<?php

declare(strict_types=1);

use Larena\Storage\Exceptions\StoragePersistenceFailed;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\StorageTransaction;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/mysql-disposable-database.php';

/*
 * StorageTransaction: a failure that ended the outermost transaction leaves every one inside it, whatever refusal it was
 * turned into; an ordinary refusal takes back its own write only. The deadlock is what MySQL makes of it: the transaction
 * is rolled back whole, its savepoints with it.
 */
$connection = larena_storage_mysql_connect(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$connection->statement('create table notes (words text)');
$note = static fn (string $words): bool => $connection->insert('insert into notes values (?)', [$words]);
$notes = static fn (): array => $connection->table('notes')->pluck('words')->all();
$deadlock = static function () use ($connection): never {
    $connection->getPdo()->rollBack();
    throw StoragePersistenceFailed::from(new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
};
$expect = static function (bool $true, string $what) use ($connection): void {
    if (!$true || $connection->transactionLevel() !== 0) {
        throw new RuntimeException($what . ' (transaction level ' . $connection->transactionLevel() . ')');
    }
};
$told = static function (Closure $write): ?Throwable {
    try {
        $write();
    } catch (Throwable $failure) {
        return $failure;
    }

    return null;
};

// Three levels: the caller is told what the innermost write was told.
$failure = $told(static fn () => StorageTransaction::run($connection, static function () use ($connection, $note, $deadlock): void {
    $note('outer');
    StorageTransaction::run($connection, static fn () => StorageTransaction::run($connection, $deadlock));
}));
$expect($failure instanceof StoragePersistenceFailed && StorageTransaction::lost($failure) !== null && $notes() === [], 'a deadlock three levels down');

// Whoever lets a failure pass inside a transaction does not let this one.
$failure = $told(static fn () => StorageTransaction::run($connection, static function () use ($connection, $note, $deadlock): void {
    $note('before');
    try {
        StorageTransaction::run($connection, $deadlock);
    } catch (StorageRejected $refused) {
        StorageTransaction::assertStands($connection, $refused);
    }
    $note('after');
}));
$expect($failure instanceof StoragePersistenceFailed && $notes() === [], 'a deadlock let pass');
// Outside any transaction it is the caller's to let pass.
$expect($told(static fn () => StorageTransaction::assertStands($connection, $failure)) === null, 'a failure with no transaction left');

// An ordinary refusal takes back its own write.
StorageTransaction::run($connection, static function () use ($connection, $note): void {
    $note('kept');
    try {
        StorageTransaction::run($connection, static function () use ($note): void {
            $note('taken back');
            throw new StorageRejected('storage_value_rejected');
        });
    } catch (StorageRejected $refused) {
        StorageTransaction::assertStands($connection, $refused);
    }
});
$expect($notes() === ['kept'], 'an ordinary refusal: ' . json_encode($notes()));
echo "StorageTransactionTest passed.\n";
