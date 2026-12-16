<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage\Blocks;

use Larena\Layout\Blocks\ServerBlock;
use Larena\Layout\Contracts\BlockServerRenderer;
use Larena\Storage\Contracts\PublishedListQuery;

/**
 * «Список записей» (blocks.yaml `storage.records`): the records of the storage list chosen in the page editor, in the
 * `cards` shape the source port gave for the page's visitor (Layout's SourcePort::drawing()), drawn by the Framework's
 * sf-list from its `items` attribute (JSON): a card's title is the row's text, its text the second line, its badge and
 * an ISO date as they are. At most one published list page of rows (PublishedListQuery::MAX_LIMIT, the most a source
 * reads): a longer answer is cut there.
 *
 * With no data (empty, an error, a page drawn with no reader) the list is drawn empty: sf-list shows its own empty state.
 */
final class RecordsBlock implements BlockServerRenderer
{

    private const ISO_DATE = '/\A\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?\z/D';

    public function render(ServerBlock $block): string
    {
        $data = $block->bindings['items'] ?? null;
        $cards = ($block->states['items'] ?? null) === 'ready' && is_array($data) && is_array($data['items'] ?? null) ? $data['items'] : [];
        $rows = [];
        foreach ($cards as $index => $card) {
            if (count($rows) >= PublishedListQuery::MAX_LIMIT || ! is_array($card) || ! is_string($card['title'] ?? null) || $card['title'] === '') {
                continue;
            }
            $row = ['id' => is_string($card['id'] ?? null) && $card['id'] !== '' ? $card['id'] : 'card-'.$index, 'text' => $card['title']];
            if (is_string($card['text'] ?? null) && $card['text'] !== '') {
                $row['supporting'] = $card['text'];
            }
            if (is_string($card['badge'] ?? null) && $card['badge'] !== '') {
                $row['badge'] = $card['badge'];
            }
            if (is_string($card['date'] ?? null) && preg_match(self::ISO_DATE, $card['date']) === 1) {
                $row['date'] = $card['date'];
            }
            $rows[] = $row;
        }
        $json = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return '<'.$block->element.' items="'.self::escape($json === false ? '[]' : $json).'"></'.$block->element.'>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
