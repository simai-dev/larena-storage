<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Larena\Storage\FirstRun\SitePagesStorage;

/**
 * The document of a site page as its visitor reads it: the Composition Document of one language out of the page's
 * field «Страница» (SitePagesStorage::DOCUMENT_FIELD, Property composition@1), taken from the values of the record
 * revision the site already read for that visitor.
 *
 * It reads nothing itself. The values are the published revision's, as ReadContracts gave them through the visitor's
 * PublishedReadVisibility filter: a draft saved after the publication, a page that is not out, a closed or an archived
 * space's page never get here, so there is no second way to a document past that one decision.
 *
 * A page has a document in a language when the field holds a JSON object for it; anything else (no field, another
 * language only, a value that is not an object) is no document, and the page shows what it showed before.
 *
 * On a page that shows its «Блоки страницы» (SitePageBlocksGuard::showsBlocks()) a document with no block of content
 * (empty(): only the page, its sections and areas) is no document either (review of 1.7.88): an editor once opened
 * there left such a draft behind, and it would have kept the page from being published or put an empty page out in
 * place of the article. The page shows its blocks, and the draft stays stored as it was.
 */
final class SitePageDocument
{
    /**
     * @param array<string, mixed> $values the public values of the record revision being shown
     * @return array<string, mixed>|null the language's document as stored, or null when the page has none in it
     */
    public static function of(array $values, string $locale): ?array
    {
        $document = self::stored($values, $locale);

        return $document !== null && self::empty($document) && SitePageBlocksGuard::showsBlocks($values) ? null : $document;
    }

