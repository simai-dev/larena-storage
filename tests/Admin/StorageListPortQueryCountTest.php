<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Larena\Access\Administration\AdministratorLabelReader;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\Contracts\QueryScopeProvider;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Access\Runtime\ScopeMembershipQueryScopeProvider;
use Larena\Access\ValueObjects\AccessDecision;
use Larena\Auth\Runtime\PersistentAdminIdentityStore;
use Larena\Core\Contracts\ScopeMembershipRegistry;
use Larena\Core\Contracts\ScopeRecord;
use Larena\Core\Contracts\ScopeRefResolver;
use Larena\Core\Contracts\ScopeResourceBindings;
use Larena\Core\Enums\ScopeKind;
use Larena\Core\Enums\ScopeStatus;
use Larena\Core\Scope\ScopeRef;
use Larena\Filesystem\Contracts\PersistentLogicalFileInspector;
use Larena\Filesystem\Enums\FileLifecycleClass;
use Larena\Filesystem\Enums\FileVisibility;
use Larena\Filesystem\ValueObjects\PersistentLogicalFileInspection;
use Larena\Property\Contracts\PropertyFieldDefinition;
use Larena\Property\Contracts\PropertyRenderContext;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Setting\Persistence\DatabaseSettingValueRepository;
use Larena\Setting\Persistence\DatabaseViewSettingsStore;
use Larena\Setting\Runtime\PersistentSettingRuntime;
use Larena\Setting\ViewConfig\ViewConfigStore;
use Larena\Storage\Admin\StorageCsvExportRows;
use Larena\Storage\Admin\Contracts\StorageSectionScope;
use Larena\Storage\Admin\DataviewListPreferences;
use Larena\Storage\Admin\StorageRecordReferences;
use Larena\Storage\Admin\StorageReferenceLabelResolver;
use Larena\Storage\Admin\StorageSchemaDataviewPort;
use Larena\Storage\Admin\StorageSchemaRecords;
use Larena\Storage\Admin\StorageSchemaScreens;
use Larena\Storage\Admin\StorageSectionGateway;
use Larena\Storage\Admin\StorageWorkbenchDataviewPort;
use Larena\Storage\Contracts\StorageSchemaEvolutionOwnerContext;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Runtime\DatabaseStorageWorkbench;
use Larena\Storage\Runtime\NullStorageSecurityEventSink;
use Larena\Storage\Runtime\StorageMetrics;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\SchemaEvolution\StorageSchemaEvolutionOwnerPolicyRegistry;
use Larena\Storage\View\SqliteStorageViewDdl;
use Larena\Storage\View\StorageViewRegistry;
use Larena\Storage\View\StorageViewSync;

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

// What one answer of the Storage list's data view port (query.change) asks, on SQLite: database queries and questions
// to access together. The list shows the labels of its reference fields (a person, two record fields, a file); every
// cell used to ask about the scope and the rights for itself, so an answer cost more with every row.
// - one, twenty and fifty rows ask the same (a longer page only shows more different people and files: each
//   different one is read once, and their number does not grow with the rows);
// - the records the rows point at are read together: the target's scope and rights once, its records in one query;
// - the scope is asked once for the answer, the right to read files once;
// - a cell shows what it showed: the labels of the answer are those the single-cell resolver gives, a refusal
//   (no right to read people, not the actor's scope) leaves the same cells without a label;
// - the gateway answers a list's query with the records only (`only` = records) and the actions named
//   (`permissions`), and still asks the rights the reads it leaves out would ask; the whole snapshot is unchanged.

/** Counts every question to access and to core; its answers are the fixture's. */
final class StorageListPortCountingAccess implements ActorOperationAuthorizer, QueryScopeProvider, ScopeMembershipRegistry, ScopeResourceBindings, ScopeRefResolver, StorageSectionScope
{
    private int $asked = 0;
    private int $queries = 0;
    private int $fileReads = 0;
    /** @var array<string, int> */
    private array $operations = [];
    /** @var array<string, list<string>> the operations an actor does not hold */
    public array $denied = [];
    /** @var list<string> the actors of the scope */
    public array $members = [];
    /** @var list<string> the files of the scope */
    public array $files = [];

    public function __construct(private string $scopeRef)
    {
    }

    public function reset(): void
    {
        $this->asked = $this->queries = $this->fileReads = 0;
        $this->operations = [];
    }

    public function query(): void
    {
        $this->queries++;
    }

    public function file(): void
    {
        $this->fileReads++;
    }

    /** @return array{queries: int, access: int, files: int, total: int, operations: array<string, int>} */
    public function counted(): array
    {
        return ['queries' => $this->queries, 'access' => $this->asked, 'files' => $this->fileReads,
            'total' => $this->queries + $this->asked + $this->fileReads, 'operations' => $this->operations];
    }

    public function assertAllowed(string $actor, string $operation): void
    {
        $this->asked++;
        $this->operations[$operation] = ($this->operations[$operation] ?? 0) + 1;
        if (!$this->allows($actor, $operation)) {
            throw new AccessMutationRejected('access_actor_forbidden');
        }
    }

    private function allows(string $actor, string $operation): bool
    {
        return in_array($actor, $this->members, true) && !in_array($operation, $this->denied[$actor] ?? [], true);
    }

    public function supports(string $resourceType, string $operation): bool
    {
        return true;
    }

    public function scope(array $query, string $actor, string $operation, array $context = []): array
    {
        $this->asked++;

        return array_key_exists('scope_ref', $query) ? ['scope_ref' => $this->scopeRef] : $query;
    }

