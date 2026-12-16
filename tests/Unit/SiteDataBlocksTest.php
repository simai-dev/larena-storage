<?php

declare(strict_types=1);

use Larena\Layout\Blocks\BlockRegistry;
use Larena\Layout\Blocks\ServerBlock;
use Larena\Storage\SitePage\Blocks\MenuBlock;
use Larena\Storage\SitePage\Blocks\RecordsBlock;
use Larena\Storage\SitePage\Blocks\SafeLink;

require_once __DIR__ . '/../../vendor/autoload.php';

/*
 * The site's blocks with data (blocks.yaml): «Список записей» and «Меню» join the page editor's catalogue in the group
 * «Данные», each with a binding the editor offers a source for (the source port, by its shape), and their server classes
 * draw what the source gave the page's visitor with the Framework's elements only.
 */
if (! class_exists(BlockRegistry::class)) {
    echo "Site data blocks skipped: larena/layout is not installed.\n";

    return;
}

// The catalogue holds both blocks with a source: Layout accepts the file, each block binds `items` in its shape.
$blocks = new BlockRegistry();
$blocks->declare('larena/storage', __DIR__ . '/../../blocks.yaml');
assert($blocks->problems() === [], json_encode($blocks->problems()));
$manifests = json_decode((string) json_encode($blocks->manifests()), true);
assert(array_keys($manifests) === ['storage.menu', 'storage.records'] || array_keys($manifests) === ['storage.records', 'storage.menu'], json_encode(array_keys($manifests)));
assert($manifests['storage.records']['data_bindings']['items']['shapes'] === ['cards'] && $manifests['storage.records']['catalogue']['group'] === 'data');
assert($manifests['storage.menu']['data_bindings']['items']['shapes'] === ['menu'] && $manifests['storage.menu']['catalogue']['group'] === 'data');
assert($manifests['storage.records']['renderer'] === ['kind' => 'custom-element', 'name' => 'sf-list']);
assert($manifests['storage.menu']['renderer'] === ['kind' => 'custom-element', 'name' => 'sf-menu']);
assert($blocks->owner('storage.records') === ['package' => 'larena/storage', 'server' => RecordsBlock::class]);
assert($blocks->owner('storage.menu') === ['package' => 'larena/storage', 'server' => MenuBlock::class]);
assert($blocks->types()->label('storage.records', 'ru') === 'Список записей' && $blocks->types()->label('storage.menu', 'ru') === 'Меню');
assert($blocks->types()->label('storage.records', 'en') === 'Record list' && $blocks->types()->label('storage.menu', 'en') === 'Menu');
// The editor offers a source for a binding by its shape: the sources of `cards` (a storage's lists) and of `menu`.
assert(array_key_exists('cards', $blocks->types()->dataShapes()) && array_key_exists('menu', $blocks->types()->dataShapes()));

$block = static fn (string $element, array $bindings, array $states, array $props = []): ServerBlock => new ServerBlock(
    'storage.x', 'n1', $element, [], $props, [], 'ru', false, $bindings, $states);

// «Меню»: the nested list sf-menu reads, the visitor's page current, its branch open; what is no safe link is no item.
$menu = (new MenuBlock())->render($block('sf-menu', ['items' => ['items' => [
    ['label' => 'Главная', 'url' => '/', 'active' => false],
    ['label' => 'Каталог <b>', 'url' => '/catalog', 'active' => true, 'children' => [
        ['label' => 'Чайники', 'url' => '/catalog/kettles', 'active' => true],
        ['label' => 'Плохая', 'url' => 'javascript:alert(1)', 'active' => false],
    ]],
    ['label' => 'Чужая', 'url' => '//evil.example/x'],
    ['label' => 'Внешняя', 'url' => 'https://example.org/a?b=1&c=2'],
]]], ['items' => 'ready'], ['orientation' => 'horizontal']));
assert($menu === '<sf-menu orientation="horizontal" appearance="navigation"><ul><li><a href="/">Главная</a></li>'
    . '<li data-open><a href="/catalog" aria-current="page">Каталог &lt;b&gt;</a><ul><li><a href="/catalog/kettles" aria-current="page">Чайники</a></li></ul></li>'
    . '<li><a href="https://example.org/a?b=1&amp;c=2">Внешняя</a></li></ul></sf-menu>', $menu);
