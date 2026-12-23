<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Larena\Storage\View\MySqlStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/mysql-disposable-database.php';
require_once __DIR__ . '/../Support/schema-related-race-cases.php';

/*
 * Two people at once over a card's related list, on a real MySQL (opt-in): two «main» entities of one client, and a client
 * archived while an entity is added from its card. The database is the caller's own, named larena_storage_race_test_…, in
 * the variables LARENA_STORAGE_RACE_MYSQL_{HOST,PORT,DATABASE,USERNAME,PASSWORD}; it must be empty and is left empty.
 * Without the variables nothing is checked, and the answer is 77 («not run»), never a success.
 */
$given = [];
foreach (['HOST', 'PORT', 'DATABASE', 'USERNAME', 'PASSWORD'] as $name) {
    $value = getenv('LARENA_STORAGE_RACE_MYSQL_' . $name);
    if ($value === false || ($value === '' && $name !== 'PASSWORD')) {
        echo "StorageSchemaRelatedRaceMySqlTest: НЕ ЗАПУСКАЛОСЬ (нужны LARENA_STORAGE_RACE_MYSQL_* отдельной пустой базы).\n";
        exit(77);
    }
    $given[strtolower($name)] = $value;
}
if (!function_exists('pcntl_fork')) {
    echo "StorageSchemaRelatedRaceMySqlTest: НЕ ЗАПУСКАЛОСЬ (нет pcntl).\n";
    exit(77);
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
try {
    $said = schemaRelatedRaceCases($connect, static fn (Connection $connection): MySqlStorageViewDdl => new MySqlStorageViewDdl($connection), true);
    echo "StorageSchemaRelatedRaceMySqlTest passed.\n" . $said . "\n";
} finally {
    $connect()->getSchemaBuilder()->dropAllTables();
}
