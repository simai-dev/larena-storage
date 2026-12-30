<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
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
use Larena\Core\Site\ConfiguredSiteLanguages;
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
use Larena\Storage\SitePage\SitePageAddressCache;
use Larena\Storage\SitePage\SitePageAddresses;
use Larena\Storage\SitePage\SitePageSpaces;
use Larena\Storage\SitePage\SitePageTree;
use Larena\Storage\SitePage\SiteRecordAddresses;
use Larena\Storage\SitePage\SpacePublishedReadVisibility;
use Larena\Storage\SitePage\SpaceRecordArea;
use Larena\Storage\SiteRedirect\SiteRedirectCache;
use Larena\Storage\SiteRedirect\SiteRedirectMiddleware;
use Larena\Storage\SiteRedirect\SiteRedirectRules;
use Larena\Storage\SiteRedirect\SiteRedirects;
use Larena\Storage\SiteRedirect\SiteRedirectsStorage;
use Larena\Storage\SiteRedirect\SiteRedirectTargets;
use Larena\Storage\SiteRedirect\SiteRedirectValidator;
use Larena\Storage\View\SqliteStorageViewDdl;
use Symfony\Component\HttpFoundation\Response;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-sitepack-import-fixture.php';

// A redirect to a page of the site answers only the reader the page is shown to (security remark 2026-12-08). The rule
// a rename leaves (SiteRedirects::ensure(), origin auto) answered everyone 301 from the old address to the new one,
// though the page lies in a closed or an archived space and answers them 404: who knew the old address learned the new
// slug. Here the real middleware, the real filter and access's real decision on a database of its own: automatic and
// manual rules to a closed page, to a record of a closed node, by a prefix; to an open page, to an address no page has
// and to another site, which answer as before; the visitor, a signed-in stranger and a member; the space archived; and
// the price — a request no rule answers asks nothing more, a rule that answers asks one read more on a site with no
// space.

const CLOSED_REDIRECT_ADMIN = 'user:admin_identity:1';
const CLOSED_REDIRECT_MEMBER = 'user:admin_identity:3';
const CLOSED_REDIRECT_STRANGER = 'user:admin_identity:77';
const CLOSED_REDIRECT_SCOPE = 'scope:main';
const CLOSED_REDIRECT_SITE = 'site:main';

final class ClosedRedirectSubjects implements AccessSubjectDirectory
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

