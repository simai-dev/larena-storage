<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Larena\Access\Contracts\AccessSubjectDirectory;
use Larena\Access\Persistence\PersistentAccessStore;
use Larena\Access\Runtime\AccessMutationAuditor;
use Larena\Access\Runtime\AccessOperationRegistry;
use Larena\Access\Runtime\EffectiveAccessReader;
use Larena\Access\Runtime\SpaceReadDecision;
use Larena\Access\ValueObjects\AdminArea;
use Larena\Core\Enums\SpaceReading;
use Larena\Core\Plane\DatabasePlaneRegistry;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;
use Larena\Core\Starter\ScopeBaselineInstaller;
use Larena\Storage\Contracts\RelationDescriptor;
use Larena\Storage\Enums\RelationDeletePolicy;
use Larena\Storage\Enums\RelationKind;
use Larena\Storage\FirstRun\SitePagesStorage;
use Larena\Storage\FirstRun\StarterSite;
use Larena\Storage\Runtime\DatabaseLocalizedValues;
use Larena\Storage\Runtime\DatabaseReadContracts;
use Larena\Storage\Runtime\DatabaseRecordRelations;
use Larena\Storage\Runtime\PublishedRecordsArePublic;
use Larena\Storage\Runtime\StarterStructureRoles;
use Larena\Storage\SitePage\SitePagePath;
use Larena\Storage\SitePage\SitePageSpaces;
use Larena\Storage\SitePage\SitePageTree;
use Larena\Storage\SitePage\SpacePublishedReadVisibility;
use Larena\Storage\SitePage\SpaceRecordArea;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-sitepack-import-fixture.php';

// Archiving a space hides its pages, it does not open them (security remark 2026-12-08): an archived space stays a
// boundary of the published read. Before, an archived space scope made no space root, so its pages were read as plain
// pages of the site by everyone — on the page, in lists and menus, in the site map and in a search, which all ask
// Storage's PublishedReadVisibility. Here: one closed space, then a closed space inside a public one (the outer one
// archived, then the inner one), each asked of the real filter on a database of its own.

const ARCHIVED_SPACE_ADMIN = 'user:admin_identity:1';
const ARCHIVED_SPACE_STRANGER = 'user:admin_identity:77';
const ARCHIVED_SPACE_SCOPE = 'scope:main';
const ARCHIVED_SPACE_SITE = 'site:main';

final class ArchivedSpaceSubjects implements AccessSubjectDirectory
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

