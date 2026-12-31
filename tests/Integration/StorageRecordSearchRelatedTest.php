<?php

declare(strict_types=1);

use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';
require_once __DIR__ . '/../Support/related-record-search-cases.php';

/* A client found by its related records, on SQLite; StorageRecordSearchRelatedMySqlTest is its MySQL twin. */

$path = versionedStorageFixtureTempPath('larena-storage-related-search-');
try {
    $connection = versionedStorageFixtureConnection($path);
    relatedRecordSearchCases($connection, new SqliteStorageViewDdl($connection), versionedStorageFixtureExpect(...));
    echo "StorageRecordSearchRelatedTest passed.\n";
} finally {
    if (is_file($path)) {
        unlink($path);
    }
}