$path = (string) tempnam(sys_get_temp_dir(), 'larena-closed-redirects-');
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
        [CLOSED_REDIRECT_ADMIN => []], [CLOSED_REDIRECT_ADMIN], CLOSED_REDIRECT_SITE, area: $area);
    $workbench = $runtime['workbench'];
    $publication = $runtime['publication'];
    $roles = $runtime['roles'];
    $starterRoles = new StarterStructureRoles($roles);
    $planes = new DatabasePlaneRegistry($connection, $scopes);
    (new StarterSite($connection, $runtime['storage'], $roles, $starterRoles, new ScopeBaselineInstaller($connection, $scopes, $planes)))->apply(CLOSED_REDIRECT_ADMIN, 'Main', 'en');
    $sitePages = new SitePagesStorage($connection, $workbench, static fn (string $actor): string => CLOSED_REDIRECT_SCOPE);
    $sitePages->adopt(CLOSED_REDIRECT_ADMIN, CLOSED_REDIRECT_SCOPE);
    $presets = new StoragePresets($workbench, $roles, $starterRoles, $sitePages, static fn (string $scope): string => CLOSED_REDIRECT_SITE);
    $pages = SitePagesStorage::STRUCTURE_ID;
    $relations = new DatabaseRecordRelations($connection);
    $parent = new RelationDescriptor(relationKey: StarterStructureRoles::SITE_TREE_RELATION, kind: RelationKind::TreeParent,
        deletePolicy: RelationDeletePolicy::Cascade, targetRoleCode: StarterStructureRoles::SITE_NODE);
    // A page of the site, under another one and giving out a storage when asked; published unless told otherwise.
    $page = static function (string $slug, ?string $under = null, ?string $storage = null, bool $publish = true) use ($workbench, $publication, $pages, $relations, $parent): string {
        $record = $workbench->createRecord(CLOSED_REDIRECT_SCOPE, $pages, ['slug' => $slug, 'title' => $slug, 'target' => '/' . $slug]
            + ($storage === null ? [] : [SitePagesStorage::RECORDS_FIELD => $storage]), CLOSED_REDIRECT_ADMIN);
        if ($under !== null) {
            $relations->define($parent, StarterSite::SCHEMA_ID, $record->recordId, $under, CLOSED_REDIRECT_ADMIN);
        }
        if ($publish) {
            $publication->publish(StarterSite::SCHEMA_ID, $record->recordId, CLOSED_REDIRECT_SITE, 'en', $record->revision, CLOSED_REDIRECT_ADMIN);
        }

        return $record->recordId;
    };
    // A storage of records with addresses («Материалы») and its schema.
    $storage = static fn (string $id): string => $presets->create(CLOSED_REDIRECT_SCOPE, $id, $id, StoragePresets::MATERIALS, CLOSED_REDIRECT_ADMIN, 'en')->schema->schemaId;
    $record = static function (string $structure, string $schema, string $slug) use ($workbench, $publication): string {
        $made = $workbench->createRecord(CLOSED_REDIRECT_SCOPE, $structure, ['slug' => $slug, 'title' => 'Title of ' . $slug], CLOSED_REDIRECT_ADMIN);
        $publication->publish($schema, $made->recordId, CLOSED_REDIRECT_SITE, 'en', $made->revision, CLOSED_REDIRECT_ADMIN);

        return $made->recordId;
    };

    // The real decision of access, with access's own tables: a member is one by a node of the space's plane.
    $store = new PersistentAccessStore($connection);
    $operations = new AccessOperationRegistry();
    (new SystemRolePresetSynchronizer($operations, $store))->synchronizeForLifecycle();
    $memberships = new DatabaseMembershipResolver($connection, $planes);
    $grants = new NodeGrantService($connection, $planes, $memberships);
    $decision = new SpaceReadDecision(new EffectiveAccessReader($store, $operations, new ClosedRedirectSubjects(),
        (new ReflectionClass(AccessMutationAuditor::class))->newInstanceWithoutConstructor(), $grants), $scopes);
    $spaceSetup = new SpaceSetup($connection, $scopes, $planes, $memberships, $grants);
    $visibility = new SpacePublishedReadVisibility(new PublishedRecordsArePublic(), $tree, $scopes, $decision);
    // What Root's site page asks for a record at an address (StoragePageRouteAdapter::resolveItem()): the published
    // record through the filter of the record's own storage. A new filter each time, as every request asks one.
    $reads = static fn (string $actor, string $schema, string $recordId): bool => $read->publishedRecord($schema, CLOSED_REDIRECT_SITE, 'en', $recordId,
        $visibility->filterFor($actor, $schema, CLOSED_REDIRECT_SITE)) !== null;
    $everyone = [SpaceReadDecision::ANONYMOUS => 'the anonymous reader', CLOSED_REDIRECT_STRANGER => 'a signed-in stranger', CLOSED_REDIRECT_MEMBER => 'a member'];
    $spaceRef = static fn (string $root): ScopeRef => ScopeRef::parse(SitePageSpaces::scopeRefOf($root));

    // The site: «About» of the site itself; «Staff room» with a page under it, renamed from «pay», and the node «News».
    $newsSchema = $storage('workbench.news');
    $about = $page('about');
    $room = $page('room');
    $salaries = $page('salaries-2026', $room);
    $moved = $page('moved', $about);
    $page('draft', $about, publish: false);
    $page('news', $room, 'workbench.news');
    $record('workbench.news', $newsSchema, 'secret');

    // The redirects of the site: what a rename leaves (automatic), and rules written by hand.
    $rules = new SiteRedirectRules($connection);
    $store = new CacheRepository(new ArrayStore());
    $maps = new SiteRedirectCache($rules, $store);
    $redirectsStorage = new SiteRedirectsStorage($connection, $workbench, $roles, $starterRoles, $rules,
        static fn (): array => [CLOSED_REDIRECT_SITE], static fn (string $siteRef, string $actor): string => CLOSED_REDIRECT_SCOPE);
    $redirectsStorage->create(CLOSED_REDIRECT_ADMIN, CLOSED_REDIRECT_SITE, 'en');
    $redirects = new SiteRedirects($connection, $workbench, $publication, $rules,
        new SiteRedirectValidator($connection, $rules, $publication, static fn (): SiteRedirectCache => $maps), static fn (string $siteRef): string => 'en');
    $auto = static fn (string $from, string $to, string $match = 'exact'): array => $redirects->ensure(CLOSED_REDIRECT_SITE, $from, $to, 301, $match, 'page moved', CLOSED_REDIRECT_ADMIN);
    $redirectsSchema = $workbench->readStructure(CLOSED_REDIRECT_SCOPE, SiteRedirectsStorage::STRUCTURE_ID, CLOSED_REDIRECT_ADMIN)->schema->schemaId;
    $manual = static function (string $from, string $to) use ($workbench, $publication, $redirectsSchema): void {
        $rule = $workbench->createRecord(CLOSED_REDIRECT_SCOPE, SiteRedirectsStorage::STRUCTURE_ID,
            ['from_address' => $from, 'to_address' => $to, 'status_code' => '302', 'match' => 'exact', 'origin' => 'manual'], CLOSED_REDIRECT_ADMIN);
        $publication->publish($redirectsSchema, $rule->recordId, CLOSED_REDIRECT_SITE, 'en', $rule->revision, CLOSED_REDIRECT_ADMIN);
    };
    $auto('/room/pay', '/room/salaries-2026');
    $auto('/old-about', '/about');
    $auto('/old-secret', '/room/news/secret');
    $auto('/old-room', '/room', 'prefix');
    $auto('/shelf', '/room', 'prefix');
    $auto('/old-open', '/about', 'prefix');
    $auto('/old-draft', '/about/moved', 'prefix');
    $manual('/promo', '/room/salaries-2026');
    $manual('/promo-none', '/room/none');
    $manual('/about-none', '/about/none');
    $manual('/to-moved', '/about/moved');
    $manual('/to-draft', '/about/draft');
    $auto('/old-home', '/', 'prefix');
    $manual('/partner', 'https://example.org/partner');
    // The full address of this site's own closed page, and of its open one.
    $manual('/full', 'https://localhost/room/salaries-2026');
    $manual('/full-open', 'https://localhost/about');
    $manual('/gone', '/nowhere');
    $manual('/to-about', '/about');
    // An address of the kind before the tree is judged by the page it leads on to.
    $auto('/older-about', '/site/en/about', 'exact');
    $auto('/older-pay', '/site/en/salaries-2026', 'exact');
    $manual('/older-promo', '/site/en/salaries-2026');
    $auto('/older-none', '/site/en/nothing', 'exact');
    $manual('/older-never', '/site/en/nothing');
    $manual('/older-moved', '/site/en/moved');
    $manual('/older-draft', '/site/en/draft');
    $page('twin', $about);
    $page('twin', $room);
    $manual('/older-twin', '/site/en/twin');

    $decisionVisibility = $visibility;
    $addressCache = new SitePageAddressCache($tree, new SitePageAddresses($tree, $read), $store, null,
        new SiteRecordAddresses($tree, new SitePageAddresses($tree, $read), $read));
    $targets = new SiteRedirectTargets($addressCache, $decisionVisibility, new ConfiguredSiteLanguages(['en'], 'en'), $tree);
    // The middleware as the provider binds it; $reader is who the application names for the request, null when it
    // names nobody (the middleware runs ahead of the session). $guarded false is the middleware as it was.
    $ask = static function (string $uri, ?string $reader, bool $guarded = true, string $method = 'GET') use ($rules, $store, $targets): array {
        $middleware = new SiteRedirectMiddleware(new SiteRedirectCache($rules, $store), static fn (): string => CLOSED_REDIRECT_SITE,
            targets: $guarded ? static fn (): SiteRedirectTargets => $targets : null,
            reader: $reader === null ? null : static fn (Request $request): string => $reader);
        $response = $middleware->handle(Request::create($uri, $method), static fn (Request $request): Response => new Response('page'));

        return [$response->getStatusCode(), $response->headers->get('Location')];
    };
    $passes = [200, null];
    $closedRules = ['/room/pay' => [301, '/room/salaries-2026'], '/promo' => [302, '/room/salaries-2026'], '/old-secret' => [301, '/room/news/secret'],
        '/old-room/salaries-2026' => [301, '/room/salaries-2026'], '/old-room' => [301, '/room'],
        // The rest of the address names no page: what stands above it answers for it, whatever the rest is written with.
        '/old-room/none' => [301, '/room/none'], '/old-room/none/X.pdf' => [301, '/room/none/X.pdf'], '/old-room/salaries-2026/x' => [301, '/room/salaries-2026/x'],
        '/full' => [302, 'https://localhost/room/salaries-2026'],
        '/promo-none' => [302, '/room/none'], '/shelf/x' => [301, '/room/x'],
        '/older-pay' => [301, '/site/en/salaries-2026'], '/older-promo' => [302, '/site/en/salaries-2026']];
    $openRules = ['/older-about' => [301, '/site/en/about'], '/older-never' => [302, '/site/en/nothing'], '/older-moved' => [302, '/site/en/moved'], '/old-about' => [301, '/about'], '/to-about' => [302, '/about'], '/partner' => [302, 'https://example.org/partner'], '/gone' => [302, '/nowhere'],
        '/full-open' => [302, 'https://localhost/about'],
        // Below an open target the rest is the visitor's own words: a closed page there and none at all answer alike.
        '/old-home/room/salaries-2026' => [301, '/room/salaries-2026'], '/old-home/room/none' => [301, '/room/none'],
        '/old-open/x' => [301, '/about/x'], '/old-open/X.pdf' => [301, '/about/X.pdf'], '/about-none' => [302, '/about/none'],
        '/to-moved' => [302, '/about/moved'], '/old-home' => [301, '/'], '/old-draft' => [301, '/about/moved'], '/old-draft/x' => [301, '/about/moved/x']];
    $everyone = [SpaceReadDecision::ANONYMOUS => 'the anonymous reader', CLOSED_REDIRECT_STRANGER => 'a signed-in stranger', CLOSED_REDIRECT_MEMBER => 'a member'];

    // ===== No space yet: every rule answers everyone, as before. =====
    foreach ($closedRules + $openRules as $from => $answer) {
        foreach ($everyone as $actor => $who) {
            storageViewExpect($ask($from, (string) $actor) === $answer, $who . ' is not led from ' . $from . ' on a site without spaces: ' . json_encode($ask($from, (string) $actor)));
        }
    }

    // The price on a site with no space. A request no rule answers asks nothing more than before; a rule that leads
    // to another site neither; a rule that leads to a page asks one read more (whether the site has a space at all).
    $queries = static function (string $uri, bool $guarded) use ($connection, $ask): int {
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $ask($uri, SpaceReadDecision::ANONYMOUS, $guarded);
        $connection->disableQueryLog();

        return count($connection->getQueryLog());
    };
    foreach (['/no-rule-here', '/about', '/room/salaries-2026', '/partner'] as $uri) {
        storageViewExpect($queries($uri, true) === $queries($uri, false), 'a request to ' . $uri . ' costs more than before: ' . $queries($uri, true) . ' against ' . $queries($uri, false));
    }
    storageViewExpect($queries('/no-rule-here', true) === 0, 'a request no rule answers reads the database: ' . $queries('/no-rule-here', true));
    storageViewExpect($queries('/room/pay', true) - $queries('/room/pay', false) === 1,
        'a rule that leads to a page costs ' . ($queries('/room/pay', true) - $queries('/room/pay', false)) . ' reads more on a site with no space');

    // ===== «Staff room» becomes a members' space. =====
    $spaceRef = static fn (string $root): ScopeRef => ScopeRef::parse(SitePageSpaces::scopeRefOf($root));
    $spaceSetup->create(CLOSED_REDIRECT_SITE, $room, 'Staff', CLOSED_REDIRECT_ADMIN);
    $scopes->setSpaceReading($spaceRef($room), SpaceReading::Members);
    $spaceSetup->addMember(SitePageSpaces::scopeRefOf($room), CLOSED_REDIRECT_MEMBER, 'reader', CLOSED_REDIRECT_ADMIN);
    foreach ($closedRules as $from => $answer) {
        // The request passes on, to what the old address gets with no rule at all: nothing tells a hidden rule from none.
        foreach ([SpaceReadDecision::ANONYMOUS => 'the anonymous reader', CLOSED_REDIRECT_STRANGER => 'a signed-in stranger'] as $actor => $who) {
            storageViewExpect($ask($from, (string) $actor) === $passes, $who . ' is led from ' . $from . ' to a closed page: ' . json_encode($ask($from, (string) $actor)));
            storageViewExpect($ask($from, (string) $actor, true, 'HEAD') === $passes, $who . ' is led from ' . $from . ' to a closed page by HEAD');
            storageViewExpect($ask($from, (string) $actor) === $ask('/no-rule-here', (string) $actor), 'a hidden rule at ' . $from . ' answers ' . $who . ' unlike no rule');
        }
        storageViewExpect($ask($from, CLOSED_REDIRECT_MEMBER) === $answer, 'a member is not led from ' . $from . ': ' . json_encode($ask($from, CLOSED_REDIRECT_MEMBER)));
        // Where the application names no reader (the middleware ahead of the session), the rule answers nobody.
        storageViewExpect($ask($from, null) === $passes, 'a rule to a closed page answers a request with no reader named: ' . $from);
        // The query a visitor adds changes nothing.
        storageViewExpect($ask($from . '?utm=1', SpaceReadDecision::ANONYMOUS) === $passes, 'a query opened the rule at ' . $from);
    }
    foreach ($openRules as $from => $answer) {
        foreach ($everyone + ['' => 'a request with no reader named'] as $actor => $who) {
            storageViewExpect($ask($from, $actor === '' ? null : (string) $actor) === $answer, $who . ' is no longer led from ' . $from . ': ' . json_encode($ask($from, $actor === '' ? null : (string) $actor)));
        }
    }
    // A request no rule answers still asks nothing, with a space on the site.
    storageViewExpect($queries('/no-rule-here', true) === 0 && $queries('/about', true) === 0, 'a request no rule answers reads the database on a site with a space');

    // A rule that answers on a site with spaces costs what the page's own check costs, once, whatever the rule.
    $extra = $queries('/room/pay', true) - $queries('/room/pay', false);
    storageViewExpect($extra >= 1 && $extra <= 12, 'a rule that leads to a page of a space costs ' . $extra . ' reads more');

    // The site in two languages: a language's folder stands for the same pages, closed and open alike.
    $two = new SiteRedirectTargets($addressCache, $decisionVisibility, new ConfiguredSiteLanguages(['en', 'ru'], 'en'), $tree);
    foreach (['/ru/room/salaries-2026', '/ru/room/none', '/ru/room/none/X.pdf'] as $target) {
        foreach ([SpaceReadDecision::ANONYMOUS, CLOSED_REDIRECT_STRANGER] as $actor) {
            storageViewExpect(!$two->follows(CLOSED_REDIRECT_SITE, $target, false, $actor), $actor . ' is led to ' . $target . ' of a closed space');
        }
        storageViewExpect($two->follows(CLOSED_REDIRECT_SITE, $target, false, CLOSED_REDIRECT_MEMBER), 'a member is not led to ' . $target);
    }
    storageViewExpect($two->follows(CLOSED_REDIRECT_SITE, '/ru/about', true, SpaceReadDecision::ANONYMOUS)
        && $two->follows(CLOSED_REDIRECT_SITE, '/ru', true, SpaceReadDecision::ANONYMOUS), 'the visitor is not led to an open page of a language');

    // ===== The space archived: a rule to its pages answers nobody, the member included. =====
    $scopes->archive($spaceRef($room), CLOSED_REDIRECT_ADMIN);
    foreach ($closedRules as $from => $answer) {
        foreach ($everyone as $actor => $who) {
            storageViewExpect($ask($from, (string) $actor) === $passes, $who . ' is led from ' . $from . ' to a page of an archived space');
        }
    }
    foreach ($openRules as $from => $answer) {
        storageViewExpect($ask($from, SpaceReadDecision::ANONYMOUS) === $answer, 'the anonymous reader is no longer led from ' . $from . ' after the archive');
    }

    // ===== A page taken off: no rule leads anybody to it, nor to a draft; a rule by hand to no page at all stays. =====
    $publication->unpublish(StarterSite::SCHEMA_ID, $moved, CLOSED_REDIRECT_SITE, 'en', CLOSED_REDIRECT_ADMIN);
    $addressCache->forget(CLOSED_REDIRECT_SITE);
    // An old address names such a page by its slug, however deep it lies; so does one that two pages of a depth have.
    foreach (['/old-draft', '/old-draft/x', '/old-draft/X.pdf', '/to-moved', '/to-draft', '/older-moved', '/older-draft', '/older-twin'] as $from) {
        foreach ($everyone as $actor => $who) {
            storageViewExpect($ask($from, (string) $actor) === $passes, $who . ' is led from ' . $from . ' to a page taken off: ' . json_encode($ask($from, (string) $actor)));
        }
    }
    storageViewExpect($ask('/older-none', SpaceReadDecision::ANONYMOUS) === $passes, 'an automatic rule to an old address of no page answers');
    storageViewExpect($ask('/older-never', SpaceReadDecision::ANONYMOUS) === [302, '/site/en/nothing'], 'a rule by hand to an old address nobody had stopped answering');
    storageViewExpect($ask('/gone', SpaceReadDecision::ANONYMOUS) === [302, '/nowhere'], 'a rule written by hand to no page stopped answering');
    storageViewExpect($about !== $salaries, 'the fixture lost a page');
} finally {
    Container::setInstance($previousContainer);
    @unlink($path);
}

echo "ClosedPageRedirectsTest passed.\n";
