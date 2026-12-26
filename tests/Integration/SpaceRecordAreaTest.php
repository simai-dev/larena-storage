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
use Larena\Storage\Admin\Contracts\StorageSectionScope;
use Larena\Storage\Admin\StorageSectionGateway;
use Larena\Storage\Compatibility\Audit\SpaceAuditHistoryArea;
use Larena\Filesystem\ValueObjects\PersistentLogicalFileInspection;
use Larena\Filesystem\Contracts\PersistentLogicalFileInspector;
use Larena\Storage\Contracts\StorageWorkbenchRecordQuery;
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

// The admin's storages for a person whose roles come only from a space (stage «Э1», admin by scope, owner 2026-12-01
// «Да, суженная админка»): the author of space A sees and changes the pages of A only — in the list, the record card,
// its history and the admin quick search; a page of space B, or of the site itself, is not there for them; any other
// storage is refused. A person with a role on the whole site (the administrator) sees every page, as before.

const SPACE_AREA_ADMIN = 'user:admin_identity:1';
const SPACE_AREA_AUTHOR = 'user:admin_identity:10';
const SPACE_AREA_SCOPE = 'scope:main';
const SPACE_AREA_SITE = 'site:main';

final class SpaceAreaSectionScope implements StorageSectionScope
{
    public function scopeForActor(string $actor): string
    {
        return SPACE_AREA_SCOPE;
    }

    public function fileBelongsToScope(string $logicalRef, string $scopeRef): bool
    {
        return false;
    }
}

/** How many times the area was read. */
final class SpaceAreaReads
{
    private int $reads = 0;

    public function read(): void
    {
        $this->reads++;
    }

    public function reset(): void
    {
        $this->reads = 0;
    }

    public function count(): int
    {
        return $this->reads;
    }
}

final class SpaceAreaInspector implements PersistentLogicalFileInspector
{
    public function inspect(string $logicalRef): PersistentLogicalFileInspection
    {
        throw new RuntimeException('not_used');
    }
}

/** @param callable(): mixed $call */
function spaceAreaRefused(callable $call, string $reason, string $message): void
{
    try {
        $call();
    } catch (StorageRejected $rejected) {
        storageViewExpect($rejected->reasonCode === $reason, $message . ': ' . $rejected->reasonCode);

        return;
    }
    storageViewExpect(false, $message . ': not refused');
}

