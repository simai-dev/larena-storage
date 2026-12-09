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
use Larena\Core\Contracts\ScopeRecord;
use Larena\Core\Enums\ScopeKind;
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

// A tree or a menu asks the published read's filter about every page it draws (Root's StorageSiteMenu and
// SitePageDocumentation, stands 2026-12-09: a signed-in reader's page of a closed documentation went from 0.25 s to
// 0.4 s between 1.7.61 and 1.7.64, when the menu began to ask). Each page cost a read of its tree edge and a read of
// the scope of every page above it. The filter now knows the spaces from the list it reads anyway and reads the tree
// once for all the pages under a space, so what it costs does not grow with the pages asked. Nothing about who reads
// what changes: every page's way up and every answer is compared with the read that asks page by page.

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

$path = (string) tempnam(sys_get_temp_dir(), 'larena-space-read-path-');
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

    // The site: pages of its own, a public space with a members' space and an archived space inside it, a members'
    // space at the top with a signed_in space inside, and pages three levels under each.
    $all = [];
    $branch = static function (string $prefix, ?string $under, int $levels) use (&$branch, &$all, $page): void {
        for ($n = 0; $n < 2; $n++) {
            $all[] = $id = $page($prefix . $n, strtoupper($prefix) . $n, $n, $under);
            if ($levels > 1) {
                $branch($prefix . $n . 'x', $id, $levels - 1);
            }
        }
    };
    $all[] = $own = $page('own', 'Own', 1);
    $branch('o', $own, 2);
    $all[] = $docs = $page('docs', 'Docs', 2);
    $branch('d', $docs, 2);
    $all[] = $closed = $page('closed', 'Closed', 3, $docs);
    $branch('c', $closed, 3);
    $all[] = $old = $page('old', 'Old', 4, $docs);
    $branch('a', $old, 2);
    $all[] = $staff = $page('staff', 'Staff', 3);
    $branch('s', $staff, 2);
    $all[] = $club = $page('club', 'Club', 5, $staff);
    $branch('k', $club, 2);
    // A space lies in another by the tree of the pages; its scope is the site's child either way.
    foreach ([[$docs, SpaceReading::Public], [$closed, SpaceReading::Members], [$old, SpaceReading::SignedIn],
        [$staff, SpaceReading::Members], [$club, SpaceReading::SignedIn]] as [$root, $reading]) {
        $scopes->create($spaceRef($root), 'Space', 'actor:installer', $site);
        $scopes->setSpaceReading($spaceRef($root), $reading);
    }
    $scopes->archive($spaceRef($old), CLOSED_MENU_ADMIN);
    $schema = StarterSite::SCHEMA_ID;
    $listed = $scopes->list(ScopeKind::Space, true);
    storageViewExpect(count($listed) === 5, 'the spaces are not all listed, the archived one too');

    // ===== 1. The same way up for every page, whatever is asked first, and the same roots. =====
    $plain = static fn (): SitePageSpaces => new SitePageSpaces($tree, $scopes);
    $knowing = static fn (): SitePageSpaces => (new SitePageSpaces($tree, $scopes))->knowing($listed);
    $expected = [];
    foreach ($all as $id) {
        $expected[$id] = $plain()->readPathOf($schema, $id);
    }
    storageViewExpect(count(array_filter($expected)) > 20 && count(array_filter($expected, static fn (array $way): bool => $way === [])) > 5, 'the fixture has no pages inside and outside spaces');
    storageViewExpect(count($expected[$all[array_search($closed, $all, true) + 1]]) === 2, 'a page of the inner space is not in two spaces');
    foreach ([$all, array_reverse($all), [$closed, ...$all], [$own, $own, ...$all]] as $order) {
        $spaces = $knowing();
        foreach ($order as $id) {
            storageViewExpect($spaces->readPathOf($schema, $id) === $expected[$id], 'the way up of a page changed when the spaces are known: ' . $id);
            storageViewExpect($spaces->isReadBoundary($id) === $plain()->isReadBoundary($id) && $spaces->isSpaceRoot($id) === $plain()->isSpaceRoot($id), 'a root changed: ' . $id);
        }
    }
    // One page asked alone, as a page's own read asks: each of them, by a memory of its own.
    foreach ($all as $id) {
        storageViewExpect($knowing()->readPathOf($schema, $id) === $expected[$id], 'a page asked alone has another way up: ' . $id);
    }
    storageViewExpect($knowing()->readPathOf($schema, 'no-such-page') === [] && $plain()->readPathOf($schema, 'no-such-page') === [], 'a page that is not there has a space');
    storageViewExpect($knowing()->knownSpace(SitePageSpaces::scopeRefOf($old)) instanceof ScopeRecord && $knowing()->knownSpace(SitePageSpaces::scopeRefOf($own)) === null
        && $knowing()->knownSpace('site:main') === null, 'the space of a ref is not the listed one');

    // ===== 2. The same answer of the filter for every page and reader, as the read page by page gives. =====
    $byPage = static function (string $actor) use ($plain, $scopes, $decision, $schema): Closure {
        $spaces = $plain();

        return SpacePublishedReadVisibility::narrow(null, static fn (string $id): array => $spaces->readPathOf($schema, $id),
            static fn (string $space): ?ScopeRecord => $scopes->read(ScopeRef::parse($space)), $decision, $actor);
    };
    foreach ([SpaceReadDecision::ANONYMOUS, CLOSED_MENU_STRANGER, CLOSED_MENU_ADMIN] as $actor) {
        $filter = $visibility->filterFor($actor, SitePagePath::ROLE, CLOSED_MENU_SITE);
        $reference = $byPage($actor);
        storageViewExpect($filter !== null, 'a site with spaces has no filter');
        $shown = 0;
        foreach ($all as $id) {
            storageViewExpect($filter($id) === $reference($id), 'the filter answers another way for ' . $actor . ': ' . $id);
            $shown += $filter($id) ? 1 : 0;
        }
        storageViewExpect($shown > 0 && $shown < count($all), 'the filter shows ' . $actor . ' everything or nothing');
    }
    $guest = $visibility->filterFor(SpaceReadDecision::ANONYMOUS, SitePagePath::ROLE, CLOSED_MENU_SITE);
    storageViewExpect($guest($docs) && !$guest($closed) && !$guest($old) && !$guest($staff) && !$guest($club) && $guest($own), 'the guest reads a closed or an archived space');
    $stranger = $visibility->filterFor(CLOSED_MENU_STRANGER, SitePagePath::ROLE, CLOSED_MENU_SITE);
    storageViewExpect(!$stranger($closed) && !$stranger($old) && !$stranger($staff) && !$stranger($club), 'a stranger reads a members\' space, what is inside one, or an archived one');

    // ===== 3. What a filter costs does not grow with the pages it is asked. =====
    $queries = static function (string $actor, array $ids) use ($visibility, $connection): int {
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $filter = $visibility->filterFor($actor, SitePagePath::ROLE, CLOSED_MENU_SITE);
        foreach ($ids as $id) {
            $filter($id);
        }
        $count = count($connection->getQueryLog());
        $connection->disableQueryLog();

        return $count;
    };
    $three = $queries(SpaceReadDecision::ANONYMOUS, array_slice($all, 0, 3));
    storageViewExpect($queries(SpaceReadDecision::ANONYMOUS, $all) === $three, 'a filter asked ' . count($all) . ' pages costs more than one asked three: ' . $queries(SpaceReadDecision::ANONYMOUS, $all) . ' and ' . $three);
    storageViewExpect($queries(SpaceReadDecision::ANONYMOUS, array_reverse($all)) === $three, 'the order of the pages changes what a filter costs');
    // One page, as a page's own read: its own edge, not the edges under every space.
    storageViewExpect($queries(SpaceReadDecision::ANONYMOUS, [$closed]) === $three - 1, 'one page does not cost one read of the tree');
    // A signed-in reader: access is asked about a members' space on top of that, once a filter, whatever the pages.
    $strangers = $queries(CLOSED_MENU_STRANGER, $all);
    storageViewExpect($strangers === $queries(CLOSED_MENU_STRANGER, array_reverse($all)) && $strangers === $queries(CLOSED_MENU_STRANGER, [...$all, ...$all]),
        'a signed-in reader\'s filter costs by the pages it is asked');
    // The ratchet: the spaces' list, the site's schema, whose pages they are, the first page's edge and the edges
    // under the spaces. A stranger's membership is asked of access once a space on top of that.
    storageViewExpect($queries(SpaceReadDecision::ANONYMOUS, $all) === 5, 'the anonymous reader\'s filter over the whole tree: ' . $queries(SpaceReadDecision::ANONYMOUS, $all) . ' queries, not 5');
    // More pages, the same cost.
    $before = $queries(SpaceReadDecision::ANONYMOUS, $all);
    $more = $all;
    for ($n = 0; $n < 30; $n++) {
        $more[] = $page('more' . $n, 'More ' . $n, $n, $n % 2 === 0 ? $closed : $own);
    }
    storageViewExpect($queries(SpaceReadDecision::ANONYMOUS, $more) === $before, 'thirty more pages cost the filter more queries');
    storageViewExpect($queries(CLOSED_MENU_STRANGER, $more) === $strangers, 'thirty more pages cost a signed-in reader\'s filter more queries');
    $moreFilter = $visibility->filterFor(SpaceReadDecision::ANONYMOUS, SitePagePath::ROLE, CLOSED_MENU_SITE);
    $moreReference = $byPage(SpaceReadDecision::ANONYMOUS);
    foreach ($more as $id) {
        storageViewExpect($moreFilter($id) === $moreReference($id), 'a page made later is answered another way: ' . $id);
    }
} finally {
    @unlink($path);
}

echo "SpaceReadPathOnceTest passed.\n";
