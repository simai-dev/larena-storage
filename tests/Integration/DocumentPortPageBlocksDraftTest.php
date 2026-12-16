<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Larena\Storage\DocumentPort\DatabaseDocumentPorts;
use Larena\Storage\DocumentPort\DocumentPortBinding;
use Larena\Storage\DocumentPort\DocumentPortRights;
use Larena\Storage\SitePage\SitePageBlocksGuard;
use Larena\Storage\SitePage\SitePageDocument;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/published-site-view-fixture.php';

// A page made of «Блоки страницы» with an old draft of the editor's document (review of 1.7.88): an empty draft (only
// the page, its sections and areas) does not hold the page back — it is no document there, so the page is published
// with its blocks after a plain edit of its title; a draft with content still does, and «Убрать черновик документа»
// takes it out of the draft for who may save the page, leaving the blocks and the revision out on the site as they are.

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
$page = static fn (string $locale, array $content): array => ['schema' => 'simai.composition.document', 'schema_version' => 1, 'id' => 'page',
    'profile' => 'ui-layout', 'locale' => $locale, 'root' => ['id' => 'root', 'type' => 'layout.page', 'slots' => ['default' => [
        ['id' => 's1', 'type' => 'layout.section', 'props' => [], 'slots' => ['default' => [
            ['id' => 'a1', 'type' => 'layout.area', 'slots' => ['default' => $content]],
        ]]],
    ]]]];
$paragraph = ['id' => 'p1', 'type' => 'content.paragraph', 'data' => ['content' => [['type' => 'text', 'value' => 'Набрано в редакторе']]]];
$article = [['type' => 'larena.text', 'version' => 1, 'params' => ['body' => '<h2>Импорт</h2><p>Статья</p>']]];

// What an empty document is: nothing but layout; a block anywhere, or a node of no type, is content.
storageViewExpect(SitePageDocument::empty($page('ru', [])), 'the editor\'s new page is empty');
storageViewExpect(SitePageDocument::empty(['root' => ['id' => 'root', 'type' => 'layout.page']]), 'a page with no slots is empty');
storageViewExpect(!SitePageDocument::empty($page('ru', [$paragraph])), 'a paragraph is content');
storageViewExpect(!SitePageDocument::empty($page('ru', [['id' => 'x']])), 'a node of no type counts as content');
storageViewExpect(SitePageDocument::of(['blocks' => $article, 'document' => ['ru' => $page('ru', [])]], 'ru') === null, 'over blocks an empty document is none');
storageViewExpect(SitePageDocument::of(['document' => ['ru' => $page('ru', [])]], 'ru') !== null, 'a page without blocks keeps its empty document');
storageViewExpect(SitePageDocument::of(['blocks' => $article, 'document' => ['ru' => $page('ru', [$paragraph])]], 'ru') !== null, 'over blocks a document with content is one');

$allowed = true;
$rights = new class ($allowed) implements DocumentPortRights {
    public function __construct(public bool &$allowed)
    {
    }

    public function rights(DocumentPortBinding $binding, string $actor): array
    {
        return ['save' => $this->allowed, 'publish' => $this->allowed];
    }
};
$guard = new SitePageBlocksGuard($runtime['read']);
$ports = new DatabaseDocumentPorts($connection, $workbench, $runtime['publication'], $rights, null, null, null, $guard);
$bindingOf = static fn (string $record): DocumentPortBinding => new DocumentPortBinding($scope, 'workbench.site_pages', $record, 'document', $site,
    ['level' => 'page', 'ref' => 'record:workbench.site_pages/' . $record . '/document'], ['ru', 'en']);
$current = static fn (string $record): Larena\Storage\Contracts\StorageWorkbenchRecord => $workbench->readRecord($scope, 'workbench.site_pages', $record, $actor);
$update = static function (string $record, array $values) use ($workbench, $scope, $actor, $current): int {
    $now = $current($record);
    $kept = array_filter($now->values, static fn (string|int $key): bool => !str_starts_with((string) $key, 'larena_'), ARRAY_FILTER_USE_KEY);

    return $workbench->updateRecord($scope, 'workbench.site_pages', $record, $now->revision, $values + $kept, $actor)->revision;
};
$publish = static fn (string $record, int $revision, string $locale = 'ru') => $runtime['publication']->publish($schemaId, $record, $site, $locale, $revision, $actor);
$out = static fn (string $record): ?int => $runtime['read']->publishedRevisions($schemaId, $site, 'ru', [$record])[$record] ?? null;

