<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Larena\Property\Runtime\CompositionDocument;
use Larena\Property\Runtime\PropertyHtmlSanitizer;

/**
 * «Перевести»: a page's «Блоки страницы», or its «Текст» (of()), as the page editor's document, for one language (step 2
 * of the docara articles, 12.12.2026). Pure: blocks in, a document or the reason there is none out; nothing is written
 * here.
 *
 * Only «Текст» blocks (`larena.text`) are moved, and only what the editor's document holds without loss: their body,
 * Property html@1 as the site shows it (PropertyHtmlSanitizer), is read as content nodes in order —
 *
 *   p → paragraph; h2–h4 → heading of that level; ul/ol → list (ol ordered), li → list item whose own words are its
 *   content and whose paragraphs, lists, code and quotes are inside it; blockquote → quote; pre → code (its text as
 *   it is); table → table, its first row the header when the table has a head; strong, em, code, del → the marks
 *   strong, em, code, strike; a → link; br → a break.
 *
 * A page is not moved at all when part of it would be lost: a block of another type (a menu, a list, the docs parts),
 * a picture (a person moves pictures into the site's files), a player, a frame or a form in the stored HTML (EMBED), a
 * table cell with more than words in it, heading cells the editor's table has no place for, words marked inside a code
 * block, a part standing where the editor has no place for it (LOSS), or more nodes than one language value of the editor
 * holds (the Framework's document port: 200). At the end the words of the document are compared with the words the site
 * shows: any difference is LOSS too. The page keeps its content then.
 *
 * The document is the editor's own page: layout.page → one section of normal width → one area → the content, as
 * sf-editor makes an empty page (emptyDocument), so the editor opens it as it opens a page it made.
 */
final class SitePageBlocksTranslation
{
    /** A block of a type the editor's document cannot hold yet. */
    public const OTHER_BLOCK = 'site_page_blocks_translation_other_block';

    /** A picture: a person moves it into the site's files first. */
    public const PICTURE = 'site_page_blocks_translation_picture';

    /** A table cell with paragraphs, lists or code in it: the editor's table holds words in a cell. */
    public const CELL = 'site_page_blocks_translation_cell';

    /** Heading cells the editor's table has no place for: it has a heading row, a heading column, or both. */
    public const TABLE_HEAD = 'site_page_blocks_translation_table_head';

    /** A code block with a link or marked words in it: the editor's code block holds plain text. */
    public const CODE = 'site_page_blocks_translation_code';

    /** A frame, a player, a drawing, a script or a form in the stored HTML: the site does not show it, the editor cannot hold it. */
    public const EMBED = 'site_page_blocks_translation_embed';

    /** A part that stands where the editor has no place for it, or words that would not come through. */
    public const LOSS = 'site_page_blocks_translation_loss';

    /** More nodes than one language value of the editor holds. */
    public const TOO_BIG = 'site_page_blocks_translation_too_big';

    /** Nothing to move: no blocks, or no words in them. */
    public const EMPTY = 'site_page_blocks_translation_empty';

    private const TEXT_BLOCK = 'larena.text';

    private const MARKS = ['strong' => 'strong', 'em' => 'em', 'code' => 'code', 'del' => 'strike'];

    /** The elements that stand as a node of their own; anything else inside a block is words. */
    private const BLOCKS = ['p', 'h2', 'h3', 'h4', 'ul', 'ol', 'blockquote', 'pre', 'table'];

    private const EMBEDDED = ['iframe', 'object', 'embed', 'video', 'audio', 'svg', 'math', 'canvas', 'script', 'noscript', 'template',
        'form', 'input', 'select', 'textarea', 'button'];

    private int $sequence = 0;

    private ?string $refusal = null;

    private function __construct()
    {
    }

    /**
     * A page's «Текст» as the document (document()): one text of the page, read as a «Текст» block is.
     *
     * @return array{document: array<string, mixed>, nodes: int}|array{reason: string, nodes?: int, block?: string}
     */
    public static function of(string $text, string $id, string $locale, int $maxNodes = CompositionDocument::MAX_NODES): array
    {
        return self::document([['type' => self::TEXT_BLOCK, 'params' => ['body' => $text]]], $id, $locale, $maxNodes);
    }