    /**
     * The language's document as the values hold it, an empty one over the page's blocks too (which of() leaves out).
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>|null
     */
    public static function stored(array $values, string $locale): ?array
    {
        $stored = $values[SitePagesStorage::DOCUMENT_FIELD] ?? null;
        if (is_string($stored) && $stored !== '') {
            // A site view may hand a value as its JSON.
            try {
                $stored = json_decode($stored, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return null;
            }
        }
        if (!is_array($stored) || $stored === [] || array_is_list($stored)) {
            return null;
        }
        $document = $stored[$locale] ?? null;
        if (!is_array($document) || $document === [] || array_is_list($document) || !is_array($document['root'] ?? null)) {
            return null;
        }
        /** @var array<string, mixed> $document */
        return $document;
    }

    /** The node types a document is laid out by; every other node is a block of content. */
    private const LAYOUT = 'layout.';

    /**
     * Whether a document holds no block of content: nothing under its root but the page's layout (`layout.*` nodes:
     * the page, its sections and areas), as the editor makes a page no one has written in yet.
     *
     * @param array<string, mixed> $document
     */
    public static function empty(array $document): bool
    {
        return !self::content($document['root'] ?? null, 0);
    }

    private static function content(mixed $node, int $depth): bool
    {
        if (!is_array($node)) {
            return false;
        }
        $type = $node['type'] ?? null;
        if (!is_string($type) || !str_starts_with($type, self::LAYOUT) || $depth > self::MAX_DEPTH) {
            // A node that is not layout, or one past the depth a document is read to, counts as content: kept, never dropped.
            return true;
        }
        foreach (is_array($node['slots'] ?? null) ? $node['slots'] : [] as $children) {
            foreach (is_array($children) ? $children : [] as $child) {
                if (self::content($child, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the page has a document in the language.
     *
     * @param array<string, mixed> $values
     */
    public static function has(array $values, string $locale): bool
    {
        return self::of($values, $locale) !== null;
    }

    /** The node types whose data is not shown to a visitor: a preserved block is kept in the Document, never drawn. */
    private const NOT_SHOWN = ['content.foreign'];

    /** The data keys of a node that hold words a visitor reads as they are. */
    private const WORDS = ['title', 'label', 'action_label', 'alt', 'code', 'role'];

    /** The inline nodes a run of text is made of. */
    private const INLINE = ['text', 'field', 'break', 'link', 'component'];

    private const MAX_DEPTH = 64;

    /**
     * The words of a document a visitor reads, for a search index: the text runs of every block (paragraphs,
     * headings, lists, table cells, captions, titles), the values of filled form fields, code, labels and picture
     * descriptions, in document order, one line a block. No markup, no address, no key and no id of the Document is
     * among them; stored markup (content.html) gives its text only; a preserved block gives nothing.
     *
     * It reads only the document it is given: the caller took that document from the published values the visitor's
     * filter let through (of()), so a search document made from these words is as visible as the page itself.
     *
     * @param array<string, mixed> $document a stored Composition Document
     */
    public static function text(array $document): string
    {
        $lines = [];
        self::nodeText($document['root'] ?? null, $lines, 0);

        return implode("\n", $lines);
    }

    /** @param list<string> $lines */
    private static function nodeText(mixed $node, array &$lines, int $depth): void
    {
        if (!is_array($node) || $depth > self::MAX_DEPTH) {
            return;
        }
        $type = $node['type'] ?? null;
        if (is_string($type) && !in_array($type, self::NOT_SHOWN, true) && is_array($node['data'] ?? null)) {
            $words = [];
            if ($type === 'content.html') {
                $markup = $node['data']['markup'] ?? null;
                $words[] = is_string($markup) ? html_entity_decode(strip_tags(str_replace('<', ' <', $markup)), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
            } else {
                self::dataText($node['data'], null, $words, 0);
            }
            $line = trim((string) preg_replace('/\s+/u', ' ', implode(' ', $words)));
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        foreach (is_array($node['slots'] ?? null) ? $node['slots'] : [] as $children) {
            foreach (is_array($children) ? $children : [] as $child) {
                self::nodeText($child, $lines, $depth + 1);
            }
        }
    }

    /**
     * The words under a node's data: an inline text run's value, a filled form field's value, and the plain words
     * the block keeps under its own keys (WORDS). Every other string (an address, a reference, a media type, a
     * language name) is left out.
     *
     * @param list<string> $words
     */
    private static function dataText(mixed $value, ?string $key, array &$words, int $depth): void
    {
        if (is_string($value)) {
            if ($key !== null && in_array($key, self::WORDS, true)) {
                $words[] = $value;
            }

            return;
        }
        if (!is_array($value) || $depth > self::MAX_DEPTH) {
            return;
        }
        if (array_is_list($value) && $value !== [] && self::isRun($value)) {
            // One run of inline text: its pieces are one phrase, joined as written («Open» + «ing» is one word).
            $run = self::runText($value, 0);
            $words[] = $run;

            return;
        }
        foreach ($value as $name => $entry) {
            self::dataText($entry, is_string($name) ? $name : $key, $words, $depth + 1);
        }
    }

    /** @param list<mixed> $list */
    private static function isRun(array $list): bool
    {
        foreach ($list as $piece) {
            if (!is_array($piece) || !in_array($piece['type'] ?? null, self::INLINE, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The words of a run: a text's and a filled field's value, a link's words (never its address), an inline atom's
     * text, a space for a line break.
     *
     * @param list<mixed> $run
     */
    private static function runText(array $run, int $depth): string
    {
        $text = '';
        foreach ($run as $piece) {
            if (!is_array($piece)) {
                continue;
            }
            $text .= match ($piece['type'] ?? null) {
                'text', 'field' => is_string($piece['value'] ?? null) ? $piece['value'] : '',
                'link' => is_array($piece['children'] ?? null) && $depth < self::MAX_DEPTH ? self::runText(array_values($piece['children']), $depth + 1) : '',
                'component' => is_array($piece['props'] ?? null) && is_string($piece['props']['text'] ?? null) ? ' ' . $piece['props']['text'] . ' ' : ' ',
                default => ' ',
            };
        }

        return $text;
    }
}
