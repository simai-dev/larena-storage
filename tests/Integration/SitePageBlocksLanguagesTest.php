<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Larena\Core\Contracts\SiteLanguages;
use Larena\Storage\Contracts\PublicationGuard;
use Larena\Storage\DocumentPort\DatabaseDocumentPorts;
use Larena\Storage\DocumentPort\DocumentPortBinding;
use Larena\Storage\DocumentPort\DocumentPortRights;
use Larena\Storage\Exceptions\PublicationRejected;
use Larena\Storage\Runtime\DatabasePublicationLifecycle;
use Larena\Storage\SitePage\SitePageBlocksGuard;
use Larena\Storage\SitePage\SitePageDocument;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/published-site-view-fixture.php';

// «Блоки страницы» moved into the editor in one language stay in the others: the move writes the language's document and
// nothing else, so a language with blocks of its own, or with none and the main language's shown, keeps showing them
// when the page is published again; and each language is held, moved and published apart.

$actor = 'actor:admin:editor';
$scope = 'scope:site-main';
$site = 'site:main';
$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$connection = $capsule->getConnection();
publishedSiteViewInstall($connection);
(require __DIR__ . '/../../database/migrations/platform/2026_11_20_000002_create_larena_storage_document_port_receipts_table.php')->up();
// A language with no translation shows the shared values, which are written in Russian.
$runtime = publishedSiteViewRuntime($connection, new SqliteStorageViewDdl($connection), $actor, $scope);
$workbench = $runtime['workbench'];
$fields = [
    publishedSiteViewField('title', 10, 'string', 'public', ['max_length' => 200], false, true),
    publishedSiteViewField('content_mode', 15, 'choice', 'public', ['options' => [['value' => 'text', 'label' => 'Text'], ['value' => 'blocks', 'label' => 'Blocks']]], true),
    publishedSiteViewField('body', 20, 'html', 'public', [], true),
    publishedSiteViewField('blocks', 30, 'content', 'public', [], true),
    publishedSiteViewField('document', 40, 'composition', 'public'),
];
$workbench->createStructure($scope, ['structure_id' => 'workbench.site_pages', 'label' => 'Pages', 'fields' => $fields], $actor);
$schemaId = $workbench->readStructure($scope, 'workbench.site_pages', $actor)->schema->schemaId;
$languages = new class implements SiteLanguages {
    public function languages(string $siteRef): array
    {
        return ['ru', 'en'];
    }

    public function main(string $siteRef): string
    {
        return 'ru';
    }

    public function mainInFolder(string $siteRef): bool
    {
        return false;
    }

    public function ownStructure(string $siteRef): bool
    {
        return false;
    }
};
$guard = new SitePageBlocksGuard($runtime['read'], $connection, $languages);
// Every publication passes the rule, as the application's does (SitePageAddressChanges asks SitePageRules).
$exists = static fn (string $schema, string $record, int $revision): bool => $connection->table('larena_storage_record_versions')
    ->where('schema_id', $schema)->where('record_id', $record)->where('revision', $revision)->exists();
$lifecycle = new DatabasePublicationLifecycle($connection, $exists, null, null, new class ($guard) implements PublicationGuard {
    public function __construct(private SitePageBlocksGuard $guard)
    {
    }

    public function assertMayPublish(string $schemaId, string $recordId, string $scopeRef, string $locale, int $revision): void
    {
        $why = $this->guard->whyNotPublish($schemaId, $recordId, $scopeRef, $locale, $revision);
        if ($why !== null) {
            throw new PublicationRejected($why);
        }
    }
});
$rights = new class implements DocumentPortRights {
    public function rights(DocumentPortBinding $binding, string $actor): array
    {
        return ['save' => true, 'publish' => true];
    }
};
$ports = new DatabaseDocumentPorts($connection, $workbench, $lifecycle, $rights, $runtime['localized'], null, null, $guard);
$bindingOf = static fn (string $record, string $structure = 'workbench.site_pages'): DocumentPortBinding => new DocumentPortBinding($scope, $structure, $record, 'document', $site,
    ['level' => 'page', 'ref' => 'record:' . $structure . '/' . $record . '/document'], ['ru', 'en']);
$document = static fn (string $locale, ?string $text): array => ['schema' => 'simai.composition.document', 'schema_version' => 1, 'id' => 'page',
    'profile' => 'ui-layout', 'locale' => $locale, 'root' => ['id' => 'root', 'type' => 'layout.page', 'slots' => ['default' => $text === null ? [] : [
        ['id' => 'p1', 'type' => 'content.paragraph', 'data' => ['content' => [['type' => 'text', 'value' => $text]]]],
    ]]]];
