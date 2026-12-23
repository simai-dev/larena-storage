<?php

declare(strict_types=1);

use Larena\Storage\View\MySqlStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/mysql-disposable-database.php';
require_once __DIR__ . '/../Support/schema-list-scope-cases.php';

/*
 * The scope a page names to the list of a declared schema, on a throwaway MySQL database (opt-in): the database compares
 * names in its own collation, so the port takes the exact name alone. Without the opt-in or the server's address nothing is
 * checked, and the answer is 77 («not run»), never a success; that is why `composer test` runs the SQLite twin only.
 */

if (!filter_var((string) getenv('LARENA_STORAGE_SCHEMA_LIST_MYSQL_TEST'), FILTER_VALIDATE_BOOL)) {
    echo "StorageSchemaListScopeMySqlTest: НЕ ЗАПУСКАЛОСЬ (нужен LARENA_STORAGE_SCHEMA_LIST_MYSQL_TEST=1).\n";
    exit(77);
}
if (!is_file(larena_storage_mysql_env_file())) {
    echo "StorageSchemaListScopeMySqlTest: НЕ ЗАПУСКАЛОСЬ (нет адреса MySQL).\n";
    exit(77);
}

$database = larena_storage_mysql_disposable_database('larena_storage_schema_list_test_');
try {
    $connection = larena_storage_mysql_connect($database['config']);
    $found = schemaListScopeCases($connection, new MySqlStorageViewDdl($connection));
    // What the check is about: this database takes a name in capitals for the site's own.
    storageViewExpect($found['site:main'] > 0 && $found['site:MAIN'] === $found['site:main'] && $found['Site:main'] === $found['site:main'],
        'the database compares names without regard to case: ' . json_encode($found, JSON_UNESCAPED_UNICODE));
    echo 'Names the database itself takes for a list of «Main»: ' . json_encode(array_filter($found), JSON_UNESCAPED_UNICODE) . "\n";
    echo "StorageSchemaListScopeMySqlTest passed.\n";
} finally {
    $database['drop']();
}
