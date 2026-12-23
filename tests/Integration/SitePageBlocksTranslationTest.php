<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Larena\Property\Runtime\CompositionDocument;
use Larena\Storage\DocumentPort\DatabaseDocumentPorts;
use Larena\Storage\DocumentPort\DocumentPortBinding;
use Larena\Storage\DocumentPort\DocumentPortRights;
use Larena\Storage\SitePage\SitePageBlocksGuard;
use Larena\Storage\SitePage\SitePageBlocksTranslation;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/published-site-view-fixture.php';

// «Перевести» (step 2 of the docara articles, 12.12.2026): a page's «Блоки страницы» become the page editor's document,
// kept as a draft. Each kind of content the articles have is moved without loss; what would be lost moves nothing; the
// draft is not published; a draft document is not replaced unless the person asks; only who may save does it.

$text = static fn (string $body): array => ['type' => 'larena.text', 'version' => 1, 'params' => ['body' => $body]];
$area = static fn (array $made): array => $made['document']['root']['slots']['default'][0]['slots']['default'][0]['slots']['default'];
$plain = static fn (string $value): array => ['type' => 'text', 'value' => $value];

// The editor's own page around the content: one section the width of the column, no padding of its own, one area.
$made = SitePageBlocksTranslation::document([$text('<p>Один</p>')], 'record:workbench.site_pages/record-1/document', 'ru');
$document = $made['document'];
storageViewExpect($document['schema'] === CompositionDocument::SCHEMA && $document['profile'] === 'ui-layout' && $document['locale'] === 'ru'
    && $document['id'] === 'record:workbench.site_pages-record-1-document' && CompositionDocument::errors($document) === [], 'a document of the editor: ' . json_encode($document));
$section = $document['root']['slots']['default'][0];
storageViewExpect($document['root']['type'] === 'layout.page' && $section['type'] === 'layout.section' && $section['props'] === ['width' => 'full', 'padding_y' => 0]
    && $section['slots']['default'][0]['type'] === 'layout.area' && $made['nodes'] === 4, 'page, section, area: ' . json_encode($section['props']));
storageViewExpect(SitePageBlocksTranslation::documentId('record:x/y z') === 'record:x-y-z' && SitePageBlocksTranslation::documentId('--') === 'page', 'the id rule of the editor');

// Headings and paragraphs, with the marks and links of the text.
$nodes = $area(SitePageBlocksTranslation::document([$text(
    "<h2>Раздел</h2><h3>Часть</h3><h4>Мелкий</h4><p>Слово <strong>жирно <code>код</code></strong> и <em>курсив</em>, <del>старое</del>,\n  <a href=\"/docs/start\">ссылка <strong>сильная</strong></a><br>строка</p>"
)], 'p', 'ru'));
storageViewExpect(array_column($nodes, 'type') === ['content.heading', 'content.heading', 'content.heading', 'content.paragraph'], 'headings and a paragraph: ' . json_encode(array_column($nodes, 'type')));
storageViewExpect([$nodes[0]['data']['level'], $nodes[1]['data']['level'], $nodes[2]['data']['level']] === [2, 3, 4] && $nodes[0]['data']['content'] === [$plain('Раздел')], 'each heading keeps its level');
storageViewExpect($nodes[3]['data']['content'] === [
    $plain('Слово '),
    ['type' => 'text', 'value' => 'жирно ', 'marks' => ['strong']],
    ['type' => 'text', 'value' => 'код', 'marks' => ['strong', 'code']],
    $plain(' и '),
    ['type' => 'text', 'value' => 'курсив', 'marks' => ['em']],
    $plain(', '),
    ['type' => 'text', 'value' => 'старое', 'marks' => ['strike']],
    $plain(', '),
    ['type' => 'link', 'href' => '/docs/start', 'children' => [$plain('ссылка '), ['type' => 'text', 'value' => 'сильная', 'marks' => ['strong']]]],
    ['type' => 'break'],
    $plain('строка'),
], 'the words with their marks, the link and the break: ' . json_encode($nodes[3]['data']['content'], JSON_UNESCAPED_UNICODE));