$current = static fn (string $record): Larena\Storage\Contracts\StorageWorkbenchRecord => $workbench->readRecord($scope, 'workbench.site_pages', $record, $actor);
$create = static fn (array $values): string => $workbench->createRecord($scope, 'workbench.site_pages', $values, $actor)->recordId;
$update = static function (string $record, array $values) use ($workbench, $scope, $actor, $current): int {
    $now = $current($record);
    $kept = array_filter($now->values, static fn (string|int $key): bool => !str_starts_with((string) $key, 'larena_'), ARRAY_FILTER_USE_KEY);

    return $workbench->updateRecord($scope, 'workbench.site_pages', $record, $now->revision, $values + $kept, $actor)->revision;
};
$publish = static fn (string $record, string $locale = 'ru') => $lifecycle->publish($schemaId, $record, $site, $locale, $current($record)->revision, $actor);
$refusal = static function (callable $act): ?string {
    try {
        $act();
    } catch (PublicationRejected $rejected) {
        return $rejected->reasonCode;
    }

    return null;
};
$out = static fn (string $record, string $locale = 'ru'): ?int => $runtime['read']->publishedRevisions($schemaId, $site, $locale, [$record])[$record] ?? null;
$keys = 0;
$save = static function (string $record, array $values) use ($ports, $bindingOf, $actor, &$keys): array {
    $port = $ports->open($bindingOf($record), $actor);

    return $port->send('document.save', ['values' => $values, 'expected_revision' => $port->send('document.load')['data']['revision'], 'client_key' => 'save-' . (++$keys)]);
};
$publishFromEditor = static function (string $record) use ($ports, $bindingOf, $actor, &$keys): array {
    $port = $ports->open($bindingOf($record), $actor);
    $loaded = $port->send('document.load');

    return $port->send('document.publish', ['revision' => $loaded['data']['revision'], 'expected_published' => $loaded['data']['published']['id'] ?? null, 'client_key' => 'publish-' . (++$keys)]);
};
$blocks = static fn (string $words): array => [['type' => 'larena.text', 'version' => 1, 'params' => ['body' => '<p>' . $words . '</p>']]];
$english = static function (string $record, array $values) use ($runtime, $schemaId, $current, $actor): void {
    // This fixture's workbench carries no translations to the next revision; the application's does.
    $runtime['localized']->write($schemaId, $record, $current($record)->revision, 'en', $values, array_keys($values), $actor, [], true);
};
// What the site draws of the published revision: the language's document, or the page's own content.
$shownOn = static function (string $record, string $locale) use ($runtime, $schemaId, $out): string {
    $revision = $out($record, $locale);
    if ($revision === null) {
        return 'not out';
    }
    $values = $runtime['read']->publicValuesAt($schemaId, $record, $revision, $locale);
    $document = SitePageDocument::of($values, $locale);
    if ($document !== null) {
        return 'document: ' . SitePageDocument::text($document);
    }
    $shown = SitePageBlocksGuard::shows($values);

    return $shown === null ? 'nothing' : $shown . ': ' . strip_tags($shown === 'text' ? $values['body'] : $values['blocks'][0]['params']['body']);
};

// 1. Blocks of its own in each language.
$page = $create(['title' => 'Доставка', 'content_mode' => 'blocks', 'blocks' => $blocks('Привезём')]);
$english($page, ['blocks' => $blocks('We deliver')]);
$publish($page);
$publish($page, 'en');
storageViewExpect($shownOn($page, 'ru') === 'blocks: Привезём' && $shownOn($page, 'en') === 'blocks: We deliver', 'both are out with their blocks');
storageViewExpect($ports->kept($bindingOf($page), $actor) === ['ru' => 'blocks', 'en' => 'blocks'], 'both are held');
$moved = $ports->translateBlocks($bindingOf($page), $actor, false);
storageViewExpect($moved['answer'] === 'translated' && $moved['language'] === 'ru' && $moved['content'] === 'blocks', 'the main language is moved: ' . json_encode($moved));
storageViewExpect($current($page)->values['content_mode'] === 'blocks' && $current($page)->values['blocks'] == $blocks('Привезём'), 'the content form and the blocks are as they were');
$english($page, ['blocks' => $blocks('We deliver')]);
$published = $publishFromEditor($page);
storageViewExpect($published['answer'] === 'applied', 'the editor publishes the moved language: ' . json_encode($published));
storageViewExpect($shownOn($page, 'ru') === 'document: Привезём' && $shownOn($page, 'en') === 'blocks: We deliver', 'the other language is as it was: ' . $shownOn($page, 'en'));
storageViewExpect($refusal(static fn () => $publish($page, 'en')) === null && $out($page, 'en') === $current($page)->revision && $shownOn($page, 'en') === 'blocks: We deliver',
    'and as it was in the new revision: ' . $shownOn($page, 'en'));

