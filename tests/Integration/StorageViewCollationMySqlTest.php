<?php

declare(strict_types=1);

use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Contracts\StorageRecordSearchQuery;
use Larena\Storage\Contracts\StorageWorkbenchRecordQuery;
use Larena\Storage\Enums\StorageWorkbenchCountMode;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\View\MySqlStorageViewDdl;
use Larena\Storage\View\StorageViewChecker;
use Larena\Storage\View\StorageViewRebuilder;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/mysql-disposable-database.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

/*
 * Every place a витрина (record ids in utf8mb4_bin) meets the records and their versions (the collation of the
 * database), on a throwaway MySQL database (opt-in) of 5000 records: the lists of the admin, with archived records and
 * by a reference, the lists and the archive of a package schema, and the check of a витрина. The statements they really
 * send are explained: a joined table is always read one row at a time by a unique key, and no base table is walked for
 * each row of a list.
 */

$optIn = getenv('LARENA_STORAGE_VIEW_MYSQL_TEST');
if (!is_string($optIn) || !filter_var($optIn, FILTER_VALIDATE_BOOL)) {
    echo "StorageViewCollationMySqlTest skipped (explicit opt-in required).\n";
    exit(0);
}

$records = 5000;
$expect = versionedStorageFixtureExpect(...);
$database = larena_storage_mysql_disposable_database('larena_storage_view_test_');
try {
    $connection = larena_storage_mysql_connect($database['config']);
    storageViewInstall($connection);
    $scope = 'scope:minimal-cms';
    $actor = 'user:1';
    ['workbench' => $workbench, 'storage' => $storage, 'views' => $views] = storageViewRuntime($connection, new MySqlStorageViewDdl($connection), $actor, $scope);

    // A storage of the admin and a schema of a package, each filled from two records written through Storage: an active
    // one and an archived one, copied under other ids (every tenth archived). Each names one of a hundred targets.
    $targets = $workbench->createStructure($scope, ['structure_id' => 'workbench.targets', 'label' => 'Targets', 'fields' => [storageViewField('title', 10, 'string')]], $actor);
    $target = $workbench->createRecord($scope, 'workbench.targets', ['title' => 'One'], $actor)->recordId;
    $items = $workbench->createStructure($scope, ['structure_id' => 'workbench.items', 'label' => 'Items', 'fields' => [
        storageViewField('title', 10, 'string', ['max_length' => 200]),
        storageViewField('target', 20, 'record', ['target_structure_id' => 'workbench.targets']),
    ]], $actor);
    $one = $workbench->createRecord($scope, 'workbench.items', ['title' => 'Стол', 'target' => $target], $actor);
    $two = $workbench->createRecord($scope, 'workbench.items', ['title' => 'Стул', 'target' => $target], $actor);
    $workbench->archiveRecord($scope, 'workbench.items', $two->recordId, $two->revision, $actor);
    $package = $storage->registerSchemaVersion(['schema_id' => 'registration.client', 'owner_package' => 'larena/registration', 'fields' => [
        ['key' => 'title', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
    ]], null, $actor)->ref;
    $storage->create('client:one', $package, ['title' => 'Клиент'], $actor);
    $gone = $storage->create('client:two', $package, ['title' => 'Клиент'], $actor)->version;
    $storage->transition('client:two', $gone->ref, $package, ['title' => 'Клиент'], 'delete', $actor);
    $schemas = [$items->schema->schemaId, 'registration.client'];
    foreach ($schemas as $schemaId) {
        $heads = $connection->table('larena_storage_records')->where('schema_id', $schemaId)->get()->map(static fn (object $row): array => (array) $row)->all();
        $byState = [];
        foreach ($heads as $head) {
            $versions = $connection->table('larena_storage_record_versions')->where('record_id', $head['record_id'])->orderBy('revision')->get()->map(static fn (object $row): array => (array) $row)->all();
            $byState[count($versions) - 1] = [$head, $versions];
        }
        $newHeads = $newVersions = [];
        for ($i = 0; $i < $records - 2; $i++) {
            [$head, $versions] = $byState[$i % 10 === 0 ? 1 : 0];
            $id = ['record_id' => 'record-' . md5($schemaId . $i), 'owner_ref' => $head['owner_ref'] . '-' . $i];
            $newHeads[] = $id + $head;
            foreach ($versions as $version) {
                unset($version['id']);
                $newVersions[] = $id + $version;
            }
        }
        foreach (['larena_storage_records' => $newHeads, 'larena_storage_record_versions' => $newVersions] as $table => $all) {
            foreach (array_chunk($all, 500) as $rows) {
                $connection->table($table)->insert($rows);
            }
        }
        (new StorageViewRebuilder($views))->rebuild($schemaId, StorageViewRebuilder::DEFAULT_CHUNK);
    }
    $tables = $connection->table('larena_storage_views')->pluck('table_name')->all();
    foreach (['larena_storage_records', 'larena_storage_record_versions', ...$tables] as $table) {
        $connection->select('analyze table `' . $table . '`');
    }

    $search = new DatabaseStorageRecordSearch($connection, PropertyTypeRegistry::builtIns(), new VersionedStorageFixtureAuthorizer(), $storage, $views);
    $list = static fn (mixed ...$with): int => (int) $workbench->listRecords(new StorageWorkbenchRecordQuery($scope, 'workbench.items', ...$with, ...['countMode' => StorageWorkbenchCountMode::Exact]), $actor)->matchedCount;
    $find = static fn (mixed ...$with): int => $search->search(new StorageRecordSearchQuery('registration.client', ...$with), $actor)->total;
    $checker = new StorageViewChecker($views);
    $check = static function (string $schemaId) use ($checker, $expect, $records): int {
        $report = $checker->check($schemaId);
        $expect($report['problems'] === [] && $report['records'] === $records && $report['rows'] === $records, 'the check: ' . json_encode($report));

        return $records;
    };
    $archived = 501;
    $places = [
        'the admin\'s list' => [static fn (): int => $list(), $records - $archived],
        'the admin\'s list, sorted, a deep page' => [static fn (): int => $list(sort: [['field' => 'title', 'direction' => 'asc']], page: 50), $records - $archived],
        'the admin\'s list with the archived' => [static fn (): int => $list(includeArchived: true), $records],
        'a related list' => [static fn (): int => $list(filters: ['target' => ['operator' => 'eq', 'value' => $target]]), $records - $archived],
        'the admin\'s search' => [static fn (): int => $list(search: 'стол'), $records - $archived],
        'a package\'s list' => [static fn (): int => $find(), $records - $archived],
        'a package\'s archive' => [static fn (): int => $find(onlyArchived: true), $archived],
        'the check of the admin\'s витрина' => [static fn (): int => $check($schemas[0]), $records],
        'the check of a package\'s витрина' => [static fn (): int => $check($schemas[1]), $records],
    ];
    foreach ($places as $name => [$call, $total]) {
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $started = hrtime(true);
        $answer = $call();
        $took = (hrtime(true) - $started) / 1e6;
        $connection->disableQueryLog();
        $expect($answer === $total, $name . ': ' . $answer . ' of ' . $total);
        $joined = 0;
        foreach ($connection->getQueryLog() as $query) {
            if (!str_starts_with($query['query'], 'select') || preg_match('/larena_storage_(view_|records|record_versions)/', $query['query']) !== 1) {
                continue;
            }
            $plan = $connection->select('explain ' . (string) preg_replace('/\/\*\+.*?\*\//', '', $query['query']), $query['bindings']);
            foreach (array_slice($plan, 1) as $row) {
                if (in_array($row->table, ['heads', 'versions', 'archived', 'vt', 's'], true)) {
                    $joined++;
                    $expect($row->type === 'eq_ref' && (int) $row->rows === 1, $name . ' walks ' . $row->table . ' for each row: ' . json_encode($plan));
                }
            }
        }
        $expect($joined > 0, $name . ': no joined table was looked at');
        printf("%s: %.0f ms\n", $name, $took);
    }
    // And it still finds what is wrong: a row of no record, a record of no row, a row behind its record.
    $view = $views->registry()->find('registration.client', true)?->tableName;
    $ids = $connection->table((string) $view)->orderBy('record_id')->limit(3)->pluck('record_id')->all();
    $connection->table((string) $view)->where('record_id', $ids[0])->update(['record_id' => 'record-' . str_repeat('0', 32)]);
    $connection->table((string) $view)->where('record_id', $ids[1])->update(['revision' => 99]);
    $connection->table((string) $view)->where('record_id', $ids[2])->delete();
    $report = $checker->check('registration.client');
    $expect([$report['missing'], $report['extra'], $report['stale']] === [2, 1, 1], 'the check misses what is wrong: ' . json_encode($report));

    echo "StorageViewCollationMySqlTest passed.\n";
} finally {
    ($connection ?? null)?->disconnect();
    $database['drop']();
}