    /**
     * The document of the blocks in the language, or the reason they are not moved (a constant of this class).
     *
     * @param list<mixed> $blocks the page's `blocks` value in that language
     * @param string $id the document's id (the editor's rule: a letter or digit first, then letters, digits and . _ : -)
     * @return array{document: array<string, mixed>, nodes: int}|array{reason: string, nodes?: int, block?: string}
     */
    public static function document(array $blocks, string $id, string $locale, int $maxNodes = CompositionDocument::MAX_NODES): array
    {
        $translation = new self();
        $content = [];
        $words = '';
        foreach ($blocks as $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            if ($type !== self::TEXT_BLOCK) {
                return ['reason' => self::OTHER_BLOCK, 'block' => is_string($type) ? mb_substr($type, 0, 64) : '?'];
            }
            $body = $block['params']['body'] ?? null;
            if (!is_string($body)) {
                continue;
            }
            array_push($content, ...$translation->blocksOf($body));
            $words .= ' ' . PropertyHtmlSanitizer::plainText($body);
            if ($translation->refusal !== null) {
                return ['reason' => $translation->refusal];
            }
        }
        if ($content === []) {
            return ['reason' => self::EMPTY];
        }
        $document = [
            'schema' => CompositionDocument::SCHEMA,
            'schema_version' => 1,
            'id' => self::documentId($id),
            'profile' => 'ui-layout',
            'locale' => $locale,
            'root' => ['id' => 'root', 'type' => 'layout.page', 'slots' => ['default' => [
                ['id' => 's1', 'type' => 'layout.section', 'props' => ['width' => 'full', 'padding_y' => 0], 'slots' => ['default' => [
                    ['id' => 'a1', 'type' => 'layout.area', 'slots' => ['default' => $content]],
                ]]],
            ]]],
        ];
        if (self::letters($words) !== self::letters(SitePageDocument::text($document))) {
            return ['reason' => self::LOSS];
        }
        $nodes = CompositionDocument::nodes($document);
        if ($nodes > $maxNodes) {
            return ['reason' => self::TOO_BIG, 'nodes' => $nodes];
        }

        return ['document' => $document, 'nodes' => $nodes];
    }

    /** The words without the space and the unseen characters between them. */
    private static function letters(string $words): string
    {
        return (string) preg_replace('/[\s\p{Z}\p{Cc}\p{Cf}]+/u', '', $words);
    }

    /** The editor's document id from an element's ref, as sf-editor makes it (emptyPortDocument); "page" when nothing is left. */
    public static function documentId(string $ref): string
    {
        $id = (string) preg_replace('/[^a-zA-Z0-9._:-]+/u', '-', $ref);
        $id = (string) preg_replace('/^[^a-zA-Z0-9]+/u', '', $id);
        $id = (string) preg_replace('/[-.:_]+$/u', '', substr($id, 0, 120));

        return $id === '' ? 'page' : $id;
    }

    /** @return list<array<string, mixed>> the nodes of one block's body */
    private function blocksOf(string $html): array
    {
        $this->notShown($html);
        $clean = PropertyHtmlSanitizer::sanitize($html);
        if (trim($clean) === '') {
            return [];
        }
        $body = self::parsed($clean)->getElementsByTagName('body')->item(0);

        return $body === null ? [] : $this->flow($body);
    }

    /** What the stored HTML holds and the site leaves out: the editor would leave it out without a word too. */
    private function notShown(string $html): void
    {
        if (trim($html) === '') {
            return;
        }
        foreach (self::parsed($html)->getElementsByTagName('*') as $element) {
            $name = strtolower($element->localName ?? '');
            if (in_array($name, self::EMBEDDED, true)) {
                $this->refusal ??= self::EMBED;
            } elseif ($name === 'img') {
                $this->refusal ??= self::PICTURE;
            }
        }
    }

