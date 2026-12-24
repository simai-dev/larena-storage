<?php

declare(strict_types=1);

use Illuminate\Database\Connection;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/rest-lock-wait-cases.php';

/*
 * A request over REST while another connection holds the database, on SQLite, which locks the whole file: 503
 * `database_busy`, nothing of it stays, the same Idempotency-Key works afterwards. The wait itself, and a held record
 * or row, only a real MySQL shows: RestLockWaitMySqlTest.
 */
$path = versionedStorageFixtureTempPath('larena-storage-rest-lock-wait-');
try {
    restLockWaitCases(static function () use ($path): Connection {
        $connection = versionedStorageFixtureConnection($path);
        $connection->statement('PRAGMA busy_timeout = 50');

        return $connection;
    }, false);
    echo "RestLockWaitTest passed.\n";
} finally {
    @unlink($path);
}
