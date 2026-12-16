<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Larena\Storage\FirstRun\SitePagesStorage;
use Larena\Storage\Runtime\DatabaseReadContracts;

/**
 * A page made of «Блоки страницы» keeps them until they are moved into the page editor (stand docara 12.12.2026: the
 * editor opened the larena-doc articles empty, and its publication would have put an empty or a new document on the
 * site in place of the article).
 *
 * The site shows a page's document instead of its blocks (SitePageDocument), and the editor does not read the blocks:
 * a document published on such a page takes the article's place. Until the blocks are moved into the editor's document
 * without loss, a document does not go out where the page shows its blocks:
 *
 * - whyNotPublish(): a revision whose language has a document and shows blocks is not published in that language
 *   (`site_page_document_replaces_blocks`), whoever publishes (the card, the editor's port, a schedule, an operation),
 *   unless the page is already out there with a document: a page the editor already made keeps being published;
 * - languages(): the languages in which the page's current revision shows its blocks and the page is not out with a
 *   document: there the editor is not opened and its port saves and publishes no document (DatabaseDocumentPorts).
 *
 * A page shows its blocks in a language when its content form there is «Блоки» (SitePagesStorage::contentMode()) and it
 * has at least one block. A page of text (`body`) is not held back here.
 */
final readonly class SitePageBlocksGuard
{
    /** The reason a person is told: the document would take the place of the page's blocks. */
    public const REPLACES_BLOCKS = 'site_page_document_replaces_blocks';

    /** The same, as the document port names it in a diagnostic. */
    public const PORT_CODE = 'replaces-page-blocks';

    public function __construct(private DatabaseReadContracts $read)
    {
    }

    /**
     * Whether one language's values of a page show its blocks: «Блоки» as its content form and at least one block.
     *
     * @param array<string, mixed> $values
     */
    public static function showsBlocks(array $values): bool
    {
        $stored = $values['blocks'] ?? null;
        if (is_string($stored) && $stored !== '') {
            // A site view may hand a value as its JSON.
            try {
                $stored = json_decode($stored, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return false;
            }
        }
        if (!is_array($stored) || $stored === [] || !array_is_list($stored)) {
            return false;
        }

        return SitePagesStorage::contentMode(['blocks' => $stored] + $values) === SitePagesStorage::CONTENT_MODE_BLOCKS;
    }

    /** Why this revision of a page may not be published in the language, or null. */
    public function whyNotPublish(string $schemaId, string $recordId, string $site, string $locale, int $revision): ?string
    {
        $values = $this->read->publicValuesAt($schemaId, $recordId, $revision, $locale);
        if (!SitePageDocument::has($values, $locale) || !self::showsBlocks($values)) {
            return null;
        }

        return $this->outWithDocument($schemaId, $recordId, $site, $locale) ? null : self::REPLACES_BLOCKS;
    }

    /**
     * The languages of $languages in which the page's revision shows its blocks and the page is not out with a document
     * on $site (null: published nowhere): a document there would take the blocks' place.
     *
     * @param list<string> $languages
     * @return list<string>
     */
    public function languages(string $schemaId, string $recordId, int $revision, ?string $site, array $languages): array
    {
        $kept = [];
        foreach ($languages as $language) {
            if (!self::showsBlocks($this->read->publicValuesAt($schemaId, $recordId, $revision, $language))) {
                continue;
            }
            if ($site === null || !$this->outWithDocument($schemaId, $recordId, $site, $language)) {
                $kept[] = $language;
            }
        }

        return $kept;
    }

    /** Whether the page is published in the language with a document of that language. */
    private function outWithDocument(string $schemaId, string $recordId, string $site, string $locale): bool
    {
        $live = $this->read->publishedRevisions($schemaId, $site, $locale, [$recordId])[$recordId] ?? null;

        return $live !== null && SitePageDocument::has($this->read->publicValuesAt($schemaId, $recordId, (int) $live, $locale), $locale);
    }
}
