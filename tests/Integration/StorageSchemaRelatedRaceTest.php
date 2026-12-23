<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/mysql-disposable-database.php';
require_once __DIR__ . '/../Support/schema-related-race-cases.php';

/*
 * Two people at once over a card's related list, on SQLite: the rows left behind. Which one is refused, and in which
 * words, is the MySQL twin's (StorageSchemaRelatedRaceMySqlTest).
 */
if (!function_exists('pcntl_fork')) {
    echo "StorageSchemaRelatedRaceTest: НЕ ЗАПУСКАЛОСЬ (нет pcntl).\n";
    exit(0);
}
$path = tempnam(sys_get_temp_dir(), 'larena-storage-schema-race-');
if (!is_string($path)) {
    throw new RuntimeException('storage_schema_race_tempfile_failed');
}
try {
    $said = schemaRelatedRaceCases(static function () use ($path): Connection {
        $connection = larena_storage_mysql_connect(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
        $connection->getPdo()->exec('PRAGMA busy_timeout = 5000');

        return $connection;
    }, static fn (Connection $connection): SqliteStorageViewDdl => new SqliteStorageViewDdl($connection), false, 3);
    echo "StorageSchemaRelatedRaceTest passed.\n" . $said . "\n";
} finally {
    @unlink($path);
}
