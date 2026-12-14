<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Larena\Storage\DocumentPort\DatabaseDocumentPorts;
use Larena\Storage\DocumentPort\DocumentPort;
use Larena\Storage\DocumentPort\DocumentPortBinding;
use Larena\Storage\DocumentPort\DocumentPortRights;
use Larena\Storage\SitePage\SitePageBlocksGuard;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/published-site-view-fixture.php';

// A page made of «Блоки страницы» keeps them (stand docara 12.12.2026: the page editor opened the larena-doc articles
// empty, and a publication from it would have put a document on the site in the article's place). Until the blocks
// are moved into the editor, the editor's port neither saves nor publishes a document in a language where the page
// shows its blocks: refused `invalid` with `replaces-page-blocks`, nothing written, the blocks as they were. The same
// rule refuses a publication of a revision that has both, whoever publishes, unless the page is already out there with
// a document. A page without blocks, and a page of text, are not held back.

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
    publishedSiteViewField('body', 20, 'html', 'public'),
    publishedSiteViewField('blocks', 30, 'content', 'public'),
    publishedSiteViewField('document', 40, 'composition', 'public'),
]], $actor);
$schemaId = $workbench->readStructure($scope, 'workbench.site_pages', $actor)->schema->schemaId;
$document = static fn (string $locale, string $text): array => ['schema' => 'simai.composition.document', 'schema_version' => 1, 'id' => 'page',
    'profile' => 'ui-layout', 'locale' => $locale, 'root' => ['id' => 'root', 'type' => 'layout.page', 'slots' => ['default' => [
        ['id' => 'p1', 'type' => 'content.paragraph', 'data' => ['content' => [['type' => 'text', 'value' => $text]]]],
    ]]]];
$article = [['type' => 'larena.text', 'version' => 1, 'params' => ['body' => '<h2>Импорт</h2><table><tr><td>a</td></tr></table><pre><code>composer</code></pre>']]];
$rights = new class implements DocumentPortRights {
    public function rights(DocumentPortBinding $binding, string $actor): array
    {
        return ['save' => true, 'publish' => true];
    }
};
$guard = new SitePageBlocksGuard($runtime['read']);
$ports = new DatabaseDocumentPorts($connection, $workbench, $runtime['publication'], $rights, null, null, null, $guard);
$bindingOf = static fn (string $record): DocumentPortBinding => new DocumentPortBinding($scope, 'workbench.site_pages', $record, 'document', $site,
    ['level' => 'page', 'ref' => 'record:workbench.site_pages/' . $record . '/document'], ['ru', 'en']);
$keys = 0;
$current = static fn (string $record): Larena\Storage\Contracts\StorageWorkbenchRecord => $workbench->readRecord($scope, 'workbench.site_pages', $record, $actor);
$update = static function (string $record, array $values) use ($workbench, $scope, $actor, $current): int {
    $now = $current($record);
    $kept = array_filter($now->values, static fn (string|int $key): bool => !str_starts_with((string) $key, 'larena_'), ARRAY_FILTER_USE_KEY);

    return $workbench->updateRecord($scope, 'workbench.site_pages', $record, $now->revision, $values + $kept, $actor)->revision;
};
$publish = static fn (string $record, int $revision, string $locale = 'ru') => $runtime['publication']->publish($schemaId, $record, $site, $locale, $revision, $actor);

// The larena-doc article: its blocks out on the site, no document.
$page = $workbench->createRecord($scope, 'workbench.site_pages', ['title' => 'Импорт', 'blocks' => $article], $actor);
$publish($page->recordId, $page->revision);
storageViewExpect(SitePageBlocksGuard::showsBlocks(['blocks' => $article]) && !SitePageBlocksGuard::showsBlocks(['blocks' => []])
    && !SitePageBlocksGuard::showsBlocks(['body' => '<p>Текст</p>', 'blocks' => $article]) && SitePageBlocksGuard::showsBlocks(['blocks' => json_encode($article)]),
    'a page shows its blocks when its content form is «Блоки» and it has one');
storageViewExpect($ports->blocksKept($bindingOf($page->recordId), $actor) === ['ru', 'en'], 'both languages show the blocks: ' . json_encode($ports->blocksKept($bindingOf($page->recordId), $actor)));

// The editor's port: a load answers (the host does not open the editor), a save is refused and writes nothing.
$port = static fn (string $record): DocumentPort => $ports->open($bindingOf($record), $actor);
$loaded = $port($page->recordId)->send('document.load');
storageViewExpect($loaded['answer'] === 'applied' && $loaded['data']['values'] === [], 'the load answers with no document: ' . json_encode($loaded));
$saved = $port($page->recordId)->send('document.save', ['values' => ['ru' => $document('ru', 'Пустая страница редактора')],
    'expected_revision' => $loaded['data']['revision'], 'client_key' => 'save-' . (++$keys)]);