// 2. The other language is still held by itself: no path puts a document over its blocks until they are moved.
storageViewExpect($ports->kept($bindingOf($page), $actor) === ['en' => 'blocks'], 'English is held, Russian is not');
$saved = $save($page, ['en' => $document('en', 'New')]);
storageViewExpect($saved['answer'] === 'refused' && ($saved['data']['diagnostics'][0]['code'] ?? null) === SitePageBlocksGuard::PORT_CODE, 'the editor saves none: ' . json_encode($saved));
$ru = $current($page)->values['document']['ru'];
$update($page, ['document' => ['ru' => $ru, 'en' => $document('en', 'New')]]);
$english($page, ['blocks' => $blocks('We deliver')]);
storageViewExpect($refusal(static fn () => $publish($page, 'en')) === SitePageBlocksGuard::REPLACES_BLOCKS && $refusal(static fn () => $publish($page)) === null, 'a direct publication, language by language');
$lifecycle->schedule($schemaId, $page, $site, 'en', $current($page)->revision, '2030-01-01 00:00:00', $actor);
storageViewExpect(($lifecycle->sweep($actor, '2030-01-02 00:00:00')['refused'][0]['reason_code'] ?? null) === SitePageBlocksGuard::REPLACES_BLOCKS, 'a schedule');
storageViewExpect($shownOn($page, 'en') === 'blocks: We deliver', 'the English blocks are on the site');
storageViewExpect($ports->translateBlocks($bindingOf($page), $actor, true, 'en')['language'] === 'en', 'the English blocks are moved');
$english($page, ['blocks' => $blocks('We deliver')]);
storageViewExpect($ports->kept($bindingOf($page), $actor) === [] && $refusal(static fn () => $publish($page, 'en')) === null && $shownOn($page, 'en') === 'document: We deliver', 'and go out as a document');

// 3. A language with no blocks of its own shows the main language's, before the move and after it.
$shared = $create(['title' => 'Оплата', 'content_mode' => 'blocks', 'blocks' => $blocks('Картой')]);
$publish($shared);
$publish($shared, 'en');
$ports->translateBlocks($bindingOf($shared), $actor, false);
storageViewExpect($publishFromEditor($shared)['answer'] === 'applied' && $shownOn($shared, 'ru') === 'document: Картой', 'the main language is out with its document');
storageViewExpect($shownOn($shared, 'en') === 'blocks: Картой', 'English is not taken down: ' . $shownOn($shared, 'en'));
storageViewExpect($refusal(static fn () => $publish($shared, 'en')) === null && $shownOn($shared, 'en') === 'blocks: Картой', 'nor emptied by the next revision: ' . $shownOn($shared, 'en'));
storageViewExpect($ports->kept($bindingOf($shared), $actor) === ['en' => 'blocks'], 'it is out with them, so it is held');
// The same for a text.
$words = $create(['title' => 'Контакты', 'body' => '<p>Звоните</p>']);
$publish($words);
$publish($words, 'en');
$ports->translateBlocks($bindingOf($words), $actor, false);
storageViewExpect($publishFromEditor($words)['answer'] === 'applied' && $shownOn($words, 'en') === 'text: Звоните', 'nor is a page of text: ' . $shownOn($words, 'en'));
// Not out in English: until the Russian blocks are moved the whole page is held, then a first English document may be written.
$fresh = $create(['title' => 'Вакансии', 'content_mode' => 'blocks', 'blocks' => $blocks('Ищем')]);
$publish($fresh);
storageViewExpect($ports->kept($bindingOf($fresh), $actor) === ['ru' => 'blocks', 'en' => 'blocks'], 'the whole page is held');
$ports->translateBlocks($bindingOf($fresh), $actor, false);
storageViewExpect($save($fresh, ['en' => $document('en', 'Hiring')])['answer'] === 'applied' && $refusal(static fn () => $publish($fresh, 'en')) === null, 'a first English page');

// 4. A move holds for the blocks that were moved, and for a draft that has their document.
$other = $create(['title' => 'Склад', 'content_mode' => 'blocks', 'blocks' => $blocks('Один')]);
$publish($other);
$ports->translateBlocks($bindingOf($other), $actor, false);
$update($other, ['blocks' => $blocks('Два')]);
storageViewExpect($refusal(static fn () => $publish($other)) === SitePageBlocksGuard::REPLACES_BLOCKS && $ports->kept($bindingOf($other), $actor)['ru'] === 'blocks', 'blocks changed after the move');
$update($other, ['blocks' => $blocks('Один'), 'document' => null]);
storageViewExpect(($ports->kept($bindingOf($other), $actor)['ru'] ?? null) === 'blocks' && $refusal(static fn () => $publish($other)) === null && $shownOn($other, 'ru') === 'blocks: Один',
    'an earlier version put back: held again, and published with its blocks');

