<?php

declare(strict_types=1);

use Larena\Storage\Enums\StoragePackageRecordState as State;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\DatabasePackageRecordStates;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/mysql-disposable-database.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * StoragePackageRecordStates on a throwaway MySQL database (opt-in), two connections: asked inside a transaction, a
 * record can be neither archived nor purged by the other side until it ends, a missing one cannot be created, the
 * other records stay free, and the answer is the last one committed, not the transaction's snapshot.
 */

$optIn = getenv('LARENA_STORAGE_VIEW_MYSQL_TEST');
if (!is_string($optIn) || !filter_var($optIn, FILTER_VALIDATE_BOOL)) {
    echo "StoragePackageRecordStatesMySqlTest skipped (explicit opt-in required).\n";
    exit(0);
}

$expect = versionedStorageFixtureExpect(...);
$database = larena_storage_mysql_disposable_database('larena_storage_view_test_');
$waits = static function (callable $call, string $message) use ($expect): void {
    $started = microtime(true);
    try {
        $call();
    } catch (StorageRejected|StorageConflict $exception) {
        for ($cause = $exception; $cause->getPrevious() !== null; $cause = $cause->getPrevious());
        $expect(microtime(true) - $started >= 0.9, $message . ' did not wait: ' . $exception->reasonCode);

        return;
    }
    throw new RuntimeException($message . ' went through');
};
try {
    $other = larena_storage_mysql_connect($database['config']);
    $asking = larena_storage_mysql_connect($database['config']);
    versionedStorageFixtureMigrate();
    foreach ([$other, $asking] as $connection) {
        $connection->statement('set session innodb_lock_wait_timeout = 1');
    }
    $storage = versionedStorageFixtureStorage($other);
    $schema = $storage->registerSchemaVersion(['schema_id' => 'server_registration.client', 'owner_package' => 'larena/server-registration', 'fields' => [
        ['key' => 'name', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
    ]], null, 'user:1');
    $states = new DatabasePackageRecordStates($asking);
    $ask = static fn (string ...$refs): array => $states->states('larena/server-registration', 'server_registration.client', array_values($refs));
    $records = [];
    foreach (range(1, 12) as $i) {
        $records[$i] = $storage->create('client:' . $i, $schema->ref, ['name' => 'К' . $i], 'user:1')->version;
    }
    $archive = static fn (int $i) => $storage->transition('client:' . $i, $records[$i]->ref, $schema->ref, ['name' => 'К' . $i], 'delete', 'user:1')->version;

    // 1. In a transaction the records asked about are held, and no other.
    $asking->beginTransaction();
    $expect($ask('client:2', 'client:1', 'client:new') === ['client:2' => State::Active, 'client:1' => State::Active, 'client:new' => State::Missing], 'the states');
    $waits(static fn () => $archive(1), 'archiving');
    $waits(static fn () => $storage->purge([$records[2]->ref], 'user:1'), 'a purge');
    $waits(static fn () => $storage->create('client:new', $schema->ref, ['name' => 'Н'], 'user:1'), 'creating the missing record');
    $expect($archive(3)->operation === 'delete', 'a record not asked about is archived meanwhile');
    $asking->commit();
    $records[1] = $archive(1);
    $expect($ask('client:1') === ['client:1' => State::Archived], 'archived once the transaction ended');

    // 2. The other way round: the answer waits for an archiving in flight, and then knows it.
    $other->beginTransaction();
    $archive(4);
    $asking->beginTransaction();
    $waits(static fn () => $ask('client:4'), 'asking about a record being archived');
    $asking->rollBack();
    $expect($ask('client:4') === ['client:4' => State::Active], 'a plain read outside a transaction does not wait');
    $other->commit();

    // 3. The transaction's snapshot is older than the archiving and the creation: the answer is not.
    $asking->beginTransaction();
    $asking->table('larena_storage_records')->count();
    $archive(5);
    $storage->create('client:late', $schema->ref, ['name' => 'П'], 'user:1');
    $expect($asking->table('larena_storage_records')->where('owner_ref', 'client:late')->doesntExist(), 'the snapshot is the old one');
    $expect($ask('client:5', 'client:late') === ['client:5' => State::Archived, 'client:late' => State::Active], 'the last committed states');
    $asking->commit();

    // 4. One order of locks whatever the order asked: the schema, then the records by id; each row by a unique key.
    $order = static function (string ...$refs) use ($asking, $ask, $expect): array {
        $asking->flushQueryLog();
        $asking->enableQueryLog();
        $asking->transaction(static fn (): array => $ask(...$refs));
        $asking->disableQueryLog();
        $locked = [];
        foreach ($asking->getQueryLog() as $query) {
            if (preg_match('/for update|for share|lock in share mode/', $query['query']) === 1) {
                $plan = $asking->select('explain ' . $query['query'], $query['bindings']);
                $expect(count($plan) === 1 && $plan[0]->type === 'const', 'a lock is not taken by one unique key: ' . json_encode($plan));
                $locked[] = [$query['query'], $query['bindings']];
            }
        }

        return $locked;
    };
    $locks = $order(...array_map(static fn (int $i): string => 'client:' . $i, range(1, 12)));
    $expect($locks === $order(...array_map(static fn (int $i): string => 'client:' . $i, range(12, 1))), 'the order of the locks follows the order asked');
    $heads = array_values(array_filter($locks, static fn (array $lock): bool => str_contains($lock[0], 'for update')));
    $ids = array_map(static fn (array $lock): string => (string) $lock[1][0], $heads);
    $sorted = $ids;
    sort($sorted, SORT_STRING);
    $expect(count($ids) === 12 && $ids === $sorted && str_contains($locks[0][0], 'larena_storage_schemas'), 'the schema first, then the records by id');

    echo "StoragePackageRecordStatesMySqlTest passed.\n";
} finally {
    // A transaction left open would hold the tables, and dropping the database would wait for it.
    foreach ([$asking ?? null, $other ?? null] as $connection) {
        $connection?->disconnect();
    }
    $database['drop']();
}
