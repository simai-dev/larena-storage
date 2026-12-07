<?php

declare(strict_types=1);

use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StorageRejected;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * G7 of the Larena server «Clients»: an import writes the Audit event storage.record.imported for each record, keeps
 * the owner ref it is given (the source's own id, `client:cli_…`), and the same import again is the record as it is,
 * with nothing written, while another record under that owner ref is a conflict.
 */

$path = versionedStorageFixtureTempPath('larena-storage-import-');
$expect = versionedStorageFixtureExpect(...);
$conflict = static function (callable $call, string $code, string $message) use ($expect): void {
    try {
        $call();
    } catch (StorageConflict|StorageRejected $exception) {
        $expect($exception->reasonCode === $code, $message . ': ' . $exception->reasonCode);

        return;
    }
    throw new RuntimeException($message . ': not refused');
};

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    $audit = new VersionedStorageFixtureAuditSink();
    $storage = versionedStorageFixtureStorage($connection, audit: $audit);
    $schema = $storage->registerSchemaVersion([
        'schema_id' => 'server_registration.client',
        'owner_package' => 'larena/server-registration',
        'fields' => [
            ['key' => 'name', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'admin', 'constraints' => []],
            ['key' => 'email', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
        ],
    ], null, 'user:1')->ref;

    // 1. The source's own id as the owner ref, a new record id, one Audit event in the import's transaction.
    $imported = $storage->importRecord('client:cli_0123456789abcdef', $schema, null, [['name' => 'ООО Ромашка'], ['name' => 'ООО «Ромашка»', 'email' => 'a@example.test']], false, 'system:import', reason: 'Перенос из таблиц сервера');
    $recordId = $imported->ref()->recordId;
    $expect(preg_match('/^record-[0-9a-f]{32}$/', $recordId) === 1 && $imported->ref()->revision === 2, 'a new record id, two revisions');
    $events = $audit->ofType('storage.record.imported');
    $expect(count($events) === 1, 'one imported event');
    $expect($events[0]->payload['record_id'] === $recordId && $events[0]->payload['record_revision'] === 2 && $events[0]->payload['owner_ref'] === 'client:cli_0123456789abcdef'
        && $events[0]->payload['archived'] === false && $events[0]->payload['reason'] === 'Перенос из таблиц сервера' && $events[0]->actor === 'system:import',
        'the event: ' . json_encode($events[0]->payload, JSON_UNESCAPED_UNICODE));
    $expect($storage->readAdminCurrentVersion('server_registration.client', 'client:cli_0123456789abcdef', 'user:1')?->ref->recordId === $recordId, 'found by the source id');

    // 2. The same import again: the record as it is, nothing written, no event.
    $versionsBefore = $connection->table('larena_storage_record_versions')->count();
    $again = $storage->importRecord('client:cli_0123456789abcdef', $schema, null, [['name' => 'ООО Ромашка'], ['name' => 'ООО «Ромашка»', 'email' => 'a@example.test']], false, 'system:import');
    $expect($again->ref()->recordId === $recordId && $again->ref()->revision === 2, 'the same import is the same record');
    $expect($connection->table('larena_storage_record_versions')->count() === $versionsBefore && count($audit->ofType('storage.record.imported')) === 1, 'nothing written again');

    // 3. Another record under that owner ref: other values, other versions, archived, another id.
    foreach ([
        'other values' => [[['name' => 'ООО Ромашка'], ['name' => 'ООО Лютик']], false, null],
        'other versions' => [[['name' => 'ООО «Ромашка»', 'email' => 'a@example.test']], false, null],
        'archived' => [[['name' => 'ООО Ромашка'], ['name' => 'ООО «Ромашка»', 'email' => 'a@example.test']], true, null],
        'another id' => [[['name' => 'ООО Ромашка'], ['name' => 'ООО «Ромашка»', 'email' => 'a@example.test']], false, 'record-' . str_repeat('a', 32)],
    ] as $case => [$versions, $archived, $id]) {
        $conflict(static fn () => $storage->importRecord('client:cli_0123456789abcdef', $schema, $id, $versions, $archived, 'system:import'), 'storage_record_import_owner_taken', $case);
    }
    $expect($connection->table('larena_storage_record_versions')->count() === $versionsBefore, 'the conflicts wrote nothing');

    // 4. A given id (a SitePack's): kept; taken by another owner ref is import_id_taken as before.
    $given = 'record-' . str_repeat('b', 32);
    $archivedImport = $storage->importRecord('client:cli_fedcba9876543210', $schema, $given, [['name' => 'ИП Иванов'], ['name' => 'ИП Иванов']], true, 'system:import');
    $expect($archivedImport->ref()->recordId === $given && $archivedImport->version->operation === 'delete', 'a given id, archived');
    $expect($audit->ofType('storage.record.imported')[1]->payload['archived'] === true && !isset($audit->ofType('storage.record.imported')[1]->payload['reason']), 'archived, no reason key');
    $conflict(static fn () => $storage->importRecord('client:cli_other', $schema, $given, [['name' => 'x']], false, 'system:import'), 'storage_record_import_id_taken', 'a taken id');
    $conflict(static fn () => $storage->importRecord('client:cli_bad', $schema, 'cli_0123', [['name' => 'x']], false, 'system:import'), 'storage_record_import_invalid', 'a bad id');

    // 5. Audit refuses the event: nothing of the import stays.
    $failing = versionedStorageFixtureStorage($connection, audit: new VersionedStorageFixtureAuditSink(['storage.record.imported']));
    $before = $connection->table('larena_storage_records')->count();
    try {
        $failing->importRecord('client:cli_audit', $schema, null, [['name' => 'x']], false, 'system:import');
        throw new RuntimeException('an import whose Audit failed was committed');
    } catch (\Larena\Storage\Exceptions\StoragePersistenceFailed) {
    }
    $expect($connection->table('larena_storage_records')->count() === $before, 'the refused import left a record');

    echo "VersionedStorageImportRecordTest passed.\n";
} finally {
    @unlink($path);
}