// 1. An empty draft is no document: a plain edit of the title is published, and the site shows the blocks.
$one = $workbench->createRecord($scope, 'workbench.site_pages', ['title' => 'Импорт', 'blocks' => $article], $actor);
$publish($one->recordId, $one->revision);
$update($one->recordId, ['document' => ['ru' => $page('ru', [])]]);
$titled = $update($one->recordId, ['title' => 'Импорт данных']);
storageViewExpect($guard->whyNotPublish($schemaId, $one->recordId, $site, 'ru', $titled) === null, 'the page with an empty draft is not held back');
$publish($one->recordId, $titled);
storageViewExpect($out($one->recordId) === $titled, 'the new title is out: ' . json_encode($out($one->recordId)));
$shown = $runtime['read']->publicValuesAt($schemaId, $one->recordId, $titled, 'ru');
storageViewExpect(SitePageDocument::of($shown, 'ru') === null && SitePageBlocksGuard::showsBlocks($shown), 'the site shows the blocks, not the empty document');
storageViewExpect(!SitePageDocument::has($shown, 'ru'), 'and the page is not counted out with a document');

// 2. A draft with content holds the page back; the person who may not save the page cannot take it out.
$two = $workbench->createRecord($scope, 'workbench.site_pages', ['title' => 'Хранилище', 'blocks' => $article], $actor);
$publish($two->recordId, $two->revision);
$draft = $update($two->recordId, ['document' => ['ru' => $page('ru', [$paragraph])], 'title' => 'Хранилище данных']);
storageViewExpect($guard->whyNotPublish($schemaId, $two->recordId, $site, 'ru', $draft) === SitePageBlocksGuard::REPLACES_BLOCKS, 'the draft with content is refused');
$allowed = false;
$denied = $ports->clearDraft($bindingOf($two->recordId), $actor);
storageViewExpect($denied === ['answer' => 'refused', 'reason' => 'access-denied'], 'who may not save the page is refused: ' . json_encode($denied));
storageViewExpect($current($two->recordId)->revision === $draft, 'and nothing is written');

// 3. «Убрать черновик документа»: the document leaves the draft; the blocks, the title and the page out stay.
$allowed = true;
$cleared = $ports->clearDraft($bindingOf($two->recordId), $actor);
storageViewExpect($cleared['answer'] === 'cleared' && $cleared['languages'] === ['ru'] && (int) $cleared['revision'] === $draft + 1, 'the draft is cleared: ' . json_encode($cleared));
$now = $current($two->recordId);
storageViewExpect(!isset($now->values['document']) && $now->values['blocks'] == $article && $now->values['title'] === 'Хранилище данных', 'only the document left the draft: ' . json_encode($now->values, JSON_UNESCAPED_UNICODE));
storageViewExpect($out($two->recordId) === $two->revision, 'the page out on the site is untouched');
storageViewExpect($guard->whyNotPublish($schemaId, $two->recordId, $site, 'ru', $now->revision) === null, 'and the page is published again as before');
$again = $ports->clearDraft($bindingOf($two->recordId), $actor);
storageViewExpect($again === ['answer' => 'refused', 'reason' => 'no-draft'], 'a second press finds nothing to clear: ' . json_encode($again));

// Another language's document, and a page out with a document, are not taken out.
$three = $workbench->createRecord($scope, 'workbench.site_pages', ['title' => 'Новая', 'document' => ['ru' => $page('ru', [$paragraph])]], $actor);
$publish($three->recordId, $three->revision);
$update($three->recordId, ['blocks' => $article, 'document' => ['ru' => $page('ru', [$paragraph]), 'en' => $page('en', [$paragraph])]]);
$cleared = $ports->clearDraft($bindingOf($three->recordId), $actor);
storageViewExpect(($cleared['languages'] ?? null) === ['en'] && array_keys($current($three->recordId)->values['document']) === ['ru'],
    'only the language held back loses its draft: ' . json_encode($cleared));

// A page of text is not a page of blocks: nothing to clear there.
$text = $workbench->createRecord($scope, 'workbench.site_pages', ['title' => 'Текст', 'body' => '<p>Текст</p>', 'document' => ['ru' => $page('ru', [$paragraph])]], $actor);
storageViewExpect($ports->clearDraft($bindingOf($text->recordId), $actor) === ['answer' => 'refused', 'reason' => 'no-draft'], 'a page of text keeps its document');

echo "DocumentPortPageBlocksDraftTest passed.\n";
