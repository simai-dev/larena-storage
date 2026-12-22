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
 * A move changes nothing of the record but its document: the content form, the blocks and the text stay as they were, for
 * another language may show them too (the form of the main language is what a language with none of its own shows). The
 * site picks the language's document first and the content form only where there is none (SitePageDocument), so each
 * language shows its own. The move is remembered beside the record: moved() writes a receipt with the content's hash
 * (larena_storage_document_port_receipts, no client key: the sweep keeps it), and only a document over that very content
 * goes out. Content changed after the move is held again.
 *
 * A language that is not out itself and only shows the main language's content, having none of its own, holds nothing
 * back: a document there is its first translation, and the content stays on the main language (for blocks once they
 * are moved there).
 *
 * An empty document over a text is refused as any other. Over blocks it is no document at all (SitePageDocument::of()):
 * a draft the editor once left there does not keep the page from being published with its blocks. Where the site last
 * showed a document, or the blocks were moved, an emptied one is refused (`site_page_document_empty_over_blocks`): the
 * old blocks would come back to the site unasked.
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

    /** An emptied document: the page's old blocks would come back in its place. */
    public const EMPTY_OVER_BLOCKS = 'site_page_document_empty_over_blocks';

    /** The receipts of content moved into the editor. */
    private const MOVED = [self::BLOCKS => 'blocks.moved', self::TEXT => 'text.moved'];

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
        $shown = self::shows($values);
        if ($shown === null) {
            return null;
        }
        if (!SitePageDocument::has($values, $locale)) {
            return $shown === self::BLOCKS && SitePageDocument::stored($values, $locale) !== null
                && ($this->isMoved($schemaId, $recordId, $locale, $shown, $values) || $this->outWithDocument($schemaId, $recordId, $site, $locale))
                ? self::EMPTY_OVER_BLOCKS : null;
        }
        if ($this->outWithDocument($schemaId, $recordId, $site, $locale) || $this->isMoved($schemaId, $recordId, $locale, $shown, $values)
            || $this->onlyMain($schemaId, $recordId, $revision, $site, $locale, $this->siteLanguages?->main($site), $shown, $values)) {
            return null;
        }

        return $shown === self::BLOCKS ? self::REPLACES_BLOCKS : self::REPLACES_TEXT;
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
            // Moved content whose document was taken out of the draft again is held as before: the editor would open empty.
            if (($this->isMoved($schemaId, $recordId, $language, $shown, $values) && SitePageDocument::stored($values, $language) !== null)
                || $this->onlyMain($schemaId, $recordId, $revision, $site, $language, $languages[0], $shown, $values)) {
                continue;
            }
            $kept[$language] = $shown;
        }

        return $kept;
    }

    /** Whether the revision shows the page's blocks or text in the language, with no document in their place. */
    public function showsOwn(string $schemaId, string $recordId, int $revision, string $locale): bool
    {
        $values = $this->read->publicValuesAt($schemaId, $recordId, $revision, $locale);

        return self::shows($values) !== null && !SitePageDocument::has($values, $locale);
    }

    /**
     * The page's own content of the kind as the revision holds it for the language: its text as it was written, or its
     * blocks.
     *
     * @param self::BLOCKS|self::TEXT $kind
     * @return ($kind is 'text' ? string : list<mixed>)
     */
    public function contentAt(string $schemaId, string $recordId, int $revision, string $locale, string $kind): string|array
    {
        return self::content($this->read->publicValuesAt($schemaId, $recordId, $revision, $locale), $kind);
    }

    /**
     * Remembers that the content of the kind the revision shows in the language was moved into the editor's document.
     *
     * @param self::BLOCKS|self::TEXT $kind
     */
    public function moved(string $schemaId, string $recordId, int $revision, string $locale, string $kind, string $actor): void
    {
        $this->database?->table(DatabaseDocumentPortStore::RECEIPTS_TABLE)->insert([
            'schema_id' => $schemaId,
            'record_id' => $recordId,
            'field_key' => SitePagesStorage::DOCUMENT_FIELD,
            'intent' => self::MOVED[$kind],
            'params_hash' => self::hash($this->contentAt($schemaId, $recordId, $revision, $locale, $kind)),
            'languages' => json_encode([$locale], JSON_THROW_ON_ERROR),
            'actor_id' => $actor,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * The marks a SitePack carries for one revision of a page (its record line's `moved`): each language whose content
     * the site lets go out under the document, moved in the editor or already shown with it here, by the content's hash.
     *
     * @param array<string, mixed> $values the revision's own values
     * @return list<array{locale: string, kind: self::BLOCKS|self::TEXT, sha256: string}>
     */
    public function marks(string $schemaId, string $recordId, int $revision, string $site, array $values): array
    {
        $marks = [];
        foreach (array_keys(self::documents($values)) as $locale) {
            $read = $this->read->publicValuesAt($schemaId, $recordId, $revision, $locale);
            $shown = self::shows($read);
            if ($shown !== null && ($this->isMoved($schemaId, $recordId, $locale, $shown, $read) || $this->outWithDocument($schemaId, $recordId, $site, $locale))) {
                $marks[] = ['locale' => $locale, 'kind' => $shown, 'sha256' => self::hash(self::content($read, $shown))];
            }
        }

        return $marks;
    }

    /**
     * Takes over the marks of a page's pack for one version the import has just written as $revision: a mark counts only
     * for the content the version brought (its hash), and is remembered for that content as it is stored here.
     *
     * @param array{values: array<string, mixed>, localized: array<string, array<string, mixed>>} $version of the pack
     * @param list<array{locale: string, kind: string, sha256: string}> $marks
     */
    public function carried(string $schemaId, string $recordId, int $revision, array $version, array $marks, string $actor): void
    {
        foreach (array_unique(array_column($marks, 'locale')) as $locale) {
            $kind = $this->marked($this->inPack($version, $locale), $marks, $locale);
            if ($kind !== null && !$this->isMoved($schemaId, $recordId, $locale, $kind, $this->read->publicValuesAt($schemaId, $recordId, $revision, $locale))) {
                $this->moved($schemaId, $recordId, $revision, $locale, $kind, $actor);
            }
        }
    }

    /**
     * Why an import will not put this version of a new page out in the language, or null: whyNotPublish() asked of the
     * pack, before anything is written. $values are the version's in the language, for the report to name the page.
     *
     * @param array{values: array<string, mixed>, localized: array<string, array<string, mixed>>} $version
     * @param list<array{locale: string, kind: string, sha256: string}> $marks
     * @param bool $out whether the pack puts another version out in the language first
     * @return array{reason: ?string, document: bool, values: array<string, mixed>}
     */
    public function heldInPack(array $version, array $marks, string $site, string $locale, bool $out = false): array
    {
        $values = $this->inPack($version, $locale);
        $shown = self::shows($values);
        $document = SitePageDocument::has($values, $locale);
        $reason = null;
        if ($shown !== null && $document && $this->marked($values, $marks, $locale) === null) {
            $main = $this->siteLanguages?->main($site);
            $ofMain = $main === null || $main === $locale || $out ? null : $this->inPack($version, $main);
            $onlyMain = $ofMain !== null && self::hash(self::content($values, $shown)) === self::hash(self::content($ofMain, $shown))
                && ($shown === self::TEXT || $this->marked($ofMain, $marks, (string) $main) !== null);
            $reason = $onlyMain ? null : ($shown === self::BLOCKS ? self::REPLACES_BLOCKS : self::REPLACES_TEXT);
        }

        return ['reason' => $reason, 'document' => $document, 'values' => $values];
    }

    /**
     * The kind of content the marks name for the language, when it is what the values show.
     *
     * @param array<string, mixed> $values
     * @param list<array{locale: string, kind: string, sha256: string}> $marks
     * @return self::BLOCKS|self::TEXT|null
     */
    private function marked(array $values, array $marks, string $locale): ?string
    {
        $shown = self::shows($values);

        return $shown !== null && in_array(['locale' => $locale, 'kind' => $shown, 'sha256' => self::hash(self::content($values, $shown))], $marks, true) ? $shown : null;
    }

    /**
     * A pack version's values as this site reads them in the language, translations along the fallback chain included.
     *
     * @param array{values: array<string, mixed>, localized: array<string, array<string, mixed>>} $version
     * @return array<string, mixed>
     */
    private function inPack(array $version, string $locale): array
    {
        $values = $version['values'];
        foreach (array_reverse($this->read->localeChain($locale)->locales) as $step) {
            $values = array_replace($values, $version['localized'][$step] ?? []);
        }

        return $values;
    }

    /**
     * The documents of a page's values, by language.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function documents(array $values): array
    {
        $stored = $values[SitePagesStorage::DOCUMENT_FIELD] ?? null;

        return is_array($stored) ? array_filter($stored, static fn (mixed $document, int|string $locale): bool => is_string($locale)
            && SitePageDocument::stored($values, $locale) !== null, ARRAY_FILTER_USE_BOTH) : [];
    }

    /**
     * @param self::BLOCKS|self::TEXT $kind
     * @param array<string, mixed> $values
     */
    private function isMoved(string $schemaId, string $recordId, string $locale, string $kind, array $values): bool
    {
        return $this->database !== null
            && $this->database->table(DatabaseDocumentPortStore::RECEIPTS_TABLE)
                ->where('schema_id', $schemaId)->where('record_id', $recordId)->where('field_key', SitePagesStorage::DOCUMENT_FIELD)
                ->where('intent', self::MOVED[$kind])->where('params_hash', self::hash(self::content($values, $kind)))
                ->where('languages', json_encode([$locale], JSON_THROW_ON_ERROR))->exists();
    }

    /**
     * @param array<string, mixed> $values
     * @param self::BLOCKS|self::TEXT $kind
     * @return ($kind is 'text' ? string : list<mixed>)
     */
    private static function content(array $values, string $kind): string|array
    {
        return $kind === self::BLOCKS ? self::blocks($values) : (is_string($values['body'] ?? null) ? $values['body'] : '');
    }

    /** @param string|list<mixed> $content */
    private static function hash(string|array $content): string
    {
        return hash('sha256', is_string($content) ? $content : json_encode(self::sorted($content), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** The same blocks give the same hash whatever order the database keeps an object's keys in. */
    private static function sorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sorted(...), $value);
    }

    /**
     * Whether a language that is not out itself shows only the main language's content: a document there is its first
     * translation, and the content stays where it was written. Blocks of the main language are such only once they
     * are moved there: until then the whole page is held.
     *
     * @param self::BLOCKS|self::TEXT $kind
     * @param array<string, mixed> $values
     */
    private function onlyMain(string $schemaId, string $recordId, int $revision, ?string $site, string $locale, ?string $main, string $kind, array $values): bool
    {
        if ($main === null || $locale === $main) {
            return false;
        }
        $ofMain = $this->read->publicValuesAt($schemaId, $recordId, $revision, $main);

        return self::hash(self::content($values, $kind)) === self::hash(self::content($ofMain, $kind))
            && ($kind === self::TEXT || $this->isMoved($schemaId, $recordId, $main, $kind, $ofMain))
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
