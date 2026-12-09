<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Larena\Access\ValueObjects\AdminArea;
use Larena\Access\ValueObjects\AdminAreaRoot;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Plane\DatabasePlaneRegistry;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;
use Larena\Core\Site\ConfiguredSiteLanguages;
use Larena\Core\Starter\ScopeBaselineInstaller;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Rest\Exceptions\ApiOperationException;
use Larena\Storage\Compatibility\Rest\RecordApiHandlers;
use Larena\Storage\Exceptions\LocalizedValueRejected;
use Larena\Storage\Exceptions\PublicationRejected;
use Larena\Storage\Exceptions\RelationRejected;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\FirstRun\SitePagesStorage;
use Larena\Storage\FirstRun\StarterSite;
use Larena\Storage\Presets\StoragePresets;
use Larena\Storage\Runtime\DatabaseLocalizedValues;
use Larena\Storage\Runtime\DatabasePublicationLifecycle;
use Larena\Storage\Runtime\DatabaseReadContracts;
use Larena\Storage\Runtime\DatabaseRecordRelations;
use Larena\Storage\Runtime\NullStorageSecurityEventSink;
use Larena\Storage\Runtime\PublicationOperationHandlers;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\Runtime\RelationOperationHandlers;
use Larena\Storage\Runtime\StarterStructureRoles;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\SitePage\SitePageAddresses;
use Larena\Storage\SitePage\SitePagePath;
use Larena\Storage\SitePage\SitePagePlacement;
use Larena\Storage\SitePage\SitePageRecordValidator;
use Larena\Storage\SitePage\SitePageRules;
use Larena\Storage\SitePage\SitePageSpaces;
use Larena\Storage\SitePage\SitePageTree;
use Larena\Storage\SitePage\SpaceRecordArea;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-sitepack-import-fixture.php';

// An archived space takes no write (larena-specs: an archived scope «blocks new writes bound to it»). The space's
// author, the space's administrator and the site's administrator cannot make, change, publish, unpublish, delete,
// bring back from the bin, purge, translate or move a page of an archived space, nor put a page into it or take one
// out; the same for a page of a live space nested in the archived one, and for a record of a storage a dynamic node of
// the archived space gives out. Nothing of a refused write is kept. Once the space is restored (core's registry: no
// record of Storage is touched) every write passes again. Writes outside spaces and in live spaces pass all along and
// pay one read of the site's spaces each.

const ARCHIVED_WRITES_ADMIN = 'user:admin_identity:1';
const ARCHIVED_WRITES_SPACE_ADMIN = 'user:admin_identity:5';
const ARCHIVED_WRITES_AUTHOR = 'user:admin_identity:10';
const ARCHIVED_WRITES_SCOPE = 'scope:main';
const ARCHIVED_WRITES_SITE = 'site:main';

/**
 * A write that must be refused because of the archived space. The site's administrator is refused by the rule itself;
 * a person limited to spaces may be refused earlier, as outside their area, because an archived space is no space of
 * theirs any more.
 *
 * @param callable(): mixed $call
 */
function archivedWriteRefused(callable $call, string $message, bool $byRuleOnly = true): void
{
    try {
        $call();
    } catch (StorageRejected|RelationRejected|PublicationRejected|LocalizedValueRejected $refused) {
        $allowed = $byRuleOnly ? [SitePageSpaces::ARCHIVED] : [SitePageSpaces::ARCHIVED, SpaceRecordArea::OUTSIDE, SpaceRecordArea::DENIED];
        storageViewExpect(in_array($refused->reasonCode, $allowed, true), $message . ': refused as ' . $refused->reasonCode);

        return;
    }
    storageViewExpect(false, $message . ': not refused');
}

