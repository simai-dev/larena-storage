<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage\Blocks;

use Larena\Layout\Blocks\ServerBlock;
use Larena\Layout\Contracts\BlockServerRenderer;

/**
 * «Меню» (blocks.yaml `storage.menu`): the links of the source chosen in the page editor (the site's pages, a storage's
 * tree), as the Framework's sf-menu reads them from markup — a nested <ul><li><a>, the visitor's page `aria-current`,
 * the branch it is in open. Without the script it stays a working list of links.
 *
 * The data is the `menu` shape the source port gave for the page's visitor (Layout's SourcePort::drawing()); with no
 * data (empty, an error, a page drawn with no reader) the element is drawn without links. A link that is not the site's
 * own path or an http(s) address is no item: a source never puts a script into a page.
 */
final class MenuBlock implements BlockServerRenderer
{
    private const MAX_ITEMS = 200;

    public function render(ServerBlock $block): string
    {
        $orientation = ($block->props['orientation'] ?? null) === 'horizontal' ? 'horizontal' : 'vertical';
        $data = $block->bindings['items'] ?? null;
        $items = ($block->states['items'] ?? null) === 'ready' && is_array($data) && is_array($data['items'] ?? null) ? $data['items'] : [];
        $count = 0;
        $list = $this->list($items, 1, $count);

        return '<'.$block->element.' orientation="'.$orientation.'"'.($orientation === 'horizontal' ? ' appearance="navigation"' : '').'>'.$list.'</'.$block->element.'>';
    }

    /** @param array<mixed> $items */
    private function list(array $items, int $level, int &$count): string
    {
        $rows = '';
        foreach ($items as $item) {
            if ($count >= self::MAX_ITEMS || ! is_array($item) || ! is_string($item['label'] ?? null) || $item['label'] === '') {
                continue;
            }
            $url = SafeLink::of($item['url'] ?? null);
            if ($url === null) {
                continue;
            }
            $count++;
            $children = $level < 2 && is_array($item['children'] ?? null) ? $this->list($item['children'], $level + 1, $count) : '';
            $active = ($item['active'] ?? false) === true;
            $rows .= '<li'.($active && $children !== '' ? ' data-open' : '').'><a href="'.self::escape($url).'"'.($active ? ' aria-current="page"' : '').'>'
                .self::escape($item['label']).'</a>'.$children.'</li>';
        }

        return $rows === '' ? '' : '<ul>'.$rows.'</ul>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
