<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Larena\Access\Contracts\AccessSubjectDirectory;
use Larena\Access\Persistence\PersistentAccessStore;
use Larena\Access\Runtime\AccessMutationAuditor;
use Larena\Access\Runtime\AccessOperationRegistry;
use Larena\Access\Runtime\EffectiveAccessReader;
use Larena\Access\Runtime\NodeGrantService;
use Larena\Access\Runtime\SpaceReadDecision;
use Larena\Access\Runtime\SpaceSetup;
use Larena\Access\Runtime\SystemRolePresetSynchronizer;
use Larena\Access\ValueObjects\AdminArea;
use Larena\Core\Enums\SpaceReading;
use Larena\Core\Plane\DatabaseMembershipResolver;
use Larena\Core\Plane\DatabasePlaneRegistry;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;
use Larena\Core\Starter\ScopeBaselineInstaller;
use Larena\Storage\Contracts\RelationDescriptor;
use Larena\Storage\Enums\RelationDeletePolicy;
use Larena\Storage\Enums\RelationKind;
use Larena\Storage\FirstRun\SitePagesStorage;
use Larena\Storage\FirstRun\StarterSite;
use Larena\Storage\Presets\StoragePresets;
use Larena\Storage\Runtime\DatabaseLocalizedValues;
use Larena\Storage\Runtime\DatabaseReadContracts;
use Larena\Storage\Runtime\DatabaseRecordRelations;
use Larena\Storage\Runtime\PublishedRecordsArePublic;
use Larena\Storage\Runtime\StarterStructureRoles;
use Larena\Storage\SitePage\SitePageAddresses;
use Larena\Storage\SitePage\SitePageSpaces;
use Larena\Storage\SitePage\SitePageTree;
use Larena\Storage\SitePage\SiteRecordAddresses;
use Larena\Storage\SitePage\SpacePublishedReadVisibility;
use Larena\Storage\SitePage\SpaceRecordArea;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-sitepack-import-fixture.php';

// The records of a dynamic node lie where the node lies (security remark 2026-12-08). A page of a closed space that
// gives out a storage (`records_storage`) answered 302/403/404 itself, while each record under its address was read by
// anyone: the published read asked the space of a site's pages only, and a record is of another storage. Here the real
// filter and the real decision of access on a database of its own: a node in a members' space with a published record,
// read by the anonymous visitor, a signed-in stranger and a member; the same with the space archived; spaces inside
// spaces; a node of the site itself, whose records stay open; and the price, which does not grow with the records.

const NODE_RECORDS_ADMIN = 'user:admin_identity:1';
const NODE_RECORDS_MEMBER = 'user:admin_identity:3';
const NODE_RECORDS_STRANGER = 'user:admin_identity:77';
const NODE_RECORDS_SCOPE = 'scope:main';
const NODE_RECORDS_SITE = 'site:main';

final class NodeRecordsSubjects implements AccessSubjectDirectory
{
    public function exists(string $subjectRef): bool
    {
        return true;
    }

    public function isActive(string $subjectRef): bool
    {
        return true;
    }
}