    private static function parsed(string $html): DOMDocument
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $dom->loadHTML('<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'
                . $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NODEFDTD);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $dom;
    }

    /**
     * The children of a container as block nodes: each block element its node, words between them a paragraph.
     *
     * @return list<array<string, mixed>>
     */
    private function flow(DOMNode $parent): array
    {
        $nodes = [];
        $words = [];
        $close = function () use (&$nodes, &$words): void {
            $inline = self::trimmed($words);
            if ($inline !== []) {
                $nodes[] = ['id' => $this->id(), 'type' => 'content.paragraph', 'data' => ['content' => $inline]];
            }
            $words = [];
        };
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && in_array(strtolower($child->localName ?? ''), self::BLOCKS, true)) {
                $close();
                $node = $this->block($child);
                if ($node !== null) {
                    $nodes[] = $node;
                }
                continue;
            }
            array_push($words, ...$this->inline($child, []));
        }
        $close();

        return $nodes;
    }

    /** @return array<string, mixed>|null */
    private function block(DOMElement $element): ?array
    {
        $name = strtolower($element->localName ?? '');

        return match ($name) {
            'p' => ($inline = self::trimmed($this->inlineOf($element))) === [] ? null
                : ['id' => $this->id(), 'type' => 'content.paragraph', 'data' => ['content' => $inline]],
            'h2', 'h3', 'h4' => ($inline = self::trimmed($this->inlineOf($element))) === [] ? null
                : ['id' => $this->id(), 'type' => 'content.heading', 'data' => ['level' => (int) $name[1], 'content' => $inline]],
            'ul', 'ol' => $this->list($element, $name === 'ol'),
            'blockquote' => ($inside = $this->flow($element)) === [] ? null
                : ['id' => $this->id(), 'type' => 'content.quote', 'slots' => ['default' => $inside]],
            'pre' => $this->code($element),
            'table' => $this->table($element),
            default => null,
        };
    }

    /** @return array<string, mixed>|null */
    private function list(DOMElement $element, bool $ordered): ?array
    {
        $id = $this->id();
        $items = [];
        $this->only($element, ['li']);
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->localName ?? '') === 'li') {
                $items[] = $this->item($child);
            }
        }
        if ($items === []) {
            return null;
        }
        $node = ['id' => $id, 'type' => 'content.list', 'slots' => ['items' => $items]];
        if ($ordered) {
            $node['props'] = ['ordered' => true];
        }

        return $node;
    }

    /**
     * A list item: its words before its first block are its content, the rest is inside it. An item of a loose list
     * (its words in a paragraph) keeps the paragraph, so it is spaced as it was.
     *
     * @return array<string, mixed>
     */
    private function item(DOMElement $element): array
    {
        $id = $this->id();
        $words = [];
        $rest = null;
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && in_array(strtolower($child->localName ?? ''), self::BLOCKS, true)) {
                $rest = $child;
                break;
            }
            array_push($words, ...$this->inline($child, []));
        }
        $node = ['id' => $id, 'type' => 'content.list-item', 'data' => ['content' => self::trimmed($words)]];
        if ($rest !== null) {
            $holder = $element->ownerDocument?->createElement('div');
            if ($holder !== null) {
                for ($at = $rest; $at !== null; $at = $next) {
                    $next = $at->nextSibling;
                    $holder->appendChild($at->cloneNode(true));
                }
                $inside = $this->flow($holder);
                if ($inside !== []) {
                    $node['slots'] = ['default' => $inside];
                }
            }
        }

        return $node;
    }

    /** @return array<string, mixed> */
    private function code(DOMElement $element): array
    {
        $code = $this->codeText($element);
        // Markdown ends a code block with a line feed; the block draws no empty last line for it.
        if (str_ends_with($code, "\n")) {
            $code = substr($code, 0, -1);
        }

        return ['id' => $this->id(), 'type' => 'content.code', 'data' => ['code' => $code]];
    }

    /** The text of a code block, a break as a line feed; anything but text in it is refused. */
    private function codeText(DOMElement $element): string
    {
        $text = '';
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMText) {
                $text .= $child->data;
            } elseif ($child instanceof DOMElement) {
                $name = strtolower($child->localName ?? '');
                if ($name === 'br') {
                    $text .= "\n";
                    continue;
                }
                if ($name !== 'code') {
                    $this->refusal ??= self::CODE;
                }
                $text .= $this->codeText($child);
            }
        }

        return $text;
    }

    /**
     * Nothing stands in the element but the named ones and the space between them: a list in a list with no item around
     * it, words in a table outside its cells would be left out.
     *
     * @param list<string> $names
     */
    private function only(DOMElement $element, array $names): void
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMText ? trim($child->data) !== ''
                : $child instanceof DOMElement && !in_array(strtolower($child->localName ?? ''), $names, true)) {
                $this->refusal ??= self::LOSS;
            }
        }
    }

    /**
     * Which heading cells the editor's table keeps: its heading row, its heading column, both or none.
     *
     * @param list<list<bool>> $heads whether each cell of each row is a heading
     */
    private function header(array $heads, bool $headRow): string
    {
        $row = $headRow || !in_array(false, $heads[0], true);
        $rest = $row ? array_slice($heads, 1) : $heads;
        $column = $rest !== [] && !in_array(false, array_map(static fn (array $cells): bool => $cells[0], $rest), true);
        foreach ($rest as $cells) {
            if (in_array(true, $column ? array_slice($cells, 1) : $cells, true)) {
                $this->refusal ??= self::TABLE_HEAD;
            }
        }

        return $row ? ($column ? 'both' : 'row') : ($column ? 'column' : 'none');
    }

    /** @return array<string, mixed>|null */
    private function table(DOMElement $element): ?array
    {
        $rows = [];
        $heads = [];
        $head = false;
        $this->only($element, ['thead', 'tbody', 'tr']);
        foreach (['thead', 'tbody'] as $part) {
            foreach ($element->getElementsByTagName($part) as $group) {
                $this->only($group, ['tr']);
            }
        }
        foreach ($element->getElementsByTagName('tr') as $row) {
            $cells = [];
            $headings = [];
            $this->only($row, ['td', 'th']);
            foreach ($row->childNodes as $cell) {
                if (!($cell instanceof DOMElement) || !in_array(strtolower($cell->localName ?? ''), ['td', 'th'], true)) {
                    continue;
                }
                foreach ($cell->getElementsByTagName('*') as $inside) {
                    if (in_array(strtolower($inside->localName ?? ''), self::BLOCKS, true)) {
                        $this->refusal ??= self::CELL;
                    }
                }
                $cells[] = self::trimmed($this->inlineOf($cell));
                $headings[] = strtolower($cell->localName ?? '') === 'th';
            }
            if ($cells !== []) {
                $head = $head || ($rows === [] && $row->parentNode instanceof DOMElement && strtolower($row->parentNode->localName ?? '') === 'thead');
                $rows[] = $cells;
                $heads[] = $headings;
            }
        }
        if ($rows === []) {
            return null;
        }

        // The look the page had: a table of a text is drawn with stripes and no frame (owner 2026-12-04 and 2026-12-12).
        return ['id' => $this->id(), 'type' => 'content.table', 'props' => ['header' => $this->header($heads, $head), 'look' => 'stripe'], 'data' => ['rows' => $rows]];
    }

    /** @return list<array<string, mixed>> */
    private function inlineOf(DOMElement $element): array
    {
        $runs = [];
        foreach ($element->childNodes as $child) {
            array_push($runs, ...$this->inline($child, []));
        }

        return $runs;
    }

    /**
     * The words of a node with the marks around it: text runs, breaks and links.
     *
     * @param list<string> $marks
     * @return list<array<string, mixed>>
     */
    private function inline(DOMNode $node, array $marks): array
    {
        if ($node instanceof DOMText) {
            $value = (string) preg_replace('/[ \t\r\n\f]+/', ' ', $node->data);
            if ($value === '') {
                return [];
            }
            $run = ['type' => 'text', 'value' => $value];
            if ($marks !== []) {
                $run['marks'] = $marks;
            }

            return [$run];
        }
        if (!($node instanceof DOMElement)) {
            return [];
        }
        $name = strtolower($node->localName ?? '');
        if ($name === 'img') {
            $this->refusal ??= self::PICTURE;

            return [];
        }
        if ($name === 'br') {
            return [['type' => 'break']];
        }
        if (isset(self::MARKS[$name]) && !in_array(self::MARKS[$name], $marks, true)) {
            $marks = [...$marks, self::MARKS[$name]];
        } elseif (!isset(self::MARKS[$name]) && $name !== 'a') {
            // A block inside words (a paragraph in a link, an item outside a list): its place would be lost.
            $this->refusal ??= self::LOSS;
        }
        $runs = [];
        foreach ($node->childNodes as $child) {
            array_push($runs, ...$this->inline($child, $marks));
        }
        if ($name === 'a' && $node->getAttribute('href') !== '') {
            // A link holds words only: one with a break in it is the same link before and after the break.
            $href = $node->getAttribute('href');
            $links = [];
            $words = [];
            foreach ([...$runs, null] as $run) {
                if ($run !== null && $run['type'] === 'text') {
                    $words[] = $run;
                    continue;
                }
                if ($words !== []) {
                    $links[] = ['type' => 'link', 'href' => $href, 'children' => $words];
                    $words = [];
                }
                if ($run !== null) {
                    $links[] = $run;
                }
            }

            return $links;
        }

        return $runs;
    }

    /**
     * The runs without the space HTML does not draw: at the start and the end, and twice in a row.
     *
     * @param list<array<string, mixed>> $runs
     * @return list<array<string, mixed>>
     */
    private static function trimmed(array $runs): array
    {
        $out = [];
        $space = true;
        foreach ($runs as $run) {
            if (($run['type'] ?? null) === 'break') {
                $out[] = $run;
                $space = true;
                continue;
            }
            if (($run['type'] ?? null) === 'link') {
                $run['children'] = self::trimmedInside($run['children'], $space);
                if ($run['children'] === []) {
                    continue;
                }
                $last = $run['children'][count($run['children']) - 1]['value'];
                $space = str_ends_with($last, ' ');
                $out[] = $run;
                continue;
            }
            $value = $space ? ltrim((string) $run['value'], ' ') : (string) $run['value'];
            if ($value === '') {
                continue;
            }
            $run['value'] = $value;
            $space = str_ends_with($value, ' ');
            $out[] = $run;
        }
        // The space at the end goes, and a break the block ends with draws nothing.
        while ($out !== []) {
            $last = count($out) - 1;
            if (($out[$last]['type'] ?? null) === 'break') {
                array_pop($out);
                continue;
            }
            if (($out[$last]['type'] ?? null) === 'text') {
                $out[$last]['value'] = rtrim((string) $out[$last]['value'], ' ');
                if ($out[$last]['value'] === '') {
                    array_pop($out);
                    continue;
                }
            }
            if (($out[$last]['type'] ?? null) === 'link') {
                $children = $out[$last]['children'];
                $end = count($children) - 1;
                $children[$end]['value'] = rtrim((string) $children[$end]['value'], ' ');
                if ($children[$end]['value'] === '') {
                    array_pop($children);
                }
                if ($children === []) {
                    array_pop($out);
                    continue;
                }
                $out[$last]['children'] = $children;
            }
            break;
        }

        return $out;
    }

    /**
     * A link's own runs with the space before them already counted.
     *
     * @param list<array<string, mixed>> $runs
     * @return list<array<string, mixed>>
     */
    private static function trimmedInside(array $runs, bool $space): array
    {
        $out = [];
        foreach ($runs as $run) {
            $value = $space ? ltrim((string) $run['value'], ' ') : (string) $run['value'];
            if ($value === '') {
                continue;
            }
            $run['value'] = $value;
            $space = str_ends_with($value, ' ');
            $out[] = $run;
        }

        return $out;
    }

    private function id(): string
    {
        return 'b' . (++$this->sequence);
    }
}
