<?php

declare(strict_types=1);

use Illuminate\Database\Query\Builder;
use Larena\Storage\View\MySqlStorageViewDdl;
use Larena\Storage\View\StorageViewQuery;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/mysql-disposable-database.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';
require_once __DIR__ . '/../Support/related-record-search-cases.php';

/* A client found by its related records, on a throwaway MySQL database (opt-in). */

if (!filter_var((string) getenv('LARENA_STORAGE_VIEW_MYSQL_TEST'), FILTER_VALIDATE_BOOL)) {
    echo "StorageRecordSearchRelatedMySqlTest skipped (explicit opt-in required).\n";
    exit(0);
}
$database = larena_storage_mysql_disposable_database('larena_storage_view_test_');
try {
    $connection = larena_storage_mysql_connect($database['config']);
    relatedRecordSearchCases($connection, new MySqlStorageViewDdl($connection), versionedStorageFixtureExpect(...));
    // A page that ran out of the time to count its rows is read without the count, whole.
    $slow = new StorageViewQuery($connection, 'larena_storage_records', static function (Builder $where): void {
        $where->where('v.schema_id', '=', 'registration.legal_entity')->whereRaw('(select count(*) from larena_storage_records as a join larena_storage_records as b on a.record_id > b.record_id where a.current_hash > b.current_hash and b.owner_ref < v.owner_ref) >= 0');
    }, []);
    $known = $slow->counting(10_000_000);
    versionedStorageFixtureExpect(count($known->page(5)) === 1 && $known->knownTotal() === 1, 'counted with the page');
    $hurried = $slow->counting(20);
    versionedStorageFixtureExpect(count($hurried->page(5)) === 1 && $hurried->knownTotal() === null, 'past its time the page comes without the count');
    echo "StorageRecordSearchRelatedMySqlTest passed.\n";
} finally {
    $database['drop']();
}
