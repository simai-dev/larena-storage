<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Larena\Storage\Exceptions\DatabaseFailure;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\StorageTransaction;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/mysql-disposable-database.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * A failure inside a larger transaction on a real MySQL (opt-in), with the words of a deadlock in a value: the record's head
 * goes back with its version, what was written around it stays. The pair of DatabaseFailureTest, 4.
 * The database is the caller's own, named larena_storage_race_test_…, in the variables
 * LARENA_STORAGE_RACE_MYSQL_{HOST,PORT,DATABASE,USERNAME,PASSWORD}; it must be empty and is left empty.
 * Without the variables nothing is checked, and the answer is 77 («not run»), never a success.
 */
$given = [];
foreach (['HOST', 'PORT', 'DATABASE', 'USERNAME', 'PASSWORD'] as $name) {
    $value = getenv('LARENA_STORAGE_RACE_MYSQL_' . $name);
    if ($value === false || ($value === '' && $name !== 'PASSWORD')) {
        echo "DatabaseFailureMySqlTest: НЕ ЗАПУСКАЛОСЬ (нужны LARENA_STORAGE_RACE_MYSQL_* отдельной пустой базы).\n";
        exit(77);
    }
    $given[strtolower($name)] = $value;
}
larena_storage_mysql_expect(preg_match('/^larena_storage_race_test_[a-z0-9_]{1,30}$/D', $given['database']) === 1, 'storage_race_mysql_database_name_invalid');

$connect = static fn (): Connection => larena_storage_mysql_connect(['driver' => 'mysql', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true] + $given);
try {
    $connection = $connect();
    $connection->getPdo();
} catch (PDOException $failure) {
    // The server's own words name the account.
    throw new RuntimeException('storage_mysql_connection_failed_' . $failure->getCode());
}
larena_storage_mysql_expect($connection->select('SHOW FULL TABLES') === [], 'storage_race_mysql_database_not_empty');
const TRICKY_WORDS = 'Deadlock found when trying to get lock; deadlock detected; Lock wait timeout exceeded; try restarting transaction';
try {
    versionedStorageFixtureMigrate();
    $connection->statement('create table notes (words varchar(190) not null)');
    $note = static fn (string $words): bool => $connection->insert('insert into notes values (?)', [$words]);
    $storage = versionedStorageFixtureStorage($connection);
    $schema = $storage->registerSchemaVersion(['schema_id' => 'notes.one', 'owner_package' => 'larena/storage', 'fields' => [
        ['key' => 'title', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
    ]], null, 'user:1')->ref;
    $record = $storage->create('note:1', $schema, ['title' => 'Прежнее'], 'user:1');
    $values = ['title' => TRICKY_WORDS];
    $writes = [
        'create' => static fn () => $storage->create('note:2', $schema, $values, 'user:1'),
        'change' => static fn () => $storage->compareAndSwap('note:1', $record->ref(), $schema, $values, 'user:1'),
    ];
    // The database itself refuses the version: a constraint of the table (3819), and a full disk said for it (1030).
    $versions = 'larena_storage_record_versions';
    $full = new ArrayObject([false]);
    $connection->beforeExecuting(static function (string $sql, array $bindings) use ($full, $versions): void {
        if ($full[0] && str_starts_with($sql, 'insert into `' . $versions . '`')) {
            $driver = new PDOException('SQLSTATE[HY000]: General error: 1030 Got error 28 from storage engine');
            $driver->errorInfo = ['HY000', 1030, 'Got error 28 from storage engine'];
            throw new QueryException('test', $sql, $bindings, $driver);
        }
    });
    foreach (['constraint', 'full disk'] as $kind) {
        if ($kind === 'constraint') {
            $connection->statement('alter table ' . $versions . " add constraint notes_words check (cast(values_json as char) not like '%Deadlock%')");
        } else {
            $connection->statement('alter table ' . $versions . ' drop check notes_words');
        }
        foreach ($writes as $what => $write) {
            $full[0] = $kind === 'full disk';
            $heads = $connection->table('larena_storage_records')->orderBy('record_id')->get()->toJson();
            StorageTransaction::run($connection, static function () use ($connection, $note, $write, $what, $kind): void {
                $note('outer ' . $what . ' ' . $kind);
                try {
                    $write();
                } catch (StorageRejected $refused) {
                    larena_storage_mysql_expect(($refused->reasonCode === 'storage_persistence_failed') === ($kind === 'full disk') && !DatabaseFailure::isBusy($refused), $what . ', ' . $kind . ': another failure, ' . $refused);
                    StorageTransaction::assertStands($connection, $refused);
                    $note('after ' . $what . ' ' . $kind);

                    return;
                }
                throw new RuntimeException($what . ', ' . $kind . ': the write went through');
            });
            $full[0] = false;
            larena_storage_mysql_expect($connection->transactionLevel() === 0 && $connection->table('larena_storage_records')->orderBy('record_id')->get()->toJson() === $heads
                && $connection->table($versions)->count() === 1, $what . ', ' . $kind . ': a record is left without its version');
            larena_storage_mysql_expect($connection->table('notes')->where('words', 'like', '% ' . $what . ' ' . $kind)->count() === 2, $what . ', ' . $kind . ': the writes around it are gone');
        }
    }
    larena_storage_mysql_expect($writes['change']()->ref()->revision === 2 && $writes['create']()->ref()->revision === 1, 'the same writes go through once the database does');
    echo "DatabaseFailureMySqlTest passed.\n";
} finally {
    $connect()->getSchemaBuilder()->dropAllTables();
}
