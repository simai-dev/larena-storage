<?php

declare(strict_types=1);

use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Contracts\StorageRecordSearchPage;
use Larena\Storage\Contracts\StorageRecordSearchQuery;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\View\MySqlStorageViewDdl;
use Larena\Storage\View\StorageViewRebuilder;
use Larena\Storage\View\StorageViewRegistry;
use Larena\Storage\View\StorageViewSync;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/mysql-disposable-database.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

/*
 * StorageRecordSearch on a throwaway MySQL database (opt-in) of 10 000 records with two versions each (CL-47): the
 * витрина keeps record ids in utf8mb4_bin, the versions table in the collation of the database, and the condition
 * «not archived» (and «the archive alone») still reads the versions by (schema, record, revision). Before, it read
 * them by the schema alone: every row of a list walked every version, and the count ran out of its time budget.
 * 1. The plan of the list's queries reads three parts of the versions' unique index, one row at a time.
 * 2. The totals are exact, with a filter and a text, in the active list and in the archive.
 * 3. The counts by reference and the range of the last change answer the same on MySQL.
 * 4. «е» finds «ё» and back, in either writing of «ё», through the index of a string too; equality keeps them apart.
 */

$optIn = getenv('LARENA_STORAGE_VIEW_MYSQL_TEST');
if (!is_string($optIn) || !filter_var($optIn, FILTER_VALIDATE_BOOL)) {
    echo "StorageRecordSearchMySqlTest skipped (explicit opt-in required).\n";
    exit(0);
}