// 5. Taken down and published again, the page is the editor's; emptied, it does not bring the old blocks back.
$lifecycle->unpublish($schemaId, $page, $site, 'ru', $actor);
storageViewExpect($shownOn($page, 'ru') === 'not out' && $shownOn($page, 'en') === 'document: We deliver', 'one language is taken down');
storageViewExpect($refusal(static fn () => $publish($page)) === null && $shownOn($page, 'ru') === 'document: Привезём', 'and published again');
storageViewExpect($save($page, ['ru' => $document('ru', null)])['answer'] === 'applied', 'an emptied draft is kept, the editor goes on');
storageViewExpect($save($page, ['ru' => $document('ru', null), 'en' => $document('en', 'Next')])['answer'] === 'applied', 'and saves on');
storageViewExpect($refusal(static fn () => $publish($page)) === SitePageBlocksGuard::EMPTY_OVER_BLOCKS && $shownOn($page, 'ru') === 'document: Привезём', 'it is not published');
$emptied = $publishFromEditor($page);
storageViewExpect($emptied['answer'] === 'refused' && $shownOn($page, 'ru') === 'document: Привезём', 'by the editor neither: ' . json_encode($emptied));
$update($page, ['blocks' => []]);
storageViewExpect($refusal(static fn () => $publish($page)) === null, 'without the old blocks an empty page may go out');
// An empty draft an editor once left over blocks that were never moved does not hold the page back (as before).
$left = $create(['title' => 'Возврат', 'content_mode' => 'blocks', 'blocks' => $blocks('Вернём'), 'document' => ['ru' => $document('ru', null)]]);
storageViewExpect($refusal(static fn () => $publish($left)) === null && $shownOn($left, 'ru') === 'blocks: Вернём', 'the page goes out with its blocks');

// 6. A page carried in a pack goes out with its document only by the mark of the very content it brings.
$carried = $create(['title' => 'Гарантия', 'content_mode' => 'blocks', 'blocks' => $blocks('Год'), 'document' => ['ru' => $document('ru', 'Год')]]);
storageViewExpect($refusal(static fn () => $publish($carried)) === SitePageBlocksGuard::REPLACES_BLOCKS, 'held');
$version = ['values' => $current($carried)->values, 'localized' => []];
storageViewExpect($guard->marks($schemaId, $carried, $current($carried)->revision, $site, $version['values']) === [], 'nothing was moved');
$mark = static fn (string $kind, string $locale, string $sha256): array => [['locale' => $locale, 'kind' => $kind, 'sha256' => $sha256]];
$own = hash('sha256', '[{"params":{"body":"<p>Год</p>"},"type":"larena.text","version":1}]');
foreach (['another content' => $mark('blocks', 'ru', hash('sha256', 'x')), 'another kind' => $mark('text', 'ru', $own), 'another language' => $mark('blocks', 'en', $own)] as $what => $foreign) {
    $guard->carried($schemaId, $carried, $current($carried)->revision, $version, $foreign, $actor);
    storageViewExpect($refusal(static fn () => $publish($carried)) === SitePageBlocksGuard::REPLACES_BLOCKS, 'a mark of ' . $what . ' moves nothing');
}
$guard->carried($schemaId, $carried, $current($carried)->revision, $version, $mark('blocks', 'ru', $own), $actor);
storageViewExpect($guard->marks($schemaId, $carried, $current($carried)->revision, $site, $version['values']) === $mark('blocks', 'ru', $own), 'and is carried on');
storageViewExpect($refusal(static fn () => $publish($carried)) === null, 'carried with its document');

// 7. An ordinary write sets no mark: `moved` is no field of a page, and the page stays held.
$typed = $create(['title' => 'Обмен', 'content_mode' => 'blocks', 'blocks' => $blocks('Обменяем'), 'document' => ['ru' => $document('ru', 'Обмен')]]);
$own = hash('sha256', '[{"params":{"body":"<p>Обменяем</p>"},"type":"larena.text","version":1}]');
$rejected = null;
try {
    $update($typed, ['moved' => $mark('blocks', 'ru', $own)]);
} catch (Larena\Storage\Exceptions\StorageValuesRejected $exception) {
    $rejected = $exception->getMessage();
}
storageViewExpect($rejected === 'storage_record_unknown_field', 'a write with `moved` is refused: ' . json_encode($rejected));
storageViewExpect($refusal(static fn () => $publish($typed)) === SitePageBlocksGuard::REPLACES_BLOCKS, 'and the page is held as before');

echo "SitePageBlocksLanguagesTest passed.\n";
