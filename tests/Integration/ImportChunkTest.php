<?php

declare(strict_types=1);

use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/mysql-disposable-database.php';
require_once __DIR__ . '/../Support/import-chunk-cases.php';

/*
 * A chunk of a file's rows is written whole or is written again, on SQLite with the database's failures put in its way. Two
 * workers and real locks are the MySQL twin's (ImportChunkMySqlTest).
 */
$said = importChunkFolder(static fn (string $folder): string => importChunkFailureCases(static function (int $case) use ($folder): ImportChunkWorld {
    // The settings that keep an import's progress take no database in memory.
    touch($path = $folder . '/storage-' . $case . '.sqlite');
    $connection = larena_storage_mysql_connect(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);

    return importChunkInstall($connection, new SqliteStorageViewDdl($connection), $folder);
}));
echo "ImportChunkTest passed.\n" . $said . "\n";