$path = (string) tempnam(sys_get_temp_dir(), 'larena-archived-space-');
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
    $area = new SpaceRecordArea(static fn (string $actor): AdminArea => AdminArea::whole($actor), $tree, $scopes);
    $runtime = sitePackImportRuntime($connection, new SqliteStorageViewDdl($connection),
        [ARCHIVED_SPACE_ADMIN => []], [ARCHIVED_SPACE_ADMIN], ARCHIVED_SPACE_SITE, area: $area);
    $workbench = $runtime['workbench'];
    $roles = $runtime['roles'];
    (new StarterSite($connection, $runtime['storage'], $roles, new StarterStructureRoles($roles),
        new ScopeBaselineInstaller($connection, $scopes, new DatabasePlaneRegistry($connection, $scopes))))->apply(ARCHIVED_SPACE_ADMIN, 'Main', 'en');
    (new SitePagesStorage($connection, $workbench, static fn (string $actor): string => ARCHIVED_SPACE_SCOPE))->adopt(ARCHIVED_SPACE_ADMIN, ARCHIVED_SPACE_SCOPE);
    $pages = SitePagesStorage::STRUCTURE_ID;
    $relations = new DatabaseRecordRelations($connection);
    $parent = new RelationDescriptor(relationKey: StarterStructureRoles::SITE_TREE_RELATION, kind: RelationKind::TreeParent,
        deletePolicy: RelationDeletePolicy::Cascade, targetRoleCode: StarterStructureRoles::SITE_NODE);
    $page = static function (string $slug, int $order, ?string $under = null) use ($workbench, $pages, $relations, $parent): string {
        $recordId = $workbench->createRecord(ARCHIVED_SPACE_SCOPE, $pages, ['slug' => $slug, 'title' => $slug, 'order_index' => $order, 'target' => '/' . $slug], ARCHIVED_SPACE_ADMIN)->recordId;
        if ($under !== null) {
            $relations->define($parent, StarterSite::SCHEMA_ID, $recordId, $under, ARCHIVED_SPACE_ADMIN);
        }

        return $recordId;
    };

    // The real decision of access; no access tables here, so a signed-in person is a member of nothing (a stranger).
    $decision = new SpaceReadDecision(new EffectiveAccessReader(
        new PersistentAccessStore($connection),
        new AccessOperationRegistry(),
        new ArchivedSpaceSubjects(),
        (new ReflectionClass(AccessMutationAuditor::class))->newInstanceWithoutConstructor(),
    ), $scopes);
    $visibility = new SpacePublishedReadVisibility(new PublishedRecordsArePublic(), $tree, $scopes, $decision);
    $reads = static function (string $actor, string $recordId) use ($visibility): bool {
        // A new filter each time, as every request asks one.
        $filter = $visibility->filterFor($actor, SitePagePath::ROLE, ARCHIVED_SPACE_SITE);

        return $filter === null || $filter($recordId);
    };
    $closedToAll = static function (string $recordId, string $what) use ($reads): void {
        foreach ([SpaceReadDecision::ANONYMOUS => 'the anonymous reader', ARCHIVED_SPACE_STRANGER => 'a signed-in stranger'] as $actor => $who) {
            storageViewExpect(!$reads($actor, $recordId), $who . ' reads ' . $what);
        }
    };
    $site = ScopeRef::parse(ARCHIVED_SPACE_SITE);
    $spaceRef = static fn (string $root): ScopeRef => ScopeRef::parse(SitePageSpaces::scopeRefOf($root));

    // ===== One closed space, the only space of the site. =====
    $rootA = $page('sec-a', 1);
    $noteA = $page('sec-a-note', 1, $rootA);
    $sitePage = $page('sec-about', 2);
    $scopes->create($spaceRef($rootA), 'Closed A', 'actor:installer', $site);
    $scopes->setSpaceReading($spaceRef($rootA), SpaceReading::Members);
    $closedToAll($noteA, 'a page of a closed space');
    $closedToAll($rootA, 'the root of a closed space');
    storageViewExpect($reads(SpaceReadDecision::ANONYMOUS, $sitePage), 'a page of the site itself is closed');

    $scopes->archive($spaceRef($rootA), ARCHIVED_SPACE_ADMIN);
    $spaces = new SitePageSpaces($tree, $scopes);
    storageViewExpect($spaces->isSpaceRoot($rootA) === false, 'an archived space is still a live space for the admin');
    storageViewExpect($spaces->readPathOf(StarterSite::SCHEMA_ID, $noteA) === [SitePageSpaces::scopeRefOf($rootA)], 'an archived space left the boundary of the published read');
    $closedToAll($noteA, 'a page of an archived space, the only space of the site');
    $closedToAll($rootA, 'the root of an archived space');
    storageViewExpect($reads(SpaceReadDecision::ANONYMOUS, $sitePage), 'archiving a space closed the site\'s own page');

    // ===== A closed space inside a public one. =====
    $rootP = $page('sec-p', 3);
    $pageP = $page('sec-p-page', 1, $rootP);
    $rootC = $page('sec-c', 2, $rootP);
    $noteC = $page('sec-c-note', 1, $rootC);
    $rootS = $page('sec-s', 4);
    $noteS = $page('sec-s-note', 1, $rootS);
    $scopes->create($spaceRef($rootP), 'Public P', 'actor:installer', $site);
    $scopes->setSpaceReading($spaceRef($rootP), SpaceReading::Public);
    $scopes->create($spaceRef($rootC), 'Closed C', 'actor:installer', $site);
    $scopes->setSpaceReading($spaceRef($rootC), SpaceReading::Members);
    $scopes->create($spaceRef($rootS), 'Staff S', 'actor:installer', $site);
    $scopes->setSpaceReading($spaceRef($rootS), SpaceReading::SignedIn);
    storageViewExpect($reads(SpaceReadDecision::ANONYMOUS, $pageP), 'a page of a public space is closed');
    storageViewExpect($reads(ARCHIVED_SPACE_STRANGER, $noteS) && !$reads(SpaceReadDecision::ANONYMOUS, $noteS), 'a signed_in space is not read by the signed-in only');
    $closedToAll($noteC, 'a page of a closed space inside a public one');
    // The page of the space archived first stays closed while other spaces live.
    $closedToAll($noteA, 'a page of an archived space beside live ones');

    // The inner space archived: its pages do not fall to the public outer one.
    $scopes->archive($spaceRef($rootC), ARCHIVED_SPACE_ADMIN);
    $closedToAll($noteC, 'a page of an archived space inside a public one');
    $closedToAll($rootC, 'the root of an archived space inside a public one');
    storageViewExpect($reads(SpaceReadDecision::ANONYMOUS, $pageP), 'archiving the inner space closed the outer one');
    storageViewExpect((new SitePageSpaces($tree, $scopes))->readPathOf(StarterSite::SCHEMA_ID, $noteC) === [SitePageSpaces::scopeRefOf($rootC), SitePageSpaces::scopeRefOf($rootP)],
        'the read path of a page lost a space');
    storageViewExpect((new SitePageSpaces($tree, $scopes))->pathOf(StarterSite::SCHEMA_ID, $noteC) === [SitePageSpaces::scopeRefOf($rootP)],
        'the live path of a page holds an archived space');

    // The outer space archived: everything under it is hidden, the inner space's pages too, whoever reads.
    $scopes->archive($spaceRef($rootP), ARCHIVED_SPACE_ADMIN);
    $closedToAll($pageP, 'a page of an archived public space');
    $closedToAll($rootP, 'the root of an archived public space');
    $closedToAll($noteC, 'a page under an archived outer space');

    // A space everyone signed in read is read by nobody once archived.
    $scopes->archive($spaceRef($rootS), ARCHIVED_SPACE_ADMIN);
    $closedToAll($noteS, 'a page of an archived signed_in space');
    storageViewExpect($scopes->list(Larena\Core\Enums\ScopeKind::Space) === [], 'a live space is left');
    $closedToAll($noteA, 'a page of an archived space when every space is archived');
    storageViewExpect($reads(SpaceReadDecision::ANONYMOUS, $sitePage) && $reads(ARCHIVED_SPACE_STRANGER, $sitePage), 'the site\'s own page is closed');
} finally {
    @unlink($path);
}

echo "ArchivedSpaceStaysClosedTest passed.\n";