$path = (string) tempnam(sys_get_temp_dir(), 'larena-space-area-');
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
    $asked = new SpaceAreaReads();
    $area = new SpaceRecordArea(static function (string $actor) use (&$areas, $asked): AdminArea {
        $asked->read();

        return $areas[$actor] ?? AdminArea::nodes($actor, []);
    }, $tree, $scopes);
    $areas[SPACE_AREA_ADMIN] = AdminArea::whole(SPACE_AREA_ADMIN);

    $runtime = sitePackImportRuntime($connection, new SqliteStorageViewDdl($connection),
        [SPACE_AREA_ADMIN => [], SPACE_AREA_AUTHOR => []], [SPACE_AREA_ADMIN, SPACE_AREA_AUTHOR], SPACE_AREA_SITE, area: $area);
    $workbench = $runtime['workbench'];
    $roles = $runtime['roles'];
    $starter = new StarterSite($connection, $runtime['storage'], $roles, new StarterStructureRoles($roles),
        new ScopeBaselineInstaller($connection, $scopes, new DatabasePlaneRegistry($connection, $scopes)));
    $starter->apply(SPACE_AREA_ADMIN, 'Main', 'en');
    (new SitePagesStorage($connection, $workbench, static fn (string $actor): string => SPACE_AREA_SCOPE))->adopt(SPACE_AREA_ADMIN, SPACE_AREA_SCOPE);
    $pages = SitePagesStorage::STRUCTURE_ID;
    $relations = new DatabaseRecordRelations($connection);
    $parent = new RelationDescriptor(relationKey: StarterStructureRoles::SITE_TREE_RELATION, kind: RelationKind::TreeParent,
        deletePolicy: RelationDeletePolicy::Cascade, targetRoleCode: StarterStructureRoles::SITE_NODE);

    $page = static function (string $slug, string $title, int $order, ?string $under = null) use ($workbench, $pages, $relations, $parent): string {
        $recordId = $workbench->createRecord(SPACE_AREA_SCOPE, $pages, ['slug' => $slug, 'title' => $title, 'order_index' => $order, 'target' => '/' . $slug], SPACE_AREA_ADMIN)->recordId;
        if ($under !== null) {
            $relations->define($parent, StarterSite::SCHEMA_ID, $recordId, $under, SPACE_AREA_ADMIN);
        }

        return $recordId;
    };
    $rootA = $page('e1-space-a', 'E1 Space A', 1);
    $noteA = $page('e1-a-note', 'E1A Note of author A', 1, $rootA);
    $rootB = $page('e1-space-b', 'E1 Space B', 2);
    $secretB = $page('e1-b-secret', 'E1B Secret of space B', 1, $rootB);
    $sitePage = $page('e1-about', 'E1 About the site', 3);
    $site = ScopeRef::parse(SPACE_AREA_SITE);
    $scopes->create(ScopeRef::parse(SitePageSpaces::scopeRefOf($rootA)), 'E1-A', 'actor:installer', $site);
    $scopes->create(ScopeRef::parse(SitePageSpaces::scopeRefOf($rootB)), 'E1-B', 'actor:installer', $site);
    $areas[SPACE_AREA_AUTHOR] = AdminArea::nodes(SPACE_AREA_AUTHOR, [new AdminAreaRoot(SitePageSpaces::scopeRefOf($rootA),
        'plane-space-a', 'node-authors', 'authors', 'editor', 'storage.record:*', 'authors')]);

    // A second storage of the site whose records belong to no space.
    $notes = $workbench->createStructure(SPACE_AREA_SCOPE, ['structure_id' => 'workbench.notes', 'label' => 'Notes',
        'fields' => [storageViewField('title', 10, 'string', [], true)]], SPACE_AREA_ADMIN);
    $note = $workbench->createRecord(SPACE_AREA_SCOPE, $notes->structureId, ['title' => 'E1 Note of the site'], SPACE_AREA_ADMIN);

    $listed = static function (string $actor, ?string $search = null) use ($workbench, $pages): array {
        $ids = array_map(static fn ($record): string => $record->recordId,
            $workbench->listRecords(new StorageWorkbenchRecordQuery(SPACE_AREA_SCOPE, $pages, search: $search, limit: 50), $actor)->items);
        sort($ids);

        return $ids;
    };
    $sorted = static function (array $ids): array {
        sort($ids);

        return $ids;
    };

    // ===== The list: the author sees the pages of A only, the administrator every page. =====
    storageViewExpect($listed(SPACE_AREA_AUTHOR) === $sorted([$rootA, $noteA]), 'the author\'s list is not the pages of A');
    // The administrator's list holds the starter site's pages as well (Home).
    storageViewExpect(array_diff([$rootA, $noteA, $rootB, $secretB, $sitePage], $listed(SPACE_AREA_ADMIN)) === [], 'the administrator lost pages');
    $page1 = $workbench->listRecords(new StorageWorkbenchRecordQuery(SPACE_AREA_SCOPE, $pages, limit: 50), SPACE_AREA_AUTHOR);
    storageViewExpect($page1->matchedCount === 2 && $page1->countExact, 'the author\'s count is not of the pages of A');
    // The search of the list is narrowed the same way.
    storageViewExpect($listed(SPACE_AREA_AUTHOR, 'E1') === $sorted([$rootA, $noteA]), 'the author\'s search found other pages');
    storageViewExpect($listed(SPACE_AREA_AUTHOR, 'Secret') === [], 'the author\'s search found the page of B');
    storageViewExpect($listed(SPACE_AREA_ADMIN, 'Secret') === [$secretB], 'the administrator\'s search lost the page of B');

    // ===== The card: A opens, B and the site's own page are not there; the administrator opens both. =====
    storageViewExpect($workbench->readRecord(SPACE_AREA_SCOPE, $pages, $noteA, SPACE_AREA_AUTHOR)->recordId === $noteA, 'the author cannot open a page of A');
    spaceAreaRefused(static fn () => $workbench->readRecord(SPACE_AREA_SCOPE, $pages, $secretB, SPACE_AREA_AUTHOR), SpaceRecordArea::OUTSIDE, 'the author opened the page of B');
    spaceAreaRefused(static fn () => $workbench->readRecord(SPACE_AREA_SCOPE, $pages, $rootB, SPACE_AREA_AUTHOR), SpaceRecordArea::OUTSIDE, 'the author opened the root of B');
    spaceAreaRefused(static fn () => $workbench->readRecord(SPACE_AREA_SCOPE, $pages, $sitePage, SPACE_AREA_AUTHOR), SpaceRecordArea::OUTSIDE, 'the author opened a page of the site');
    spaceAreaRefused(static fn () => $workbench->recordHistory(SPACE_AREA_SCOPE, $pages, $secretB, SPACE_AREA_AUTHOR), SpaceRecordArea::OUTSIDE, 'the author read the history of B');
    storageViewExpect($workbench->readRecord(SPACE_AREA_SCOPE, $pages, $secretB, SPACE_AREA_ADMIN)->recordId === $secretB, 'the administrator cannot open the page of B');
    storageViewExpect($workbench->readRecord(SPACE_AREA_SCOPE, $pages, $noteA, SPACE_AREA_ADMIN)->recordId === $noteA, 'the administrator cannot open the page of A');

    // ===== Changes: a page of A changes, a page of B does not. =====
    $current = $workbench->readRecord(SPACE_AREA_SCOPE, $pages, $noteA, SPACE_AREA_AUTHOR);
    $values = array_filter($current->values, static fn (string|int $key): bool => !str_starts_with((string) $key, 'larena_'), ARRAY_FILTER_USE_KEY);
    $changed = $workbench->updateRecord(SPACE_AREA_SCOPE, $pages, $noteA, $current->revision, ['title' => 'E1A Note, edited'] + $values, SPACE_AREA_AUTHOR);
    storageViewExpect($changed->values['title'] === 'E1A Note, edited', 'the author cannot change a page of A');
    $b = $workbench->readRecord(SPACE_AREA_SCOPE, $pages, $secretB, SPACE_AREA_ADMIN);
    $bValues = array_filter($b->values, static fn (string|int $key): bool => !str_starts_with((string) $key, 'larena_'), ARRAY_FILTER_USE_KEY);
    spaceAreaRefused(static fn () => $workbench->updateRecord(SPACE_AREA_SCOPE, $pages, $secretB, $b->revision, ['title' => 'Taken'] + $bValues, SPACE_AREA_AUTHOR),
        SpaceRecordArea::OUTSIDE, 'the author changed the page of B');
    spaceAreaRefused(static fn () => $workbench->archiveRecord(SPACE_AREA_SCOPE, $pages, $secretB, $b->revision, SPACE_AREA_AUTHOR),
        SpaceRecordArea::OUTSIDE, 'the author archived the page of B');
    storageViewExpect($workbench->readRecord(SPACE_AREA_SCOPE, $pages, $secretB, SPACE_AREA_ADMIN)->revision === $b->revision, 'the page of B changed');
    // A page the author creates lands outside a space until it is placed: refused, and nothing is left behind.
    $before = count($listed(SPACE_AREA_ADMIN));
    spaceAreaRefused(static fn () => $workbench->createRecord(SPACE_AREA_SCOPE, $pages, ['slug' => 'e1-loose', 'title' => 'E1 Loose', 'order_index' => 9, 'target' => '/e1-loose'], SPACE_AREA_AUTHOR),
        SpaceRecordArea::OUTSIDE, 'the author created a page outside the space');
    storageViewExpect(count($listed(SPACE_AREA_ADMIN)) === $before, 'a refused page was kept');

    // ===== Another storage of the site: closed to the author, open to the administrator. =====
    spaceAreaRefused(static fn () => $workbench->listRecords(new StorageWorkbenchRecordQuery(SPACE_AREA_SCOPE, $notes->structureId, limit: 50), SPACE_AREA_AUTHOR),
        SpaceRecordArea::DENIED, 'the author listed another storage');
    spaceAreaRefused(static fn () => $workbench->readRecord(SPACE_AREA_SCOPE, $notes->structureId, $note->recordId, SPACE_AREA_AUTHOR),
        SpaceRecordArea::DENIED, 'the author opened a record of another storage');
    spaceAreaRefused(static fn () => $workbench->createRecord(SPACE_AREA_SCOPE, $notes->structureId, ['title' => 'E1 Mine'], SPACE_AREA_AUTHOR),
        SpaceRecordArea::DENIED, 'the author wrote to another storage');
    storageViewExpect(count($workbench->listRecords(new StorageWorkbenchRecordQuery(SPACE_AREA_SCOPE, $notes->structureId, limit: 50), SPACE_AREA_ADMIN)->items) === 1,
        'the administrator lost the other storage, or the author wrote to it');
    // The storages listed: the site pages only for the author, every storage for the administrator.
    $structureIds = static fn (string $actor): array => array_map(static fn ($structure): string => $structure->structureId, $workbench->listStructures(SPACE_AREA_SCOPE, $actor));
    storageViewExpect($structureIds(SPACE_AREA_AUTHOR) === [$pages], 'the author\'s storages: ' . implode(', ', $structureIds(SPACE_AREA_AUTHOR)));
    storageViewExpect(in_array($notes->structureId, $structureIds(SPACE_AREA_ADMIN), true), 'the administrator lost a storage');
    storageViewExpect($workbench->readStructure(SPACE_AREA_SCOPE, $pages, SPACE_AREA_AUTHOR)->structureId === $pages, 'the author cannot read the pages\' storage');
    spaceAreaRefused(static fn () => $workbench->readStructure(SPACE_AREA_SCOPE, $notes->structureId, SPACE_AREA_AUTHOR), SpaceRecordArea::DENIED, 'the author read another storage');
    storageViewExpect($workbench->recordsCreatedPerDay(SPACE_AREA_SCOPE, $pages, SPACE_AREA_AUTHOR) === null, 'the author saw the whole storage\'s activity');

    // ===== The admin quick search (StorageRecordsSearchSource → the gateway): the same answer. =====
    $gateway = new StorageSectionGateway(new SitePackImportAccess([SPACE_AREA_ADMIN => [], SPACE_AREA_AUTHOR => []]), new SpaceAreaSectionScope(), $workbench, new SpaceAreaInspector());
    $titles = static function (string $actor) use ($gateway): array {
        $found = array_map(static fn (array $hit): string => $hit['title'], $gateway->searchRecords($actor, null, 'E1', 50));
        sort($found);

        return $found;
    };
    storageViewExpect($titles(SPACE_AREA_AUTHOR) === ['E1 Space A', 'E1A Note, edited'], 'the author\'s quick search: ' . implode(', ', $titles(SPACE_AREA_AUTHOR)));
    $admin = $titles(SPACE_AREA_ADMIN);
    storageViewExpect(in_array('E1B Secret of space B', $admin, true) && in_array('E1A Note, edited', $admin, true) && in_array('E1 Note of the site', $admin, true),
        'the administrator\'s quick search: ' . implode(', ', $admin));

    // The area is read once a second per person, not on every list.
    $asked->reset();
    $listed(SPACE_AREA_ADMIN);
    $listed(SPACE_AREA_ADMIN);
    storageViewExpect($asked->count() === 0, 'the area was read again within a second');

    // ===== The journal by area (T-041): the history shows the author the changes of the pages of A and of a space
    // nested in A — never of B or of the site's own pages; the administrator is not limited. =====
    $openA = $page('e1-a-open', 'E1A Open space inside A', 2, $rootA);
    $openNote = $page('e1-a-open-note', 'E1A Note of the nested space', 1, $openA);
    $scopes->create(ScopeRef::parse(SitePageSpaces::scopeRefOf($openA)), 'E1-A-open', 'actor:installer', $site);
    $journal = new SpaceAuditHistoryArea($area);
    $subjects = $journal->subjects(SPACE_AREA_AUTHOR);
    storageViewExpect($subjects === $sorted(array_map(static fn (string $id): string => 'storage-record:' . $id, [$rootA, $noteA, $openA, $openNote])),
        'the author\'s journal objects: ' . implode(', ', $subjects ?? ['null']));
    foreach ([$rootB, $secretB, $sitePage, $note->recordId] as $outside) {
        storageViewExpect(!in_array('storage-record:' . $outside, $subjects ?? [], true), 'the author\'s journal holds a page outside A: ' . $outside);
    }
    storageViewExpect($journal->subjects(SPACE_AREA_ADMIN) === null, 'the administrator\'s journal was limited');
    storageViewExpect($journal->subjects('user:admin_identity:99') === null, 'a person with no area was limited in the journal');
    storageViewExpect($area->openRecordsOfArea(SPACE_AREA_ADMIN, SpaceAuditHistoryArea::READ) === null, 'the administrator\'s area was limited');
    // Fails closed (security review of T-041, B-2): a person whose node grant holds the right while their area came back
    // empty (a plane that cannot be read leaves no root) works on nothing and reads no journal, rather than everything.
    $broken = 'user:admin_identity:98';
    $closed = new SpaceRecordArea(static fn (string $actor): AdminArea => $areas[$actor] ?? AdminArea::nodes($actor, []), $tree, $scopes,
        static fn (string $actor, ?string $operation): bool => $actor === $broken);
    storageViewExpect($closed->openRecordsOfArea($broken, SpaceAuditHistoryArea::READ) === [], 'an empty area under a grant opened the journal');
    storageViewExpect((new SpaceAuditHistoryArea($closed))->subjects($broken) === [], 'an empty area under a grant named journal objects');
    storageViewExpect($closed->openRecords($broken, StarterSite::SCHEMA_ID, 'storage.record.update') === [], 'an empty area under a grant opened pages');
    storageViewExpect(!$closed->opensStorage($broken, 'other-storage', 'storage.workbench.structure.list'), 'an empty area under a grant opened another storage');
    $refused = false;
    try {
        $closed->assertRecordOpen($broken, $noteA, 'storage.record.update');
    } catch (\Larena\Storage\Exceptions\StorageRejected) {
        $refused = true;
    }
    storageViewExpect($refused, 'an empty area under a grant opened a page of A');
    // No grant at all: not limited here, the operation's own check decides, as before; the administrator stays whole.
    storageViewExpect($closed->openRecordsOfArea('user:admin_identity:99', SpaceAuditHistoryArea::READ) === null, 'a person with no grant was limited');
    storageViewExpect($closed->openRecordsOfArea(SPACE_AREA_ADMIN, SpaceAuditHistoryArea::READ) === null, 'the administrator was limited');

    // ===== Rollback from the history (record.revert): a page of A goes back, a page of B cannot, even by its address. =====
    $b = $workbench->readRecord(SPACE_AREA_SCOPE, $pages, $secretB, SPACE_AREA_ADMIN);
    $bValues = array_filter($b->values, static fn (string|int $key): bool => !str_starts_with((string) $key, 'larena_'), ARRAY_FILTER_USE_KEY);
    $bChanged = $workbench->updateRecord(SPACE_AREA_SCOPE, $pages, $secretB, $b->revision, ['title' => 'E1B Secret, second'] + $bValues, SPACE_AREA_ADMIN);
    $reverted = $gateway->dispatch(SPACE_AREA_AUTHOR, SPACE_AREA_SCOPE, 'record.revert', ['structure_id' => $pages, 'record_id' => $secretB,
        'from_revision' => $b->revision, 'expected_revision' => $bChanged->revision]);
    storageViewExpect(($reverted['status'] ?? null) !== 'ok', 'the author rolled back the page of B');
    storageViewExpect($workbench->readRecord(SPACE_AREA_SCOPE, $pages, $secretB, SPACE_AREA_ADMIN)->revision === $bChanged->revision, 'the page of B was rolled back');
    $a = $workbench->readRecord(SPACE_AREA_SCOPE, $pages, $noteA, SPACE_AREA_AUTHOR);
    $back = $gateway->dispatch(SPACE_AREA_AUTHOR, SPACE_AREA_SCOPE, 'record.revert', ['structure_id' => $pages, 'record_id' => $noteA,
        'from_revision' => 1, 'expected_revision' => $a->revision]);
    storageViewExpect(($back['status'] ?? null) === 'ok', 'the author cannot roll back a page of A: ' . json_encode($back['reason_code'] ?? null));
    storageViewExpect($workbench->readRecord(SPACE_AREA_SCOPE, $pages, $noteA, SPACE_AREA_AUTHOR)->values['title'] === 'E1A Note of author A', 'the page of A did not go back');

    // The area is of the operation asked about: a role on the whole site counts for what it holds, a role in a space for its pages.
    $both = 'user:admin_identity:97';
    $mixed = new SpaceRecordArea(static fn (string $actor, string $operation): AdminArea => $operation === 'storage.publication.publish'
        ? AdminArea::whole($actor) : AdminArea::nodes($actor, $areas[SPACE_AREA_AUTHOR]->roots), $tree, $scopes);
    storageViewExpect($mixed->openRecords($both, StarterSite::SCHEMA_ID, 'storage.workbench.record.list') === $area->openRecords(SPACE_AREA_AUTHOR, StarterSite::SCHEMA_ID, 'storage.workbench.record.list'),
        'the list is not of the space');
    storageViewExpect($mixed->openRecords($both, StarterSite::SCHEMA_ID, 'storage.publication.publish') === null, 'the publication is not of the whole site');
    storageViewExpect($mixed->isWhole($both, 'storage.publication.publish') && !$mixed->isWhole($both, 'storage.workbench.record.list'), 'the whole site is of the operation');

    // The spaces are read in one list: what a storage of 200 pages asks is what one of 30 asks.
    $asks = [];
    foreach ([30, 200] as $count) {
        for ($n = $connection->table('larena_storage_record_relations')->where('relation_id', 'like', 'many-%')->count(); $n < $count; $n++) {
            $connection->table('larena_storage_record_relations')->insert(['relation_id' => 'many-' . $n, 'relation_key' => 'site_tree_parent', 'kind' => 'tree_parent',
                'schema_id' => StarterSite::SCHEMA_ID, 'from_record_id' => 'record-' . md5('many-' . $n), 'to_record_id' => $rootA, 'tree_child_key' => 'record-' . md5('many-' . $n),
                'path' => $rootA . '/record-' . md5('many-' . $n), 'order_index' => $n, 'delete_policy' => 'restrict', 'status' => 'active',
                'created_by' => SPACE_AREA_ADMIN, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
        }
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $many = $area->openRecords(SPACE_AREA_AUTHOR, StarterSite::SCHEMA_ID, 'storage.workbench.record.list') ?? [];
        $asks[$count] = count($connection->getQueryLog());
        $connection->disableQueryLog();
        storageViewExpect(count($many) === $count + 4, 'the pages of a space of ' . $count . ' pages: ' . count($many));
    }
    storageViewExpect($asks[30] === $asks[200], 'the queries grow with the pages: ' . json_encode($asks));

    // Someone access gives no area (no role, no grant) is not limited here: the operation's check decides.
    storageViewExpect($area->openRecords('user:admin_identity:99', StarterSite::SCHEMA_ID, 'storage.workbench.record.list') === null, 'a person with no area was limited');
    storageViewExpect($area->openRecords(SPACE_AREA_ADMIN, StarterSite::SCHEMA_ID, 'storage.workbench.record.list') === null, 'the administrator was limited');
} finally {
    @unlink($path);
}

echo "SpaceRecordAreaTest passed.\n";
