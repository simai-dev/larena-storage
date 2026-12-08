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
use Larena\Storage\SitePage\SitePageAddressCache;
use Larena\Storage\SitePage\SitePageAddresses;
use Larena\Storage\SitePage\SitePageMenu;
use Larena\Storage\SitePage\SitePagePath;
use Larena\Storage\SitePage\SitePageSpaces;
use Larena\Storage\SitePage\SitePageTree;
use Larena\Storage\SitePage\SpacePublishedReadVisibility;
use Larena\Storage\SitePage\SpaceRecordArea;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-sitepack-import-fixture.php';

// The menu of a site and a closed space (security check 2026-12-08). SitePageMenu::pages() is the site's menu for no
// reader in particular: it is kept in the cache under the addresses' generation and shared by every visitor, so it names
// the pages of a closed space too, with their titles. Who draws a menu for a reader passes it through Storage's
// PublishedReadVisibility, the check the page itself makes (Root's StorageSiteMenu and SitePageDocumentation), and then
// a page the reader may not open is no item of their menu: not for the anonymous visitor, not for a signed-in stranger,
// and for nobody once the space is archived. Asked of the real menu and the real filter on a database of its own.

const CLOSED_MENU_ADMIN = 'user:admin_identity:1';
const CLOSED_MENU_STRANGER = 'user:admin_identity:77';
const CLOSED_MENU_SCOPE = 'scope:main';
const CLOSED_MENU_SITE = 'site:main';

final class ClosedMenuSubjects implements AccessSubjectDirectory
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