// Lists: ordered and not, nested, an item of a loose list keeps its paragraph, code inside an item.
$nodes = $area(SitePageBlocksTranslation::document([$text(
    '<ul><li>Первый<ul><li>Вложенный</li></ul></li><li><strong>Второй</strong></li></ul>'
    . "<ol><li><p>Возьмите копию.</p></li><li><p>Запустите скрипт:</p><pre><code>./install.sh /var/www\n</code></pre></li></ol>"
)], 'p', 'ru'));
[$bullets, $numbers] = $nodes;
storageViewExpect($bullets['type'] === 'content.list' && !isset($bullets['props']) && ($numbers['props'] ?? null) === ['ordered' => true], 'ul and ol');
$first = $bullets['slots']['items'][0];
storageViewExpect($first['type'] === 'content.list-item' && $first['data']['content'] === [$plain('Первый')]
    && $first['slots']['default'][0]['type'] === 'content.list' && $first['slots']['default'][0]['slots']['items'][0]['data']['content'] === [$plain('Вложенный')],
    'a nested list stays inside its item: ' . json_encode($first, JSON_UNESCAPED_UNICODE));
storageViewExpect($bullets['slots']['items'][1]['data']['content'] === [['type' => 'text', 'value' => 'Второй', 'marks' => ['strong']]], 'an item of words');
$loose = $numbers['slots']['items'];
storageViewExpect($loose[0]['data']['content'] === [] && $loose[0]['slots']['default'][0]['type'] === 'content.paragraph'
    && $loose[0]['slots']['default'][0]['data']['content'] === [$plain('Возьмите копию.')], 'a loose item keeps its paragraph, spaced as it was');
storageViewExpect(array_column($loose[1]['slots']['default'], 'type') === ['content.paragraph', 'content.code']
    && $loose[1]['slots']['default'][1]['data']['code'] === './install.sh /var/www', 'code inside an item: ' . json_encode($loose[1], JSON_UNESCAPED_UNICODE));

// A quote of paragraphs, code as it is written, a table with its head row and one without.
$nodes = $area(SitePageBlocksTranslation::document([$text(
    '<blockquote><p><strong>Для кого:</strong> владелец.</p><p>Второй абзац.</p></blockquote>'
    . "<pre><code>composer quality:full\n  --strict &lt;x&gt;\n</code></pre>"
    . '<table><thead><tr><th>Метка</th><th>Смысл</th></tr></thead><tbody><tr><td><code>pro</code></td><td>Платный <a href="https://simai.ru">пакет</a></td></tr></tbody></table>'
    . '<table><tr><td>a</td><td>b</td></tr></table>'
), $text('<p>Второй блок</p>')], 'p', 'ru'));
storageViewExpect(array_column($nodes, 'type') === ['content.quote', 'content.code', 'content.table', 'content.table', 'content.paragraph'], 'quote, code, tables and the next block in order: ' . json_encode(array_column($nodes, 'type')));
storageViewExpect(array_column($nodes[0]['slots']['default'], 'type') === ['content.paragraph', 'content.paragraph']
    && $nodes[0]['slots']['default'][0]['data']['content'][0] === ['type' => 'text', 'value' => 'Для кого:', 'marks' => ['strong']], 'the quote holds its paragraphs');
storageViewExpect($nodes[1]['data']['code'] === "composer quality:full\n  --strict <x>", 'the code keeps its lines and spaces: ' . json_encode($nodes[1]['data']['code']));
storageViewExpect($nodes[2]['props'] === ['header' => 'row', 'look' => 'stripe'] && $nodes[2]['data']['rows'] === [
    [[$plain('Метка')], [$plain('Смысл')]],
    [[['type' => 'text', 'value' => 'pro', 'marks' => ['code']]], [$plain('Платный '), ['type' => 'link', 'href' => 'https://simai.ru', 'children' => [$plain('пакет')]]]],
], 'the table, its head row first: ' . json_encode($nodes[2], JSON_UNESCAPED_UNICODE));
storageViewExpect($nodes[3]['props'] === ['header' => 'none', 'look' => 'stripe'] && $nodes[3]['data']['rows'] === [[[$plain('a')], [$plain('b')]]], 'a table without a head has no head row');
storageViewExpect($nodes[4]['data']['content'] === [$plain('Второй блок')], 'the next «Текст» block follows');
$ids = [];
array_walk_recursive($nodes, static function (mixed $value, string|int $key) use (&$ids): void {
    if ($key === 'id') {
        $ids[] = $value;
    }
});
storageViewExpect(count($ids) === count(array_unique($ids)), 'every node has its own id');

