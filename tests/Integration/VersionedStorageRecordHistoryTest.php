<?php

declare(strict_types=1);

use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Access\Runtime\AccessOperationRegistry;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Providers\StorageServiceProvider;
use Larena\Storage\Runtime\VersionedStorage;
use Symfony\Component\Yaml\Yaml;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * B4 (larena-server-registration#22): the history of a record is read by its own Access right,
 * storage.record.history.read, without the right to change the record (nor to read it).
 */

$path = versionedStorageFixtureTempPath('larena-storage-history-');
$expect = versionedStorageFixtureExpect(...);
$operation = VersionedStorage::HISTORY_READ_OPERATION;

try {
    // The operation is registered with the others, declared in access.yaml and named in both languages.
    $registry = new AccessOperationRegistry();
    (new ReflectionMethod(StorageServiceProvider::class, 'registerAccessOperations'))->invoke(null, $registry);
    $registered = null;
    foreach ($registry->all() as $descriptor) {
        // The code the server's «Clients» name (larena-server-registration#22), spelled out.
        if ($descriptor->code === 'storage.record.history.read') {
            $registered = $descriptor;
        }
    }
    $expect($registered !== null, 'the history operation is registered');
    $expect($registered->requiredGrant === 'read' && $registered->target === 'storage.record:all' && $registered->risk === 'high'
        && $registered->ownerPackage === 'larena/storage', 'the history operation is a read of storage records');
    $declared = array_column(Yaml::parseFile(__DIR__ . '/../../access.yaml')['operations'], 'code');
    $expect(in_array($operation, $declared, true), 'access.yaml declares the history operation');

    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    $storage = versionedStorageFixtureStorage($connection);
    $schema = $storage->registerSchemaVersion([
        'schema_id' => 'registration.client',
        'owner_package' => 'larena/registration',
        'fields' => [
            ['key' => 'name', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'public', 'constraints' => []],
        ],
    ], null, 'user:1')->ref;
    $write = $storage->create('client:1', $schema, ['name' => 'v1'], 'user:1');
    for ($revision = 2; $revision <= 5; $revision++) {
        $write = $storage->compareAndSwap('client:1', $write->ref(), $schema, ['name' => 'v' . $revision], 'user:' . $revision);
    }
    $recordId = $write->ref()->recordId;

    // A reader with the history right only: no read, no update.
    $historyOnly = new VersionedStorageFixtureAuthorizer([$operation]);
    $reader = versionedStorageFixtureStorage($connection, $historyOnly);
    $page = $reader->readRecordHistory('registration.client', $recordId, 'user:auditor', limit: 2);
    $expect(array_map(static fn ($v): int => $v->ref->revision, $page->versions) === [5, 4] && $page->before === 4, 'the first page is the newest two');
    $expect($page->versions[0]->values === ['name' => 'v5'] && $page->versions[0]->createdBy === 'user:5' && $page->versions[0]->operation === 'update', 'a version carries its values, author and operation');
    $page = $reader->readRecordHistory('registration.client', $recordId, 'user:auditor', before: $page->before, limit: 2);
    $expect(array_map(static fn ($v): int => $v->ref->revision, $page->versions) === [3, 2] && $page->before === 2, 'the second page continues below');
    $page = $reader->readRecordHistory('registration.client', $recordId, 'user:auditor', before: $page->before, limit: 2);
    $expect(array_map(static fn ($v): int => $v->ref->revision, $page->versions) === [1] && $page->before === null, 'the last page ends the history');
    $expect(array_values(array_unique($historyOnly->asked)) === [$operation], 'reading the history asks only the history right');

    // The history right does not let a reader change the record or read it otherwise.
    try {
        $reader->compareAndSwap('client:1', $write->ref(), $schema, ['name' => 'nope'], 'user:auditor');
        throw new RuntimeException('a history reader changed the record');
    } catch (AccessMutationRejected) {
    }
    try {
        $reader->readAdminCurrentVersion('registration.client', 'client:1', 'user:auditor');
        throw new RuntimeException('a history reader read the record by storage.record.read');
    } catch (AccessMutationRejected) {
    }

    // Read and update rights without the history right: the history is refused.
    $editor = versionedStorageFixtureStorage($connection, new VersionedStorageFixtureAuthorizer(['storage.record.read', 'storage.record.update']));
    try {
        $editor->readRecordHistory('registration.client', $recordId, 'user:editor');
        throw new RuntimeException('the history was read without its right');
    } catch (AccessMutationRejected) {
    }

    // Bad input and an unknown record.
    foreach ([
        ['storage_record_history_invalid', 'not-a-record', null, 20],
        ['storage_record_history_invalid', $recordId, null, 0],
        ['storage_record_history_invalid', $recordId, null, 101],
        ['storage_record_history_invalid', $recordId, 1, 20],
        ['storage_record_unknown', 'record-' . str_repeat('0', 32), null, 20],
    ] as [$code, $id, $before, $limit]) {
        try {
            $reader->readRecordHistory('registration.client', $id, 'user:auditor', $before, $limit);
            throw new RuntimeException('a bad history read was answered: ' . $code);
        } catch (StorageRejected $exception) {
            $expect($exception->reasonCode === $code, 'expected ' . $code . ', got ' . $exception->reasonCode);
        }
    }

    // A tampered version is never handed out.
    $connection->table('larena_storage_record_versions')->where('record_id', $recordId)->where('revision', 3)->update(['values_json' => '{"name":"tampered"}']);
    try {
        $reader->readRecordHistory('registration.client', $recordId, 'user:auditor');
        throw new RuntimeException('a tampered version was read');
    } catch (StorageRejected $exception) {
        $expect($exception->reasonCode === 'storage_record_values_corrupt', 'a tampered version is storage_record_values_corrupt');
    }

    echo "VersionedStorageRecordHistoryTest passed.\n";
} finally {
    @unlink($path);
}
