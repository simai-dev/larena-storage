<?php

declare(strict_types=1);

use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Core\Contracts\OperationAccessGate;
use Larena\Core\Contracts\OperationAuditRecorder;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDecision;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Contracts\OperationResult;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Core\Registry\CoreOperationProvider;
use Larena\Core\Registry\DeclaredOperationRegistry;
use Larena\Core\Runtime\CatalogOperationHandler;
use Larena\Core\Runtime\ConnectionOperationTransactionBoundary;
use Larena\Core\Runtime\OperationHandlerCatalog;
use Larena\Core\Runtime\RegistryOperationRuntime;
use Larena\Core\Runtime\SyncOperationRuntime;
use Larena\Core\Runtime\UndeclaredCapabilityGate;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Contracts\StorageRecordVersionRef;
use Larena\Storage\Exceptions\LocalizedValueRejected;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Registry\StorageOperationProvider;
use Larena\Storage\Runtime\DatabaseLocalizedValues;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\Runtime\VersionedStorage;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * G6 of the Larena server «Clients»: a schema whose definition says `reason_required` refuses every change of its
 * records without a reason, with no larena/admin and no screen declared (the server runs without the admin, G2) — update, archive, restore, «make main», import, and the storage.record.update
 * operation (REST) — with storage_record_reason_required, writing nothing; with a reason each goes through. Another
 * schema changes as before. And a required field holding '' (Property turns spaces alone into it) is empty on every
 * write path: create, update, import, a translation.
 */

final class ReasonRequiredGate implements OperationAccessGate
{
    public function decideAccess(OperationDescriptor $descriptor, OperationContext $context): OperationDecision
    {
        return OperationDecision::allowed(OperationExecutionMode::Sync);
    }
}

final class ReasonRequiredAudit implements OperationAuditRecorder
{
    public function recordDecision(OperationDescriptor $descriptor, OperationContext $context, OperationDecision $decision, string $phase): array
    {
        return ['phase' => $phase];
    }

    public function recordResult(OperationDescriptor $descriptor, OperationContext $context, OperationResult $result, string $phase): array
    {
        return ['phase' => $phase];
    }
}