// What would be lost moves nothing.
$refused = static fn (array $blocks, int $max = CompositionDocument::MAX_NODES): ?string => SitePageBlocksTranslation::document($blocks, 'p', 'ru', $max)['reason'] ?? null;
storageViewExpect($refused([$text('<p>a</p>'), ['type' => 'larena.menu', 'version' => 1, 'params' => []]]) === SitePageBlocksTranslation::OTHER_BLOCK, 'a block of another type');
storageViewExpect(SitePageBlocksTranslation::document([['type' => 'larena.docs.tree', 'params' => []]], 'p', 'ru')['block'] === 'larena.docs.tree', 'which one is named');
storageViewExpect($refused([$text('<p>a <img src="https://example.com/a.png" alt="a"></p>')]) === SitePageBlocksTranslation::PICTURE, 'a picture');
storageViewExpect($refused([$text('<table><tr><td><ul><li>a</li></ul></td></tr></table>')]) === SitePageBlocksTranslation::CELL, 'a cell with a list');
storageViewExpect($refused([$text('<p>a</p><p>b</p>')], 4) === SitePageBlocksTranslation::TOO_BIG
    && SitePageBlocksTranslation::document([$text('<p>a</p><p>b</p>')], 'p', 'ru', 4)['nodes'] === 5, 'more nodes than the editor holds');
storageViewExpect($refused([]) === SitePageBlocksTranslation::EMPTY && $refused([$text('<p> </p>')]) === SitePageBlocksTranslation::EMPTY, 'nothing to move');

storageViewExpect($refused([$text('<p>a <iframe src="https://example.com/v"></iframe></p>')]) === SitePageBlocksTranslation::EMBED
    && $refused([$text('<p>a</p><video src="/a.mp4"></video>')]) === SitePageBlocksTranslation::EMBED, 'a frame, a player: the site does not show them, the editor would drop them unseen');
storageViewExpect($refused([$text('<p>a <img src="data:image/png;base64,AAAA"></p>')]) === SitePageBlocksTranslation::PICTURE, 'a picture the site leaves out');
storageViewExpect($refused([$text('<pre>a <a href="/b">b</a></pre>')]) === SitePageBlocksTranslation::CODE && $refused([$text('<pre>a <strong>b</strong></pre>')]) === SitePageBlocksTranslation::CODE, 'a link or marks in code');
storageViewExpect($refused([$text('<ul><li>a</li><ul><li>b</li></ul></ul>')]) === SitePageBlocksTranslation::LOSS, 'a list in a list with no item around it');
storageViewExpect($refused([$text('<table><caption>Подпись</caption><tr><td>a</td></tr></table>')]) === SitePageBlocksTranslation::LOSS, 'words of a table outside its cells');
storageViewExpect($refused([$text('<table><tr><td>a</td><th>b</th></tr><tr><td>c</td><td>d</td></tr></table>')]) === SitePageBlocksTranslation::TABLE_HEAD, 'a heading cell in the middle');
storageViewExpect($refused([$text('<li>a</li><li>b</li>')]) === SitePageBlocksTranslation::LOSS, 'items with no list');

// What the table and the link keep: a heading row without a thead, a heading column, a break inside a link, a break in code.
$headed = static fn (string $rows): string => $area(SitePageBlocksTranslation::document([$text('<table>' . $rows . '</table>')], 'p', 'ru'))[0]['props']['header'];
storageViewExpect($headed('<tr><th>a</th><th>b</th></tr><tr><td>c</td><td>d</td></tr>') === 'row' && $headed('<tr><th>a</th><td>b</td></tr><tr><th>c</th><td>d</td></tr>') === 'column'
    && $headed('<tr><th>a</th><th>b</th></tr><tr><th>c</th><td>d</td></tr>') === 'both', 'the heading cells of a table');
$nodes = $area(SitePageBlocksTranslation::document([$text('<p><a href="/x">один<br>два</a></p><pre>a<br>b</pre>')], 'p', 'ru'));
storageViewExpect($nodes[0]['data']['content'] === [['type' => 'link', 'href' => '/x', 'children' => [$plain('один')]], ['type' => 'break'], ['type' => 'link', 'href' => '/x', 'children' => [$plain('два')]]]
    && $nodes[1]['data']['code'] === "a\nb", 'a break in a link and in code: ' . json_encode($nodes, JSON_UNESCAPED_UNICODE));