foreach ([[[], []], [['items' => null], ['items' => 'error']], [['items' => ['items' => []]], ['items' => 'empty']]] as [$bindings, $states]) {
    assert((new MenuBlock())->render($block('sf-menu', $bindings, $states)) === '<sf-menu orientation="vertical"></sf-menu>');
}

// «Список записей»: the cards as sf-list's rows in its items attribute, escaped; a date only when it is ISO.
$records = (new RecordsBlock())->render($block('sf-list', ['items' => ['items' => [
    ['id' => 'r1', 'title' => 'Новость "1"', 'text' => '<script>x</script>', 'badge' => 'новое', 'date' => '2026-12-12'],
    ['title' => 'Без id', 'date' => 'вчера'],
    ['text' => 'без заголовка'],
]]], ['items' => 'ready']));
preg_match('/\A<sf-list items="([^"]*)"><\/sf-list>\z/', $records, $match);
assert(isset($match[1]), $records);
$rows = json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
assert($rows === [
    ['id' => 'r1', 'text' => 'Новость "1"', 'supporting' => '<script>x</script>', 'badge' => 'новое', 'date' => '2026-12-12'],
    ['id' => 'card-1', 'text' => 'Без id'],
], json_encode($rows, JSON_UNESCAPED_UNICODE));
assert(! str_contains($records, '<script>'), 'the text is in an escaped attribute, never markup');
assert((new RecordsBlock())->render($block('sf-list', ['items' => null], ['items' => 'error'])) === '<sf-list items="[]"></sf-list>');
// No more rows than one published list page (the most a source reads).
$many = array_map(static fn (int $n): array => ['id' => 'r'.$n, 'title' => 'T'.$n], range(1, \Larena\Storage\Contracts\PublishedListQuery::MAX_LIMIT + 5));
preg_match('/items="([^"]*)"/', (new RecordsBlock())->render($block('sf-list', ['items' => ['items' => $many]], ['items' => 'ready'])), $long);
assert(count(json_decode(html_entity_decode($long[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true)) === \Larena\Storage\Contracts\PublishedListQuery::MAX_LIMIT);

// A label with markup in it is text, in the menu and in the list.
$scripted = (new MenuBlock())->render($block('sf-menu', ['items' => ['items' => [['label' => '<script>alert(1)</script>', 'url' => '/x']]]], ['items' => 'ready']));
assert($scripted === '<sf-menu orientation="vertical"><ul><li><a href="/x">&lt;script&gt;alert(1)&lt;/script&gt;</a></li></ul></sf-menu>', $scripted);
$listed = (new RecordsBlock())->render($block('sf-list', ['items' => ['items' => [['title' => '<script>alert(1)</script>']]]], ['items' => 'ready']));
assert(! str_contains($listed, '<script>') && str_contains($listed, '&lt;script&gt;'), $listed);

// A link a block prints is the site's path or an http(s) address.
foreach (['/', '/a/b?c=1', 'https://x.org', 'http://x.org/p'] as $good) {
    assert(SafeLink::of($good) === $good, $good);
}
foreach (['', '//x.org', 'javascript:alert(1)', 'JAVASCRIPT:x', 'JaVaScRiPt:alert(1)', 'jAvAsCrIpT:x', ' javascript:x', "java\tscript:x", 'data:text/html,x', 'DaTa:x', 'vbscript:x', 'a/b', "/a\nb", '/a b', '/\\', '/\\evil.example', '\\\\x', 'https://', 'mailto:a@b'] as $bad) {
    assert(SafeLink::of($bad) === null, $bad);
}

echo "Site data blocks passed.\n";