    public function explain(string $resourceType, string $actor, string $operation, array $context = []): AccessDecision
    {
        $this->asked++;
        $this->operations['explain:' . $operation] = ($this->operations['explain:' . $operation] ?? 0) + 1;

        return $this->allows($actor, $operation)
            ? AccessDecision::allow($operation, $actor, $resourceType . ':' . $this->scopeRef, 'fixture_allowed')
            : AccessDecision::deny($operation, $actor, $resourceType . ':denied', 'fixture_denied');
    }

    public function scopeForActor(string $actor): string
    {
        $this->asked++;
        if (!in_array($actor, $this->members, true)) {
            throw new RuntimeException(StorageSectionScope::SCOPE_DENIED);
        }

        return $this->scopeRef;
    }

    public function fileBelongsToScope(string $logicalRef, string $scopeRef): bool
    {
        $this->asked++;

        return $scopeRef === $this->scopeRef && in_array($logicalRef, $this->files, true);
    }

    private function record(): ScopeRecord
    {
        return new ScopeRecord(ScopeRef::of(ScopeKind::Organization, 'tenant-alpha'), ScopeKind::Organization, null, 'Alpha', ScopeStatus::Active,
            'fixture', null, $this->scopeRef);
    }

    public function resolve(string $reference): ?ScopeRecord
    {
        $this->asked++;

        return $reference === $this->scopeRef ? $this->record() : null;
    }

    public function exists(string $reference): bool
    {
        $this->asked++;

        return $reference === $this->scopeRef;
    }

    public function defaultScopeOf(string $subjectRef): ?ScopeRecord
    {
        $this->asked++;

        return in_array($subjectRef, $this->members, true) ? $this->record() : null;
    }

    public function isMember(ScopeRef $scope, string $subjectRef): bool
    {
        $this->asked++;

        return in_array($subjectRef, $this->members, true);
    }

    public function belongsTo(string $resourceType, string $resourceRef, ScopeRef $scope): bool
    {
        $this->asked++;

        return in_array($resourceRef, $this->files, true);
    }

    public function scopeOf(string $resourceType, string $resourceRef): ?ScopeRecord
    {
        $this->asked++;

        return in_array($resourceRef, $this->files, true) ? $this->record() : null;
    }

    public function assign(ScopeRef $scope, string $subjectRef, string $actorId, ?string $correlationId = null): void
    {
        throw new LogicException('fixture_read_only');
    }

    public function revoke(ScopeRef $scope, string $subjectRef, string $actorId, ?string $correlationId = null): void
    {
        throw new LogicException('fixture_read_only');
    }

    public function scopesOf(string $subjectRef, ?string $search = null, ?string $cursor = null, int $limit = 50): array
    {
        throw new LogicException('fixture_unused');
    }

    public function countScopesOf(string $subjectRef): int
    {
        throw new LogicException('fixture_unused');
    }

    public function setDefault(string $subjectRef, ScopeRef $scope): void
    {
        throw new LogicException('fixture_read_only');
    }

    public function bind(string $resourceType, string $resourceRef, ScopeRef $scope): void
    {
        throw new LogicException('fixture_read_only');
    }

    public function listRefs(ScopeRef $scope, string $resourceType, ?string $cursor = null, int $limit = 50): array
    {
        throw new LogicException('fixture_unused');
    }
}