// The port: a draft of the record, nothing published.
$actor = 'actor:admin:editor';
$scope = 'scope:site-main';
$site = 'site:main';
$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$connection = $capsule->getConnection();
publishedSiteViewInstall($connection);
(require __DIR__ . '/../../database/migrations/platform/2026_11_20_000002_create_larena_storage_document_port_receipts_table.php')->up();
$runtime = publishedSiteViewRuntime($connection, new SqliteStorageViewDdl($connection), $actor, $scope);
$workbench = $runtime['workbench'];
$workbench->createStructure($scope, ['structure_id' => 'workbench.site_pages', 'label' => 'Pages', 'fields' => [
    publishedSiteViewField('title', 10, 'string', 'public', ['max_length' => 200], false, true),
    publishedSiteViewField('content_mode', 15, 'choice', 'public', ['options' => [['value' => 'text', 'label' => 'Text'], ['value' => 'blocks', 'label' => 'Blocks']]]),
    publishedSiteViewField('body', 20, 'html', 'public'),
    publishedSiteViewField('blocks', 30, 'content', 'public'),
    publishedSiteViewField('document', 40, 'composition', 'public'),
]], $actor);
$schemaId = $workbench->readStructure($scope, 'workbench.site_pages', $actor)->schema->schemaId;
$saves = true;
$rights = new class ($saves) implements DocumentPortRights {
    public function __construct(public bool &$saves)
    {
    }

    public function rights(DocumentPortBinding $binding, string $actor): array
    {
        return ['save' => $this->saves, 'publish' => $this->saves];
    }
};
$ports = new DatabaseDocumentPorts($connection, $workbench, $runtime['publication'], $rights, null, null, null, new SitePageBlocksGuard($runtime['read'], $connection));
$bindingOf = static fn (string $record): DocumentPortBinding => new DocumentPortBinding($scope, 'workbench.site_pages', $record, 'document', $site,
    ['level' => 'page', 'ref' => 'record:workbench.site_pages/' . $record . '/document'], ['ru', 'en']);
$current = static fn (string $record): Larena\Storage\Contracts\StorageWorkbenchRecord => $workbench->readRecord($scope, 'workbench.site_pages', $record, $actor);
$article = [$text('<h2>Импорт</h2><p>Текст <a href="/docs/start">статьи</a>.</p><pre><code>composer</code></pre>')];
$page = $workbench->createRecord($scope, 'workbench.site_pages', ['title' => 'Импорт', 'content_mode' => 'blocks', 'blocks' => $article], $actor);
$runtime['publication']->publish($schemaId, $page->recordId, $site, 'ru', $page->revision, $actor);

// Only who may save the page's document moves it.
$saves = false;
$denied = $ports->translateBlocks($bindingOf($page->recordId), $actor, false);
storageViewExpect($denied === ['answer' => 'refused', 'reason' => 'access-denied'] && $current($page->recordId)->revision === $page->revision, 'a reader who may not save moves nothing: ' . json_encode($denied));
$saves = true;

$moved = $ports->translateBlocks($bindingOf($page->recordId), $actor, false);
storageViewExpect($moved['answer'] === 'translated' && $moved['language'] === 'ru' && $moved['nodes'] === 6, 'the page is moved: ' . json_encode($moved));
$after = $current($page->recordId);
storageViewExpect($after->values['content_mode'] === 'blocks' && $after->values['blocks'] == $article
    && array_keys($after->values['document']) === ['ru'] && CompositionDocument::errors($after->values['document']['ru']) === [], 'a draft: the document, the content form and the blocks as they were');
storageViewExpect(($runtime['read']->publishedRevisions($schemaId, $site, 'ru', [$page->recordId])[$page->recordId] ?? null) === $page->revision, 'nothing is published');
storageViewExpect($ports->blocksKept($bindingOf($page->recordId), $actor) === [], 'the editor opens the draft now');
$loaded = $ports->open($bindingOf($page->recordId), $actor)->send('document.load');
storageViewExpect(($loaded['data']['values']['ru']['root']['type'] ?? null) === 'layout.page', 'the editor loads the moved document');
$published = $ports->open($bindingOf($page->recordId), $actor)->send('document.publish', ['revision' => $loaded['data']['revision'],
    'expected_published' => $loaded['data']['published']['id'] ?? null, 'client_key' => 'publish-1']);
storageViewExpect(($published['answer'] ?? null) === 'applied', 'and the person publishes it: ' . json_encode($published));
storageViewExpect($ports->translateBlocks($bindingOf($page->recordId), $actor, false)['reason'] === 'not-blocks', 'a page shown from its document is not moved again');

// A draft document is not replaced without the person asking.
$other = $workbench->createRecord($scope, 'workbench.site_pages', ['title' => 'Другая', 'content_mode' => 'blocks', 'blocks' => $article,
    'document' => ['ru' => $after->values['document']['ru']]], $actor);
