<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Illuminate\Database\ConnectionInterface;
use Larena\Core\Contracts\SiteLanguages;
use Larena\Property\Runtime\PropertyHtmlSanitizer;
use Larena\Storage\Contracts\PublicationState;
use Larena\Storage\DocumentPort\DatabaseDocumentPortStore;
use Larena\Storage\Enums\PublicationTransitionValue;
use Larena\Storage\FirstRun\SitePagesStorage;
use Larena\Storage\Runtime\DatabasePublicationLifecycle;
use Larena\Storage\Runtime\DatabaseReadContracts;

/**
 * A page's own content, its «Блоки страницы» or its «Текст» (`body`), stays until it is moved into the page editor
 * (stand docara 12.12.2026: the editor opened the larena-doc articles empty, and its publication would have put an empty
 * or a new document on the site in place of the article; docara 1.7.123: the same with a page of text).
 *
 * The site shows a page's document instead of its own content (SitePageDocument), and the editor does not read that
 * content: a document published on such a page takes its place. One rule for both kinds, by what the site shows in the
 * language (shows(), after SitePagesStorage::contentMode()):
 *
 * - whyNotPublish(): a revision whose language has a document over its own content is not published in that language
 *   (`site_page_document_replaces_blocks`, `site_page_document_replaces_text`), whoever publishes (the card, the
 *   editor's port, a schedule, an operation), unless the page is out there with a document, or was when it was taken
 *   down: a page the editor already made keeps being published;
 * - languages(): the languages in which the page's current revision is held so: there the editor's port saves and
 *   publishes no document (DatabaseDocumentPorts), and the editor's page offers to move the content.
 *
 * Moving blocks turns the page's content form to «Текст», so the revision shows no blocks any more. A page's text stays
 * in the record as it was (another language may show it too), so a move is remembered beside the record: moved() writes
 * a receipt with the text's hash (larena_storage_document_port_receipts, no client key: the sweep keeps it), and only a
 * document over that very text goes out. A text changed after the move is held again.
 *
 * A language that is not out itself and only shows the main language's text, having none of its own, holds nothing back:
 * a document there is its first translation, and the text stays on the main language. An empty document over blocks is no document at all (SitePageDocument::of()); over a text it
 * is one, and is refused.
 */