$path = (string) tempnam(sys_get_temp_dir(), 'larena-archived-space-writes-');
$previousContainer = Container::getInstance();
try {
    $container = new Container();
    $capsule = new Capsule($container);
    $capsule->addConnection(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
    $capsule->setAsGlobal();
    /** @var Connection $connection */
    $connection = $capsule->getConnection();
    $connection->setTransactionManager(new DatabaseTransactionsManager());
    $connection->setEventDispatcher(new Dispatcher($container));
    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $connection->getSchemaBuilder());
    Container::setInstance($container);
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
    $read = new DatabaseReadContracts($connection, new DatabaseLocalizedValues($connection));
    $tree = new SitePageTree($connection, $read);
    // The one rule, as the application composes it: asked afresh at each write.
    $why = static fn (string $schemaId, string ...$recordIds): ?string => (new SitePageSpaces($tree, $scopes))->whyNotWritable($schemaId, ...$recordIds);
    $relations = new DatabaseRecordRelations($connection, null, null, null, $why);

    // The people: the site's administrator works on the whole site; the space's administrator and the space's author
    // hold their roles in every space made below, whatever its state — the most they could be given.
    /** @var list<string> $granted */
    $granted = [];
    $area = new SpaceRecordArea(static function (string $actor, ?string $operation = null) use (&$granted): AdminArea {
        if ($actor === ARCHIVED_WRITES_ADMIN) {
            return AdminArea::whole($actor);
        }
        $role = $actor === ARCHIVED_WRITES_SPACE_ADMIN ? 'space_admin' : 'space_author';

        return AdminArea::nodes($actor, array_map(static fn (string $scope): AdminAreaRoot
            => new AdminAreaRoot($scope, 'plane-' . $scope, 'node-' . $scope, $role, $role, 'storage.record:*', $role), $granted));
    }, $tree, $scopes);
    $people = [ARCHIVED_WRITES_ADMIN => 'the site\'s administrator', ARCHIVED_WRITES_SPACE_ADMIN => 'the space\'s administrator', ARCHIVED_WRITES_AUTHOR => 'the space\'s author'];

    $holder = new stdClass();
    $runtime = sitePackImportRuntime($connection, new SqliteStorageViewDdl($connection),
        array_fill_keys(array_keys($people), []), array_keys($people), ARCHIVED_WRITES_SITE,
        static fn (): array => [$holder->validator], area: $area, whyNotWritable: $why);
    $addresses = new SitePageAddresses($tree, $read);
    $placement = new SitePagePlacement();
    $holder->validator = new SitePageRecordValidator(new SitePageRules($tree, $addresses, $read, static fn (): array => ['admin'], new ConfiguredSiteLanguages(['en'], 'en')),
        $tree, $addresses, $placement, null, static fn (): DatabaseRecordRelations => $relations);
    $workbench = $runtime['workbench'];
    $publication = $runtime['publication'];
    $localized = $runtime['localized'];
    $roles = $runtime['roles'];
    $starterRoles = new StarterStructureRoles($roles);
    (new StarterSite($connection, $runtime['storage'], $roles, $starterRoles,
        new ScopeBaselineInstaller($connection, $scopes, new DatabasePlaneRegistry($connection, $scopes))))->apply(ARCHIVED_WRITES_ADMIN, 'Main', 'en');
    $sitePages = new SitePagesStorage($connection, $workbench, static fn (string $actor): string => ARCHIVED_WRITES_SCOPE);
    $sitePages->adopt(ARCHIVED_WRITES_ADMIN, ARCHIVED_WRITES_SCOPE);
    $presets = new StoragePresets($workbench, $roles, $starterRoles, $sitePages, static fn (string $scope): string => ARCHIVED_WRITES_SITE);
    $pages = SitePagesStorage::STRUCTURE_ID;
    $schema = StarterSite::SCHEMA_ID;

    $make = static fn (string $actor, string $slug, ?string $under, array $more = []): string => $placement->within($under,
        static fn (): string => $workbench->createRecord(ARCHIVED_WRITES_SCOPE, $pages, ['slug' => $slug, 'title' => 'Page ' . $slug, 'target' => '/' . $slug] + $more, $actor)->recordId, true);
    $page = static fn (string $record, string $actor = ARCHIVED_WRITES_ADMIN) => $workbench->readRecord(ARCHIVED_WRITES_SCOPE, $pages, $record, $actor);
    $change = static function (string $actor, string $record, string $title) use ($workbench, $pages, $page) {
        $now = $page($record);

        return $workbench->updateRecord(ARCHIVED_WRITES_SCOPE, $pages, $record, $now->revision, ['title' => $title] + $now->values, $actor);
    };
    $handlers = new RelationOperationHandlers($relations, area: $area);
    $treeOps = RelationOperationHandlers::descriptors();
    $move = static fn (string $actor, string $record, ?string $parent): array => $handlers->handle($treeOps['storage.tree.move'], new OperationContext(
        actorId: $actor, correlationId: 'corr-move', metadata: ['relation_key' => SitePagePath::RELATION, 'record_id' => $record, 'new_parent_record_id' => $parent]));
    // A page at the top of the site has no edge yet: it is put under a page by a new edge.
    $place = static fn (string $actor, string $record, string $parent): array => $handlers->handle($treeOps['storage.relation.define'], new OperationContext(actorId: $actor, correlationId: 'corr-define',
        metadata: ['relation_key' => SitePagePath::RELATION, 'kind' => 'tree_parent', 'delete_policy' => 'restrict', 'schema_id' => StarterSite::SCHEMA_ID, 'from_record_id' => $record, 'to_record_id' => $parent]));
    $publications = new PublicationOperationHandlers($publication, $area);
    $publicationOps = PublicationOperationHandlers::descriptors();
    $publish = static fn (string $actor, string $verb, string $record, string $ofSchema = StarterSite::SCHEMA_ID): array => $publications->handle($publicationOps['storage.publication.' . $verb], new OperationContext(
        actorId: $actor, correlationId: 'corr-' . $verb, metadata: ['schema_id' => $ofSchema, 'record_id' => $record, 'scope_ref' => ARCHIVED_WRITES_SITE, 'locale' => 'en', 'scheduled_at' => '2031-06-01T00:00:00Z',
            'revision' => (int) $connection->table('larena_storage_records')->where('record_id', $record)->value('current_revision')]));
    $recordOps = new RecordOperationHandlers($runtime['storage'], null, $area, $connection);
    $recordOperations = RecordOperationHandlers::descriptors();
    $head = static fn (string $record): object => $connection->table('larena_storage_records')->where('record_id', $record)->first();
    $stored = static function (string $record) use ($connection, $head): array {
        $row = $head($record);

        return json_decode((string) $connection->table('larena_storage_record_versions')->where('record_id', $record)
            ->where('revision', $row->current_revision)->value('values_json'), true, 512, JSON_THROW_ON_ERROR);
    };
    $updateOp = static function (RecordOperationHandlers $ops, string $actor, string $record, string $title) use ($recordOperations, $head, $stored): array {
        $row = $head($record);

        return $ops->handle($recordOperations['storage.record.update'], new OperationContext(actorId: $actor, correlationId: 'corr-record-update',
            metadata: ['schema_id' => (string) $row->schema_id, 'schema_version' => (int) $row->current_schema_version, 'owner_ref' => (string) $row->owner_ref,
                'record_id' => $record, 'expected_revision' => (int) $row->current_revision, 'values' => ['title' => $title] + $stored($record)]));
    };
    $createOp = static function (string $actor, string $like, string $ownerRef) use ($recordOps, $recordOperations, $head, $stored): array {
        $row = $head($like);

        return $recordOps->handle($recordOperations['storage.record.create'], new OperationContext(actorId: $actor, correlationId: 'corr-record-create',
            metadata: ['schema_id' => (string) $row->schema_id, 'schema_version' => (int) $row->current_schema_version, 'owner_ref' => $ownerRef,
                'values' => ['slug' => 'by-operation', 'title' => 'By operation'] + $stored($like)]));
    };
    // Everything a write could leave behind.
    $footprint = static function () use ($connection): string {
        $rows = [];
        foreach (['larena_storage_records' => 'record_id', 'larena_storage_record_versions' => 'record_id', DatabaseRecordRelations::TABLE => 'relation_id',
            DatabasePublicationLifecycle::STATES_TABLE => 'publication_id', DatabaseLocalizedValues::TABLE => 'id'] as $table => $order) {
            $rows[$table] = array_map(static fn (object $row): array => array_diff_key((array) $row, ['updated_at' => true]), $connection->table($table)->orderBy($order)->get()->all());
        }

        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    };

    // ===== The site: a page of the site itself; a live space «Live»; the space «Archive» with a page, a page in the
    // bin, a page with a publication scheduled, a dynamic node «News» giving out a storage, and a live space «Nested»
    // inside it. =====
    $newsSchema = $presets->create(ARCHIVED_WRITES_SCOPE, 'workbench.news', 'News', StoragePresets::MATERIALS, ARCHIVED_WRITES_ADMIN, 'en')->schema->schemaId;
    $about = $make(ARCHIVED_WRITES_ADMIN, 'about', null);
    $loose = $make(ARCHIVED_WRITES_ADMIN, 'loose', null);
    $liveRoot = $make(ARCHIVED_WRITES_ADMIN, 'live', null);
    $liveNote = $make(ARCHIVED_WRITES_ADMIN, 'live-note', $liveRoot);
    $archiveRoot = $make(ARCHIVED_WRITES_ADMIN, 'archive', null);
    $archiveNote = $make(ARCHIVED_WRITES_ADMIN, 'archive-note', $archiveRoot);
    $archiveOther = $make(ARCHIVED_WRITES_ADMIN, 'archive-other', $archiveRoot);
    $archiveOut = $make(ARCHIVED_WRITES_ADMIN, 'archive-out', $archiveRoot);
    $archiveBin = $make(ARCHIVED_WRITES_ADMIN, 'archive-bin', $archiveRoot);
    $archiveDue = $make(ARCHIVED_WRITES_ADMIN, 'archive-due', $archiveRoot);
    $news = $make(ARCHIVED_WRITES_ADMIN, 'news', $archiveRoot, [SitePagesStorage::RECORDS_FIELD => 'workbench.news']);
    $nestedRoot = $make(ARCHIVED_WRITES_ADMIN, 'nested', $archiveNote);
    $nestedNote = $make(ARCHIVED_WRITES_ADMIN, 'nested-note', $nestedRoot);
    $nestedOther = $make(ARCHIVED_WRITES_ADMIN, 'nested-other', $nestedRoot);
    $secret = $workbench->createRecord(ARCHIVED_WRITES_SCOPE, 'workbench.news', ['slug' => 'secret', 'title' => 'Secret'], ARCHIVED_WRITES_ADMIN)->recordId;
    $workbench->archiveRecord(ARCHIVED_WRITES_SCOPE, $pages, $archiveBin, $page($archiveBin)->revision, ARCHIVED_WRITES_ADMIN);
    $publish(ARCHIVED_WRITES_ADMIN, 'publish', $archiveOut);
    $publication->schedule($schema, $archiveDue, ARCHIVED_WRITES_SITE, 'en', $page($archiveDue)->revision, '2031-01-01T00:00:00Z', ARCHIVED_WRITES_ADMIN);
    $site = ScopeRef::parse(ARCHIVED_WRITES_SITE);
    $spaceRef = static fn (string $root): ScopeRef => ScopeRef::parse(SitePageSpaces::scopeRefOf($root));
    foreach (['Live' => $liveRoot, 'Archive' => $archiveRoot, 'Nested' => $nestedRoot] as $name => $root) {
        $scopes->create($spaceRef($root), $name, 'actor:installer', $site);
        $granted[] = SitePageSpaces::scopeRefOf($root);
    }
    $spaces = new SitePageSpaces($tree, $scopes);
    foreach ([$about, $liveNote, $archiveNote, $nestedNote] as $record) {
        storageViewExpect($spaces->whyNotWritable($schema, $record) === null, 'a page is closed for writing while every space is live');
    }
    storageViewExpect($spaces->whyNotWritable($newsSchema) === null, 'a node\'s storage is closed for writing while every space is live');
    storageViewExpect($spaces->archivedSpacesOf($schema) === [] && $spaces->archivedSpacesOf($newsSchema) === [], 'an archived space is named while every space is live');
    // While the space is live its people write in it.
    foreach ($people as $actor => $who) {
        $change($actor, $archiveNote, 'Changed by ' . $actor);
        $change($actor, $nestedNote, 'Changed by ' . $actor);
    }

    // ===== «Archive» is archived (core's registry, as core.scope.archive does). =====
    $scopes->archive($spaceRef($archiveRoot), ARCHIVED_WRITES_ADMIN);
    storageViewExpect($spaces->whyNotWritable($schema, $archiveRoot) === SitePageSpaces::ARCHIVED && $spaces->whyNotWritable($schema, $archiveNote) === SitePageSpaces::ARCHIVED,
        'a page of an archived space is open for writing');
    storageViewExpect($spaces->whyNotWritable($schema, $nestedRoot) === SitePageSpaces::ARCHIVED && $spaces->whyNotWritable($schema, $nestedNote) === SitePageSpaces::ARCHIVED,
        'a page of a live space nested in an archived one is open for writing');
    storageViewExpect($spaces->whyNotWritable($newsSchema) === SitePageSpaces::ARCHIVED && $spaces->whyNotWritable($newsSchema, $secret) === SitePageSpaces::ARCHIVED,
        'a record of a node in an archived space is open for writing');
    storageViewExpect($spaces->whyNotWritable($schema, $about) === null && $spaces->whyNotWritable($schema, $liveNote) === null && $spaces->whyNotWritable($schema) === null,
        'a page outside the archived space is closed for writing');
    // What the writes past the rule say in the audit (ArchivedSpaceMaintenance): the archived spaces that hold the
    // records — of a whole storage, of the records named, and of a storage a node of the archived space gives out.
    $archiveScope = SitePageSpaces::scopeRefOf($archiveRoot);
    storageViewExpect($spaces->archivedSpacesOf($schema) === [$archiveScope], 'the pages\' storage does not name its archived space: ' . json_encode($spaces->archivedSpacesOf($schema)));
    storageViewExpect($spaces->archivedSpacesOf($schema, [$nestedNote, $about]) === [$archiveScope] && $spaces->archivedSpacesOf($schema, [$archiveRoot]) === [$archiveScope],
        'a page of the archived space does not name it');
    storageViewExpect($spaces->archivedSpacesOf($schema, [$about, $loose, $liveRoot, $liveNote]) === [], 'a page outside the archived space names it');
    storageViewExpect($spaces->archivedSpacesOf($newsSchema) === [$archiveScope] && $spaces->archivedSpacesOf($newsSchema, [$secret]) === [$archiveScope],
        'a storage a node of the archived space gives out does not name the space');
    // Many records at once are asked by the tree's edges: the same answer.
    storageViewExpect($spaces->whyNotWritable($schema, $about, $loose, $liveRoot, $liveNote, $nestedOther) === SitePageSpaces::ARCHIVED
        && $spaces->whyNotWritable($schema, $about, $loose, $liveRoot, $liveNote, $about . '-x') === null, 'many records at once are answered wrong');

    $before = $footprint();
    foreach ($people as $actor => $who) {
        // The site's administrator is refused by the rule alone; the others at least as strictly.
        $strict = $actor === ARCHIVED_WRITES_ADMIN;
        // A page of the archived space, and a page of the live space nested in it — which is still a space of the
        // limited people, so there it is the rule that refuses them too.
        foreach (['a page of the archived space' => [$archiveNote, $archiveOther, $strict], 'a page of the space nested in it' => [$nestedNote, $nestedOther, true]] as $what => [$record, $sibling, $byRule]) {
            archivedWriteRefused(static fn () => $make($actor, 'made-' . substr($record, -6), $record), $who . ' made a page under ' . $what, $byRule);
            archivedWriteRefused(static fn () => $change($actor, $record, 'Taken'), $who . ' changed ' . $what, $byRule);
            archivedWriteRefused(static fn () => $updateOp($recordOps, $actor, $record, 'Taken by operation'), $who . ' changed ' . $what . ' by the record operation', $byRule);
            archivedWriteRefused(static fn () => $publish($actor, 'publish', $record), $who . ' published ' . $what, $byRule);
            archivedWriteRefused(static fn () => $publish($actor, 'schedule', $record), $who . ' scheduled ' . $what, $byRule);
            archivedWriteRefused(static fn () => $workbench->archiveRecord(ARCHIVED_WRITES_SCOPE, $pages, $record, $page($record)->revision, $actor), $who . ' deleted ' . $what, $byRule);
            archivedWriteRefused(static fn () => $move($actor, $record, $sibling), $who . ' moved ' . $what . ' inside its space', $byRule);
            archivedWriteRefused(static fn () => $localized->write($schema, $record, $page($record)->revision, 'en', ['title' => 'Taken'], ['title'], $actor), $who . ' translated ' . $what, $byRule);
        }
        // What is out on the site is not taken off, and what lies in the bin is neither brought back nor purged.
        archivedWriteRefused(static fn () => $publish($actor, 'unpublish', $archiveOut), $who . ' unpublished a page of the archived space', $strict);
        archivedWriteRefused(static fn () => $workbench->restoreRecord(ARCHIVED_WRITES_SCOPE, $pages, $archiveBin, $page($archiveBin)->revision, $actor), $who . ' brought a page of the archived space back from the bin', $strict);
        archivedWriteRefused(static fn () => $workbench->purgeRecords(ARCHIVED_WRITES_SCOPE, $pages, [$archiveBin => $page($archiveBin)->revision], $actor), $who . ' purged a page of the archived space', $strict);
        // Nothing is put into the archived space or the space nested in it, and nothing is taken out.
        archivedWriteRefused(static fn () => $place($actor, $loose, $archiveNote), $who . ' put a page into the archived space', $strict);
        archivedWriteRefused(static fn () => $place($actor, $loose, $nestedNote), $who . ' put a page into the space nested in the archived one', $strict);
        archivedWriteRefused(static fn () => $move($actor, $liveNote, $archiveNote), $who . ' moved a page of a live space into the archived space', $strict);
        archivedWriteRefused(static fn () => $move($actor, $liveNote, $nestedNote), $who . ' moved a page of a live space into the space nested in the archived one', $strict);
        archivedWriteRefused(static fn () => $move($actor, $archiveNote, null), $who . ' took a page out of the archived space', $strict);
        archivedWriteRefused(static fn () => $move($actor, $nestedNote, $liveRoot), $who . ' took a page out of the space nested in the archived one', $strict);
        archivedWriteRefused(static fn () => $make($actor, 'made-under-root', $archiveRoot), $who . ' made a page under the archived space\'s root', $strict);
        // The records of the dynamic node of the archived space.
        archivedWriteRefused(static fn () => $workbench->createRecord(ARCHIVED_WRITES_SCOPE, 'workbench.news', ['slug' => 'made', 'title' => 'Made'], $actor), $who . ' made a record of the node', $strict);
        archivedWriteRefused(static fn () => $createOp($actor, $secret, 'owner-by-operation-' . ltrim((string) strrchr($actor, ':'), ':')), $who . ' made a record of the node by the record operation', $strict);
        archivedWriteRefused(static function () use ($workbench, $secret, $actor): void {
            $now = $workbench->readRecord(ARCHIVED_WRITES_SCOPE, 'workbench.news', $secret, ARCHIVED_WRITES_ADMIN);
            $workbench->updateRecord(ARCHIVED_WRITES_SCOPE, 'workbench.news', $secret, $now->revision, ['title' => 'Taken'] + $now->values, $actor);
        }, $who . ' changed a record of the node', $strict);
        archivedWriteRefused(static fn () => $publish($actor, 'publish', $secret, $newsSchema), $who . ' published a record of the node', $strict);
        archivedWriteRefused(static fn () => $workbench->archiveRecord(ARCHIVED_WRITES_SCOPE, 'workbench.news', $secret,
            $workbench->readRecord(ARCHIVED_WRITES_SCOPE, 'workbench.news', $secret, ARCHIVED_WRITES_ADMIN)->revision, $actor), $who . ' deleted a record of the node', $strict);
    }
    storageViewExpect($footprint() === $before, 'a refused write to the archived space was kept');
    // The sweep does not put out what was scheduled in the archived space: the schedule stays until the space is back.
    $swept = $publication->sweep(ARCHIVED_WRITES_ADMIN, '2032-01-01T00:00:00Z');
    storageViewExpect($swept['published_count'] === 0 && array_column($swept['refused'], 'reason_code') === [SitePageSpaces::ARCHIVED],
        'the sweep published a page of the archived space: ' . json_encode($swept));
    storageViewExpect($footprint() === $before, 'a refused sweep was kept');

    // Outside the archived space everything is written as before, by each of them where they work.
    $change(ARCHIVED_WRITES_ADMIN, $about, 'About changed');
    $publish(ARCHIVED_WRITES_ADMIN, 'publish', $about);
    $made = $make(ARCHIVED_WRITES_ADMIN, 'made-at-top', null);
    $place(ARCHIVED_WRITES_ADMIN, $made, $about);
    storageViewExpect($tree->parentOf($schema, $made) === $about, 'the administrator cannot move a page of the site');
    foreach ($people as $actor => $who) {
        $change($actor, $liveNote, 'Live changed by ' . $actor);
        $publish($actor, 'publish', $liveNote);
        $publish($actor, 'unpublish', $liveNote);
        storageViewExpect($tree->parentOf($schema, $make($actor, 'live-made-' . ltrim((string) strrchr($actor, ':'), ':'), $liveNote)) === $liveNote, $who . ' cannot make a page in a live space');
        $updateOp($recordOps, $actor, $liveNote, 'Live by operation');
    }

    // ===== «Archive» is restored (core's registry, as core.scope.restore does): no record of Storage is touched, and
    // every write passes again. =====
    $before = $footprint();
    $scopes->restore($spaceRef($archiveRoot), ARCHIVED_WRITES_ADMIN);
    storageViewExpect((new SitePageSpaces($tree, $scopes))->archivedSpacesOf($schema) === [] && (new SitePageSpaces($tree, $scopes))->archivedSpacesOf($newsSchema) === [], 'a restored space is still named as archived');
    storageViewExpect($footprint() === $before, 'restoring a space wrote records of Storage');
    foreach ([$archiveRoot, $archiveNote, $nestedNote] as $record) {
        storageViewExpect($spaces->whyNotWritable($schema, $record) === null, 'a page of a restored space is still closed for writing');
    }
    storageViewExpect($spaces->whyNotWritable($newsSchema, $secret) === null, 'a record of a node of a restored space is still closed for writing');
    foreach ($people as $actor => $who) {
        foreach (['a page of the restored space' => [$archiveNote, $archiveOther], 'a page of the space nested in it' => [$nestedNote, $nestedOther]] as $what => [$record, $sibling]) {
            storageViewExpect(($change($actor, $record, 'Restored by ' . $actor)->values['title'] ?? null) === 'Restored by ' . $actor, $who . ' cannot change ' . $what);
            $updateOp($recordOps, $actor, $record, 'Restored by operation');
            storageViewExpect(($publish($actor, 'publish', $record)['state']['is_published'] ?? null) === true, $who . ' cannot publish ' . $what);
            storageViewExpect(($publish($actor, 'unpublish', $record)['state']['is_published'] ?? null) === false, $who . ' cannot unpublish ' . $what);
            $child = $make($actor, 'back-' . ltrim((string) strrchr($actor, ':'), ':') . '-' . substr($record, -6), $record);
            storageViewExpect($tree->parentOf($schema, $child) === $record, $who . ' cannot make a page under ' . $what);
            $move($actor, $child, $sibling);
            storageViewExpect($tree->parentOf($schema, $child) === $sibling, $who . ' cannot move a page inside ' . $what . '\'s space');
            $gone = $workbench->archiveRecord(ARCHIVED_WRITES_SCOPE, $pages, $child, $page($child)->revision, $actor);
            $workbench->restoreRecord(ARCHIVED_WRITES_SCOPE, $pages, $child, $gone->revision, $actor);
            try {
                $localized->write($schema, $record, $page($record)->revision, 'en', ['title' => 'Restored'], ['title'], $actor);
            } catch (LocalizedValueRejected $refused) {
                // The pages' own rules of translation may refuse it; the archived space does not any more.
                storageViewExpect($refused->reasonCode !== SitePageSpaces::ARCHIVED, $who . ' cannot translate ' . $what);
            }
        }
    }
    // The administrator's own: the bin, the node's records, a page moved in and out, and the schedule that waited.
    $back = $workbench->restoreRecord(ARCHIVED_WRITES_SCOPE, $pages, $archiveBin, $page($archiveBin)->revision, ARCHIVED_WRITES_ADMIN);
    $binned = $workbench->archiveRecord(ARCHIVED_WRITES_SCOPE, $pages, $archiveBin, $back->revision, ARCHIVED_WRITES_ADMIN);
    $workbench->purgeRecords(ARCHIVED_WRITES_SCOPE, $pages, [$archiveBin => $binned->revision], ARCHIVED_WRITES_ADMIN);
    storageViewExpect($connection->table('larena_storage_records')->where('record_id', $archiveBin)->doesntExist(), 'the administrator cannot purge a page of the restored space');
    $workbench->createRecord(ARCHIVED_WRITES_SCOPE, 'workbench.news', ['slug' => 'made', 'title' => 'Made'], ARCHIVED_WRITES_ADMIN);
    $now = $workbench->readRecord(ARCHIVED_WRITES_SCOPE, 'workbench.news', $secret, ARCHIVED_WRITES_ADMIN);
    $workbench->updateRecord(ARCHIVED_WRITES_SCOPE, 'workbench.news', $secret, $now->revision, ['title' => 'Secret changed'] + $now->values, ARCHIVED_WRITES_ADMIN);
    storageViewExpect(($publish(ARCHIVED_WRITES_ADMIN, 'publish', $secret, $newsSchema)['state']['is_published'] ?? null) === true, 'the administrator cannot publish a record of the node of the restored space');
    $place(ARCHIVED_WRITES_ADMIN, $loose, $archiveNote);
    $move(ARCHIVED_WRITES_ADMIN, $loose, null);
    storageViewExpect($tree->parentOf($schema, $loose) === null, 'the administrator cannot move a page in and out of the restored space');
    $swept = $publication->sweep(ARCHIVED_WRITES_ADMIN, '2032-01-01T00:00:00Z');
    storageViewExpect($swept['published_count'] === 1 && $swept['refused'] === [], 'the schedule of the restored space was not swept: ' . json_encode($swept));

    // ===== The price. A write outside spaces and in a live space pays one read more than a write that asks nothing:
    // N writes cost at most N reads over the same N writes of a storage with no rule, and nothing grows with N. =====
    $access = new SitePackImportAccess(array_fill_keys(array_keys($people), []));
    $plain = new RecordOperationHandlers(new VersionedStorage($connection, PropertyTypeRegistry::builtIns(), $access, new NullStorageSecurityEventSink(), $access,
        'archived-space-writes-test-cursor-key-32-bytes', null, $runtime['views']), null, null, $connection);
    $guarded = new RecordOperationHandlers($runtime['storage'], null, null, $connection);
    /** @var ArrayObject<int, string> $queries */
    $queries = new ArrayObject();
    $connection->listen(static function (QueryExecuted $query) use ($queries): void {
        $queries->append($query->sql);
    });
    $cost = static function (RecordOperationHandlers $ops, array $records, int $times) use ($queries, $updateOp): array {
        $queries->exchangeArray([]);
        for ($i = 0; $i < $times; $i++) {
            foreach ($records as $record) {
                $updateOp($ops, ARCHIVED_WRITES_ADMIN, $record, 'Priced ' . $i);
            }
        }
        $reads = array_values(array_filter($queries->getArrayCopy(), static fn (string $sql): bool => str_starts_with(ltrim($sql), 'select')));

        return [count($reads), count(array_filter($reads, static fn (string $sql): bool => str_contains($sql, 'larena_core_scopes')))];
    };
    $targets = [$about, $liveNote, $nestedNote];
    foreach ([1, 12] as $times) {
        $writes = $times * count($targets);
        [$plainReads] = $cost($plain, $targets, $times);
        [$guardedReads, $scopeReads] = $cost($guarded, $targets, $times);
        storageViewExpect($guardedReads - $plainReads <= $writes && $scopeReads <= $writes,
            sprintf('%d writes outside archived spaces pay more than one read each: %d against %d, %d of the spaces', $writes, $guardedReads, $plainReads, $scopeReads));
    }
    // With an archived space somewhere on the site a write elsewhere also reads its own way up and the storage's nodes:
    // a constant per write, whatever the number of writes, pages and spaces.
    $elsewhere = $make(ARCHIVED_WRITES_ADMIN, 'elsewhere', null);
    $scopes->create($spaceRef($elsewhere), 'Elsewhere', 'actor:installer', $site);
    $scopes->archive($spaceRef($elsewhere), ARCHIVED_WRITES_ADMIN);
    foreach ([1, 12] as $times) {
        $writes = $times * count($targets);
        [$plainReads] = $cost($plain, $targets, $times);
        [$guardedReads] = $cost($guarded, $targets, $times);
        storageViewExpect($guardedReads - $plainReads <= 3 * $writes,
            sprintf('%d writes beside an archived space pay more than three reads each: %d against %d', $writes, $guardedReads, $plainReads));
    }
    archivedWriteRefused(static fn () => $updateOp($guarded, ARCHIVED_WRITES_ADMIN, $elsewhere, 'Taken'), 'the administrator changed the root of an archived space');

    // REST answers the refusal as a conflict with its reason, not as an internal error.
    $answered = (new ReflectionMethod(RecordApiHandlers::class, 'refusal'))->invoke(null, new StorageRejected(SitePageSpaces::ARCHIVED));
    storageViewExpect($answered instanceof ApiOperationException && $answered->httpStatus === 409 && $answered->errorCode === SitePageSpaces::ARCHIVED,
        'REST does not answer a write to an archived space as 409 ' . SitePageSpaces::ARCHIVED);
} finally {
    Container::setInstance($previousContainer);
    @unlink($path);
}

echo "ArchivedSpaceWritesTest passed.\n";
