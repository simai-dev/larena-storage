<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Access\ValueObjects\AdminArea;
use Larena\Access\ValueObjects\AdminAreaRoot;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Plane\DatabasePlaneRegistry;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;
use Larena\Core\Starter\ScopeBaselineInstaller;
use Larena\Storage\Contracts\RelationDescriptor;
use Larena\Storage\DocumentPort\AccessDocumentPortRights;
use Larena\Storage\DocumentPort\DocumentPortBinding;
use Larena\Storage\Enums\RelationDeletePolicy;
use Larena\Storage\Enums\RelationKind;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\FirstRun\SitePagesStorage;
use Larena\Storage\FirstRun\StarterSite;
use Larena\Storage\Runtime\DatabaseAdminRecordTreeReader;
use Larena\Storage\Runtime\DatabaseLocalizedValues;
use Larena\Storage\Runtime\DatabaseReadContracts;
use Larena\Storage\Runtime\DatabaseRecordRelations;
use Larena\Storage\Runtime\PublicationOperationHandlers;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\Runtime\RelationOperationHandlers;
use Larena\Storage\Runtime\StarterStructureRoles;
use Larena\Core\Site\ConfiguredSiteLanguages;
use Larena\Storage\SitePage\SitePageAddresses;
use Larena\Storage\SitePage\SitePagePath;
use Larena\Storage\SitePage\SitePagePlacement;
use Larena\Storage\SitePage\SitePageRecordValidator;
use Larena\Storage\SitePage\SitePageRules;
use Larena\Storage\SitePage\SitePageSpaces;
use Larena\Storage\SitePage\SitePageTree;
use Larena\Storage\Runtime\DatabaseStorageWorkbench;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\Runtime\NullStorageSecurityEventSink;
use Larena\Storage\SchemaEvolution\StorageSchemaEvolutionOwnerPolicyRegistry;
use Larena\Storage\SitePage\SpaceAreaRecordAuthorizer;
use Larena\Storage\SitePage\SpaceRecordArea;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-sitepack-import-fixture.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

// A space's author works with the pages of the space (stage «Э1», block 2e; Specs e1-reconciliation §1 «author writes
// and publishes its pages»): they make a page under a page of their space in one step (the page and its edge in one
// transaction), move a page inside the space, publish and unpublish it. A page of a space they only read (B), of
// another space of theirs (C, for a move), or of the site itself is refused, and so are moves to the top, edges
// defined by hand and the publication sweep. The administrator works as before.

const SPACE_AUTHOR_ADMIN = 'user:admin_identity:1';
const SPACE_AUTHOR_ACTOR = 'user:admin_identity:10';
const SPACE_AUTHOR_SCOPE = 'scope:main';

/** @param callable(): mixed $call */
function spaceAuthorRefused(callable $call, string $message): void
{
    try {
        $call();
    } catch (StorageRejected $rejected) {
        storageViewExpect(in_array($rejected->reasonCode, [SpaceRecordArea::OUTSIDE, SpaceRecordArea::DENIED], true), $message . ': ' . $rejected->reasonCode);

        return;
    } catch (RuntimeException $rejected) {
        storageViewExpect(str_contains($rejected::class, 'Rejected') && in_array((string) ($rejected->reasonCode ?? ''), [SpaceRecordArea::OUTSIDE], true),
            $message . ': ' . $rejected::class . ' ' . $rejected->getMessage());

        return;
    }
    storageViewExpect(false, $message . ': not refused');
}