storageViewExpect($saved['answer'] === 'refused' && $saved['reason'] === 'invalid', 'the save is refused: ' . json_encode($saved));
$said = $saved['data']['diagnostics'][0] ?? [];
storageViewExpect(($said['code'] ?? null) === 'replaces-page-blocks' && ($said['language'] ?? null) === 'ru' && ($said['reason'] ?? null) === SitePageBlocksGuard::REPLACES_BLOCKS
    && is_string($said['message'] ?? null) && $said['message'] !== '', 'with the diagnostic that says why: ' . json_encode($said, JSON_UNESCAPED_UNICODE));
storageViewExpect($current($page->recordId)->revision === $page->revision && $current($page->recordId)->values['blocks'] == $article
    && !isset($current($page->recordId)->values['document']), 'nothing is written: the blocks stay, no document');

// A draft with a document already made (before this rule, or past the editor): the port does not publish it.
$draft = $update($page->recordId, ['document' => ['ru' => $document('ru', 'Пустая страница редактора')]]);
$loaded = $port($page->recordId)->send('document.load');
storageViewExpect(array_column($loaded['not_shown'] ?? [], 'code') === ['replaces-page-blocks'], 'a load names the language: ' . json_encode($loaded['not_shown'] ?? null));
$refused = $port($page->recordId)->send('document.publish', ['revision' => $loaded['data']['revision'], 'expected_published' => $loaded['data']['published']['id'] ?? null,
    'client_key' => 'publish-' . (++$keys)]);
storageViewExpect($refused['answer'] === 'refused' && $refused['reason'] === 'invalid'
    && ($refused['data']['diagnostics'][0]['code'] ?? null) === 'replaces-page-blocks', 'the publication is refused: ' . json_encode($refused));
$out = $runtime['read']->publishedRevisions($schemaId, $site, 'ru', [$page->recordId])[$page->recordId] ?? null;
storageViewExpect($out === $page->revision, 'the site still shows the article\'s revision: ' . json_encode($out));
// The rule is the page's, not the port's: any publication of that revision is refused (SitePageRules asks it).
storageViewExpect($guard->whyNotPublish($schemaId, $page->recordId, $site, 'ru', $draft) === SitePageBlocksGuard::REPLACES_BLOCKS, 'the publication rule refuses the revision');
storageViewExpect($guard->whyNotPublish($schemaId, $page->recordId, $site, 'ru', $page->revision) === null, 'the article\'s own revision is published as before');

// A page without blocks is edited in the editor as before: saved and published.
$empty = $workbench->createRecord($scope, 'workbench.site_pages', ['title' => 'Новая'], $actor);
storageViewExpect($ports->blocksKept($bindingOf($empty->recordId), $actor) === [], 'a page without blocks is not held back');
$loaded = $port($empty->recordId)->send('document.load');
$saved = $port($empty->recordId)->send('document.save', ['values' => ['ru' => $document('ru', 'Новая страница')], 'expected_revision' => $loaded['data']['revision'],
    'client_key' => 'save-' . (++$keys)]);
storageViewExpect($saved['answer'] === 'applied', 'its document is saved: ' . json_encode($saved));
$made = $port($empty->recordId)->send('document.publish', ['revision' => $saved['data']['revision'], 'expected_published' => null, 'client_key' => 'publish-' . (++$keys)]);
storageViewExpect($made['answer'] === 'applied', 'and published: ' . json_encode($made));

// A page of text is not held back here (its body is not blocks).
$text = $workbench->createRecord($scope, 'workbench.site_pages', ['title' => 'Текст', 'body' => '<p>Текст</p>', 'blocks' => $article], $actor);
storageViewExpect($ports->blocksKept($bindingOf($text->recordId), $actor) === [], 'a page of text is not held back');

// A page already out with a document goes on being published, blocks or none: the editor made it.
$made = (int) $current($empty->recordId)->revision;
$withBlocks = $update($empty->recordId, ['blocks' => $article]);
storageViewExpect($guard->whyNotPublish($schemaId, $empty->recordId, $site, 'ru', $withBlocks) === null, 'a page out with a document is published as before');
storageViewExpect($ports->blocksKept($bindingOf($empty->recordId), $actor) === ['en'], 'only the language it is not out in with a document is held: '
    . json_encode($ports->blocksKept($bindingOf($empty->recordId), $actor)) . ' after ' . $made);

// Another composition field of the same storage is not a page document: nothing is held back.
$other = new DocumentPortBinding($scope, 'workbench.site_pages', $page->recordId, 'body_doc', $site, ['level' => 'page', 'ref' => 'x'], ['ru']);
storageViewExpect($ports->blocksKept($other, $actor) === [], 'only the page document field is held');

echo "DocumentPortPageBlocksTest passed.\n";