$path = tempnam(sys_get_temp_dir(), 'larena-storage-list-port-queries-');
if (!is_string($path)) {
    throw new RuntimeException('storage_list_port_queries_tempfile_failed');
}
$container = new Container();
Container::setInstance($container);
$capsule = new Capsule($container);
$capsule->addConnection(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
$capsule->setEventDispatcher(new Dispatcher($container));
$capsule->setAsGlobal();
$connection = $capsule->getConnection();
$container->instance('db', $capsule->getDatabaseManager());
$container->instance('db.schema', $connection->getSchemaBuilder());
$container->instance('router', new Router(new Dispatcher($container), $container));
Facade::clearResolvedInstances();
Schema::swap($connection->getSchemaBuilder());
DB::swap($capsule->getDatabaseManager());
Route::swap($container->make('router'));

try {
    $scope = 'scope:tenant-alpha';
    $actor = 'user:admin_identity:1';
    // Reads the list and its records, but may not read people.
    $noPeople = 'user:admin_identity:2';
    // Works in another scope.
    $outsider = 'user:admin_identity:9';
    storageViewInstall($connection);
    (require __DIR__ . '/../../database/migrations/platform/2026_09_26_000001_create_larena_storage_structure_role_tables.php')->up();
    (require __DIR__ . '/../../database/migrations/platform/2026_09_27_000001_create_larena_storage_record_relations_table.php')->up();
    $schema = $connection->getSchemaBuilder();
    $schema->create('larena_setting_values', static function (Blueprint $table): void {
        $table->id();
        $table->string('setting_namespace', 120);
        $table->string('setting_key', 160);
        $table->string('scope', 32);
        $table->string('scope_id', 120);
        $table->json('value');
        $table->unsignedBigInteger('revision')->default(1);
        $table->timestamps();
        $table->unique(['setting_namespace', 'setting_key', 'scope', 'scope_id']);
    });
    DatabaseViewSettingsStore::createSchema($schema);
    $schema->create('larena_admin_identities', static function (Blueprint $table): void {
        $table->id();
        $table->string('email');
        $table->string('display_name');
        $table->string('status');
        $table->timestamp('disabled_at')->nullable();
    });
    $people = [1 => 'Anna Admin', 2 => 'Boris Editor', 3 => 'Vera Reader'];
    foreach ($people as $id => $name) {
        $connection->table('larena_admin_identities')->insert(['id' => $id, 'email' => 'person' . $id . '@example.test', 'display_name' => $name, 'status' => 'active']);
    }
    $files = ['7f0c4c1e-6f0b-4d55-9d0a-0d5a7a3a0001' => 'Договор.pdf', '7f0c4c1e-6f0b-4d55-9d0a-0d5a7a3a0002' => 'Смета.xlsx',
        '7f0c4c1e-6f0b-4d55-9d0a-0d5a7a3a0003' => 'Акт.pdf'];

    $access = new StorageListPortCountingAccess($scope);
    $access->members = [$actor, $noPeople];
    $access->denied = [$noPeople => ['auth.user.read']];
    $access->files = array_keys($files);

    // The workbench with its list table, as the витрина fixture wires it, over the counting access.
    $properties = PropertyTypeRegistry::builtIns();
    $events = new NullStorageSecurityEventSink();
    $views = new StorageViewSync($connection, new StorageViewRegistry($connection, 0.0), new SqliteStorageViewDdl($connection));
    $cursorKey = 'storage-list-port-queries-cursor-key-minimum-32-bytes';
    $metrics = new StorageMetrics();
    $versioned = new VersionedStorage($connection, $properties, $access, $events, $access, $cursorKey, null, $views, $metrics);
    $policies = new StorageSchemaEvolutionOwnerPolicyRegistry();
    $policies->protect('larena/storage', static function (StorageSchemaEvolutionOwnerContext $context, ?object $capability): void {
        if (!$capability instanceof DatabaseStorageWorkbench) {
            throw new RuntimeException('capability_invalid');
        }
    }, 'workbench.');
    $policies->seal();
    $workbench = new DatabaseStorageWorkbench($connection, $properties, $access, $access, $versioned, $policies, $cursorKey, $events, $views, null, $metrics);

    $field = static fn (string $key, int $position, string $type, array $constraints = []): array => [
        'key' => $key, 'label' => ucfirst($key), 'position' => $position, 'type' => $type, 'type_version' => 1,
        'required' => false, 'visibility' => 'admin', 'constraints' => $constraints,
    ];
    $workbench->createStructure($scope, ['structure_id' => 'workbench.sections', 'label' => 'Sections', 'fields' => [$field('title', 10, 'string')]], $actor);
    $workbench->createStructure($scope, ['structure_id' => 'workbench.items', 'label' => 'Items', 'fields' => [
        $field('title', 10, 'string'),
        $field('section', 20, 'record', ['target_structure_id' => 'workbench.sections']),
        // A record of the list's own storage.
        $field('parent', 30, 'record', ['target_structure_id' => 'workbench.items']),
        $field('author', 40, 'user'),
        $field('document', 50, 'file'),
    ]], $actor);
    $sections = [];
    foreach (['Новости', 'Документы', 'Отчёты'] as $title) {
        $sections[] = $workbench->createRecord($scope, 'workbench.sections', ['title' => $title], $actor)->recordId;
    }
    // Created in the same second as the others, so it may stand anywhere in the list: it points at no record of its own storage.
    $root = $workbench->createRecord($scope, 'workbench.items', ['title' => 'Корень', 'section' => $sections[0], 'author' => 'user:admin_identity:1',
        'document' => array_keys($files)[0]], $actor)->recordId;
    for ($n = 1; $n <= 55; $n++) {
        $workbench->createRecord($scope, 'workbench.items', ['title' => 'Запись ' . $n, 'section' => $sections[$n % 3], 'parent' => $root,
            'author' => 'user:admin_identity:' . (1 + $n % 3), 'document' => array_keys($files)[$n % 3]], $actor);
    }

    $inspector = new class($files, $access) implements PersistentLogicalFileInspector {
        /** @param array<string, string> $files */
        public function __construct(private array $files, private StorageListPortCountingAccess $counter)
        {
        }

        public function inspect(string $logicalRef): PersistentLogicalFileInspection
        {
            $this->counter->file();

            return isset($this->files[$logicalRef])
                ? PersistentLogicalFileInspection::existing($logicalRef, true, FileVisibility::Private, FileLifecycleClass::Persistent,
                    ['public_id' => $logicalRef, 'display_name' => $this->files[$logicalRef], 'mime_type' => 'application/pdf', 'extension' => 'pdf',
                        'size_bytes' => 10, 'alt_text' => null])
                : PersistentLogicalFileInspection::missing($logicalRef);
        }
    };
    $scopes = new ScopeMembershipQueryScopeProvider($access, $access, $access, $access);
    $newLabels = static fn (): StorageReferenceLabelResolver => new StorageReferenceLabelResolver($scopes, $access,
        new AdministratorLabelReader(new PersistentAdminIdentityStore($connection), $access), $inspector, new StorageRecordReferences($workbench));

    $values = new DatabaseSettingValueRepository($connection);
    $lists = new DataviewListPreferences($access, $workbench, new PersistentSettingRuntime($values, $connection), $values, ViewConfigStore::on($connection));
    $gateway = new StorageSectionGateway($access, $access, $workbench, $inspector);
    $translator = new class implements Translator {
        public function get($key, array $replace = [], $locale = null)
        {
            return $key;
        }

        public function choice($key, $number, array $replace = [], $locale = null)
        {
            return $key;
        }

        public function getLocale()
        {
            return 'ru';
        }

        public function setLocale($locale)
        {
        }
    };
    $exceptions = new class implements ExceptionHandler {
        public function report(Throwable $e)
        {
            throw $e;
        }

        public function shouldReport(Throwable $e)
        {
            return true;
        }

        public function render($request, Throwable $e)
        {
            throw $e;
        }

        public function renderForConsole($output, Throwable $e)
        {
        }
    };
    // A port of its own for every answer, as every request has: nothing is remembered from the answer before.
    $ask = static function (string $who, array $asked) use ($gateway, $workbench, $newLabels, $lists, $translator, $exceptions, $scope): array {
        $port = new StorageWorkbenchDataviewPort($gateway, $workbench, $newLabels(), $lists, $translator,
            new UrlGenerator(new RouteCollection(), Request::create('http://localhost/')), $exceptions);

        return $port->raise($who, $scope, 'workbench.items', 'query.change', ['sequence' => 1, 'query' => $asked + ['page' => 1]]);
    };
    $connection->listen(static function () use ($access): void {
        $access->query();
    });
    /** @return array{answer: array<string, mixed>, queries: int, access: int, files: int, total: int, operations: array<string, int>} */
    $measure = static function (string $who, array $asked) use ($ask, $access): array {
        $access->reset();
        $answer = $ask($who, $asked);

        return ['answer' => $answer] + $access->counted();
    };
    /** What a call is refused with, or null when it is not refused. */
    $refusal = static function (callable $call): ?Throwable {
        try {
            $call();
        } catch (Throwable $refused) {
            return $refused;
        }

        return null;
    };
    $cell = static fn (array $record, string $key): mixed => is_array($record['display_values'][$key] ?? null)
        ? ($record['display_values'][$key]['label'] ?? null) : null;

    // The first list of a storage builds its list table; that is not what an answer costs.
    $ask($actor, ['per_page' => 20]);

    $cost = [];
    foreach ([1, 20, 50] as $rows) {
        $run = $measure($actor, ['per_page' => $rows]);
        // Records made in one moment stand in the order of their random ids. The root has no parent to read, so a page of
        // it alone asks less than any other row does: one row is measured on a record with a parent.
        if ($rows === 1 && ($run['answer']['data']['records'][0]['id'] ?? null) === $root) {
            $run = $measure($actor, ['per_page' => 1, 'page' => 2]);
        }
        storageViewExpect($run['answer']['answer'] === 'applied' && count($run['answer']['data']['records']) === $rows, 'the list of ' . $rows . ' rows: '
            . json_encode($run['answer'], JSON_UNESCAPED_UNICODE));
        foreach ($run['answer']['data']['records'] as $record) {
            storageViewExpect(in_array($cell($record, 'section'), ['Новости', 'Документы', 'Отчёты'], true), 'a section by its title: ' . json_encode($record, JSON_UNESCAPED_UNICODE));
            storageViewExpect($cell($record, 'parent') === ($record['id'] === $root ? null : 'Корень'), 'a record of the list\'s own storage by its title');
            storageViewExpect(in_array($cell($record, 'author'), $people, true), 'an author by their name: ' . json_encode($record, JSON_UNESCAPED_UNICODE));
            storageViewExpect(in_array($cell($record, 'document'), $files, true), 'a file by its name: ' . json_encode($record, JSON_UNESCAPED_UNICODE));
        }
        $cost[$rows] = $run;
    }
    $total = static fn (array $run): int => $run['total'];
    fwrite(STDERR, 'storage_list_port_asks ' . json_encode(array_map(static fn (array $run): array
        => ['queries' => $run['queries'], 'access' => $run['access'], 'files' => $run['files'], 'total' => $run['total']], $cost)) . "\n");
    // One row shows one person and one file, a longer page all three of each: each different person is one question
    // to access and one read, each different file one question, one check of its scope and one read. Their number is
    // that of the different people and files, not of the rows.
    $otherPeopleAndFiles = 2 * 2 + 2 * 3;
    storageViewExpect($total($cost[20]) <= $total($cost[1]) + $otherPeopleAndFiles, 'twenty rows ask no more than one row and the other people and files: '
        . $total($cost[1]) . ' → ' . $total($cost[20]));
    storageViewExpect($total($cost[50]) <= $total($cost[20]), 'fifty rows ask no more than twenty: ' . $total($cost[20]) . ' → ' . $total($cost[50]));
    storageViewExpect($cost[50]['queries'] <= $cost[20]['queries'] && $cost[20]['queries'] <= $cost[1]['queries'] + 2,
        'the database is asked the same: ' . $cost[1]['queries'] . ', ' . $cost[20]['queries'] . ', ' . $cost[50]['queries']);
    // Once for the answer: the right to read files; the records' own rights once for each of the two target storages.
    $operations = $cost[50]['operations'];
    storageViewExpect(($operations['filesystem.file.read'] ?? 0) === 1, 'the right to read files is asked once: ' . json_encode($operations));
    storageViewExpect(($operations['explain:storage.workbench.record.read'] ?? 0) === 2 && ($operations['storage.record.read'] ?? 0) === 2,
        'the records of each target storage are read under one check: ' . json_encode($operations));
    storageViewExpect(($operations['auth.user.read'] ?? 0) === 1, 'the right to the people is asked once: ' . json_encode($operations));
    // The storage is read once (the list's own), and the other target once: the storages of the scope are not listed.
    storageViewExpect(($operations['explain:storage.workbench.structure.read'] ?? 0) === 2 && !isset($operations['explain:storage.workbench.structure.list']),
        'the storage is read once and the scope\'s storages are not listed: ' . json_encode($operations));
    // The rights the reads left out would ask are still asked, and only the actions the list shows.
    storageViewExpect(($operations['storage.workbench.structure.list'] ?? 0) === 1 && ($operations['storage.workbench.record.update'] ?? 0) === 1
        && !isset($operations['storage.workbench.structure.purge']) && !isset($operations['storage.sitepack.export']),
        'the list asks the rights it needs: ' . json_encode($operations));

    // The same labels as the single-cell resolver gives, cell by cell (what the list showed before); that way costs
    // with every row.
    $fields = $workbench->readStructure($scope, 'workbench.items', $actor)->fields;
    $context = PropertyRenderContext::admin('ru', false, $actor, $scope);
    $single = $newLabels();
    $storedValues = [];
    foreach ($cost[50]['answer']['data']['records'] as $record) {
        $storedValues[$record['id']] = $workbench->readRecord($scope, 'workbench.items', $record['id'], $actor)->values;
    }
    $access->reset();
    foreach ($cost[50]['answer']['data']['records'] as $record) {
        $stored = $storedValues[$record['id']];
        foreach ($fields as $definition) {
            if (!in_array($definition['type'], ['record', 'user', 'file'], true)) {
                continue;
            }
            if (($stored[$definition['key']] ?? null) === null) {
                continue;
            }
            $label = $single->resolveLabel(PropertyFieldDefinition::make($definition['key'], $definition['type'], 'lang:' . $definition['key'],
                $definition['constraints'], false), 1, $stored[$definition['key']], $context);
            storageViewExpect($label === $cell($record, $definition['key']), 'the same label as cell by cell for ' . $definition['key']);
        }
    }
    $cellByCell = $access->counted();
    fwrite(STDERR, 'storage_list_port_cell_by_cell_labels_of_50_rows ' . json_encode(array_diff_key($cellByCell, ['operations' => true])) . "\n");
    storageViewExpect($cellByCell['total'] > 4 * $total($cost[50]), 'cell by cell costs with every row: ' . $cellByCell['total']);

    // The background export's lines: the same with the labels of a page read together, the right to the people asked once.
    $records = array_map(static fn (string $id): array => ['record_id' => $id, 'values' => $storedValues[$id]], array_keys($storedValues));
    $keys = StorageCsvExportRows::shownKeys($fields);
    $lines = static fn (StorageCsvExportRows $rows): array => array_map(static fn (array $record): string => $rows->row($record['record_id'], $record['values'],
        $keys, $fields, 'ru', $actor, $scope), $records);
    $export = new StorageCsvExportRows($newLabels());
    $oneByOne = $lines($export);
    $access->reset();
    storageViewExpect($lines($export->forRecords($records, $keys, $fields, 'ru', $actor, $scope)) === $oneByOne, 'the same lines');
    storageViewExpect(($access->counted()['operations']['auth.user.read'] ?? 0) === 1, 'the export asks the right to the people once a page');

    // No right to read people: the authors have no label, the other cells keep theirs, and the refusal is asked once.
    $refused = $measure($noPeople, ['per_page' => 20]);
    storageViewExpect($refused['answer']['answer'] === 'applied' && count($refused['answer']['data']['records']) === 20, 'the list of a person who may not read people');
    foreach ($refused['answer']['data']['records'] as $record) {
        storageViewExpect($cell($record, 'author') === null && $cell($record, 'parent') === ($record['id'] === $root ? null : 'Корень') && in_array($cell($record, 'document'), $files, true),
            'only the authors lose their label: ' . json_encode($record, JSON_UNESCAPED_UNICODE));
    }
    storageViewExpect(($refused['operations']['auth.user.read'] ?? 0) === 1, 'the refused right is asked once: ' . json_encode($refused['operations']));
    // ... as the single-cell resolver refuses it.
    $refusedContext = PropertyRenderContext::admin('ru', false, $noPeople, $scope);
    storageViewExpect($refusal(static fn () => $newLabels()->resolveLabel(PropertyFieldDefinition::make('author', 'user', 'lang:author', [], false), 1,
        'user:admin_identity:1', $refusedContext)) instanceof AccessMutationRejected, 'the single cell refuses a person who may not read people');

    // The labels of an answer for an actor who does not work in the scope: every reference is refused, as cell by cell,
    // and nothing of the records is read.
    $outside = PropertyRenderContext::admin('ru', false, $outsider, $scope);
    $rows = array_map(static fn (array $record): array => $workbench->readRecord($scope, 'workbench.items', $record['id'], $actor)->values,
        array_slice($cost[20]['answer']['data']['records'], 0, 5));
    $access->reset();
    $page = $newLabels()->page($fields, $rows, $outside);
    storageViewExpect(!isset($access->counted()['operations']['explain:storage.workbench.record.read']), 'no record is read for an actor outside the scope');
    foreach ([['section', 'record', ['target_structure_id' => 'workbench.sections'], $rows[0]['section']], ['author', 'user', [], 'user:admin_identity:1'],
        ['document', 'file', [], array_keys($files)[0]]] as [$key, $type, $constraints, $reference]) {
        foreach ([$page, $newLabels()] as $resolver) {
            $denied = $refusal(static fn () => $resolver->resolveLabel(PropertyFieldDefinition::make($key, $type, 'lang:' . $key, $constraints, false), 1, $reference, $outside));
            storageViewExpect($denied instanceof RuntimeException && $denied->getMessage() === 'storage_page_scope_denied',
                'refused as outside the scope: ' . $key . ' ' . ($denied?->getMessage() ?? 'not refused'));
        }
    }

    // Records read together are those each read alone gives; one that is not there is left out, as is another
    // storage's; a refused right refuses them all.
    $together = $workbench->readRecords($scope, 'workbench.sections', [...$sections, 'record-' . str_repeat('0', 32), $root], $actor);
    storageViewExpect(count($together) === 3 && array_diff($sections, array_keys($together)) === [],
        'the records that are there, and no other storage\'s: ' . json_encode(array_keys($together)));
    foreach ($sections as $recordId) {
        storageViewExpect($together[$recordId] == $workbench->readRecord($scope, 'workbench.sections', $recordId, $actor), 'the record as its own read gives it');
    }
    $access->denied[$noPeople][] = 'storage.record.read';
    storageViewExpect($refusal(static fn () => $workbench->readRecords($scope, 'workbench.sections', $sections, $noPeople)) instanceof AccessMutationRejected,
        'records are not read together without the right to read a record');
    $access->denied[$noPeople] = ['auth.user.read', 'storage.workbench.record.read'];
    storageViewRejects(static fn () => $workbench->readRecords($scope, 'workbench.sections', $sections, $noPeople), 'storage_workbench_scope_denied');
    storageViewRejects(static fn () => $workbench->readRecords($scope, 'workbench.unknown', $sections, $actor), 'storage_workbench_structure_unknown');
    $access->denied[$noPeople] = ['auth.user.read'];

    // The gateway: a list's own query gets the records and the actions it names; the whole snapshot is unchanged.
    $whole = $gateway->snapshot($actor, $scope, ['structure_id' => 'workbench.items', 'surface' => 'storage_section', 'per_page' => 5, 'page' => 1]);
    $only = $gateway->snapshot($actor, $scope, ['structure_id' => 'workbench.items', 'surface' => 'storage_section', 'per_page' => 5, 'page' => 1,
        'only' => StorageSectionGateway::ONLY_RECORDS, 'permissions' => ['record.update', 'structure.configure']]);
    storageViewExpect($whole['status'] === 'ok' && count($whole['structures']) === 2 && ($whole['selected_structure']['structure_id'] ?? null) === 'workbench.items'
        && count($whole['permissions']) === 22, 'the whole snapshot: ' . json_encode(array_keys($whole['permissions'] ?? [])));
    storageViewExpect($only['status'] === 'ok' && $only['structures'] === [] && $only['selected_structure'] === null
        && $only['permissions'] === ['record.update' => true, 'structure.configure' => true] && $only['records'] == $whole['records'],
        'the records only: ' . json_encode([$only['status'], $only['permissions']]));
    foreach ([['only' => 'structures'], ['permissions' => ['record.fly']], ['permissions' => 'record.update'], ['only' => 'records', 'records' => 'skip']] as $invalid) {
        storageViewExpect($gateway->snapshot($actor, $scope, ['structure_id' => 'workbench.items', 'surface' => 'storage_section'] + $invalid)['status'] === 'rejected',
            'an invalid query: ' . json_encode($invalid));
    }
    // The rights the two reads ask are asked of a list's query too: without one of them it is refused as before.
    foreach (['storage.workbench.structure.list', 'storage.workbench.structure.read'] as $right) {
        $access->denied[$noPeople] = [$right];
        storageViewExpect($gateway->snapshot($noPeople, $scope, ['structure_id' => 'workbench.items', 'surface' => 'storage_section',
            'only' => StorageSectionGateway::ONLY_RECORDS])['status'] === 'rejected', 'a list without ' . $right);
        storageViewExpect($gateway->snapshot($noPeople, $scope, ['structure_id' => 'workbench.items', 'surface' => 'storage_section'])['status'] === 'rejected',
            'the whole snapshot without ' . $right);
    }
    // Several actions behind one right ask it once.
    $access->reset();
    $gateway->permissions($actor);
    $rights = $access->counted()['operations'];
    storageViewExpect($rights !== [] && max($rights) === 1 && count($rights) < 22, 'each right is asked once: ' . json_encode($rights));
    // References between a package's schemas (`target_schema_id`, as the update server's catalog points a bundle's item
    // at a module and a bundle): a cell shows the target record's title by the rule of a storage's references, over
    // the fields the target schema's screen shows (its `title`, else its first string field); its records are read as
    // that schema's own list reads them (storage.record.list and .read), together: one query for each target schema
    // whatever the number of rows. A person who may not read records, a record that is not there, a schema no screen
    // declares: no label, and never the raw identifier. A storage's references keep theirs (above).
    $plain = static fn (string $key, string $type = 'string', array $constraints = []): array => ['key' => $key, 'type' => $type,
        'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => $constraints];
    $owner = ['owner_package' => 'larena/catalog'];
    $moduleSchema = $versioned->registerSchemaVersion(['schema_id' => 'catalog.module', 'fields' => [$plain('code'), $plain('title')]] + $owner, null, $actor)->ref;
    $bundleSchema = $versioned->registerSchemaVersion(['schema_id' => 'catalog.bundle', 'fields' => [$plain('code'), $plain('label')]] + $owner, null, $actor)->ref;
    $hiddenSchema = $versioned->registerSchemaVersion(['schema_id' => 'catalog.hidden', 'fields' => [$plain('title')]] + $owner, null, $actor)->ref;
    $itemSchema = $versioned->registerSchemaVersion(['schema_id' => 'catalog.bundle_item', 'fields' => [$plain('note'),
        $plain('bundle', 'record', ['target_schema_id' => 'catalog.bundle']), $plain('module', 'record', ['target_schema_id' => 'catalog.module']),
        $plain('hidden', 'record', ['target_schema_id' => 'catalog.hidden'])]] + $owner, null, $actor)->ref;
    $screens = new StorageSchemaScreens();
    $screens->register(['schema_id' => 'catalog.module', 'label' => 'Модули', 'fields' => ['code' => 'Код', 'title' => 'Название']]);
    // No `title` among the shown fields: the first string field the screen shows (`label`), not the schema's first (`code`).
    $screens->register(['schema_id' => 'catalog.bundle', 'label' => 'Комплекты', 'fields' => ['label' => 'Название', 'code' => 'Код']]);
    $screens->register(['schema_id' => 'catalog.bundle_item', 'label' => 'Состав', 'fields' => ['note' => 'Заметка', 'bundle' => 'Комплект',
        'module' => 'Модуль', 'hidden' => 'Скрытое']]);
    $moduleTitles = [];
    foreach (['storage' => 'Хранилище', 'access' => 'Доступ', 'admin' => 'Админка'] as $code => $title) {
        $moduleTitles[$versioned->create('module:' . $code, $moduleSchema, ['code' => $code, 'title' => $title], $actor)->ref()->recordId] = $title;
    }
    $bundleLabels = [];
    foreach (['base' => 'Базовый', 'pro' => 'Расширенный'] as $code => $label) {
        $bundleLabels[$versioned->create('bundle:' . $code, $bundleSchema, ['code' => $code, 'label' => $label], $actor)->ref()->recordId] = $label;
    }
    $hiddenRecord = $versioned->create('hidden:1', $hiddenSchema, ['title' => 'Не объявлено'], $actor)->ref()->recordId;
    $archivedModule = $versioned->create('module:old', $moduleSchema, ['code' => 'old', 'title' => 'Старый модуль'], $actor)->ref();
    for ($n = 0; $n < 30; $n++) {
        $versioned->create('item:' . $n, $itemSchema, ['note' => 'Позиция ' . $n, 'bundle' => array_keys($bundleLabels)[$n % 2],
            'module' => $n === 0 ? $archivedModule->recordId : array_keys($moduleTitles)[$n % 3], 'hidden' => $hiddenRecord], $actor);
    }
    // A module the catalog has since archived: the item that names it still does.
    $archivedVersion = $versioned->readAdminCurrentVersion('catalog.module', 'module:old', $actor);
    $versioned->transition('module:old', $archivedVersion->ref, $moduleSchema, $archivedVersion->values, 'delete', $actor);
    $search = new DatabaseStorageRecordSearch($connection, $properties, $access, $versioned, $views);
    $schemaRecords = new StorageSchemaRecords($screens, $versioned, $search, $access, $translator);
    $schemaLabels = static fn (): StorageReferenceLabelResolver => new StorageReferenceLabelResolver($scopes, $access,
        new AdministratorLabelReader(new PersistentAdminIdentityStore($connection), $access), $inspector, new StorageRecordReferences($workbench, $schemaRecords));
    $schemaLists = new DataviewListPreferences($access, $workbench, new PersistentSettingRuntime($values, $connection), $values, ViewConfigStore::on($connection), $schemaRecords);
    $askSchema = static fn (string $who, int $perPage): array => (new StorageSchemaDataviewPort($schemaRecords, $schemaLists, $schemaLabels(), $translator, $exceptions, scopes: $access))
        ->raise($who, $scope, 'catalog.bundle_item', 'query.change', ['sequence' => 1, 'query' => ['page' => 1, 'per_page' => $perPage]]);
    // The first list of a schema builds its list table, and so do the first reads of its targets; that is not what an answer costs.
    $askSchema($actor, 30);
    $schemaCost = [];
    foreach ([1, 30] as $perPage) {
        $access->reset();
        $answer = $askSchema($actor, $perPage);
        $schemaCost[$perPage] = $access->counted();
        storageViewExpect($answer['answer'] === 'applied' && count($answer['data']['records']) === $perPage, 'the list of the bundle items: '
            . json_encode($answer, JSON_UNESCAPED_UNICODE));
        foreach ($answer['data']['records'] as $record) {
            storageViewExpect(in_array($cell($record, 'bundle'), $bundleLabels, true), 'a bundle by the first string field its screen shows: ' . json_encode($record, JSON_UNESCAPED_UNICODE));
            storageViewExpect(in_array($cell($record, 'module'), [...array_values($moduleTitles), 'Старый модуль'], true), 'a module by its title: ' . json_encode($record, JSON_UNESCAPED_UNICODE));
            storageViewExpect($cell($record, 'hidden') === null, 'a record of a schema no screen declares has no label: ' . $record['id']);
        }
    }
    fwrite(STDERR, 'storage_schema_reference_label_asks ' . json_encode(array_map(static fn (array $run): array => array_diff_key($run, ['operations' => true]), $schemaCost)) . "\n");
    storageViewExpect($schemaCost[30]['queries'] <= $schemaCost[1]['queries'] + 2,
        'the records thirty rows point at are read together, as one row\'s: ' . $schemaCost[1]['queries'] . ' → ' . $schemaCost[30]['queries']);
    storageViewExpect(($schemaCost[30]['operations']['storage.record.read'] ?? 0) <= ($schemaCost[1]['operations']['storage.record.read'] ?? 0),
        'the right to read records is asked no more for thirty rows: ' . json_encode([$schemaCost[1]['operations'], $schemaCost[30]['operations']]));

    // The single cell gives the same labels; a record an archive holds is still named; one that is not there is not.
    $schemaContext = PropertyRenderContext::admin('ru', false, $actor, $scope);
    $moduleField = PropertyFieldDefinition::make('module', 'record', 'lang:module', ['target_schema_id' => 'catalog.module'], false);
    $bundleField = PropertyFieldDefinition::make('bundle', 'record', 'lang:bundle', ['target_schema_id' => 'catalog.bundle'], false);
    foreach ($moduleTitles as $recordId => $title) {
        storageViewExpect($schemaLabels()->resolveLabel($moduleField, 1, $recordId, $schemaContext) === $title, 'a module by its title, cell by cell: ' . $title);
    }
    storageViewExpect($schemaLabels()->resolveLabel($moduleField, 1, $archivedModule->recordId, $schemaContext) === 'Старый модуль', 'an archived module keeps its title');
    storageViewExpect($schemaLabels()->resolveLabel($moduleField, 1, 'record-' . str_repeat('0', 32), $schemaContext) === null, 'a record that is not there has no label');
    storageViewExpect($schemaLabels()->resolveLabel($bundleField, 1, array_key_first($moduleTitles), $schemaContext) === null, 'another schema\'s record has no label');

    // Without the right to read records: no label, cell by cell and for a whole answer, and no refusal of the list.
    $rowsOfItems = array_map(static fn (int $n): array => $versioned->readAdminCurrentVersion('catalog.bundle_item', 'item:' . $n, $actor)->values, range(1, 6));
    $itemFields = $schemaRecords->structure($scope, 'catalog.bundle_item', $actor)->fields;
    $access->denied[$noPeople] = ['auth.user.read', 'storage.record.read'];
    $noReadContext = PropertyRenderContext::admin('ru', false, $noPeople, $scope);
    $noReadPage = $schemaLabels()->page($itemFields, $rowsOfItems, $noReadContext);
    foreach ($rowsOfItems as $values) {
        storageViewExpect($schemaLabels()->resolveLabel($moduleField, 1, $values['module'], $noReadContext) === null
            && $noReadPage->resolveLabel($moduleField, 1, $values['module'], $noReadContext) === null
            && $noReadPage->resolveLabel($bundleField, 1, $values['bundle'], $noReadContext) === null, 'no label without the right to read records');
    }
    // ... nor without the right to list the target schema.
    $access->denied[$noPeople] = ['auth.user.read', 'storage.record.list'];
    storageViewExpect($schemaLabels()->resolveLabel($moduleField, 1, array_key_first($moduleTitles), $noReadContext) === null, 'no label without the right to list records');
    $access->denied[$noPeople] = ['auth.user.read'];
    storageViewExpect($schemaLabels()->resolveLabel($moduleField, 1, array_key_first($moduleTitles), $noReadContext) === reset($moduleTitles), 'with the rights back, the label');

    // On a package's own page (`scope:site`, no site's scope) the same labels, by the target schema's own rights: the list
    // shows the client of a legal entity there too, for one query of the target whatever the number of rows.
    $page = StorageSchemaScreens::PAGE_SCOPE;
    for ($n = 30; $n < 55; $n++) {
        $versioned->create('item:' . $n, $itemSchema, ['note' => 'Позиция ' . $n, 'bundle' => array_keys($bundleLabels)[$n % 2],
            'module' => array_keys($moduleTitles)[$n % 3], 'hidden' => $hiddenRecord], $actor);
    }
    $askPage = static fn (string $who, int $perPage): array => (new StorageSchemaDataviewPort($schemaRecords, $schemaLists, $schemaLabels(), $translator, $exceptions, scopes: $access))
        ->raise($who, $page, 'catalog.bundle_item', 'query.change', ['sequence' => 1, 'query' => ['page' => 1, 'per_page' => $perPage]]);
    $askPage($actor, 50);
    $pageCost = [];
    foreach ([1, 20, 50] as $perPage) {
        $access->reset();
        $answer = $askPage($actor, $perPage);
        $pageCost[$perPage] = $access->counted();
        storageViewExpect($answer['answer'] === 'applied' && count($answer['data']['records']) === $perPage, 'the list on a package page: ' . json_encode($answer, JSON_UNESCAPED_UNICODE));
        foreach ($answer['data']['records'] as $record) {
            storageViewExpect(in_array($cell($record, 'bundle'), $bundleLabels, true) && in_array($cell($record, 'module'), [...array_values($moduleTitles), 'Старый модуль'], true)
                && $cell($record, 'hidden') === null, 'the references of a package page by their titles: ' . json_encode($record, JSON_UNESCAPED_UNICODE));
        }
    }
    fwrite(STDERR, 'storage_schema_package_page_asks ' . json_encode(array_map(static fn (array $run): array => array_diff_key($run, ['operations' => true]), $pageCost)) . "\n");
    storageViewExpect($pageCost[1]['total'] === $pageCost[20]['total'] && $pageCost[20]['total'] === $pageCost[50]['total'],
        'one, twenty and fifty rows ask the same: ' . json_encode(array_column($pageCost, 'total')));
    // No right on the target's records: nothing of them is told, by the list or by the card's own cell; no other kind of
    // reference opens there, and another scope the actor does not work in stays refused.
    $pageContext = static fn (string $who): PropertyRenderContext => PropertyRenderContext::admin('ru', false, $who, $page);
    foreach (['storage.record.read', 'storage.record.list'] as $right) {
        $access->denied[$noPeople] = [$right];
        $whole = $schemaLabels()->page($itemFields, $rowsOfItems, $pageContext($noPeople));
        foreach ([$whole, $schemaLabels()] as $resolver) {
            storageViewExpect($resolver->resolveLabel($moduleField, 1, $rowsOfItems[0]['module'], $pageContext($noPeople)) === null, 'no label on a package page without ' . $right);
        }
    }
    $access->denied[$noPeople] = [];
    storageViewExpect($schemaLabels()->resolveLabel($moduleField, 1, $rowsOfItems[0]['module'], $pageContext($noPeople)) !== null, 'with the rights, the label on a package page');
    foreach ([['author', 'user', [], 'user:admin_identity:1'], ['section', 'record', ['target_structure_id' => 'workbench.sections'], $sections[0]],
        ['document', 'file', [], array_keys($files)[0]]] as [$key, $type, $constraints, $reference]) {
        $definition = PropertyFieldDefinition::make($key, $type, 'lang:' . $key, $constraints, false);
        foreach ([$schemaLabels()->page([], [], $pageContext($actor)), $schemaLabels()] as $resolver) {
            storageViewExpect($refusal(static fn () => $resolver->resolveLabel($definition, 1, $reference, $pageContext($actor))) !== null, 'the scope is still asked for ' . $key);
        }
    }
    $outsideSchema = PropertyRenderContext::admin('ru', false, $outsider, $scope);
    storageViewExpect($refusal(static fn () => $schemaLabels()->resolveLabel($moduleField, 1, $rowsOfItems[0]['module'], $outsideSchema)) !== null
        && $schemaLabels()->resolveLabel($moduleField, 1, $rowsOfItems[0]['module'], $pageContext($outsider)) === null, 'nothing for a person outside');
} finally {
    $capsule->getDatabaseManager()->disconnect();
    @unlink($path);
}

echo "StorageListPortQueryCountTest passed.\n";