$records = 10_000;
$expect = versionedStorageFixtureExpect(...);
$database = larena_storage_mysql_disposable_database('larena_storage_view_test_');
try {
    $connection = larena_storage_mysql_connect($database['config']);
    storageViewInstall($connection);
    $properties = PropertyTypeRegistry::builtIns();
    $authorizer = new VersionedStorageFixtureAuthorizer();
    $views = new StorageViewSync($connection, new StorageViewRegistry($connection, 0.0), new MySqlStorageViewDdl($connection));
    $storage = new VersionedStorage($connection, $properties, $authorizer,
        new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]), views: $views);
    $search = new DatabaseStorageRecordSearch($connection, $properties, $authorizer, $storage, $views);
    $schemaId = 'registration.legal_entity';
    $field = static fn (string $key, string $type, array $constraints = []): array => [
        'key' => $key, 'type' => $type, 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => $constraints,
    ];
    $storage->registerSchemaVersion(['schema_id' => 'registration.client', 'owner_package' => 'larena/registration', 'fields' => [$field('name', 'string')]], null, 'user:1');
    $storage->registerSchemaVersion(['schema_id' => $schemaId, 'owner_package' => 'larena/registration', 'fields' => [
        $field('name', 'string'), $field('client', 'record', ['target_schema_id' => 'registration.client']),
    ]], null, 'user:1');

    // Ten thousand records of a hundred clients, two versions each, every tenth archived, one changed a minute.
    $client = static fn (int $i): string => 'record-' . sprintf('%032x', 0xC000 + $i % 100);
    $start = new DateTimeImmutable('2026-12-01T00:00:00Z');
    $heads = $versions = [];
    $named = 0;
    for ($i = 0; $i < $records; $i++) {
        $id = 'record-' . md5('entity ' . $i);
        $archived = $i % 10 === 0;
        $name = ($i % 8 === 1 ? 'Ромашка ' : 'Лютик ') . $i;
        $named += $i % 8 === 1 && !$archived ? 1 : 0;
        $json = json_encode(['client' => $client($i), 'name' => $name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $hash = hash('sha256', $json);
        $at = $start->modify('+' . $i . ' minutes')->format('Y-m-d H:i:s');
        $heads[] = ['record_id' => $id, 'schema_id' => $schemaId, 'owner_ref' => 'entity:' . $i, 'current_revision' => 2,
            'current_schema_version' => 1, 'current_hash' => $hash, 'created_at' => '2026-11-01 00:00:00', 'updated_at' => $at];
        foreach ([1 => 'create', 2 => $archived ? 'delete' : 'update'] as $revision => $operation) {
            $versions[] = ['schema_id' => $schemaId, 'record_id' => $id, 'revision' => $revision, 'owner_ref' => 'entity:' . $i, 'schema_version' => 1,
                'values_json' => $json, 'content_hash' => $hash, 'operation' => $operation, 'created_by' => 'user:1', 'correlation_id' => null, 'created_at' => $at];
        }
    }
    foreach (array_chunk($heads, 1000) as $rows) {
        $connection->table('larena_storage_records')->insert($rows);
    }
    foreach (array_chunk($versions, 1000) as $rows) {
        $connection->table('larena_storage_record_versions')->insert($rows);
    }
    // Registering the schema laid its витрина out, or the first search does; the rows are filled by the rebuild.
    (new StorageViewRebuilder($views))->rebuild($schemaId, StorageViewRebuilder::DEFAULT_CHUNK);
    foreach (['larena_storage_records', 'larena_storage_record_versions', (string) $connection->table('larena_storage_views')->where('schema_id', $schemaId)->value('table_name')] as $table) {
        $connection->select('analyze table `' . $table . '`');
    }
    $find = static fn (mixed ...$with): StorageRecordSearchPage => $search->search(new StorageRecordSearchQuery($schemaId, ...$with), 'user:1');

    // 1. The plan.
    foreach (['active' => [], 'archived' => ['onlyArchived' => true]] as $state => $with) {
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $find(...$with, text: 'ромашка', textFields: ['name']);
        $connection->disableQueryLog();
        $listed = array_values(array_filter($connection->getQueryLog(), static fn (array $q): bool => str_contains($q['query'], 'as `archived`')));
        $expect($listed !== [], 'the ' . $state . ' list asks for the archived versions');
        foreach ($listed as $query) {
            $sql = (string) preg_replace('/\/\*\+.*?\*\//', '', $query['query']);
            $plan = array_values(array_filter($connection->select('explain ' . $sql, $query['bindings']), static fn (object $row): bool => $row->table === 'archived'));
            $expect(count($plan) === 1 && $plan[0]->key === 'storage_record_revision_unique' && $plan[0]->type === 'eq_ref' && (int) $plan[0]->rows === 1,
                'the ' . $state . ' list reads one version by its schema, record and revision: ' . json_encode($plan));
        }
    }

    // 2. The totals.
    $page = $find();
    $expect($page->total === 9000 && $page->totalExact && count($page->records) === 20, 'the active list: ' . json_encode([$page->total, $page->totalExact]));
    $page = $find(text: 'ромашка', textFields: ['name']);
    $expect($page->total === $named && $page->totalExact, 'a text: ' . json_encode([$page->total, $page->totalExact, $named]));
    $page = $find(filters: ['name' => ['operator' => 'contains', 'value' => 'ромашка']], sort: [['field' => 'name', 'direction' => 'asc']], sortable: ['name'], page: 5);
    $expect($page->total === $named && $page->totalExact && count($page->records) === 20, 'a filter, sorted, deeper: ' . json_encode([$page->total, $page->totalExact]));
    $page = $find(onlyArchived: true);
    $expect($page->total === 1000 && $page->totalExact, 'the archive alone: ' . json_encode([$page->total, $page->totalExact]));
    $expect($find(includeArchived: true, text: '9999', textFields: ['name'])->total === 1, 'both states');

    // 3. The counts by reference, and the last change.
    $page = $find(referenceField: 'client', referenceRecords: [$client(7), $client(10), 'record-' . str_repeat('0', 32)]);
    $expect($page->referenceCounts === [$client(7) => 100, $client(10) => 0, 'record-' . str_repeat('0', 32) => 0] && $page->total === 100,
        'how many name each client: ' . json_encode($page->referenceCounts));
    $page = $find(updatedFrom: $start->modify('+100 minutes'), updatedUntil: $start->modify('+199 minutes'));
    $expect($page->total === 90 && $page->totalExact, 'a hundred minutes of changes without the archived ten: ' . $page->total);

    // 4. «ё» and «е». The prefix goes through an index of the string: the range must not lose either of them.
    $bees = $storage->registerSchemaVersion(['schema_id' => 'registration.bee', 'owner_package' => 'larena/registration', 'fields' => [$field('name', 'string', ['max_length' => 60])]], null, 'user:1')->ref;
    foreach (['Пчёлка', 'Пчелка', 'ПЧЁЛКА', "Пч\u{0435}\u{0308}лка", 'Пчуолка', 'Ёлка', "\u{0415}\u{0308}лка", 'елка'] as $i => $name) {
        $storage->create('bee:' . $i, $bees, ['name' => $name], 'user:1');
    }
    $find4 = static fn (mixed ...$with): int => $search->search(new StorageRecordSearchQuery('registration.bee', ...$with), 'user:1')->total;
    $find4();
    $sheet = (string) $connection->table('larena_storage_views')->where('schema_id', 'registration.bee')->value('table_name');
    $compile = static fn (string $operator, string $asked): int => $find4(filters: ['name' => ['operator' => $operator, 'value' => $asked]]);
    // «елка» is in «пчелка» too: contains finds it there, a prefix does not.
    foreach (['пчелка' => [4, 4], 'пчёлка' => [4, 4], 'ПЧЁЛ' => [4, 4], "пч\u{0435}\u{0308}" => [4, 4], 'елка' => [7, 3], 'Ёл' => [7, 3]] as $asked => [$anywhere, $count]) {
        $found = [$find4(text: $asked, textFields: ['name']), $compile('contains', $asked), $compile('starts_with', $asked)];
        $expect($found === [$anywhere, $anywhere, $count], '«' . $asked . '»: ' . json_encode($found));
        // The very range an indexed string adds, whatever this schema indexes.
        $folded = Larena\Storage\View\StorageViewQueryCompiler::lower($asked);
        $range = substr($folded, 0, (int) strpos($folded, 'е') + 2) . '%';
        $column = (string) collect($connection->select('show full columns from `' . $sheet . '`'))->first(static fn (object $c): bool => $c->Collation === 'utf8mb4_unicode_ci' && str_starts_with($c->Field, 'c'))?->Field;
        $expect((int) $connection->scalar('select count(*) from `' . $sheet . '` where `' . $column . '` like ?', [$range]) >= $count, 'the range of «' . $asked . '» keeps them all');
    }
    $expect($compile('eq', 'Пчелка') === 1, 'equality is exact');

    echo "StorageRecordSearchMySqlTest passed.\n";
} finally {
    $database['drop']();
}
