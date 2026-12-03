<?php

declare(strict_types=1);

use Larena\Storage\Contracts\StorageRecordVersionRef;
use Larena\Storage\Exceptions\StoragePersistenceFailed;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\VersionedStorage;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * B3 (larena-server-registration#22): a record change carries the reason a person gave, in the payload of its Audit
 * event, and a change whose Audit event is refused leaves nothing behind: no version, no moved head.
 */

$path = versionedStorageFixtureTempPath('larena-storage-reason-');
$expect = versionedStorageFixtureExpect(...);

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    $audit = new VersionedStorageFixtureAuditSink();
    $storage = versionedStorageFixtureStorage($connection, audit: $audit);

    $schema = $storage->registerSchemaVersion([
        'schema_id' => 'registration.client',
        'owner_package' => 'larena/registration',
        'fields' => [
            ['key' => 'name', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'public', 'constraints' => []],
            ['key' => 'email', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
        ],
    ], null, 'user:1')->ref;
    $created = $storage->create('client:1', $schema, ['name' => 'ООО Ромашка', 'email' => 'a@example.test'], 'user:1');

    // A reason is in the update's event, trimmed; the line break stays.
    $updated = $storage->compareAndSwap(
        'client:1',
        $created->ref(),
        $schema,
        ['name' => 'ООО «Ромашка»', 'email' => 'a@example.test'],
        'user:1',
        reason: "  Клиент прислал письмо:\r\nисправить название  ",
    );
    $events = $audit->ofType('storage.record.updated');
    $expect(count($events) === 1, 'the update wrote one Audit event');
    $expect(($events[0]->payload['reason'] ?? null) === "Клиент прислал письмо:\nисправить название", 'the reason is in the update event, trimmed');
    $expect($events[0]->payload['record_revision'] === 2, 'the event names the written revision');

    // No reason: the payload is as it was before reasons, without the key.
    $updatedAgain = $storage->compareAndSwap('client:1', $updated->ref(), $schema, ['name' => 'ООО «Ромашка»', 'email' => 'b@example.test'], 'user:1');
    $events = $audit->ofType('storage.record.updated');
    $expect(count($events) === 2 && !array_key_exists('reason', $events[1]->payload), 'no reason leaves no reason key');

    // A transition carries its reason too.
    $archived = $storage->transition('client:1', $updatedAgain->ref(), $schema, ['name' => 'ООО «Ромашка»', 'email' => 'b@example.test'], 'delete', 'user:1', reason: 'Дубль клиента 42');
    $events = $audit->ofType('storage.record.deleted');
    $expect(count($events) === 1 && $events[0]->payload['reason'] === 'Дубль клиента 42', 'the archive event carries its reason');
    $restored = $storage->transition('client:1', $archived->ref(), $schema, ['name' => 'ООО «Ромашка»', 'email' => 'b@example.test'], 'restore', 'user:1', reason: 'Архивировали по ошибке');
    $events = $audit->ofType('storage.record.restored');
    $expect(count($events) === 1 && $events[0]->payload['reason'] === 'Архивировали по ошибке', 'the restore event carries its reason');

    // A bad reason is refused before anything is written or asked.
    $versionsBefore = $connection->table('larena_storage_record_versions')->count();
    foreach (['', "   \n ", str_repeat('я', VersionedStorage::CHANGE_REASON_MAX + 1), "bell\x07", "tab\tinside", "\xff\xfe"] as $bad) {
        try {
            $storage->compareAndSwap('client:1', $restored->ref(), $schema, ['name' => 'x', 'email' => 'x@example.test'], 'user:1', reason: $bad);
            throw new RuntimeException('a bad reason was taken: ' . bin2hex($bad));
        } catch (StorageRejected $exception) {
            $expect($exception->reasonCode === 'storage_record_reason_invalid', 'a bad reason is storage_record_reason_invalid');
        }
    }
    try {
        $storage->transition('client:1', $restored->ref(), $schema, ['name' => 'x'], 'delete', 'user:1', reason: '');
        throw new RuntimeException('a transition took an empty reason');
    } catch (StorageRejected $exception) {
        $expect($exception->reasonCode === 'storage_record_reason_invalid', 'a transition refuses an empty reason');
    }
    $longest = str_repeat('я', VersionedStorage::CHANGE_REASON_MAX);
    $kept = $storage->compareAndSwap('client:1', $restored->ref(), $schema, ['name' => 'ООО «Ромашка»', 'email' => 'c@example.test'], 'user:1', reason: $longest);
    $expect($audit->ofType('storage.record.updated')[2]->payload['reason'] === $longest, 'a reason of the longest length is kept whole');
    $expect($connection->table('larena_storage_record_versions')->count() === $versionsBefore + 1, 'only the good write made a version');

    // Audit refuses the event: the write is undone, whichever of the record writes it is.
    foreach ([
        'storage.record.updated' => static fn (VersionedStorage $failing, StorageRecordVersionRef $ref) => $failing->compareAndSwap('client:1', $ref, $schema, ['name' => 'AUDIT_REFUSED', 'email' => 'c@example.test'], 'user:1', reason: 'не должно остаться'),
        'storage.record.deleted' => static fn (VersionedStorage $failing, StorageRecordVersionRef $ref) => $failing->transition('client:1', $ref, $schema, ['name' => 'AUDIT_REFUSED'], 'delete', 'user:1', reason: 'не должно остаться'),
    ] as $refusedType => $write) {
        $headBefore = (array) $connection->table('larena_storage_records')->where('record_id', $kept->ref()->recordId)->first();
        $countBefore = $connection->table('larena_storage_record_versions')->count();
        $failingAudit = new VersionedStorageFixtureAuditSink([$refusedType]);
        $failing = versionedStorageFixtureStorage($connection, audit: $failingAudit);
        try {
            $write($failing, $kept->ref());
            throw new RuntimeException($refusedType . ': a write whose Audit failed was committed');
        } catch (StoragePersistenceFailed $exception) {
            $expect($exception->reasonCode === 'storage_persistence_failed', 'an Audit failure is storage_persistence_failed');
        }
        $expect((array) $connection->table('larena_storage_records')->where('record_id', $kept->ref()->recordId)->first() === $headBefore, $refusedType . ': the head moved');
        $expect($connection->table('larena_storage_record_versions')->count() === $countBefore, $refusedType . ': a version stayed');
        $expect($failingAudit->events === [], $refusedType . ': an Audit event stayed');
        $expect(!str_contains((string) json_encode($connection->table('larena_storage_record_versions')->pluck('values_json')->all(), JSON_UNESCAPED_UNICODE), 'AUDIT_REFUSED'), $refusedType . ': the refused values were stored');
    }

    // Inside a caller's transaction the refusal undoes the caller's other writes too.
    $failing = versionedStorageFixtureStorage($connection, audit: new VersionedStorageFixtureAuditSink(['storage.record.updated']));
    $other = $storage->create('client:2', $schema, ['name' => 'ИП Иванов'], 'user:1');
    $countBefore = $connection->table('larena_storage_record_versions')->count();
    try {
        $connection->transaction(static function () use ($storage, $failing, $other, $kept, $schema): void {
            $storage->compareAndSwap('client:2', $other->ref(), $schema, ['name' => 'ИП Иванов И. И.'], 'user:1', reason: 'первая');
            $failing->compareAndSwap('client:1', $kept->ref(), $schema, ['name' => 'AUDIT_REFUSED'], 'user:1', reason: 'вторая');
        });
        throw new RuntimeException('a caller transaction with a refused Audit event was committed');
    } catch (StoragePersistenceFailed) {
    }
    $expect($connection->table('larena_storage_record_versions')->count() === $countBefore, 'the caller transaction left a version');
    $expect((int) $connection->table('larena_storage_records')->where('record_id', $other->ref()->recordId)->value('current_revision') === 1, 'the first write of the caller transaction stayed');

    echo "VersionedStorageChangeReasonTest passed.\n";
} finally {
    @unlink($path);
}