$path = (string) tempnam(sys_get_temp_dir(), 'larena-space-author-');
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
    $relations = new DatabaseRecordRelations($connection);

    // The author: author of A and C, reader of B. What they write is narrowed to A and C; what they read, to A, B, C.
    $writes = ['storage.workbench.record.create', 'storage.workbench.record.update', 'storage.relation.manage',
        'storage.publication.publish', 'storage.publication.unpublish', 'storage.publication.schedule'];
    /** @var array<string, string> $spaceOf letter => scope */
    $spaceOf = [];
    $root = static fn (string $letter, string $role) => new AdminAreaRoot($letter, 'plane-' . $letter, 'node-' . $letter, $role, $role, 'storage.record:*', $role);
    $area = new SpaceRecordArea(static function (string $actor, ?string $operation = null) use (&$spaceOf, $writes, $root): AdminArea {
        if ($actor === SPACE_AUTHOR_ADMIN) {
            return AdminArea::whole($actor);
        }
        if ($actor !== SPACE_AUTHOR_ACTOR || $spaceOf === []) {
            return AdminArea::nodes($actor, []);
        }
        $letters = $operation !== null && in_array($operation, $writes, true) ? ['A', 'C']
            : ($operation === null || str_contains($operation, '.read') || str_contains($operation, '.list') ? ['A', 'B', 'C'] : []);

        return AdminArea::nodes($actor, array_map(static fn (string $letter) => $root($spaceOf[$letter], 'space_author'), $letters));
    }, $tree, $scopes);

    $holder = new stdClass();
    $runtime = sitePackImportRuntime($connection, new SqliteStorageViewDdl($connection),
        [SPACE_AUTHOR_ADMIN => [], SPACE_AUTHOR_ACTOR => []], [SPACE_AUTHOR_ADMIN, SPACE_AUTHOR_ACTOR], 'site:main',
        static fn (): array => [$holder->validator], area: $area);
    $addresses = new SitePageAddresses($tree, $read);
    $placement = new SitePagePlacement();
    $holder->validator = new SitePageRecordValidator(new SitePageRules($tree, $addresses, $read, static fn (): array => ['admin'], new ConfiguredSiteLanguages(['en'], 'en')),
        $tree, $addresses, $placement, null, static fn (): DatabaseRecordRelations => $relations);
    $workbench = $runtime['workbench'];
    $roles = $runtime['roles'];
    (new StarterSite($connection, $runtime['storage'], $roles, new StarterStructureRoles($roles),
        new ScopeBaselineInstaller($connection, $scopes, new DatabasePlaneRegistry($connection, $scopes))))->apply(SPACE_AUTHOR_ADMIN, 'Main', 'en');
    (new SitePagesStorage($connection, $workbench, static fn (string $actor): string => SPACE_AUTHOR_SCOPE))->adopt(SPACE_AUTHOR_ADMIN, SPACE_AUTHOR_SCOPE);
    $pages = SitePagesStorage::STRUCTURE_ID;
    $schema = StarterSite::SCHEMA_ID;
    $edge = new RelationDescriptor(SitePagePath::RELATION, RelationKind::TreeParent, RelationDeletePolicy::Restrict);

    $make = static function (string $actor, string $slug, ?string $under, bool $place = true) use ($workbench, $pages, $placement): string {
        return $placement->within($under, static fn (): string => $workbench->createRecord(SPACE_AUTHOR_SCOPE, $pages,
            ['slug' => $slug, 'title' => 'E1 ' . $slug, 'target' => '/' . $slug], $actor)->recordId, $place);
    };
    $rootA = $make(SPACE_AUTHOR_ADMIN, 'e1-space-a', null);
    $rootB = $make(SPACE_AUTHOR_ADMIN, 'e1-space-b', null);
    $rootC = $make(SPACE_AUTHOR_ADMIN, 'e1-space-c', null);
    $sitePage = $make(SPACE_AUTHOR_ADMIN, 'e1-about', null);
    $site = ScopeRef::parse('site:main');
    foreach (['A' => $rootA, 'B' => $rootB, 'C' => $rootC] as $letter => $rootId) {
        $scopes->create(ScopeRef::parse(SitePageSpaces::scopeRefOf($rootId)), 'E1-' . $letter, 'actor:installer', $site);
        $spaceOf[$letter] = SitePageSpaces::scopeRefOf($rootId);
    }
    // The administrator places pages in one step too, and as before by an edge after the write.
    $noteB = $make(SPACE_AUTHOR_ADMIN, 'e1-b-note', $rootB);
    storageViewExpect($tree->parentOf($schema, $noteB) === $rootB, 'the administrator\'s page was not placed in one step');
    $loose = $make(SPACE_AUTHOR_ADMIN, 'e1-loose', $rootB, false);
    storageViewExpect($tree->parentOf($schema, $loose) === null, 'a page not asked to be placed was placed');
    $relations->define($edge, $schema, $loose, $rootB, SPACE_AUTHOR_ADMIN);
    storageViewExpect($tree->parentOf($schema, $loose) === $rootB, 'the administrator cannot place a page after the write');

    // ===== Create: under a page of A in one step; under B, C-less top and the site refused, nothing kept. =====
    $noteA = $make(SPACE_AUTHOR_ACTOR, 'e1-a-note', $rootA);
    storageViewExpect($tree->parentOf($schema, $noteA) === $rootA, 'the author\'s page is not under its parent');
    $deepA = $make(SPACE_AUTHOR_ACTOR, 'e1-a-deep', $noteA);
    storageViewExpect($tree->parentOf($schema, $deepA) === $noteA, 'the author\'s child page is not under its parent');
    $count = static fn (): int => $connection->table('larena_storage_records')->where('schema_id', $schema)->count();
    $before = $count();
    spaceAuthorRefused(static fn () => $make(SPACE_AUTHOR_ACTOR, 'e1-into-b', $rootB), 'the author made a page in B');
    spaceAuthorRefused(static fn () => $make(SPACE_AUTHOR_ACTOR, 'e1-into-site', $sitePage), 'the author made a page under the site\'s page');
    spaceAuthorRefused(static fn () => $make(SPACE_AUTHOR_ACTOR, 'e1-top', null), 'the author made a page at the top');
    spaceAuthorRefused(static fn () => $make(SPACE_AUTHOR_ACTOR, 'e1-unplaced', $rootA, false), 'the author made a page left at the top');
    storageViewExpect($count() === $before, 'a refused page was kept');

    // ===== Move: inside A only. =====
    $handlers = new RelationOperationHandlers($relations, area: $area);
    $descriptors = RelationOperationHandlers::descriptors();
    $move = static fn (string $actor, string $record, ?string $parent): array => $handlers->handle($descriptors['storage.tree.move'], new OperationContext(
        actorId: $actor, correlationId: 'corr-move', metadata: ['relation_key' => SitePagePath::RELATION, 'record_id' => $record, 'new_parent_record_id' => $parent]));
    $move(SPACE_AUTHOR_ACTOR, $deepA, $rootA);
    storageViewExpect($tree->parentOf($schema, $deepA) === $rootA, 'the author cannot move a page inside A');
    spaceAuthorRefused(static fn () => $move(SPACE_AUTHOR_ACTOR, $deepA, $rootB), 'the author moved a page into B');
    spaceAuthorRefused(static fn () => $move(SPACE_AUTHOR_ACTOR, $deepA, $rootC), 'the author moved a page from A into C');
    spaceAuthorRefused(static fn () => $move(SPACE_AUTHOR_ACTOR, $deepA, null), 'the author moved a page to the top');
    spaceAuthorRefused(static fn () => $move(SPACE_AUTHOR_ACTOR, $noteB, $rootB), 'the author moved a page of B');
    spaceAuthorRefused(static fn () => $move(SPACE_AUTHOR_ACTOR, $sitePage, $rootA), 'the author took the site\'s page into A');
    spaceAuthorRefused(static fn () => $handlers->handle($descriptors['storage.relation.define'], new OperationContext(actorId: SPACE_AUTHOR_ACTOR, correlationId: 'corr-define',
        metadata: ['relation_key' => SitePagePath::RELATION, 'kind' => 'tree_parent', 'delete_policy' => 'restrict', 'schema_id' => $schema, 'from_record_id' => $deepA, 'to_record_id' => $noteA])),
        'the author defined an edge by hand');
    storageViewExpect($tree->parentOf($schema, $deepA) === $rootA && $tree->parentOf($schema, $noteB) === $rootB && $tree->parentOf($schema, $sitePage) === null, 'a refused move moved');
    // The administrator moves anywhere, to the top too.
    $move(SPACE_AUTHOR_ADMIN, $loose, null);
    storageViewExpect($tree->parentOf($schema, $loose) === null, 'the administrator cannot move a page to the top');

    // ===== Publication: the author's pages of A only; no sweep. =====
    $publication = new PublicationOperationHandlers($runtime['publication'], $area);
    $published = PublicationOperationHandlers::descriptors();
    $revision = static fn (string $record): int => $workbench->readRecord(SPACE_AUTHOR_SCOPE, $pages, $record, SPACE_AUTHOR_ADMIN)->revision;
    $publish = static fn (string $actor, string $verb, string $record): array => $publication->handle($published['storage.publication.' . $verb], new OperationContext(
        actorId: $actor, correlationId: 'corr-' . $verb, metadata: ['schema_id' => $schema, 'record_id' => $record, 'scope_ref' => SPACE_AUTHOR_SCOPE, 'locale' => 'en', 'revision' => $revision($record)]));
    $state = $publish(SPACE_AUTHOR_ACTOR, 'publish', $noteA)['state'];
    storageViewExpect(($state['is_published'] ?? null) === true, 'the author cannot publish a page of A: ' . json_encode($state));
    $state = $publish(SPACE_AUTHOR_ACTOR, 'unpublish', $noteA)['state'];
    storageViewExpect(($state['is_published'] ?? null) === false, 'the author cannot unpublish a page of A: ' . json_encode($state));
    spaceAuthorRefused(static fn () => $publish(SPACE_AUTHOR_ACTOR, 'publish', $noteB), 'the author published a page of B');
    spaceAuthorRefused(static fn () => $publish(SPACE_AUTHOR_ACTOR, 'publish', $sitePage), 'the author published the site\'s page');
    spaceAuthorRefused(static fn () => $publication->handle($published['storage.publication.sweep'], new OperationContext(actorId: SPACE_AUTHOR_ACTOR, correlationId: 'corr-sweep')),
        'the author ran the sweep');
    $state = $publish(SPACE_AUTHOR_ADMIN, 'publish', $noteB)['state'];
    storageViewExpect(($state['is_published'] ?? null) === true, 'the administrator cannot publish a page of B');

    // ===== The site pages tree: the author reads the pages of their spaces and the path above them, with the right a
    // node grant opens (storage.workbench.record.list), not storage.record.read, which it does not. =====
    $rights = new class implements ActorOperationAuthorizer {
        public function assertAllowed(string $actor, string $operation): void
        {
            if ($actor !== SPACE_AUTHOR_ADMIN && !($actor === SPACE_AUTHOR_ACTOR && $operation === 'storage.workbench.record.list')) {
                throw new AccessMutationRejected('access_actor_forbidden');
            }
        }
    };
    $treeOf = static fn (string $actor): array => array_column((new DatabaseAdminRecordTreeReader($connection, $rights, null, $area))->tree($schema, SitePagePath::RELATION, $actor), 'parent_record_id', 'record_id');
    $seen = $treeOf(SPACE_AUTHOR_ACTOR);
    foreach ([$rootA, $noteA, $deepA, $rootB, $noteB, $rootC] as $recordId) {
        storageViewExpect(array_key_exists($recordId, $seen), 'the author does not see a page of their spaces in the tree: ' . $recordId);
    }
    storageViewExpect(!array_key_exists($sitePage, $seen), 'the author sees a page of the site outside their spaces in the tree');
    storageViewExpect(($seen[$noteA] ?? null) === $rootA, 'the author\'s tree lost a page\'s parent');
    storageViewExpect(count($treeOf(SPACE_AUTHOR_ADMIN)) > count($seen) && array_key_exists($sitePage, $treeOf(SPACE_AUTHOR_ADMIN)), 'the administrator does not see the whole tree');
    // A space nested in a space the person does not read (N under a page of B): the pages above N are the path, with
    // their title, slug and state only, never their other fields.
    $rootN = $make(SPACE_AUTHOR_ADMIN, 'e1-space-n', $noteB);
    $scopes->create(ScopeRef::parse(SitePageSpaces::scopeRefOf($rootN)), 'E1-N', 'actor:installer', $site);
    $areaN = new SpaceRecordArea(static fn (string $actor, ?string $operation = null): AdminArea => $actor === SPACE_AUTHOR_ACTOR
        ? AdminArea::nodes($actor, [$root(SitePageSpaces::scopeRefOf($rootN), 'space_author')]) : AdminArea::whole($actor), $tree, $scopes);
    $nested = [];
    foreach ((new DatabaseAdminRecordTreeReader($connection, $rights, null, $areaN))->tree($schema, SitePagePath::RELATION, SPACE_AUTHOR_ACTOR) as $row) {
        $nested[$row['record_id']] = $row['values'];
    }
    storageViewExpect(array_keys($nested) === array_values(array_intersect(array_keys($nested), [$rootB, $noteB, $rootN])) && count($nested) === 3,
        'the author of a nested space sees other pages than their space and the path: ' . json_encode(array_keys($nested)));
    storageViewExpect(isset($nested[$rootN]['target']), 'the author lost the fields of their own space\'s page');
    foreach ([$rootB, $noteB] as $above) {
        storageViewExpect(($nested[$above]['title'] ?? null) !== null && isset($nested[$above]['slug']), 'a page of the path lost its title or slug');
        storageViewExpect(array_diff(array_keys($nested[$above]), ['title', 'slug', 'larena_record_state']) === [], 'a page of the path gave other fields: ' . json_encode(array_keys($nested[$above])));
    }
    // The same tree read in parts (AdminRecordTreeLevels) is narrowed the same way: the page of N with the path above
    // it, the path keeping its title, slug and state; a level shows only the way to N; a page outside is not there.
    $levels = new DatabaseAdminRecordTreeReader($connection, $rights, null, $areaN);
    $lineageN = $levels->lineage($schema, SitePagePath::RELATION, SPACE_AUTHOR_ACTOR, $rootN);
    storageViewExpect(array_column($lineageN, 'record_id') === [$rootN, $noteB, $rootB], 'the lineage of N is not N and its path: ' . json_encode(array_column($lineageN, 'record_id')));
    storageViewExpect(isset($lineageN[0]['values']['target']) && array_diff(array_keys($lineageN[1]['values']), ['title', 'slug', 'larena_record_state']) === [],
        'the lineage of N gave the path\'s other fields or lost the page\'s own');
    storageViewExpect($levels->lineage($schema, SitePagePath::RELATION, SPACE_AUTHOR_ACTOR, $sitePage) === [], 'the author reads a page outside their spaces by its id');
    $topN = $levels->level($schema, SitePagePath::RELATION, SPACE_AUTHOR_ACTOR, null, 0, 50);
    storageViewExpect(array_column($topN['rows'], 'record_id') === [$rootB] && $topN['total'] === 1 && $topN['has_children'] === [$rootB],
        'the top level of the author of N is not the way to N: ' . json_encode($topN));
    $underB = $levels->level($schema, SitePagePath::RELATION, SPACE_AUTHOR_ACTOR, $rootB, 0, 50);
    storageViewExpect(array_column($underB['rows'], 'record_id') === [$noteB] && array_diff(array_keys($underB['rows'][0]['values']), ['title', 'slug', 'larena_record_state']) === [],
        'the level under B of the author of N is not the path: ' . json_encode(array_column($underB['rows'], 'record_id')));
    // A search over the tree in parts finds the author's own pages only: not the path above N, not a page of the site
    // or of another space, which the administrator finds.
    $foundN = $levels->search($schema, SitePagePath::RELATION, SPACE_AUTHOR_ACTOR, 'e1', 0, 50);
    storageViewExpect(array_column($foundN['rows'], 'record_id') === [$rootN] && $foundN['more'] === false && isset($foundN['rows'][0]['values']['target']),
        'the author of N finds other pages than their own: ' . json_encode(array_column($foundN['rows'], 'record_id')));
    storageViewExpect($levels->search($schema, SitePagePath::RELATION, SPACE_AUTHOR_ACTOR, 'e1-about', 0, 50)['rows'] === []
        && $levels->search($schema, SitePagePath::RELATION, SPACE_AUTHOR_ACTOR, 'e1-a-note', 0, 50)['rows'] === [], 'the author of N finds a page outside their spaces');
    storageViewExpect(array_column($levels->search($schema, SitePagePath::RELATION, SPACE_AUTHOR_ADMIN, 'E1-ABOUT', 0, 50)['rows'], 'record_id') === [$sitePage],
        'the administrator does not find the site\'s page');
    $levelRefused = false;
    try {
        $levels->level($schema, SitePagePath::RELATION, 'user:nobody', null, 0, 50);
    } catch (AccessMutationRejected) {
        $levelRefused = true;
    }
    storageViewExpect($levelRefused, 'a person with no right to read the tree reads a level of it');
    // Every space on the way up (Э1+): N's pages lie in N and in B, the innermost first; a page of the site in none.
    $spacesOnPath = new SitePageSpaces($tree, $scopes);
    storageViewExpect($spacesOnPath->pathOf($schema, $rootN) === [SitePageSpaces::scopeRefOf($rootN), $spaceOf['B']], 'a page of N lies in N and in B: ' . json_encode($spacesOnPath->pathOf($schema, $rootN)));
    storageViewExpect($spacesOnPath->pathOf($schema, $noteB) === [$spaceOf['B']] && $spacesOnPath->pathOf($schema, $sitePage) === [], 'a page of B lies in B only, a page of the site in no space');
    // The workbench's record rights (its own copy of the versioned storage): for the author the record right is asked as
    // the workbench's narrowed one, which a node grant opens; for the administrator, and for any other right, as asked.
    $asked = new class implements ActorOperationAuthorizer {
        /** @var list<string> */
        public array $operations = [];

        public function assertAllowed(string $actor, string $operation): void
        {
            $this->operations[] = $actor . ' ' . $operation;
        }

        /** @return list<string> The rights asked since the last call; listens afresh. */
        public function take(): array
        {
            $operations = $this->operations;
            $this->operations = [];

            return $operations;
        }
    };
    $records = new SpaceAreaRecordAuthorizer($asked, $area);
    foreach (['storage.record.read', 'storage.record.create', 'storage.record.update', 'storage.record.purge'] as $operation) {
        $records->assertAllowed(SPACE_AUTHOR_ACTOR, $operation);
        $records->assertAllowed(SPACE_AUTHOR_ADMIN, $operation);
    }
    $operations = $asked->take();
    storageViewExpect($operations === [
        SPACE_AUTHOR_ACTOR . ' storage.workbench.record.read', SPACE_AUTHOR_ADMIN . ' storage.record.read',
        SPACE_AUTHOR_ACTOR . ' storage.workbench.record.create', SPACE_AUTHOR_ADMIN . ' storage.record.create',
        SPACE_AUTHOR_ACTOR . ' storage.workbench.record.update', SPACE_AUTHOR_ADMIN . ' storage.record.update',
        SPACE_AUTHOR_ACTOR . ' storage.record.purge', SPACE_AUTHOR_ADMIN . ' storage.record.purge',
    ], 'the workbench\'s record rights are asked wrong: ' . json_encode($operations));
    // A site's reader who is the author of A (Stands, test 1.7.55): the whole site for reading, A only for writing. The
    // record's writes are asked as the workbench's narrowed ones (kept in A by the workbench), its reads as asked.
    $readerAuthor = 'user:admin_identity:11';
    $mixed = new SpaceAreaRecordAuthorizer($asked, new SpaceRecordArea(static fn (string $actor, ?string $operation = null): AdminArea
        => $operation !== null && in_array($operation, $writes, true) ? AdminArea::nodes($actor, [$root($spaceOf['A'], 'space_author')]) : AdminArea::whole($actor), $tree, $scopes));
    foreach (['storage.record.read', 'storage.record.create', 'storage.record.update'] as $operation) {
        $mixed->assertAllowed($readerAuthor, $operation);
    }
    $operations = $asked->take();
    storageViewExpect($operations === [$readerAuthor . ' storage.record.read', $readerAuthor . ' storage.workbench.record.create',
        $readerAuthor . ' storage.workbench.record.update'], 'a site\'s reader who authors a space is asked wrong: ' . json_encode($operations));
    // The page editor's rights (AccessDocumentPortRights) are the decisions its writes take (T-017 finding): that reader
    // saves and publishes a page of A, and a page of B opens read only — no save, no publish — though Access lets them
    // read it and holds the write somewhere.
    $everything = new StorageViewFixtureAccess($readerAuthor, SPACE_AUTHOR_SCOPE);
    $editorRights = new AccessDocumentPortRights($everything, $everything, new SpaceRecordArea(static fn (string $actor, ?string $operation = null): AdminArea
        => $operation !== null && in_array($operation, $writes, true) ? AdminArea::nodes($actor, [$root($spaceOf['A'], 'space_author')]) : AdminArea::whole($actor), $tree, $scopes));
    $bound = static fn (string $record): DocumentPortBinding => new DocumentPortBinding(SPACE_AUTHOR_SCOPE, $pages, $record, 'document', 'site:main',
        ['level' => 'page', 'ref' => 'record:' . $pages . '/' . $record . '/document', 'title' => 'E1'], ['en']);
    storageViewExpect($editorRights->rights($bound($noteA), $readerAuthor) === ['save' => true, 'publish' => true],
        'the editor of a page of A is not saved by its author: ' . json_encode($editorRights->rights($bound($noteA), $readerAuthor)));
    storageViewExpect($editorRights->rights($bound($noteB), $readerAuthor) === ['save' => false, 'publish' => false],
        'the editor of a page of B offers its reader a save: ' . json_encode($editorRights->rights($bound($noteB), $readerAuthor)));
    // ===== The workbench itself for the author of N, the record rights denied as a node grant denies them: their own
    // pages open, change and are made through the narrowed rights; a page outside N (B's, the path above N) is refused
    // by id to open and to change, a page under one is refused, and a move under a page outside N is refused. =====
    $strict = new SitePackImportAccess([SPACE_AUTHOR_ADMIN => [], SPACE_AUTHOR_ACTOR => ['storage.record.read', 'storage.record.create', 'storage.record.update']]);
    $ownerPolicies = new StorageSchemaEvolutionOwnerPolicyRegistry();
    $ownerPolicies->seal();
    $cursor = 'space-author-pages-test-cursor-key-32-bytes';
    $workbenchN = new DatabaseStorageWorkbench($connection, Larena\Property\Runtime\PropertyTypeRegistry::builtIns(), $strict, $strict,
        new VersionedStorage($connection, Larena\Property\Runtime\PropertyTypeRegistry::builtIns(), new SpaceAreaRecordAuthorizer($strict, $areaN), new NullStorageSecurityEventSink(), $strict, $cursor, null, $runtime['views']),
        $ownerPolicies, $cursor, null, $runtime['views'], recordValidators: static fn (): array => [$holder->validator], area: $areaN);
    $makeN = static fn (string $slug, ?string $under): string => $placement->within($under, static fn (): string => $workbenchN->createRecord(SPACE_AUTHOR_SCOPE, $pages,
        ['slug' => $slug, 'title' => 'E1 ' . $slug, 'target' => '/' . $slug], SPACE_AUTHOR_ACTOR)->recordId, true);
    $ownN = $workbenchN->readRecord(SPACE_AUTHOR_SCOPE, $pages, $rootN, SPACE_AUTHOR_ACTOR);
    storageViewExpect($ownN->recordId === $rootN, 'the author cannot open their own page through the workbench');
    $childN = $makeN('e1-n-note', $rootN);
    storageViewExpect($tree->parentOf($schema, $childN) === $rootN, 'the author cannot make a page in N through the workbench');
    $mine = $workbenchN->readRecord(SPACE_AUTHOR_SCOPE, $pages, $childN, SPACE_AUTHOR_ACTOR);
    $changed = $workbenchN->updateRecord(SPACE_AUTHOR_SCOPE, $pages, $childN, $mine->revision, ['title' => 'E1 n note changed'] + $mine->values, SPACE_AUTHOR_ACTOR);
    storageViewExpect(($changed->values['title'] ?? null) === 'E1 n note changed', 'the author cannot change their own page through the workbench');
    foreach (['a page of B' => $noteB, 'the space root above N' => $rootB, 'the site\'s page' => $sitePage] as $what => $outside) {
        spaceAuthorRefused(static fn () => $workbenchN->readRecord(SPACE_AUTHOR_SCOPE, $pages, $outside, SPACE_AUTHOR_ACTOR), 'the author of N opened ' . $what);
        $theirs = $workbench->readRecord(SPACE_AUTHOR_SCOPE, $pages, $outside, SPACE_AUTHOR_ADMIN);
        spaceAuthorRefused(static fn () => $workbenchN->updateRecord(SPACE_AUTHOR_SCOPE, $pages, $outside, $theirs->revision, ['title' => 'E1 taken'] + $theirs->values, SPACE_AUTHOR_ACTOR),
            'the author of N changed ' . $what);
    }
    $before = $count();
    spaceAuthorRefused(static fn () => $makeN('e1-n-into-b', $noteB), 'the author of N made a page under a page of B');
    spaceAuthorRefused(static fn () => $makeN('e1-n-into-path', $rootB), 'the author of N made a page under the path above N');
    storageViewExpect($count() === $before, 'a refused page of the author of N was kept');
    $handlersN = new RelationOperationHandlers($relations, area: $areaN);
    $moveN = static fn (string $record, ?string $parent): array => $handlersN->handle($descriptors['storage.tree.move'], new OperationContext(
        actorId: SPACE_AUTHOR_ACTOR, correlationId: 'corr-move-n', metadata: ['relation_key' => SitePagePath::RELATION, 'record_id' => $record, 'new_parent_record_id' => $parent]));
    spaceAuthorRefused(static fn () => $moveN($childN, $noteB), 'the author of N moved their page under a page of B');
    spaceAuthorRefused(static fn () => $moveN($childN, $rootB), 'the author of N moved their page under the path above N');
    storageViewExpect($tree->parentOf($schema, $childN) === $rootN, 'a refused move of the author of N moved');
    storageViewExpect($workbench->readRecord(SPACE_AUTHOR_SCOPE, $pages, $noteB, SPACE_AUTHOR_ADMIN)->values['title'] !== 'E1 taken', 'a refused change was kept');

    // ===== The record operations (storage.record.update/create, REST and commands) for the author of A and C, whose
    // record rights the versioned storage grants unnarrowed: kept to the area as the workbench keeps them, and a refused
    // write, checked after it inside its transaction, leaves nothing. =====
    $recordOps = new RecordOperationHandlers($runtime['storage'], null, $area, $connection);
    $recordOperations = RecordOperationHandlers::descriptors();
    $head = static fn (string $record): object => $connection->table('larena_storage_records')->where('record_id', $record)->first();
    $stored = static function (string $record) use ($connection, $head): array {
        $row = $head($record);

        return json_decode((string) $connection->table('larena_storage_record_versions')->where('record_id', $record)
            ->where('revision', $row->current_revision)->value('values_json'), true, 512, JSON_THROW_ON_ERROR);
    };
    $updateOp = static function (string $actor, string $record, string $title) use ($recordOps, $recordOperations, $head, $stored, $schema): array {
        $row = $head($record);

        return $recordOps->handle($recordOperations['storage.record.update'], new OperationContext(actorId: $actor, correlationId: 'corr-record-update',
            metadata: ['schema_id' => $schema, 'schema_version' => (int) $row->current_schema_version, 'owner_ref' => (string) $row->owner_ref,
                'record_id' => $record, 'expected_revision' => (int) $row->current_revision, 'values' => ['title' => $title] + $stored($record)]));
    };
    $updated = $updateOp(SPACE_AUTHOR_ACTOR, $noteA, 'E1 a note by operation');
    storageViewExpect($updated['record']['record_id'] === $noteA && ($stored($noteA)['title'] ?? null) === 'E1 a note by operation',
        'the author cannot change a page of A by the record operation');
    foreach (['a page of B' => $noteB, 'the site\'s page' => $sitePage] as $what => $outside) {
        $kept = (array) $head($outside);
        spaceAuthorRefused(static fn () => $updateOp(SPACE_AUTHOR_ACTOR, $outside, 'E1 taken by operation'), 'the author changed ' . $what . ' by the record operation');
        storageViewExpect((array) $head($outside) === $kept && ($stored($outside)['title'] ?? null) !== 'E1 taken by operation', 'a refused record operation on ' . $what . ' was kept');
    }
    $before = $count();
    spaceAuthorRefused(static fn () => $recordOps->handle($recordOperations['storage.record.create'], new OperationContext(actorId: SPACE_AUTHOR_ACTOR, correlationId: 'corr-record-create',
        metadata: ['schema_id' => $schema, 'schema_version' => (int) $head($noteA)->current_schema_version, 'owner_ref' => (string) $head($noteA)->owner_ref . '-op',
            'values' => ['title' => 'E1 op top'] + $stored($noteA)])), 'the author made a page outside their spaces by the record operation');
    storageViewExpect($count() === $before, 'a refused record operation create was kept');
    $adminDone = $updateOp(SPACE_AUTHOR_ADMIN, $noteB, 'E1 b note by operation');
    storageViewExpect(($stored($noteB)['title'] ?? null) === 'E1 b note by operation' && $adminDone['record']['revision'] > 1, 'the administrator cannot change a page of B by the record operation');

    // ===== The history of a record (storage.record.history): a person limited to spaces reads the history of the pages
    // of their area only; where only the reading is limited, a page outside it is told by the names of its fields. =====
    $historyRights = new SitePackImportAccess([SPACE_AUTHOR_ADMIN => [], SPACE_AUTHOR_ACTOR => []]);
    $historyOf = static fn (SpaceRecordArea $within, string $actor, string $record): array => (new RecordOperationHandlers($runtime['storage'], null, $within, $connection, authorizer: $historyRights))
        ->handle($recordOperations['storage.record.history'], new OperationContext(actorId: $actor, correlationId: 'corr-record-history', metadata: ['schema_id' => $schema, 'record_id' => $record]))['versions'];
    $inA = new SpaceRecordArea(static fn (string $actor, ?string $operation = null): AdminArea => AdminArea::nodes($actor, [$root($spaceOf['A'], 'space_author')]), $tree, $scopes);
    $ownHistory = $historyOf($inA, SPACE_AUTHOR_ACTOR, $noteA);
    storageViewExpect(($ownHistory[0]['values']['title'] ?? null) === 'E1 a note by operation' && $ownHistory[0]['changed'] === ['title'],
        'the author is not given the values of their page\'s history: ' . json_encode($ownHistory[0]));
    spaceAuthorRefused(static fn () => $historyOf($inA, SPACE_AUTHOR_ACTOR, $noteB), 'the author read the history of a page of another space');
    spaceAuthorRefused(static fn () => $historyOf($inA, SPACE_AUTHOR_ACTOR, $sitePage), 'the author read the history of the site\'s page');
    $readingInA = new SpaceRecordArea(static fn (string $actor, ?string $operation = null): AdminArea => $operation === 'storage.workbench.record.read'
        ? AdminArea::nodes($actor, [$root($spaceOf['A'], 'space_author')])
        : AdminArea::whole($actor), $tree, $scopes);
    $outside = $historyOf($readingInA, SPACE_AUTHOR_ACTOR, $noteB);
    storageViewExpect($outside[0]['changed'] === ['title'] && array_filter(array_column($outside, 'values')) === [] && array_filter(array_column($outside, 'reason')) === [],
        'a page the person does not read gave more than the names of its fields: ' . json_encode($outside[0]));
    storageViewExpect(($historyOf($readingInA, SPACE_AUTHOR_ACTOR, $noteA)[0]['values']['title'] ?? null) === 'E1 a note by operation', 'a page the person reads gave no values');

    try {
        (new DatabaseAdminRecordTreeReader($connection, $rights))->tree($schema, SitePagePath::RELATION, SPACE_AUTHOR_ACTOR);
        storageViewExpect(false, 'without the area the author read the whole tree');
    } catch (AccessMutationRejected) {
    }
} finally {
    @unlink($path);
}

echo "SpaceAuthorPagesTest passed.\n";