$path = versionedStorageFixtureTempPath('larena-storage-reason-required-');
$expect = versionedStorageFixtureExpect(...);
$refused = static function (callable $call, string $code, string $message) use ($expect): void {
    try {
        $call();
    } catch (StorageRejected $exception) {
        $expect($exception->reasonCode === $code, $message . ': ' . $exception->reasonCode);

        return;
    }
    throw new RuntimeException($message . ': not refused');
};

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    (require __DIR__ . '/../../database/migrations/platform/2026_09_28_000001_create_larena_storage_localized_values_table.php')->up();
    $audit = new VersionedStorageFixtureAuditSink();
    // The plain storage, as a server without larena/admin builds it: no screens, no registry of them.
    $expect(!class_exists(\Larena\Admin\Record\AdminRecordLayoutStore::class, false), 'nothing of the admin is loaded');
    $storage = new VersionedStorage(
        $connection,
        PropertyTypeRegistry::builtIns(),
        new VersionedStorageFixtureAuthorizer(),
        new AuditEventPipeline(new DefaultAuditRedactor(), [$audit]),
    );
    $fields = [
        ['key' => 'name', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'admin', 'constraints' => [], 'localized' => true],
        ['key' => 'main', 'type' => 'boolean', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
        ['key' => 'client', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
    ];
    // The flag is the schema's own: in its definition, kept only when true (a definition without it hashes as before).
    $refused(static fn () => $storage->registerSchemaVersion(['schema_id' => 'server_registration.bad', 'owner_package' => 'larena/server-registration', 'fields' => $fields, 'reason_required' => 'yes'], null, 'user:1'),
        'storage_schema_definition_unknown_key', 'a reason_required that is not true or false');
    $registered = $storage->registerSchemaVersion(['schema_id' => 'server_registration.client', 'owner_package' => 'larena/server-registration', 'fields' => $fields, 'reason_required' => true], null, 'user:1');
    $schema = $registered->ref;
    $notesVersion = $storage->registerSchemaVersion(['schema_id' => 'server_registration.note', 'owner_package' => 'larena/server-registration', 'fields' => $fields, 'reason_required' => false], null, 'user:1');
    $notes = $notesVersion->ref;
    $expect($registered->reasonRequired && $storage->schemaVersion($schema)->reasonRequired && !$storage->schemaVersion($notes)->reasonRequired, 'the flag is read back from the stored definition');
    $stored = static fn (string $schemaId): string => (string) $connection->table('larena_storage_schema_versions')->where('schema_id', $schemaId)->value('definition');
    $expect(str_contains($stored('server_registration.client'), '"reason_required":true') && !str_contains($stored('server_registration.note'), 'reason_required'),
        'only true is stored, so a definition without the flag hashes as before');

    // 1. Creating needs no reason; every change does.
    $a = $storage->create('client:a', $schema, ['name' => 'ООО Альфа', 'main' => true, 'client' => 'g'], 'user:1');
    $b = $storage->create('client:b', $schema, ['name' => 'ООО Бета', 'main' => false, 'client' => 'g'], 'user:1');
    $versionsBefore = $connection->table('larena_storage_record_versions')->count();
    $refused(static fn () => $storage->compareAndSwap('client:a', $a->ref(), $schema, ['name' => 'ООО Альфа-2'], 'user:1'), 'storage_record_reason_required', 'an update without a reason');
    $refused(static fn () => $storage->transition('client:a', $a->ref(), $schema, $a->version->values, 'delete', 'user:1'), 'storage_record_reason_required', 'an archive without a reason');
    $refused(static fn () => $storage->switchPrimary($schema, 'main', $a->ref(), $b->ref(), 'user:1', 'client'), 'storage_record_reason_required', '«make main» without a reason');
    $refused(static fn () => $storage->importRecord('client:c', $schema, null, [['name' => 'ООО Гамма']], false, 'system:import'), 'storage_record_reason_required', 'an import without a reason');
    $refused(static fn () => $storage->compareAndSwap('client:a', $a->ref(), $schema, ['name' => 'x'], 'user:1', reason: '   '), 'storage_record_reason_invalid', 'a blank reason is no reason');
    $expect($connection->table('larena_storage_record_versions')->count() === $versionsBefore, 'the refused changes wrote nothing');

    // With a reason each goes through.
    $updated = $storage->compareAndSwap('client:a', $a->ref(), $schema, ['name' => 'ООО Альфа-2', 'main' => true, 'client' => 'g'], 'user:1', reason: 'Письмо клиента');
    [, $bMain] = $storage->switchPrimary($schema, 'main', $updated->ref(), $b->ref(), 'user:1', 'client', reason: 'Основное — Бета');
    $archived = $storage->transition('client:b', $bMain->ref(), $schema, $bMain->version->values, 'delete', 'user:1', reason: 'Дубль');
    $refused(static fn () => $storage->transition('client:b', $archived->ref(), $schema, $archived->version->values, 'restore', 'user:1'), 'storage_record_reason_required', 'a restore without a reason');
    $storage->transition('client:b', $archived->ref(), $schema, $archived->version->values, 'restore', 'user:1', reason: 'По ошибке');
    $storage->importRecord('client:c', $schema, null, [['name' => 'ООО Гамма']], false, 'system:import', reason: 'Перенос');
    $expect(count($audit->ofType('storage.record.imported')) === 1, 'the import with a reason is written');

    // Another schema changes as before.
    $note = $storage->create('note:1', $notes, ['name' => 'Заметка'], 'user:1');
    $storage->compareAndSwap('note:1', $note->ref(), $notes, ['name' => 'Заметка-2'], 'user:1');

    // 2. The storage.record.update operation (REST): no reason — refused; a reason — written, in the Audit event.
    $registry = DeclaredOperationRegistry::fromProviders([new CoreOperationProvider(), new StorageOperationProvider()]);
    $catalog = new OperationHandlerCatalog();
    $catalog->register('storage.handler.record', static fn (): RecordOperationHandlers => new RecordOperationHandlers($storage));
    $handler = new CatalogOperationHandler($registry, $catalog);
    $runtime = new RegistryOperationRuntime($registry, new SyncOperationRuntime(new ReasonRequiredGate(), new UndeclaredCapabilityGate(), new ReasonRequiredAudit(), $handler, new ConnectionOperationTransactionBoundary($connection)), $handler);
    $head = static fn (string $owner): StorageRecordVersionRef => $storage->readAdminCurrentVersion('server_registration.client', $owner, 'user:1')->ref;
    $input = static fn (array $extra = []): array => array_replace(['schema_id' => 'server_registration.client', 'schema_version' => $schema->version, 'owner_ref' => 'client:c',
        'record_id' => $head('client:c')->recordId, 'expected_revision' => $head('client:c')->revision, 'values' => ['name' => 'ООО Гамма-2']], $extra);
    $context = static fn (array $metadata): OperationContext => new OperationContext('user:1', 'correlation-' . bin2hex(random_bytes(4)), metadata: $metadata);
    $without = $runtime->execute('storage.record.update', $context($input()));
    $expect(!$without->successful() && $head('client:c')->revision === 1, 'REST without a reason is refused: ' . json_encode($without->runtimeTrace));
    // The handler's refusal behind it, as the runtime hides it (handler_failed).
    $records = new RecordOperationHandlers($storage);
    $refused(static fn () => $records->handle(RecordOperationHandlers::descriptors()['storage.record.update'], $context($input())), 'storage_record_reason_required', 'the operation without a reason');
    $with = $runtime->execute('storage.record.update', $context($input(['reason' => 'Клиент сменил название'])));
    $expect($with->successful() && $head('client:c')->revision === 2, 'REST with a reason: ' . json_encode($with->runtimeTrace));
    $events = $audit->ofType('storage.record.updated');
    $expect(end($events)->payload['reason'] === 'Клиент сменил название', 'the operation\'s reason is in the Audit event');

    // 3. A required field holding '' is empty on every path (the reason given, so only the value is refused).
    $refused(static fn () => $storage->create('client:e', $schema, ['name' => ''], 'user:1'), 'storage_record_required_field_missing', 'create with an empty name');
    $refused(static fn () => $storage->compareAndSwap('client:c', $head('client:c'), $schema, ['name' => ''], 'user:1', reason: 'x'), 'storage_record_required_field_missing', 'update with an empty name');
    $refused(static fn () => $storage->importRecord('client:e', $schema, null, [['name' => '']], false, 'system:import', reason: 'x'), 'storage_record_required_field_missing', 'import with an empty name');
    $refused(static fn () => $records->handle(RecordOperationHandlers::descriptors()['storage.record.update'], $context($input(['reason' => 'x', 'values' => ['name' => '']]))),
        'storage_record_required_field_missing', 'the operation with an empty name');
    $translations = new DatabaseLocalizedValues($connection);
    try {
        $translations->write('server_registration.client', $head('client:c')->recordId, $head('client:c')->revision, 'en', ['name' => ''], ['name'], 'user:1');
        throw new RuntimeException('an empty translation of a required field was written');
    } catch (LocalizedValueRejected $exception) {
        $expect($exception->reasonCode === 'value_invalid', 'an empty translation: ' . $exception->reasonCode);
    }
    $translations->write('server_registration.client', $head('client:c')->recordId, $head('client:c')->revision, 'en', ['name' => 'Gamma'], ['name'], 'user:1');

    echo "VersionedStorageReasonRequiredTest passed.\n";
} finally {
    @unlink($path);
}
