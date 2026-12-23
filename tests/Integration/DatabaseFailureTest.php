<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Exceptions\DatabaseFailure;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StoragePersistenceFailed;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\StorageTransaction;
use Larena\Storage\SchemaEvolution\DatabaseStorageSchemaEvolution;
use Larena\Storage\SchemaEvolution\StorageSchemaEvolutionOwnerPolicyRegistry;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/mysql-disposable-database.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * What a failure of the database is, is decided by its codes, not by words a value or a schema may hold; and a refusal of
 * Storage carries the failure without the query and its values.
 */
const TRICKY = 'unique duplicate constraint 1062 deadlock detected; Deadlock found when trying to get lock; database is locked; Lock wait timeout exceeded; try restarting transaction';

$expect = versionedStorageFixtureExpect(...);
$failed = static function (Closure $write): Throwable {
    try {
        $write();
    } catch (Throwable $failure) {
        return $failure;
    }
    throw new RuntimeException('the write went through');
};
$query = static function (?array $info, string $words, array $bindings = [TRICKY]): QueryException {
    $driver = new PDOException($words);
    $driver->errorInfo = $info;

    return new QueryException('test', 'insert into notes values (?)', $bindings, $driver);
};

// 1. The codes, each driver's, whatever the query holds.
$kinds = static fn (Throwable $failure): string => implode(' ', array_keys(array_filter(['busy' => DatabaseFailure::isBusy($failure), 'unique' => DatabaseFailure::isUnique($failure),
    'constraint' => DatabaseFailure::isConstraint($failure), 'data' => DatabaseFailure::isData($failure), 'timeout' => DatabaseFailure::isTimeout($failure)])));
