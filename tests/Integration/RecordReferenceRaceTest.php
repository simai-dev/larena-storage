<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/mysql-disposable-database.php';
require_once __DIR__ . '/../Support/record-reference-race-cases.php';

/*
 * A reference is checked together with the write, on SQLite: the rows left behind. Which write waits, and what the other one
 * is told, is the MySQL twin's (RecordReferenceRaceMySqlTest).
 */
if (!function_exists('pcntl_fork')) {
    echo "RecordReferenceRaceTest: НЕ ЗАПУСКАЛОСЬ (нет pcntl).\n";
    exit(0);
}
$path = tempnam(sys_get_temp_dir(), 'larena-storage-reference-race-');
if (!is_string($path)) {
    throw new RuntimeException('storage_reference_race_tempfile_failed');
}
try {
    $said = recordReferenceRaceCases(static function () use ($path): Connection {
        $connection = larena_storage_mysql_connect(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
        $connection->getPdo()->exec('PRAGMA busy_timeout = 5000');

        return $connection;
    }, static fn (Connection $connection): SqliteStorageViewDdl => new SqliteStorageViewDdl($connection), false);
    echo "RecordReferenceRaceTest passed.\n" . $said . "\n";
} finally {
    @unlink($path);
}