$twice = $ports->translateBlocks($bindingOf($other->recordId), $actor, false);
storageViewExpect($twice === ['answer' => 'refused', 'reason' => 'draft-exists'] && $current($other->recordId)->revision === $other->revision, 'refused, nothing written: ' . json_encode($twice));
$replaced = $ports->translateBlocks($bindingOf($other->recordId), $actor, true);
storageViewExpect($replaced['answer'] === 'translated' && $current($other->recordId)->values['content_mode'] === 'blocks', 'replaced when asked: ' . json_encode($replaced));

// A page with no content of its own, and a page whose blocks hold a picture, are not moved (a page of text: SitePageTextGuardTest).
$plainPage = $workbench->createRecord($scope, 'workbench.site_pages', ['title' => 'Пустая', 'content_mode' => 'text', 'body' => '<p><br></p>'], $actor);
storageViewExpect($ports->translateBlocks($bindingOf($plainPage->recordId), $actor, false)['reason'] === 'not-blocks', 'a page with an empty text');
$picture = $workbench->createRecord($scope, 'workbench.site_pages', ['title' => 'Картинка', 'content_mode' => 'blocks', 'blocks' => [$text('<p><img src="https://example.com/a.png" alt="a"></p>')]], $actor);
storageViewExpect($ports->translateBlocks($bindingOf($picture->recordId), $actor, false)['reason'] === SitePageBlocksTranslation::PICTURE
    && $current($picture->recordId)->revision === $picture->revision, 'a page with a picture keeps its blocks');

// Another composition field of the storage is not a page's document.
$field = new DocumentPortBinding($scope, 'workbench.site_pages', $page->recordId, 'body_doc', $site, ['level' => 'page', 'ref' => 'x'], ['ru']);
storageViewExpect($ports->translateBlocks($field, $actor, false)['reason'] === 'not-blocks', 'only the page document field');

// A write the storage refuses: the person reads words, the code goes to the log (security review of 1.7.91).
$workbench->createStructure($scope, ['structure_id' => 'workbench.locked_pages', 'label' => 'Locked pages', 'fields' => [
    publishedSiteViewField('title', 10, 'string', 'public', ['max_length' => 200], false, true),
    publishedSiteViewField('content_mode', 15, 'choice', 'public', ['options' => [['value' => 'text', 'label' => 'Text'], ['value' => 'blocks', 'label' => 'Blocks']]]),
    publishedSiteViewField('blocks', 30, 'content', 'public'),
    publishedSiteViewField('document', 40, 'composition', 'public'),
], 'rules' => ['fields' => ['document' => ['create_only' => true]]]], $actor);
$logged = new class extends Psr\Log\AbstractLogger {
    /** @var list<array{string, array<array-key, mixed>}> */
    public array $lines = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->lines[] = [(string) $message, $context];
    }
};
$words = new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader(), 'ru');
$words->addLines(['admin.section.document_editor.translate.refused' => 'Страницу не удалось перевести.'], 'ru', 'larena-storage');
$speaking = new DatabaseDocumentPorts($connection, $workbench, $runtime['publication'], $rights, null, null, null, new SitePageBlocksGuard($runtime['read'], $connection), $words, $logged);
$locked = $workbench->createRecord($scope, 'workbench.locked_pages', ['title' => 'Замок', 'content_mode' => 'blocks', 'blocks' => $article], $actor);
$lockedBinding = new DocumentPortBinding($scope, 'workbench.locked_pages', $locked->recordId, 'document', $site,
    ['level' => 'page', 'ref' => 'record:workbench.locked_pages/' . $locked->recordId . '/document'], ['ru', 'en']);
$refusedWrite = $speaking->translateBlocks($lockedBinding, $actor, false);
$said = json_encode($refusedWrite, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
storageViewExpect(($refusedWrite['reason'] ?? null) === 'invalid' && ($refusedWrite['diagnostics'][0]['message'] ?? null) === 'Страницу не удалось перевести.',
    'the person reads words: ' . $said);
storageViewExpect(!str_contains($said, 'storage_'), 'no code of Storage reaches the person: ' . $said);
storageViewExpect(count($logged->lines) === 1 && $logged->lines[0][0] === 'storage_page_blocks_translation_refused'
    && str_starts_with((string) ($logged->lines[0][1]['reason'] ?? ''), 'storage_'), 'the code is in the log: ' . json_encode($logged->lines));
storageViewExpect($current($page->recordId)->revision >= 1 && $workbench->readRecord($scope, 'workbench.locked_pages', $locked->recordId, $actor)->revision === $locked->revision,
    'and nothing is written');

echo "SitePageBlocksTranslationTest passed.\n";
