<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Larena\Access\ValueObjects\AdminArea;
use Larena\Access\ValueObjects\AdminAreaRoot;
use Larena\Core\Plane\DatabasePlaneRegistry;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;
use Larena\Core\Starter\ScopeBaselineInstaller;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Core\Contracts\OperationContext;
use Larena\Storage\Contracts\StorageRecordSearch;
use Larena\Storage\Contracts\StorageRecordSearchQuery;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\Contracts\StorageWorkbenchRecordQuery;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Enums\RelationKind;
use Larena\Storage\Enums\RelationDeletePolicy;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\FirstRun\SitePagesStorage;
use Larena\Storage\FirstRun\StarterSite;
use Larena\Storage\Runtime\DatabaseLocalizedValues;
use Larena\Storage\Runtime\DatabaseReadContracts;
use Larena\Storage\Runtime\DatabaseRecordRelations;
use Larena\Storage\Contracts\RelationDescriptor;
use Larena\Storage\Runtime\StarterStructureRoles;
use Larena\Storage\SitePage\SitePageSpaces;
use Larena\Storage\SitePage\SitePageTree;
use Larena\Storage\SitePage\SpaceRecordArea;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-sitepack-import-fixture.php';

/*
 * A list filtered by an ИНН (T-043, Servers Z-029: «a client with this ИНН is already there», owner 2026-12-08): a
 * field of Property type ru.inn@1 takes eq and in (StorageRecordQueryNormalizer), compiled in SQL on its column of the
 * витрина (StorageViewQueryCompiler), on the very list path every other filter takes, under the person's rights.
 * 1. The value is normalized as a stored ИНН is: «77 07-083 893» and «7707.083.893» find 7707083893.
 * 2. A person limited to a space (SpaceRecordArea) finds a match among the records they may read only: a match in a
 *    record outside their area is not there — no item, a count of 0 — while the administrator finds both.
 * 3. A value that is no ИНН (not 10 or 12 digits, a wrong control digit, letters) is refused with
 *    storage_workbench_record_filter_invalid, like a value any other type refuses; contains is no operator of ru.inn.
 * 4. The package schemas' list (StorageRecordSearch, behind GET /api/v1/admin/storage/records) takes the same filter.
 * 5. The record list operation (storage.record.list, REST's filter_field/filter_value): a person limited to space A
 *    finds the ИНН in A alone; the record of B with the same ИНН is neither listed nor counted (total 1).
 * 6. The same operation's `also_record_ids` (CL-12–18: search OR a set of ids): the area narrows the union — an id of
 *    B or of the site in the author's set is neither listed nor counted, and a set of such ids alone answers as ids
 *    nobody has; the administrator gets every record of the set.
 */

const INN_AREA_ADMIN = 'user:admin_identity:1';
const INN_AREA_AUTHOR = 'user:admin_identity:10';
const INN_AREA_SCOPE = 'scope:main';
const INN_AREA_SITE = 'site:main';

/** @param callable(): mixed $call */
function innAreaRefused(callable $call, string $reason, string $message): void
{
    try {
        $call();
    } catch (StorageRejected $rejected) {
        storageViewExpect($rejected->reasonCode === $reason, $message . ': ' . $rejected->reasonCode);

        return;
    }
    storageViewExpect(false, $message . ': not refused');
}