$path = (string) tempnam(sys_get_temp_dir(), 'larena-closed-menu-');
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
    $read = new DatabaseReadContracts($connection, new DatabaseLocalizedValues($connection));
    $tree = new SitePageTree($connection, $read);
    $area = new SpaceRecordArea(static fn (string $actor): AdminArea => AdminArea::whole($actor), $tree, $scopes);
    $runtime = sitePackImportRuntime($connection, new SqliteStorageViewDdl($connection),
        [CLOSED_MENU_ADMIN => []], [CLOSED_MENU_ADMIN], CLOSED_MENU_SITE, area: $area);
    $workbench = $runtime['workbench'];
    $publication = $runtime['publication'];
    $roles = $runtime['roles'];
    (new StarterSite($connection, $runtime['storage'], $roles, new StarterStructureRoles($roles),
        new ScopeBaselineInstaller($connection, $scopes, new DatabasePlaneRegistry($connection, $scopes))))->apply(CLOSED_MENU_ADMIN, 'Main', 'en');
    (new SitePagesStorage($connection, $workbench, static fn (string $actor): string => CLOSED_MENU_SCOPE))->adopt(CLOSED_MENU_ADMIN, CLOSED_MENU_SCOPE);
    $pages = SitePagesStorage::STRUCTURE_ID;
    $relations = new DatabaseRecordRelations($connection);
    $parent = new RelationDescriptor(relationKey: StarterStructureRoles::SITE_TREE_RELATION, kind: RelationKind::TreeParent,
        deletePolicy: RelationDeletePolicy::Cascade, targetRoleCode: StarterStructureRoles::SITE_NODE);
    // A published page that shows in menus (`visible_in_menu`), under another one when asked.
    $page = static function (string $slug, string $title, int $order, ?string $under = null) use ($workbench, $publication, $pages, $relations, $parent): string {
        $record = $workbench->createRecord(CLOSED_MENU_SCOPE, $pages, ['slug' => $slug, 'title' => $title, 'order_index' => $order,
            'target' => '/' . $slug, SitePagesStorage::MENU_FIELD => true], CLOSED_MENU_ADMIN);
        if ($under !== null) {
            $relations->define($parent, StarterSite::SCHEMA_ID, $record->recordId, $under, CLOSED_MENU_ADMIN);
        }
        $publication->publish(StarterSite::SCHEMA_ID, $record->recordId, CLOSED_MENU_SITE, 'en', $record->revision, CLOSED_MENU_ADMIN);

        return $record->recordId;
    };

    // The real decision of access; no access tables here, so a signed-in person is a member of nothing (a stranger).
    // A member's menu is asked in Root (ArchivedSpaceSiteTest), where access is whole.
    $decision = new SpaceReadDecision(new EffectiveAccessReader(
        new PersistentAccessStore($connection),
        new AccessOperationRegistry(),
        new ClosedMenuSubjects(),
        (new ReflectionClass(AccessMutationAuditor::class))->newInstanceWithoutConstructor(),
    ), $scopes);
    $visibility = new SpacePublishedReadVisibility(new PublishedRecordsArePublic(), $tree, $scopes, $decision);
    $addresses = new SitePageAddresses($tree, $read);
    // A new menu each time, as every request has one (the provider binds it scoped), with no cache between them.
    $menu = static fn (): SitePageMenu => new SitePageMenu(new SitePageAddressCache($tree, $addresses), $tree, $read, $addresses);
    $titles = static fn (array $items): array => array_values(array_map(static fn (array $item): string => $item['title'], $items));
    $shared = static fn (): array => $titles($menu()->pages(CLOSED_MENU_SITE, 'en'));
    // The menu as it is drawn for a reader: the shared pages the page's own filter lets through, a new filter each time.
    $drawn = static function (string $actor) use ($menu, $visibility, $titles): array {
        $filter = $visibility->filterFor($actor, SitePagePath::ROLE, CLOSED_MENU_SITE);

        return $titles(array_filter($menu()->pages(CLOSED_MENU_SITE, 'en'), static fn (array $item): bool => $filter === null || $filter($item['record'])));
    };
    $site = ScopeRef::parse(CLOSED_MENU_SITE);
    $spaceRef = static fn (string $root): ScopeRef => ScopeRef::parse(SitePageSpaces::scopeRefOf($root));

    $about = $page('menu-about', 'About us', 1);
    $root = $page('menu-staff', 'Staff room', 2);
    $note = $page('menu-salaries', 'Salaries 2026', 1, $root);

    // ===== No space yet: every page is in everyone's menu. =====
    foreach ([SpaceReadDecision::ANONYMOUS, CLOSED_MENU_STRANGER] as $actor) {
        storageViewExpect(array_intersect(['About us', 'Staff room', 'Salaries 2026'], $drawn($actor)) === ['About us', 'Staff room', 'Salaries 2026'],
            'a site without spaces lost a page of its menu for ' . $actor);
    }

    // ===== «Staff room» becomes a closed space. =====
    $scopes->create($spaceRef($root), 'Staff', 'actor:installer', $site);
    $scopes->setSpaceReading($spaceRef($root), SpaceReading::Members);
    // The shared menu, for no reader, still names the closed pages: who reads it must ask the page's filter.
    storageViewExpect(in_array('Staff room', $shared(), true) && in_array('Salaries 2026', $shared(), true), 'the shared menu no longer names the pages of a closed space');
    foreach ([SpaceReadDecision::ANONYMOUS => 'the anonymous reader', CLOSED_MENU_STRANGER => 'a signed-in stranger'] as $actor => $who) {
        $seen = $drawn((string) $actor);
        storageViewExpect(!in_array('Staff room', $seen, true), $who . ' sees the root of a closed space in the menu');
        storageViewExpect(!in_array('Salaries 2026', $seen, true), $who . ' sees a page of a closed space in the menu');
        storageViewExpect(in_array('About us', $seen, true), $who . ' lost a page of the site itself from the menu');
    }
    // The answer is the page's own: what the filter refuses is what the menu leaves out.
    $filter = $visibility->filterFor(SpaceReadDecision::ANONYMOUS, SitePagePath::ROLE, CLOSED_MENU_SITE);
    storageViewExpect($filter !== null && !$filter($note) && !$filter($root) && $filter($about), 'the page filter and the menu disagree');

    // ===== A signed_in space: the signed-in reader has its pages in the menu, the visitor does not. =====
    $scopes->setSpaceReading($spaceRef($root), SpaceReading::SignedIn);
    storageViewExpect(in_array('Salaries 2026', $drawn(CLOSED_MENU_STRANGER), true), 'a signed-in reader lost a page of a signed_in space from the menu');
    storageViewExpect(!in_array('Salaries 2026', $drawn(SpaceReadDecision::ANONYMOUS), true), 'the anonymous reader sees a page of a signed_in space in the menu');

    storageViewExpect(in_array('Salaries 2026', $shared(), true), 'the shared menu lost a page of a signed_in space');

    // ===== Archived: in nobody's menu, though the space was read by everyone signed in. =====
    $scopes->archive($spaceRef($root), CLOSED_MENU_ADMIN);
    foreach ([SpaceReadDecision::ANONYMOUS => 'the anonymous reader', CLOSED_MENU_STRANGER => 'a signed-in stranger'] as $actor => $who) {
        $seen = $drawn((string) $actor);
        storageViewExpect(!in_array('Staff room', $seen, true) && !in_array('Salaries 2026', $seen, true), $who . ' sees a page of an archived space in the menu');
        storageViewExpect(in_array('About us', $seen, true), $who . ' lost a page of the site itself after the archive');
    }
    // The shared menu is as it was: archiving a space publishes nothing, so nothing rebuilds it.
    storageViewExpect(in_array('Staff room', $shared(), true) && in_array('Salaries 2026', $shared(), true), 'the shared menu changed with the archive');
} finally {
    @unlink($path);
}

echo "ClosedSpaceMenuTest passed.\n";
