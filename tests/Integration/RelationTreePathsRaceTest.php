<?php

declare(strict_types=1);

use Illuminate\Database\Connection;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/mysql-disposable-database.php';
require_once __DIR__ . '/../Support/relation-tree-paths-race-cases.php';

/*
 * Two people change one tree at once, on SQLite: the paths left behind. Who waits for whom is the MySQL twin's
 * (RelationTreePathsRaceMySqlTest).
 */
if (!function_exists('pcntl_fork')) {
    echo "RelationTreePathsRaceTest: НЕ ЗАПУСКАЛОСЬ (нет pcntl).\n";
    exit(0);
}
$path = tempnam(sys_get_temp_dir(), 'larena-storage-tree-race-');
if (!is_string($path)) {
    throw new RuntimeException('storage_tree_race_tempfile_failed');
}
try {
    $said = relationTreePathsRaceCases(static function () use ($path): Connection {
        $connection = larena_storage_mysql_connect(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
        $connection->getPdo()->exec('PRAGMA busy_timeout = 5000');

        return $connection;
    });
    echo "RelationTreePathsRaceTest passed.\n" . $said . "\n";
} finally {
    @unlink($path);
}