$path = (string) tempnam(sys_get_temp_dir(), 'larena-node-records-');
$previousContainer = Container::getInstance();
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
    // A space set up by access announces itself once committed.
    $container->instance('events', new Dispatcher($container));
    Container::setInstance($container);
    Facade::clearResolvedInstances();
    Schema::swap($connection->getSchemaBuilder());
    sitePackImportInstall($connection);
    $core = __DIR__ . '/../../vendor/larena/core/database/migrations/platform';
    $access = __DIR__ . '/../../vendor/larena/access/database/migrations';
    foreach ([
        $core . '/2026_09_24_000001_create_larena_core_scopes_table.php',
        $core . '/2026_09_24_000002_create_larena_core_planes_table.php',
        $core . '/2026_09_24_000003_create_larena_core_plane_nodes_table.php',
        $core . '/2026_09_24_000004_create_larena_core_memberships_table.php',
        $core . '/2026_10_12_000004_add_legacy_ref_to_larena_core_scopes_table.php',
        $core . '/2026_12_01_000001_add_space_reading_to_larena_core_scopes_table.php',
        $access . '/2026_07_10_000001_create_larena_access_role_tables.php',
        $access . '/2026_07_12_000001_add_custom_role_fields_to_larena_access_roles.php',
        $access . '/2026_07_13_000002_expand_larena_access_subject_roles_to_many.php',
        $access . '/platform/2026_09_25_000001_create_larena_access_node_grants_table.php',
        __DIR__ . '/../../database/migrations/2026_10_29_000001_add_larena_storage_workbench_structure_adoption.php',
    ] as $file) {
        (require $file)->up();
    }
    $scopes = new DatabaseScopeRegistry($connection);
    $read = new DatabaseReadContracts($connection, new DatabaseLocalizedValues($connection));
    $tree = new SitePageTree($connection, $read);
    $area = new SpaceRecordArea(static fn (string $actor): AdminArea => AdminArea::whole($actor), $tree, $scopes);
    $runtime = sitePackImportRuntime($connection, new SqliteStorageViewDdl($connection),
        [NODE_RECORDS_ADMIN => []], [NODE_RECORDS_ADMIN], NODE_RECORDS_SITE, area: $area);
    $workbench = $runtime['workbench'];
    $publication = $runtime['publication'];
    $roles = $runtime['roles'];
    $starterRoles = new StarterStructureRoles($roles);
    $planes = new DatabasePlaneRegistry($connection, $scopes);
    (new StarterSite($connection, $runtime['storage'], $roles, $starterRoles, new ScopeBaselineInstaller($connection, $scopes, $planes)))->apply(NODE_RECORDS_ADMIN, 'Main', 'en');
    $sitePages = new SitePagesStorage($connection, $workbench, static fn (string $actor): string => NODE_RECORDS_SCOPE);
    $sitePages->adopt(NODE_RECORDS_ADMIN, NODE_RECORDS_SCOPE);
    $presets = new StoragePresets($workbench, $roles, $starterRoles, $sitePages, static fn (string $scope): string => NODE_RECORDS_SITE);
    $pages = SitePagesStorage::STRUCTURE_ID;
    $relations = new DatabaseRecordRelations($connection);
    $parent = new RelationDescriptor(relationKey: StarterStructureRoles::SITE_TREE_RELATION, kind: RelationKind::TreeParent,
        deletePolicy: RelationDeletePolicy::Cascade, targetRoleCode: StarterStructureRoles::SITE_NODE);
    // A page of the site, under another one and giving out a storage when asked; published unless told otherwise.
    $page = static function (string $slug, ?string $under = null, ?string $storage = null, bool $publish = true) use ($workbench, $publication, $pages, $relations, $parent): string {
        $record = $workbench->createRecord(NODE_RECORDS_SCOPE, $pages, ['slug' => $slug, 'title' => $slug, 'target' => '/' . $slug]
            + ($storage === null ? [] : [SitePagesStorage::RECORDS_FIELD => $storage]), NODE_RECORDS_ADMIN);
        if ($under !== null) {
            $relations->define($parent, StarterSite::SCHEMA_ID, $record->recordId, $under, NODE_RECORDS_ADMIN);
        }
        if ($publish) {
            $publication->publish(StarterSite::SCHEMA_ID, $record->recordId, NODE_RECORDS_SITE, 'en', $record->revision, NODE_RECORDS_ADMIN);
        }

        return $record->recordId;
    };
    // A storage of records with addresses («Материалы») and its schema.
    $storage = static fn (string $id): string => $presets->create(NODE_RECORDS_SCOPE, $id, $id, StoragePresets::MATERIALS, NODE_RECORDS_ADMIN, 'en')->schema->schemaId;
    $record = static function (string $structure, string $schema, string $slug) use ($workbench, $publication): string {
        $made = $workbench->createRecord(NODE_RECORDS_SCOPE, $structure, ['slug' => $slug, 'title' => 'Title of ' . $slug], NODE_RECORDS_ADMIN);
        $publication->publish($schema, $made->recordId, NODE_RECORDS_SITE, 'en', $made->revision, NODE_RECORDS_ADMIN);

        return $made->recordId;
    };

    // The real decision of access, with access's own tables: a member is one by a node of the space's plane.
    $store = new PersistentAccessStore($connection);
    $operations = new AccessOperationRegistry();
    (new SystemRolePresetSynchronizer($operations, $store))->synchronizeForLifecycle();
    $memberships = new DatabaseMembershipResolver($connection, $planes);
    $grants = new NodeGrantService($connection, $planes, $memberships);
    $decision = new SpaceReadDecision(new EffectiveAccessReader($store, $operations, new NodeRecordsSubjects(),
        (new ReflectionClass(AccessMutationAuditor::class))->newInstanceWithoutConstructor(), $grants), $scopes);
    $spaceSetup = new SpaceSetup($connection, $scopes, $planes, $memberships, $grants);
    $visibility = new SpacePublishedReadVisibility(new PublishedRecordsArePublic(), $tree, $scopes, $decision);
    // What Root's site page asks for a record at an address (StoragePageRouteAdapter::resolveItem()): the published
    // record through the filter of the record's own storage. A new filter each time, as every request asks one.
    $reads = static fn (string $actor, string $schema, string $recordId): bool => $read->publishedRecord($schema, NODE_RECORDS_SITE, 'en', $recordId,
        $visibility->filterFor($actor, $schema, NODE_RECORDS_SITE)) !== null;
    $everyone = [SpaceReadDecision::ANONYMOUS => 'the anonymous reader', NODE_RECORDS_STRANGER => 'a signed-in stranger', NODE_RECORDS_MEMBER => 'a member'];
    $spaceRef = static fn (string $root): ScopeRef => ScopeRef::parse(SitePageSpaces::scopeRefOf($root));

    // «Staff room» with the node «News» under it, a node «Blog» of the site itself, and a storage no page gives out.
    $newsSchema = $storage('workbench.news');
    $blogSchema = $storage('workbench.blog');
    $looseSchema = $storage('workbench.loose');
    $room = $page('room');
    $news = $page('news', $room, 'workbench.news');
    $blog = $page('blog', null, 'workbench.blog');
    $secret = $record('workbench.news', $newsSchema, 'secret');
    $post = $record('workbench.blog', $blogSchema, 'post');
    $loose = $record('workbench.loose', $looseSchema, 'loose');
    $addresses = new SiteRecordAddresses($tree, new SitePageAddresses($tree, $read), $read);
    storageViewExpect($addresses->addressOf($newsSchema, NODE_RECORDS_SITE, 'en', $secret) === '/room/news/secret', 'the record of the node has no address under it: '
        . json_encode($addresses->addressOf($newsSchema, NODE_RECORDS_SITE, 'en', $secret)));

    // ===== No space yet: every record is read by everyone, and no filter is made. =====
    foreach ($everyone as $actor => $who) {
        storageViewExpect($reads((string) $actor, $newsSchema, $secret) && $reads((string) $actor, $blogSchema, $post), $who . ' does not read a record of a site without spaces');
    }
    storageViewExpect($visibility->filterFor(SpaceReadDecision::ANONYMOUS, $newsSchema, NODE_RECORDS_SITE) === null, 'a site without spaces filters its records');

    // ===== «Staff room» becomes a members' space: the records of its node close with the node. =====
    $spaceSetup->create(NODE_RECORDS_SITE, $room, 'Staff', NODE_RECORDS_ADMIN);
    $scopes->setSpaceReading($spaceRef($room), SpaceReading::Members);
    $spaceSetup->addMember(SitePageSpaces::scopeRefOf($room), NODE_RECORDS_MEMBER, 'reader', NODE_RECORDS_ADMIN);
    $pageFilter = static fn (string $actor): ?Closure => $visibility->filterFor($actor, StarterSite::ROLE_REF, NODE_RECORDS_SITE);
    foreach ([SpaceReadDecision::ANONYMOUS => 'the anonymous reader', NODE_RECORDS_STRANGER => 'a signed-in stranger'] as $actor => $who) {
        storageViewExpect($pageFilter((string) $actor)?->__invoke($news) === false, $who . ' reads the node of a closed space');
        storageViewExpect(!$reads((string) $actor, $newsSchema, $secret), $who . ' reads a record of a node in a closed space');
        // Asked by the role instead of the storage, as a read may be: the same answer.
        storageViewExpect($visibility->filterFor((string) $actor, SiteRecordAddresses::ROLE, NODE_RECORDS_SITE)?->__invoke($secret) === false,
            $who . ' reads a record of a node in a closed space when asked by the role');
        // What a list on a page, the menu of the storage's tree and the site map read: the storage's published records.
        $listed = $read->publishedProjection($newsSchema, NODE_RECORDS_SITE, 'en', visibilityFilter: $visibility->filterFor((string) $actor, $newsSchema, NODE_RECORDS_SITE));
        storageViewExpect($listed->records === [], $who . ' lists the records of a node in a closed space');
    }
    $pageOfMember = $pageFilter(NODE_RECORDS_MEMBER);
    storageViewExpect(($pageOfMember === null || $pageOfMember($news)) && $reads(NODE_RECORDS_MEMBER, $newsSchema, $secret), 'a member does not read the node of their space or its record');
    // The node of the site itself and a storage no page gives out are as they were, with no filter of their own.
    foreach ($everyone as $actor => $who) {
        storageViewExpect($reads((string) $actor, $blogSchema, $post), $who . ' lost a record of an open node');
        storageViewExpect($reads((string) $actor, $looseSchema, $loose), $who . ' lost a record of a storage no page gives out');
    }
    storageViewExpect($visibility->filterFor(SpaceReadDecision::ANONYMOUS, $blogSchema, NODE_RECORDS_SITE) === null
        && $visibility->filterFor(SpaceReadDecision::ANONYMOUS, $looseSchema, NODE_RECORDS_SITE) === null, 'a storage outside every space got a filter');

    // The price: the node's spaces are found once for a filter, so reading many records asks no more than reading one.
    $manyIds = [$secret];
    foreach (range(1, 12) as $number) {
        $manyIds[] = $record('workbench.news', $newsSchema, 'more-' . $number);
    }
    $queriesFor = static function (array $recordIds) use ($connection, $visibility, $newsSchema): int {
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $filter = $visibility->filterFor(NODE_RECORDS_STRANGER, $newsSchema, NODE_RECORDS_SITE);
        foreach ($recordIds as $recordId) {
            storageViewExpect($filter !== null && !$filter($recordId), 'a stranger reads a record of the closed node');
        }
        $connection->disableQueryLog();

        return count($connection->getQueryLog());
    };
    $one = $queriesFor([$secret]);
    $many = $queriesFor($manyIds);
    // Not an exact match: core's scope registry keeps a scope's row for a second (DatabaseScopeRegistry::row()), so the
    // read of the space itself is in one count or the other by the clock. A read for every record would add twelve.
    storageViewExpect($many <= $one + 2, 'the filter asks the database for every record: ' . $one . ' for one, ' . $many . ' for ' . count($manyIds));
    storageViewExpect($one <= 16, 'the filter of a node\'s records costs ' . $one . ' reads');

    // A node not put out yet says where its records belong as well: they are not listed while it is closed.
    $draftsSchema = $storage('workbench.drafts');
    $page('drafts', $room, 'workbench.drafts', false);
    $draft = $record('workbench.drafts', $draftsSchema, 'draft');
    storageViewExpect(!$reads(SpaceReadDecision::ANONYMOUS, $draftsSchema, $draft) && $reads(NODE_RECORDS_MEMBER, $draftsSchema, $draft),
        'the records of a node not put out yet do not follow its space');

    // ===== The space archived: its node's records are read by nobody, the member included. =====
    $scopes->archive($spaceRef($room), NODE_RECORDS_ADMIN);
    foreach ($everyone as $actor => $who) {
        storageViewExpect(!$reads((string) $actor, $newsSchema, $secret), $who . ' reads a record of a node in an archived space');
        storageViewExpect($reads((string) $actor, $blogSchema, $post), $who . ' lost a record of an open node after the archive');
    }

    // ===== A node that no longer gives the storage out lets its records go. =====
    $current = $workbench->readRecord(NODE_RECORDS_SCOPE, $pages, $news, NODE_RECORDS_ADMIN);
    $values = array_filter($current->values, static fn (string|int $key): bool => !str_starts_with((string) $key, 'larena_'), ARRAY_FILTER_USE_KEY);
    unset($values[SitePagesStorage::RECORDS_FIELD]);
    $updated = $workbench->updateRecord(NODE_RECORDS_SCOPE, $pages, $news, $current->revision, $values, NODE_RECORDS_ADMIN);
    // Until the page is put out again it still gives the storage out, by the revision it has on the site.
    storageViewExpect(!$reads(SpaceReadDecision::ANONYMOUS, $newsSchema, $secret), 'a node changed but not put out let its records go');
    $publication->publish(StarterSite::SCHEMA_ID, $news, NODE_RECORDS_SITE, 'en', $updated->revision, NODE_RECORDS_ADMIN);
    storageViewExpect($reads(SpaceReadDecision::ANONYMOUS, $newsSchema, $secret), 'the records of a storage no page gives out any more stay closed');

    // ===== Spaces inside spaces: a node's records are read only when every space on the node's way up is read. =====
    // A public space inside a members' one: the inner one opens nothing the outer one closes.
    $outer = $page('outer');
    $inner = $page('inner', $outer);
    $innerSchema = $storage('workbench.inner');
    $page('inner-news', $inner, 'workbench.inner');
    $innerRecord = $record('workbench.inner', $innerSchema, 'inner-record');
    $spaceSetup->create(NODE_RECORDS_SITE, $outer, 'Outer', NODE_RECORDS_ADMIN);
    $scopes->setSpaceReading($spaceRef($outer), SpaceReading::Members);
    $spaceSetup->addMember(SitePageSpaces::scopeRefOf($outer), NODE_RECORDS_MEMBER, 'reader', NODE_RECORDS_ADMIN);
    $scopes->create($spaceRef($inner), 'Inner', 'actor:installer', ScopeRef::parse(NODE_RECORDS_SITE));
    $scopes->setSpaceReading($spaceRef($inner), SpaceReading::Public);
    storageViewExpect(!$reads(SpaceReadDecision::ANONYMOUS, $innerSchema, $innerRecord) && !$reads(NODE_RECORDS_STRANGER, $innerSchema, $innerRecord),
        'a public space inside a closed one opened the records of its node');
    storageViewExpect($reads(NODE_RECORDS_MEMBER, $innerSchema, $innerRecord), 'a member of the outer space does not read the records of a node in a public space inside it');
    // The outer one archived: nobody, though the node's own space is public and live.
    $scopes->archive($spaceRef($outer), NODE_RECORDS_ADMIN);
    foreach ($everyone as $actor => $who) {
        storageViewExpect(!$reads((string) $actor, $innerSchema, $innerRecord), $who . ' reads a record of a node in a public space under an archived one');
    }

    // A members' space inside a public one: the node of the inner one is closed, a node of the outer one beside it is not.
    $hall = $page('hall');
    $vault = $page('vault', $hall);
    $vaultSchema = $storage('workbench.vault');
    $hallSchema = $storage('workbench.hall');
    $page('vault-news', $vault, 'workbench.vault');
    $page('hall-news', $hall, 'workbench.hall');
    $vaultRecord = $record('workbench.vault', $vaultSchema, 'vault-record');
    $hallRecord = $record('workbench.hall', $hallSchema, 'hall-record');
    $scopes->create($spaceRef($hall), 'Hall', 'actor:installer', ScopeRef::parse(NODE_RECORDS_SITE));
    $scopes->setSpaceReading($spaceRef($hall), SpaceReading::Public);
    $spaceSetup->create(NODE_RECORDS_SITE, $vault, 'Vault', NODE_RECORDS_ADMIN);
    $scopes->setSpaceReading($spaceRef($vault), SpaceReading::Members);
    $spaceSetup->addMember(SitePageSpaces::scopeRefOf($vault), NODE_RECORDS_MEMBER, 'reader', NODE_RECORDS_ADMIN);
    storageViewExpect(!$reads(SpaceReadDecision::ANONYMOUS, $vaultSchema, $vaultRecord) && !$reads(NODE_RECORDS_STRANGER, $vaultSchema, $vaultRecord),
        'a closed space inside a public one left the records of its node open');
    storageViewExpect($reads(NODE_RECORDS_MEMBER, $vaultSchema, $vaultRecord), 'a member of the inner space does not read the records of its node');
    foreach ($everyone as $actor => $who) {
        storageViewExpect($reads((string) $actor, $hallSchema, $hallRecord), $who . ' lost a record of a node in a public space');
    }
} finally {
    Container::setInstance($previousContainer);
    @unlink($path);
}

echo "SpaceNodeRecordsStayClosedTest passed.\n";