foreach ([
    [['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'], 'busy'],
    [['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'], 'busy'],
    [['HY000', 1020, 'Record has changed since last read in table'], 'busy'],
    [['HY000', 3572, 'Statement aborted because lock(s) could not be acquired immediately and NOWAIT is set.'], 'busy'],
    [['HY000', 5, 'database is locked'], 'busy'],
    [['HY000', 6, 'database table is locked'], 'busy'],
    [['HY000', 261, 'database is locked'], 'busy'],
    [['40P01', 7, 'ERROR: deadlock detected'], 'busy'],
    [['55P03', 7, 'ERROR: canceling statement due to lock timeout'], 'busy'],
    [['23000', 1062, "Duplicate entry 'secret' for key 'x'"], 'unique constraint data'],
    [['23000', 1452, 'Cannot add or update a child row'], 'constraint data'],
    [['23000', 1048, "Column 'x' cannot be null"], 'constraint data'],
    [['23000', 19, 'UNIQUE constraint failed: notes.words'], 'unique constraint data'],
    [['23000', 19, 'NOT NULL constraint failed: notes.words'], 'constraint data'],
    [['23505', 7, 'ERROR: duplicate key value'], 'unique constraint data'],
    [['22001', 1406, "Data too long for column 'x'"], 'data'],
    [['HY000', 3024, 'maximum statement execution time exceeded'], 'timeout'],
    [['70100', 1969, 'Query execution was interrupted (max_statement_time exceeded)'], 'timeout'],
    [['HY000', 1030, 'Got error 28 from storage engine'], ''],
    [['HY000', 1, 'no such table: notes'], ''],
    [['42S02', 1146, "Table 'x.notes' doesn't exist"], ''],
    [['HY000', 2006, 'MySQL server has gone away'], ''],
    [null, 'The connection is gone'], // no codes at all
] as [$info, $kind]) {
    $kind = $info === null ? '' : $kind;
    $failure = $query($info, $info === null ? 'The connection is gone' : 'SQLSTATE[' . $info[0] . ']: Some words: ' . $info[1] . ' ' . $info[2]);
    $what = json_encode($info);
    $expect($kinds($failure) === $kind, $what . ' is «' . $kinds($failure) . '»');
    // The same after Laravel read it as a deadlock by its words, within a refusal, and once more within another.
    $refusal = new StorageRejected('storage_outer', new StorageConflict('storage_inner', new DeadlockException($failure->getMessage(), 0, $failure)));
    $expect($kinds($refusal) === $kind && DatabaseFailure::leftLevel($refusal), $what . ' in a refusal is «' . $kinds($refusal) . '»');
    foreach ([TRICKY, 'secret', 'insert into'] as $private) {
        $expect(!str_contains((string) $refusal, $private), $what . ': a refusal repeats the query: ' . $refusal);
    }
    $expect($kinds(new RuntimeException(TRICKY, 0, new StoragePersistenceFailed('storage_persistence_failed', $failure))) === $kind, $what . ' in another exception');
}
$expect($kinds($query(null, 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction')) === 'busy', 'the codes read from the driver\'s message');
$expect($kinds(new RuntimeException(TRICKY)) === '', 'words alone are no failure of the database');
$plain = new RuntimeException('no database');
$expect(DatabaseFailure::withoutQuery($plain) === $plain, 'any other cause is kept as it is');

// 2. What SQLite says itself.
$path = versionedStorageFixtureTempPath('larena-storage-failure-');
try {
    $connection = versionedStorageFixtureConnection($path);
    $connection->statement('create table notes (words text not null unique)');
    $note = static fn (?string $words): bool => $connection->insert('insert into notes values (?)', [$words]);
    $note(TRICKY);
    $expect($kinds($failed(static fn () => $note(TRICKY))) === 'unique constraint data', 'the same words twice');
    $expect($kinds($failed(static fn () => $note(null))) === 'constraint data', 'no words');
    $expect($kinds($failed(static fn () => $connection->insert('insert into nowhere values (?)', [TRICKY]))) === '', 'no table');
    $other = larena_storage_mysql_connect(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'busy_timeout' => 0]);
    $connection->beginTransaction();
    $note('held');
    $locked = $failed(static fn () => $other->insert('insert into notes values (?)', ['secret']));
    $connection->rollBack();
    $expect($kinds($locked) === 'busy', 'a locked file: ' . $locked->getMessage());
    $expect($failed(static fn () => StorageTransaction::told(static fn () => throw $locked))->getMessage() === StorageTransaction::BUSY, 'and it is told as busy');

    // 3. Storage's own writes. The database fails at the query named; the values and the schema hold every word looked for.
    versionedStorageFixtureMigrate();
    $audit = new VersionedStorageFixtureAuditSink();
    $storage = versionedStorageFixtureStorage($connection, null, $audit);
    $fault = new class {
        public string $query = '';
        /** @var array{string, int, string} */
        public array $info = ['', 0, ''];
    };
    $connection->beforeExecuting(static function (string $sql, array $bindings, Connection $connection) use ($fault): void {
        if ($fault->query !== '' && str_starts_with($sql, $fault->query)) {
            $fault->query = '';
            $driver = new PDOException('SQLSTATE[' . $fault->info[0] . ']: General error: ' . $fault->info[1] . ' ' . $fault->info[2]);
            $driver->errorInfo = $fault->info;
            throw new QueryException('test', $sql, $bindings, $driver);
        }
    });
    $definition = static fn (string $id): array => ['schema_id' => $id, 'owner_package' => 'larena/storage', 'fields' => [
        ['key' => 'title', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
        ['key' => 'unique_duplicate_constraint', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
    ]];
    $schema = $storage->registerSchemaVersion($definition('notes.one'), null, 'user:1')->ref;
    $values = ['title' => TRICKY, 'unique_duplicate_constraint' => 'a secret of the client that nobody else may read'];
    $record = $storage->create('note:1', $schema, ['title' => 'Прежнее'], 'user:1');
    $with = static function (array $info, string $at, Closure $write) use ($fault, $failed): StorageRejected {
        [$fault->info, $fault->query] = [$info, $at];
        $failure = $failed($write);
        if ($fault->query !== '' || !$failure instanceof StorageRejected) {
            throw new RuntimeException('not refused by the failure at ' . $at . ': ' . $failure->getMessage());
        }

        return $failure;
    };
    $broken = ['HY000', 1030, 'Got error 28 from storage engine'];
    $deadlock = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];
    $duplicate = ['23000', 1062, "Duplicate entry '" . $values['unique_duplicate_constraint'] . "' for key 'x'"];
    $version = 'insert into "larena_storage_record_versions"';
    $create = static fn () => $storage->create('note:2', $schema, $values, 'user:1');
    $change = static fn () => $storage->compareAndSwap('note:1', $record->ref(), $schema, $values, 'user:1');
    foreach ([
        'a schema' => ['insert into "larena_storage_schemas"', static fn () => $storage->registerSchemaVersion($definition('notes.two'), null, 'user:1'), 'storage_persistence_failed', 'storage_schema_version_conflict'],
        'a create' => [$version, $create, 'storage_persistence_failed', 'storage_record_owner_conflict'],
        'a change' => [$version, $change, 'storage_record_revision_conflict', 'storage_record_revision_conflict'],
    ] as $what => [$at, $write, $busy, $taken]) {
        foreach ([[$broken, 'storage_persistence_failed', false], [$deadlock, $busy, true], [$duplicate, $taken, false]] as [$info, $reason, $lost]) {
            $refused = $with($info, $at, $write);
            $expect($refused->reasonCode === $reason && (StorageTransaction::lost($refused) !== null) === $lost, $what . ', ' . $info[1] . ': ' . $refused->reasonCode);
            foreach ([TRICKY, $values['unique_duplicate_constraint'], 'unique_duplicate_constraint'] as $private) {
                $expect(!str_contains((string) $refused, $private), $what . ', ' . $info[1] . ': the refusal repeats the query');
            }
        }
    }

    // 4. Within a larger transaction a failure that only reads like a deadlock takes its own writes back, no more: the
    //    record's head is written when the version fails.
    foreach (['create' => $create, 'change' => $change] as $what => $write) {
        $before = $connection->table('larena_storage_record_versions')->count();
        StorageTransaction::run($connection, static function () use ($connection, $with, $broken, $version, $write, $note, $what): void {
            $note('outer ' . $what);
            StorageTransaction::assertStands($connection, $with($broken, $version, $write));
            $note('after ' . $what);
        });
        $expect($connection->transactionLevel() === 0 && $connection->table('larena_storage_record_versions')->count() === $before
            && $connection->table('larena_storage_records')->count() === 1 && $connection->table('notes')->where('words', 'like', '% ' . $what)->count() === 2,
            'a ' . $what . ' that failed inside: its writes are taken back, the others stay');
    }
    // A transaction Laravel itself left that way is not let pass.
    $left = $failed(static fn () => $connection->transaction(static function () use ($connection, $note, $query): void {
        try {
            $connection->transaction(static function () use ($note, $query): void {
                $note('half');
                throw $query(['HY000', 1030, 'Got error 28 from storage engine'], 'SQLSTATE[HY000]: General error: 1030 Got error 28 from storage engine');
            });
        } catch (Throwable $failure) {
            StorageTransaction::assertStands($connection, StoragePersistenceFailed::from($failure));
        }
    }));
    $expect(StorageTransaction::lost($left) === null && $connection->table('notes')->where('words', 'half')->doesntExist(), 'half a write is not kept');

    // 5. A change of a schema that failed is told to Audit by what it was: a conflict only when it is one.
    (require __DIR__ . '/../../database/migrations/2026_07_14_000002_create_larena_storage_schema_migration_tables.php')->up();
    $policies = new StorageSchemaEvolutionOwnerPolicyRegistry();
    $policies->seal();
    $evolution = new DatabaseStorageSchemaEvolution($connection, PropertyTypeRegistry::builtIns(), new VersionedStorageFixtureAuthorizer(),
        new AuditEventPipeline(new DefaultAuditRedactor(), [$audit]), $policies);
    $wider = $definition('notes.one');
    $wider['fields'][] = ['key' => 'more', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []];
    $plan = static fn () => $evolution->plan($schema, $wider, 'user:1');
    $told = static fn (): array => array_map(static fn ($event): mixed => $event->payload['reason_code'] ?? null, $audit->ofType('storage.schema_migration.rejected'));
    foreach ([[$broken, 'storage_persistence_failed'], [$duplicate, 'storage_schema_migration_conflict']] as [$info, $reason]) {
        $before = count($told());
        $refused = $with($info, 'insert into "larena_storage_schema_migration_plans"', $plan);
        $expect($refused->reasonCode === $reason && array_slice($told(), $before) === [$reason], 'a plan, ' . $info[1] . ': ' . $refused->reasonCode . ', Audit: ' . json_encode(array_slice($told(), $before)));
    }
    $planned = $plan();
    foreach ([[$broken, 'storage_persistence_failed'], [$duplicate, 'storage_schema_migration_conflict']] as [$info, $reason]) {
        $before = count($told());
        $refused = $with($info, 'insert into "larena_storage_schema_versions"', static fn () => $evolution->apply($planned->planRef, $planned->planHash, 'user:1'));
        $expect($refused->reasonCode === $reason && array_slice($told(), $before) === [$reason], 'an apply, ' . $info[1] . ': ' . $refused->reasonCode . ', Audit: ' . json_encode(array_slice($told(), $before)));
    }

    $expect(!str_contains(json_encode($audit->events, JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_UNICODE), 'secret'), 'Audit repeats a value');
    $expect($change()->ref()->revision === 2 && $create()->ref()->revision === 1, 'the same writes go through once the database does');
} finally {
    unlink($path);
}
echo "DatabaseFailureTest passed.\n";