$path = (string) tempnam(sys_get_temp_dir(), 'larena-inn-filter-');
try {
    $container = new Container();
    $capsule = new Capsule($container);
    $capsule->addConnection(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
    $capsule->setAsGlobal();
    /** @var Connection $connection */
    $connection = $capsule->getConnection();
    $connection->setTransactionManager(new DatabaseTransactionsManager());
    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $connection->getSchemaBuilder());
    Facade::clearResolvedInstances();
    Schema::swap($connection->getSchemaBuilder());
    sitePackImportInstall($connection);
    $core = __DIR__ . '/../../vendor/larena/core/database/migrations/platform';
    foreach ([
        $core . '/2026_09_24_000001_create_larena_core_scopes_table.php',
        $core . '/2026_09_24_000002_create_larena_core_planes_table.php',
        $core . '/2026_09_24_000003_create_larena_core_plane_nodes_table.php',
        $core . '/2026_10_12_000004_add_legacy_ref_to_larena_core_scopes_table.php',
        $core . '/2026_12_01_000001_add_space_reading_to_larena_core_scopes_table.php',
        __DIR__ . '/../../database/migrations/2026_10_29_000001_add_larena_storage_workbench_structure_adoption.php',
    ] as $file) {
        (require $file)->up();
    }
    $scopes = new DatabaseScopeRegistry($connection);
    $tree = new SitePageTree($connection, new DatabaseReadContracts($connection, new DatabaseLocalizedValues($connection)));

    // Who works where: the administrator in the whole admin, the author in space A (filled in once A exists), a
    // stranger nowhere (no role, no grant: the operation's own check decides, as before).
    /** @var array<string, AdminArea> $areas */
    $areas = [];
    $area = new SpaceRecordArea(static function (string $actor) use (&$areas): AdminArea {
        return $areas[$actor] ?? AdminArea::nodes($actor, []);
    }, $tree, $scopes);
    $areas[INN_AREA_ADMIN] = AdminArea::whole(INN_AREA_ADMIN);

    $runtime = sitePackImportRuntime($connection, new SqliteStorageViewDdl($connection),
        [INN_AREA_ADMIN => [], INN_AREA_AUTHOR => []], [INN_AREA_ADMIN, INN_AREA_AUTHOR], INN_AREA_SITE, area: $area);
    $workbench = $runtime['workbench'];
    $roles = $runtime['roles'];
    $starter = new StarterSite($connection, $runtime['storage'], $roles, new StarterStructureRoles($roles),
        new ScopeBaselineInstaller($connection, $scopes, new DatabasePlaneRegistry($connection, $scopes)));
    $starter->apply(INN_AREA_ADMIN, 'Main', 'en');
    (new SitePagesStorage($connection, $workbench, static fn (string $actor): string => INN_AREA_SCOPE))->adopt(INN_AREA_ADMIN, INN_AREA_SCOPE);
    $pages = SitePagesStorage::STRUCTURE_ID;
    $relations = new DatabaseRecordRelations($connection);
    $parent = new RelationDescriptor(relationKey: StarterStructureRoles::SITE_TREE_RELATION, kind: RelationKind::TreeParent,
        deletePolicy: RelationDeletePolicy::Cascade, targetRoleCode: StarterStructureRoles::SITE_NODE);

    // The pages get an ИНН field (a client's, say), as an administrator adds one in the storage's settings.
    $current = $workbench->readStructure(INN_AREA_SCOPE, $pages, INN_AREA_ADMIN);
    $workbench->updateStructure(INN_AREA_SCOPE, $pages, $current->version, ['structure_id' => $pages, 'label' => $current->label,
        'fields' => [...$current->fields, storageViewField('inn', 1000, 'ru.inn')]], INN_AREA_ADMIN);

    $page = static function (string $slug, string $title, int $order, ?string $under = null, ?string $inn = null) use ($workbench, $pages, $relations, $parent): string {
        $recordId = $workbench->createRecord(INN_AREA_SCOPE, $pages, ['slug' => $slug, 'title' => $title, 'order_index' => $order, 'target' => '/' . $slug]
            + ($inn === null ? [] : ['inn' => $inn]), INN_AREA_ADMIN)->recordId;
        if ($under !== null) {
            $relations->define($parent, StarterSite::SCHEMA_ID, $recordId, $under, INN_AREA_ADMIN);
        }

        return $recordId;
    };
    // Two clients: 7707083893 in a page of A and in a page of B, 7728168971 in a page of B alone, 500100732259 (a
    // person's twelve digits) in a page of the site. Written with spaces and hyphens, stored as digits.
    $rootA = $page('inn-space-a', 'Space A', 1);
    $shared = '7707083893';
    $hidden = '7728168971';
    $person = '500100732259';
    $clientA = $page('inn-a-client', 'Client of A', 1, $rootA, '77 07-083 893');
    $rootB = $page('inn-space-b', 'Space B', 2);
    $clientB = $page('inn-b-client', 'Client of B', 1, $rootB, $shared);
    $secretB = $page('inn-b-secret', 'Secret client of B', 2, $rootB, $hidden);
    $sitePage = $page('inn-about', 'Client of the site', 3, null, $person);
    $site = ScopeRef::parse(INN_AREA_SITE);
    $scopes->create(ScopeRef::parse(SitePageSpaces::scopeRefOf($rootA)), 'INN-A', 'actor:installer', $site);
    $scopes->create(ScopeRef::parse(SitePageSpaces::scopeRefOf($rootB)), 'INN-B', 'actor:installer', $site);
    $areas[INN_AREA_AUTHOR] = AdminArea::nodes(INN_AREA_AUTHOR, [new AdminAreaRoot(SitePageSpaces::scopeRefOf($rootA),
        'plane-space-a', 'node-authors', 'authors', 'editor', 'storage.record:*', 'authors')]);
    storageViewExpect($workbench->readRecord(INN_AREA_SCOPE, $pages, $clientA, INN_AREA_ADMIN)->values['inn'] === $shared,
        'an ИНН written with spaces and hyphens is not stored as its digits');

    $sorted = static function (array $ids): array {
        sort($ids);

        return $ids;
    };
    $found = static function (string $actor, array $filter) use ($workbench, $pages): array {
        $page = $workbench->listRecords(new StorageWorkbenchRecordQuery(INN_AREA_SCOPE, $pages, filters: ['inn' => $filter], limit: 50), $actor);
        $ids = array_map(static fn ($record): string => $record->recordId, $page->items);
        sort($ids);

        return ['ids' => $ids, 'count' => $page->matchedCount, 'exact' => $page->countExact];
    };
    $eq = static fn (string $value): array => ['operator' => 'eq', 'value' => $value];

    // ===== 1. The administrator finds every record with the ИНН, however it is written. =====
    storageViewExpect($found(INN_AREA_ADMIN, $eq($shared)) === ['ids' => $sorted([$clientA, $clientB]), 'count' => 2, 'exact' => true],
        'the administrator did not find both records of the ИНН: ' . json_encode($found(INN_AREA_ADMIN, $eq($shared))));
    foreach (['77 07-083 893', '7707.083.893', " 7707083893\t", '7707-083-893'] as $written) {
        storageViewExpect($found(INN_AREA_ADMIN, $eq($written))['ids'] === $sorted([$clientA, $clientB]), 'the ИНН written as «' . $written . '» was not found');
    }
    storageViewExpect($found(INN_AREA_ADMIN, $eq($person))['ids'] === [$sitePage], 'the person\'s twelve-digit ИНН was not found');
    storageViewExpect($found(INN_AREA_ADMIN, ['operator' => 'in', 'values' => ['7728 168 971', $person]])['ids'] === $sorted([$secretB, $sitePage]),
        'the ИНН filter by a list of values');
    storageViewExpect($found(INN_AREA_ADMIN, $eq('7736050003')) === ['ids' => [], 'count' => 0, 'exact' => true], 'an ИНН nobody has found a record');

    // ===== 2. The author of space A: a match among the records they may read only. =====
    storageViewExpect($found(INN_AREA_AUTHOR, $eq($shared)) === ['ids' => [$clientA], 'count' => 1, 'exact' => true],
        'the author\'s match is not the record of A alone: ' . json_encode($found(INN_AREA_AUTHOR, $eq($shared))));
    storageViewExpect($found(INN_AREA_AUTHOR, $eq('77 07 083 893'))['ids'] === [$clientA], 'the author\'s ИНН with spaces');
    // A match in records outside the area only: no item, and the count does not tell it is there.
    storageViewExpect($found(INN_AREA_AUTHOR, $eq($hidden)) === ['ids' => [], 'count' => 0, 'exact' => true],
        'the author learnt of the ИНН of a record of B: ' . json_encode($found(INN_AREA_AUTHOR, $eq($hidden))));
    storageViewExpect($found(INN_AREA_AUTHOR, $eq($person)) === ['ids' => [], 'count' => 0, 'exact' => true],
        'the author learnt of the ИНН of a page of the site');
    storageViewExpect($found(INN_AREA_AUTHOR, ['operator' => 'in', 'values' => [$hidden, $person, $shared]]) === ['ids' => [$clientA], 'count' => 1, 'exact' => true],
        'the author\'s list of ИНН reached records outside the area');
    // The answer for a hidden ИНН is the answer for an ИНН nobody has.
    storageViewExpect($found(INN_AREA_AUTHOR, $eq($hidden)) === $found(INN_AREA_AUTHOR, $eq('7736050003')), 'a hidden match differs from no match');

    // ===== 3. A value that is no ИНН is refused, for the administrator and the author alike. =====
    foreach (['770708389', '77070838931', '7707083890', '50010073225', 'ИНН 7707083893', '7707O83893', '', '7707/083/893'] as $wrong) {
        foreach ([INN_AREA_ADMIN, INN_AREA_AUTHOR] as $actor) {
            innAreaRefused(static fn () => $found($actor, $eq($wrong)), 'storage_workbench_record_filter_invalid', 'the value «' . $wrong . '» was taken as an ИНН');
        }
    }
    innAreaRefused(static fn () => $found(INN_AREA_ADMIN, ['operator' => 'in', 'values' => [$shared, '123']]), 'storage_workbench_record_filter_invalid',
        'a list holding a value that is no ИНН was taken');
    innAreaRefused(static fn () => $found(INN_AREA_ADMIN, ['operator' => 'contains', 'value' => '7707']), 'storage_query_filter_operator_unsupported',
        'a part of an ИНН was taken as a filter');
    innAreaRefused(static fn () => $found(INN_AREA_ADMIN, ['operator' => 'eq', 'value' => ['7707083893']]), 'storage_workbench_record_filter_invalid',
        'a list was taken as one ИНН');

    // ===== 4. The package schemas' list (StorageRecordSearch) takes the same filter on the same витрина. =====
    $search = new DatabaseStorageRecordSearch($connection, PropertyTypeRegistry::builtIns(), new SitePackImportAccess([INN_AREA_ADMIN => []]),
        $runtime['storage'], $runtime['views']);
    $searched = static function (array $filter) use ($search): array {
        $page = $search->search(new StorageRecordSearchQuery(StarterSite::SCHEMA_ID, filters: ['inn' => $filter], perPage: 50), INN_AREA_ADMIN);
        $ids = array_map(static fn ($record): string => $record->ref->recordId, $page->records);
        sort($ids);

        return ['ids' => $ids, 'total' => $page->total];
    };
    storageViewExpect($searched($eq('77-07-083-893')) === ['ids' => $sorted([$clientA, $clientB]), 'total' => 2],
        'the package list did not find the ИНН: ' . json_encode($searched($eq('77-07-083-893'))));
    innAreaRefused(static fn () => $searched($eq('7707083890')), 'storage_workbench_record_filter_invalid', 'the package list took a wrong control digit');

    // ===== 5. The record list operation (storage.record.list, behind REST's filter_field/filter_value): the author of
    // space A finds the ИНН among the records of A alone — the record of B with the same ИНН is neither a row nor
    // counted, and an ИНН held only outside the area is the answer for an ИНН nobody has. =====
    $listSearch = new DatabaseStorageRecordSearch($connection, PropertyTypeRegistry::builtIns(),
        new SitePackImportAccess([INN_AREA_ADMIN => [], INN_AREA_AUTHOR => []]), $runtime['storage'], $runtime['views']);
    $operations = new RecordOperationHandlers($runtime['storage'], null, $area, $connection, static fn (): StorageRecordSearch => $listSearch);
    $listed = static function (string $actor, string $inn) use ($operations): array {
        $page = $operations->handle(RecordOperationHandlers::descriptors()[RecordOperationHandlers::LIST], new OperationContext($actor, bin2hex(random_bytes(16)),
            metadata: ['schema_id' => StarterSite::SCHEMA_ID, 'filter_field' => 'inn', 'filter_value' => $inn, 'limit' => 50]));
        $ids = array_map(static fn (array $record): string => (string) $record['record_id'], $page['records']);
        sort($ids);

        return ['ids' => $ids, 'total' => $page['total'], 'exact' => $page['total_exact']];
    };
    storageViewExpect($listed(INN_AREA_ADMIN, '77 07-083 893') === ['ids' => $sorted([$clientA, $clientB]), 'total' => 2, 'exact' => true],
        'the administrator\'s record list did not find both records of the ИНН: ' . json_encode($listed(INN_AREA_ADMIN, $shared)));
    storageViewExpect($listed(INN_AREA_AUTHOR, $shared) === ['ids' => [$clientA], 'total' => 1, 'exact' => true],
        'the author\'s record list reached the record of B with the same ИНН: ' . json_encode($listed(INN_AREA_AUTHOR, $shared)));
    storageViewExpect($listed(INN_AREA_AUTHOR, $hidden) === ['ids' => [], 'total' => 0, 'exact' => true]
        && $listed(INN_AREA_AUTHOR, $hidden) === $listed(INN_AREA_AUTHOR, '7736050003'),
        'the author\'s record list told an ИНН held only in B from one nobody has: ' . json_encode($listed(INN_AREA_AUTHOR, $hidden)));

    // ===== 6. also_record_ids: search OR a set of ids, under the same area. =====
    $union = static function (string $actor, array $set, ?string $text = null) use ($operations): array {
        $page = $operations->handle(RecordOperationHandlers::descriptors()[RecordOperationHandlers::LIST], new OperationContext($actor, bin2hex(random_bytes(16)),
            metadata: ['schema_id' => StarterSite::SCHEMA_ID, 'also_record_ids' => $set, 'limit' => 50]
                + ($text === null ? [] : ['search' => $text, 'search_fields' => ['title']])));
        $ids = array_map(static fn (array $record): string => (string) $record['record_id'], $page['records']);
        sort($ids);

        return ['ids' => $ids, 'total' => $page['total'], 'exact' => $page['total_exact']];
    };
    $set = [$clientA, $clientB, $secretB, $sitePage];
    storageViewExpect($union(INN_AREA_ADMIN, $set, 'no-such-title') === ['ids' => $sorted($set), 'total' => 4, 'exact' => true],
        'the administrator\'s search OR set did not list the whole set: ' . json_encode($union(INN_AREA_ADMIN, $set, 'no-such-title')));
    storageViewExpect($union(INN_AREA_AUTHOR, $set, 'no-such-title') === ['ids' => [$clientA], 'total' => 1, 'exact' => true],
        'the author\'s search OR set reached records outside the area: ' . json_encode($union(INN_AREA_AUTHOR, $set, 'no-such-title')));
    storageViewExpect($union(INN_AREA_AUTHOR, [$clientB, $secretB], 'Space') === ['ids' => [$rootA], 'total' => 1, 'exact' => true],
        'the author\'s text match beside a set of B: only the page of A: ' . json_encode($union(INN_AREA_AUTHOR, [$clientB, $secretB], 'Space')));
    storageViewExpect($union(INN_AREA_AUTHOR, [$clientB, $secretB, $sitePage]) === ['ids' => [], 'total' => 0, 'exact' => true]
        && $union(INN_AREA_AUTHOR, [$clientB, $secretB, $sitePage]) === $union(INN_AREA_AUTHOR, ['record-' . str_repeat('0', 32)]),
        'the author\'s set of records outside the area told from ids nobody has: ' . json_encode($union(INN_AREA_AUTHOR, [$clientB, $secretB, $sitePage])));
} finally {
    @unlink($path);
}

echo "RecordListInnFilterTest passed.\n";
