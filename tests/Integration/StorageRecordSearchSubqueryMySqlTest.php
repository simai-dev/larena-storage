<?php

declare(strict_types=1);

use Illuminate\Database\Query\Builder;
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
 * `within` and `without` on a throwaway MySQL database (opt-in): 10 000 records and a package's own table of 30 000
 * rows whose record ids are in the collation of the database, the витрина's in utf8mb4_bin.
 * 1. The package's table is read by its indexes whether its query answers a few ids or most of them: a few are looked
 *    up in the витрина's primary key, and with most of them each record is looked up in the package's index.
 * 2. The totals are exact and the pages whole; the counts by reference are of the narrowed list.
 * 3. The p50 and p95 of each list are printed, not asserted: they are the machine's.
 */

$optIn = getenv('LARENA_STORAGE_VIEW_MYSQL_TEST');
if (!is_string($optIn) || !filter_var($optIn, FILTER_VALIDATE_BOOL)) {
    echo "StorageRecordSearchSubqueryMySqlTest skipped (explicit opt-in required).\n";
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
    $field = static fn (string $key, string $type, array $constraints = []): array => [
        'key' => $key, 'type' => $type, 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => $constraints,
    ];
    $schemaId = 'registration.legal_entity';
    $storage->registerSchemaVersion(['schema_id' => 'registration.client', 'owner_package' => 'larena/registration', 'fields' => [$field('name', 'string')]], null, 'user:1');
    $storage->registerSchemaVersion(['schema_id' => $schemaId, 'owner_package' => 'larena/registration', 'fields' => [
        $field('name', 'string'), $field('client', 'record', ['target_schema_id' => 'registration.client']),
    ]], null, 'user:1');

    // Every tenth record is archived; three rows of the package's table name each of the first 8000 records, five
    // records are named by an `urgent` one, and some rows name none.
    $client = static fn (int $i): string => 'record-' . sprintf('%032x', 0xC000 + $i % 100);
    $id = static fn (int $i): string => 'record-' . md5('entity ' . $i);
    $heads = $versions = $licences = [];
    for ($i = 0; $i < $records; $i++) {
        $json = json_encode(['client' => $client($i), 'name' => 'Лютик ' . $i], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $hash = hash('sha256', $json);
        $common = ['schema_id' => $schemaId, 'record_id' => $id($i), 'owner_ref' => 'entity:' . $i, 'created_at' => '2026-12-01 00:00:00'];
        $heads[] = $common + ['current_revision' => 2, 'current_schema_version' => 1, 'current_hash' => $hash, 'updated_at' => '2026-12-01 00:00:00'];
        foreach ([1 => 'create', 2 => $i % 10 === 0 ? 'delete' : 'update'] as $revision => $operation) {
            $versions[] = $common + ['revision' => $revision, 'schema_version' => 1, 'values_json' => $json, 'content_hash' => $hash,
                'operation' => $operation, 'created_by' => 'user:1', 'correlation_id' => null];
        }
        foreach ([1, 2, 3] as $copy) {
            $licences[] = ['entity_record_id' => $i < 8000 ? $id($i) : null, 'state' => $copy === 1 && $i > 0 && $i < 6 ? 'urgent' : 'active'];
        }
    }
    $connection->getSchemaBuilder()->create('registration_licences', static function (\Illuminate\Database\Schema\Blueprint $table): void {
        $table->id();
        $table->string('entity_record_id', 39)->nullable()->index('licences_entity_index');
        $table->string('state', 16)->index('licences_state_index');
    });
    foreach (['larena_storage_records' => $heads, 'larena_storage_record_versions' => $versions, 'registration_licences' => $licences] as $table => $all) {
        foreach (array_chunk($all, 1000) as $rows) {
            $connection->table($table)->insert($rows);
        }
    }
    (new StorageViewRebuilder($views))->rebuild($schemaId, StorageViewRebuilder::DEFAULT_CHUNK);
    $view = (string) $connection->table('larena_storage_views')->where('schema_id', $schemaId)->value('table_name');
    foreach (['larena_storage_records', 'larena_storage_record_versions', 'registration_licences', $view] as $table) {
        $connection->select('analyze table `' . $table . '`');
    }
    $few = static fn (): Builder => $connection->table('registration_licences')->where('state', 'urgent')->select('entity_record_id');
    $many = static fn (): Builder => $connection->table('registration_licences as l')->select('l.entity_record_id as id');
    $find = static fn (mixed ...$with): StorageRecordSearchPage => $search->search(new StorageRecordSearchQuery($schemaId, ...$with), 'user:1');

    $sorted = ['sort' => [['field' => 'name', 'direction' => 'asc']], 'sortable' => ['name']];
    $lists = [
        'within a few' => [['within' => $few()], 5],
        'within many' => [['within' => $many()], 7200],
        'within many, sorted, page 100' => [['within' => $many(), 'page' => 100] + $sorted, 7200],
        'without a few' => [['without' => $few()], 8995],
        'without many' => [['without' => $many()], 1800],
        'without many, sorted, page 5' => [['without' => $many(), 'page' => 5] + $sorted, 1800],
        'within many, without a few, a text' => [['within' => $many(), 'without' => $few(), 'text' => 'лютик 7', 'textFields' => ['name']], null],
        'without many, the archive alone' => [['without' => $many(), 'onlyArchived' => true], 200],
    ];
    foreach ($lists as $name => [$with, $total]) {
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $page = $find(...$with);
        $connection->disableQueryLog();
        $expect($page->totalExact && ($total === null || $page->total === $total) && count($page->records) === min(20, $page->total),
            $name . ': ' . json_encode([$page->total, $page->totalExact, count($page->records)]));
        $asked = array_values(array_filter($connection->getQueryLog(), static fn (array $q): bool => str_contains($q['query'], 'registration_licences')));
        $expect($asked !== [], $name . ': one statement asks the package\'s table');
        foreach ($asked as $query) {
            if (str_starts_with($query['query'], 'explain ')) {
                continue;
            }
            $sql = (string) preg_replace('/\/\*\+.*?\*\//', '', $query['query']);
            $plan = [];
            foreach ($connection->select('explain ' . $sql, $query['bindings']) as $row) {
                $plan[(string) $row->table] = $row;
            }
            $shown = json_encode(array_map(static fn (object $row): array => [$row->type, $row->key, $row->rows], $plan));
            foreach (['l' => 'licences_entity_index', 'registration_licences' => $name === 'within a few' ? 'licences_state_index' : 'licences_entity_index'] as $table => $key) {
                $expect(!isset($plan[$table]) || ($plan[$table]->type === 'ref' && $plan[$table]->key === $key), $name . ': the package\'s table is not read by its index: ' . $shown);
            }
            $expect($name !== 'within a few' || ($plan['v']->type === 'eq_ref' && $plan['v']->key === 'PRIMARY'), $name . ': the витрина is not read by its key: ' . $shown);
        }
        $times = [];
        for ($run = 0; $run < 40; $run++) {
            $started = hrtime(true);
            $find(...$with);
            $times[] = (hrtime(true) - $started) / 1e6;
        }
        sort($times);
        printf("%s: p50 %.0f ms, p95 %.0f ms, total %d\n", $name, $times[19], $times[37], $page->total);
    }
    // A query MySQL has to work out first (a set of its own) answers the same.
    $expect($find(within: $many()->distinct()->limit(50)->orderBy('l.entity_record_id')->whereNotNull('l.entity_record_id'), includeArchived: true)->total === 50, 'a limited set');
    $expect($find(without: $few()->union($many()->where('l.state', 'active')->select('l.entity_record_id')))->total === 1800, 'a union');

    // The counts by reference are of the narrowed list: records 1–5 are of the clients 1–5, one each.
    $page = $find(within: $few(), referenceField: 'client', referenceRecords: [$client(1), $client(5), $client(7)]);
    $expect($page->total === 2 && $page->referenceCounts === [$client(1) => 1, $client(5) => 1, $client(7) => 0], 'the counts within: ' . json_encode($page->referenceCounts));
    $page = $find(without: $many(), referenceField: 'client', referenceRecords: [$client(7), $client(10)]);
    $expect($page->total === 20 && $page->referenceCounts === [$client(7) => 20, $client(10) => 0], 'the counts without: ' . json_encode($page->referenceCounts));

    echo "StorageRecordSearchSubqueryMySqlTest passed.\n";
} finally {
    ($connection ?? null)?->disconnect();
    $database['drop']();
}