final readonly class SitePageBlocksGuard
{
    /** What the site shows of a page without a document. */
    public const BLOCKS = 'blocks';

    public const TEXT = 'text';

    /** The reason a person is told: the document would take the place of the page's blocks. */
    public const REPLACES_BLOCKS = 'site_page_document_replaces_blocks';

    /** The same for the page's «Текст». */
    public const REPLACES_TEXT = 'site_page_document_replaces_text';

    /** The same, as the document port names it in a diagnostic. */
    public const PORT_CODE = 'replaces-page-blocks';

    public const PORT_CODE_TEXT = 'replaces-page-text';

    /** The receipt of a text moved into the editor. */
    private const MOVED = 'text.moved';

    /** @param ConnectionInterface|null $database where moves and past publications are read; without it none is known */
    public function __construct(
        private DatabaseReadContracts $read,
        private ?ConnectionInterface $database = null,
        private ?SiteLanguages $siteLanguages = null,
    ) {
    }

    /**
     * What one language's values of a page show of its own: `blocks`, `text`, or null when there is nothing to lose.
     *
     * @param array<string, mixed> $values
     * @return self::BLOCKS|self::TEXT|null
     */
    public static function shows(array $values): ?string
    {
        return match (true) {
            self::showsBlocks($values) => self::BLOCKS,
            self::showsText($values) => self::TEXT,
            default => null,
        };
    }

    /**
     * Whether one language's values of a page show its blocks: «Блоки» as its content form and at least one block.
     *
     * @param array<string, mixed> $values
     */
    public static function showsBlocks(array $values): bool
    {
        $stored = self::blocks($values);

        return $stored !== [] && SitePagesStorage::contentMode(['blocks' => $stored] + $values) === SitePagesStorage::CONTENT_MODE_BLOCKS;
    }

    /**
     * Whether one language's values of a page show its text: «Текст» as its content form and something a visitor sees in
     * `body` (words or a picture; an editor's empty paragraph is nothing).
     *
     * @param array<string, mixed> $values
     */
    public static function showsText(array $values): bool
    {
        $body = $values['body'] ?? null;
        if (!is_string($body) || trim($body) === ''
            || SitePagesStorage::contentMode(['blocks' => self::blocks($values)] + $values) !== SitePagesStorage::CONTENT_MODE_TEXT) {
            return false;
        }

        return trim(PropertyHtmlSanitizer::plainText($body), " \u{00A0}") !== '' || str_contains(PropertyHtmlSanitizer::sanitize($body), '<img');
    }

    /** Why this revision of a page may not be published in the language, or null. */
    public function whyNotPublish(string $schemaId, string $recordId, string $site, string $locale, int $revision): ?string
    {
        $values = $this->read->publicValuesAt($schemaId, $recordId, $revision, $locale);
        if (!SitePageDocument::has($values, $locale)) {
            return null;
        }
        $shown = self::shows($values);
        if ($shown === null || $this->outWithDocument($schemaId, $recordId, $site, $locale)) {
            return null;
        }
        if ($shown === self::BLOCKS) {
            return self::REPLACES_BLOCKS;
        }

        return $this->isMoved($schemaId, $recordId, $locale, $values)
            || $this->onlyMainText($schemaId, $recordId, $revision, $site, $locale, $this->siteLanguages?->main($site), $values) ? null : self::REPLACES_TEXT;
    }

    /**
     * The languages of $languages (the main one first) in which a document would take the place of the page's own content
     * on $site (null: published nowhere), and of which: `blocks` or `text`.
     *
     * @param list<string> $languages
     * @return array<string, self::BLOCKS|self::TEXT>
     */
    public function languages(string $schemaId, string $recordId, int $revision, ?string $site, array $languages): array
    {
        $kept = [];
        foreach ($languages as $language) {
            $values = $this->read->publicValuesAt($schemaId, $recordId, $revision, $language);
            $shown = self::shows($values);
            if ($shown === null || ($site !== null && $this->outWithDocument($schemaId, $recordId, $site, $language))) {
                continue;
            }
            // A moved text whose document was taken out of the draft again is held as before: the editor would open empty.
            if ($shown === self::TEXT && (($this->isMoved($schemaId, $recordId, $language, $values) && SitePageDocument::has($values, $language))
                || $this->onlyMainText($schemaId, $recordId, $revision, $site, $language, $languages[0], $values))) {
                continue;
            }
            $kept[$language] = $shown;
        }

        return $kept;
    }

    /** The page's «Текст» as the revision holds it for the language, as it was written. */
    public function textAt(string $schemaId, string $recordId, int $revision, string $locale): string
    {
        $body = $this->read->publicValuesAt($schemaId, $recordId, $revision, $locale)['body'] ?? null;

        return is_string($body) ? $body : '';
    }

    /** Remembers that a person moved this text of the page into the editor's document of the language. */
    public function moved(string $schemaId, string $recordId, string $locale, string $text, string $actor): void
    {
        $this->database?->table(DatabaseDocumentPortStore::RECEIPTS_TABLE)->insert([
            'schema_id' => $schemaId,
            'record_id' => $recordId,
            'field_key' => SitePagesStorage::DOCUMENT_FIELD,
            'intent' => self::MOVED,
            'params_hash' => hash('sha256', $text),
            'languages' => json_encode([$locale], JSON_THROW_ON_ERROR),
            'actor_id' => $actor,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** @param array<string, mixed> $values */
    private function isMoved(string $schemaId, string $recordId, string $locale, array $values): bool
    {
        return $this->database !== null && is_string($values['body'] ?? null)
            && $this->database->table(DatabaseDocumentPortStore::RECEIPTS_TABLE)
                ->where('schema_id', $schemaId)->where('record_id', $recordId)->where('field_key', SitePagesStorage::DOCUMENT_FIELD)
                ->where('intent', self::MOVED)->where('params_hash', hash('sha256', $values['body']))
                ->where('languages', json_encode([$locale], JSON_THROW_ON_ERROR))->exists();
    }

    /**
     * Whether a language that is not out itself shows only the main language's text: a document there is its first
     * translation, and the text stays where it was written.
     *
     * @param array<string, mixed> $values
     */
    private function onlyMainText(string $schemaId, string $recordId, int $revision, ?string $site, string $locale, ?string $main, array $values): bool
    {
        return $main !== null && $locale !== $main
            && ($values['body'] ?? null) === $this->textAt($schemaId, $recordId, $revision, $main)
            && ($site === null || !isset($this->read->publishedRevisions($schemaId, $site, $locale, [$recordId])[$recordId]));
    }

    /**
     * Whether the page is published in the language with a document of that language; for a page taken down, whether the
     * last thing the site showed there was one.
     */
    private function outWithDocument(string $schemaId, string $recordId, string $site, string $locale): bool
    {
        $shown = $this->read->publishedRevisions($schemaId, $site, $locale, [$recordId])[$recordId]
            ?? $this->database?->table(DatabasePublicationLifecycle::LOG_TABLE)
                ->where('publication_id', PublicationState::identity($schemaId, $recordId, $site, $locale))
                ->whereIn('transition', [PublicationTransitionValue::Publish->value, PublicationTransitionValue::SweepPublish->value])
                ->orderByDesc('id')->value('revision');

        return $shown !== null && SitePageDocument::has($this->read->publicValuesAt($schemaId, $recordId, (int) $shown, $locale), $locale);
    }

    /**
     * @param array<string, mixed> $values
     * @return list<mixed>
     */
    private static function blocks(array $values): array
    {
        $stored = $values['blocks'] ?? null;
        if (is_string($stored) && $stored !== '') {
            // A site view may hand a value as its JSON.
            try {
                $stored = json_decode($stored, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return [];
            }
        }

        return is_array($stored) && array_is_list($stored) ? $stored : [];
    }
}
