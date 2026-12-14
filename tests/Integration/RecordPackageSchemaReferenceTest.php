<?php

declare(strict_types=1);

use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\PackageSchemas\ShortTokenSchemas;
use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\Runtime\VersionedStorage;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * record@1 pointing to a package's schema (`target_schema_id`, Servers' request 2026-12-12: a legal entity's and a
 * contact's client on the registration server):
 * 1. The schema version: the target is the schema itself or a registered schema of the same owner package; another
 *    package's schema, or one not registered, is storage_schema_record_target_invalid.
 * 2. The write: the record named is a current record of the target schema, not archived (else
 *    reference_target_unavailable); a value the change leaves as it was is not asked again.
 * 3. The access: a person limited by a short token names no record of a schema closed to it (as a target that is not
 *    there); the schema opened, the same write passes.
 * 4. The purge (owner decision on record@1): a record named by another record is never purged, archived or not; a
 *    record named only by the records purged with it is.
 * 5. Without the right to read records (security review of 1.7.91), whoever writes: a record that is there, one that is
 *    not, one archived and one of another schema are refused alike — the same exception, rule, detail and text.
 * 6. The scope: a write with a scope names only a record of that scope; a record of no scope is of none.
 * A section's storage never names a package's schema: StorageWorkbenchWriteRulesTest.
 */

$path = versionedStorageFixtureTempPath('larena-storage-record-package-reference-');
$expect = versionedStorageFixtureExpect(...);
/** @return list<string> the rules of the refused fields (`field:rule`), or the reason code */
$refusedWith = static function (callable $call, string $message): array {
    try {
        $call();
    } catch (StorageValuesRejected $exception) {
        return array_map(static fn (array $violation): string => $violation['field'] . ':' . $violation['rule'], $exception->violations);
    } catch (StorageRejected $exception) {
        return [$exception->reasonCode];
    }
    throw new RuntimeException($message . ': not refused');
};
$field = static fn (string $key, string $type, array $constraints = []): array => [
    'key' => $key, 'type' => $type, 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => $constraints,
];
$package = 'larena/server-registration';

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    $limited = 'user:cabinet_staff';
    $schemas = new ShortTokenSchemas($connection, static fn (string $actor): ?string => $actor === $limited ? 'service:cabinet' : null);
    $storage = new VersionedStorage(
        $connection,
        PropertyTypeRegistry::builtIns(),
        new VersionedStorageFixtureAuthorizer(),
        new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]),
        shortTokenSchemas: $schemas,
    );

    // 1. The schema version.
    $clients = $storage->registerSchemaVersion(['schema_id' => 'server_registration.client', 'owner_package' => $package,
        'fields' => [$field('name', 'string'), $field('parent', 'record', ['target_schema_id' => 'server_registration.client'])]], null, 'user:1')->ref;
    $entities = $storage->registerSchemaVersion(['schema_id' => 'server_registration.legal_entity', 'owner_package' => $package,
        'fields' => [$field('name', 'string'), $field('client', 'record', ['target_schema_id' => 'server_registration.client'])]], null, 'user:1')->ref;
    $expect($entities->schemaId === 'server_registration.legal_entity', 'a reference to a schema of the same package registers');
    $storage->registerSchemaVersion(['schema_id' => 'other_package.item', 'owner_package' => 'larena/other', 'fields' => [$field('name', 'string')]], null, 'user:1');
    $expect($refusedWith(static fn () => $storage->registerSchemaVersion(['schema_id' => 'server_registration.foreign', 'owner_package' => $package,
        'fields' => [$field('item', 'record', ['target_schema_id' => 'other_package.item'])]], null, 'user:1'), 'another package\'s schema')
        === [RecordWriteRules::SCHEMA_TARGET_INVALID], 'a reference to another package\'s schema is refused');
    $expect($refusedWith(static fn () => $storage->registerSchemaVersion(['schema_id' => 'server_registration.dangling', 'owner_package' => $package,
        'fields' => [$field('client', 'record', ['target_schema_id' => 'server_registration.nothing'])]], null, 'user:1'), 'a schema not registered')
        === [RecordWriteRules::SCHEMA_TARGET_INVALID], 'a reference to a schema not registered is refused');
    $expect(!$connection->table('larena_storage_schemas')->whereIn('schema_id', ['server_registration.foreign', 'server_registration.dangling'])->exists(),
        'and neither schema is written');

    // 2. The write.
    $alpha = $storage->create('client:alpha', $clients, ['name' => 'Alpha'], 'user:1');
    $entity = $storage->create('entity:alpha', $entities, ['name' => 'Alpha LLC', 'client' => $alpha->ref()->recordId], 'user:1');
    $expect($entity->version->values['client'] === $alpha->ref()->recordId, 'a record of the target schema is named');
    $expect($refusedWith(static fn () => $storage->create('entity:none', $entities, ['client' => 'record-' . str_repeat('0', 32)], 'user:1'), 'a record not there')
        === ['client:' . RecordWriteRules::REFERENCE_UNAVAILABLE], 'a record that does not exist is refused');
    $item = $storage->create('item:one', new Larena\Storage\Contracts\StorageSchemaVersionRef('other_package.item', 1), ['name' => 'One'], 'user:1');
    $expect($refusedWith(static fn () => $storage->create('entity:item', $entities, ['client' => $item->ref()->recordId], 'user:1'), 'a record of another schema')
        === ['client:' . RecordWriteRules::REFERENCE_UNAVAILABLE], 'a record of another schema is refused');
    $gamma = $storage->create('client:gamma', $clients, ['name' => 'Gamma'], 'user:1');
    $gammaArchived = $storage->transition('client:gamma', $gamma->ref(), $clients, $gamma->version->values, 'delete', 'user:1');
    $expect($refusedWith(static fn () => $storage->create('entity:gamma', $entities, ['client' => $gamma->ref()->recordId], 'user:1'), 'an archived record')
        === ['client:' . RecordWriteRules::REFERENCE_UNAVAILABLE], 'an archived record is refused');
    $beta = $storage->create('client:beta', $clients, ['name' => 'Beta', 'parent' => $alpha->ref()->recordId], 'user:1');
    $expect($beta->version->values['parent'] === $alpha->ref()->recordId, 'the same schema may be the target');

    // 3. The access.
    $schemas->open($package, 'server_registration.legal_entity');
    $expect($refusedWith(static fn () => $storage->create('entity:limited', $entities, ['name' => 'Limited', 'client' => $alpha->ref()->recordId], $limited), 'a closed target')
        === ['client:' . RecordWriteRules::REFERENCE_UNAVAILABLE], 'a person limited by a short token names no record of a schema closed to it');
    $schemas->open($package, 'server_registration.client');
    $opened = $storage->create('entity:limited', $entities, ['name' => 'Limited', 'client' => $alpha->ref()->recordId], $limited);
    $expect($opened->version->values['client'] === $alpha->ref()->recordId, 'the target opened, the same write passes');

    // 5. Without the right to read records: one answer, whatever is named.
    $noRead = new VersionedStorage($connection, PropertyTypeRegistry::builtIns(),
        new VersionedStorageFixtureAuthorizer(['storage.record.create', 'storage.record.update']),
        new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]), shortTokenSchemas: $schemas);
    $answer = static function (callable $call): string {
        try {
            $call();
        } catch (StorageValuesRejected $exception) {
            return json_encode([$exception::class, $exception->reasonCode, $exception->getMessage(), $exception->violations], JSON_THROW_ON_ERROR);
        }
        throw new RuntimeException('a reference written without the right to read');
    };
    $archivedClient = $storage->create('client:archived', $clients, ['name' => 'Archived'], 'user:1');
    $storage->transition('client:archived', $archivedClient->ref(), $clients, $archivedClient->version->values, 'delete', 'user:1');
    $answers = [];
    foreach (['there' => $beta->ref()->recordId, 'not there' => 'record-' . str_repeat('0', 32), 'archived' => $archivedClient->ref()->recordId,
        'of another schema' => $item->ref()->recordId] as $case => $named) {
        $answers[$case] = $answer(static fn () => $noRead->create('entity:no-read', $entities, ['name' => 'No read', 'client' => $named], 'user:2'));
    }
    $expect(count(array_unique($answers)) === 1, 'without the right to read, every target is answered alike: ' . json_encode($answers));
    $expect(str_contains($answers['there'], RecordWriteRules::REFERENCE_UNAVAILABLE), 'as a target that is not there');
    $expect($answers['there'] === $answer(static fn () => $storage->create('entity:none2', $entities, ['client' => 'record-' . str_repeat('0', 32)], 'user:1')),
        'the very answer a reader gets for a record that is not there');
    $entityNow = $storage->readAdminCurrentVersion('server_registration.legal_entity', 'entity:alpha', 'user:1');
    $kept = $noRead->compareAndSwap('entity:alpha', $entityNow->ref, $entities, ['name' => 'Alpha kept'] + $entityNow->values, 'user:2');
    $expect($kept->version->values['client'] === $alpha->ref()->recordId, 'a reference the change leaves as it was needs no reading');

    // 6. The scope.
    $scopedClients = $storage->registerSchemaVersion(['schema_id' => 'server_registration.scoped_client', 'owner_package' => $package,
        'fields' => [$field('larena_scope_ref', 'string'), $field('name', 'string')]], null, 'user:1')->ref;
    $scopedEntities = $storage->registerSchemaVersion(['schema_id' => 'server_registration.scoped_entity', 'owner_package' => $package,
        'fields' => [$field('larena_scope_ref', 'string'), $field('client', 'record', ['target_schema_id' => 'server_registration.scoped_client'])]], null, 'user:1')->ref;
    $ofAlpha = $storage->create('scoped:alpha', $scopedClients, ['larena_scope_ref' => 'scope:alpha', 'name' => 'A'], 'user:1');
    $ofBeta = $storage->create('scoped:beta', $scopedClients, ['larena_scope_ref' => 'scope:beta', 'name' => 'B'], 'user:1');
    $ofNone = $storage->create('scoped:none', $scopedClients, ['name' => 'None'], 'user:1');
    $inAlpha = static fn (string $named): array => ['larena_scope_ref' => 'scope:alpha', 'client' => $named];
    $expect($storage->create('scoped:a1', $scopedEntities, $inAlpha($ofAlpha->ref()->recordId), 'user:1')->version->values['client'] === $ofAlpha->ref()->recordId,
        'a record of the write\'s scope is named');
    foreach (['another scope' => $ofBeta, 'no scope' => $ofNone] as $case => $other) {
        $expect($refusedWith(static fn () => $storage->create('scoped:x', $scopedEntities, $inAlpha($other->ref()->recordId), 'user:1'), $case)
            === ['client:' . RecordWriteRules::REFERENCE_UNAVAILABLE], 'a record of ' . $case . ' is not the write\'s scope\'s');
    }

    // 4. The purge.
    $expect($refusedWith(static fn () => $storage->purge([$alpha->ref()], 'user:1'), 'a named record')
        === ['storage_record_purge_referenced'], 'a record named by another record is never purged');
    $alphaArchived = $storage->transition('client:alpha', $alpha->ref(), $clients, $alpha->version->values, 'delete', 'user:1');
    $expect($refusedWith(static fn () => $storage->purge([$alphaArchived->ref()], 'user:1'), 'a named archived record')
        === ['storage_record_purge_referenced'], 'archived, it is still not purged');
    $entityNow = $storage->readAdminCurrentVersion('server_registration.legal_entity', 'entity:alpha', 'user:1');
    $storage->compareAndSwap('entity:alpha', $entityNow->ref, $entities, ['name' => 'Alpha Ltd'] + $entityNow->values, 'user:1');
    $expect(true, 'a reference the change leaves as it was is not asked again, its target archived meanwhile');
    $expect($storage->purge([$gammaArchived->ref()], 'user:1') >= 1, 'a record nobody names is purged');
    $delta = $storage->create('client:delta', $clients, ['name' => 'Delta'], 'user:1');
    $epsilon = $storage->create('client:epsilon', $clients, ['name' => 'Epsilon', 'parent' => $delta->ref()->recordId], 'user:1');
    $expect($storage->purge([$delta->ref(), $epsilon->ref()], 'user:1') >= 2, 'a record named only by the records purged with it is purged');
    // A large purge (more than a hundred records) is the one pass over the referencing schema: the same answers.
    $many = [];
    for ($i = 0; $i < 105; $i++) {
        $many[] = $storage->create('client:many-' . $i, $clients, ['name' => 'Many ' . $i], 'user:1')->ref();
    }
    $storage->create('entity:many', $entities, ['name' => 'Many LLC', 'client' => $many[104]->recordId], 'user:1');
    $expect($refusedWith(static fn () => $storage->purge($many, 'user:1'), 'a large purge with a named record')
        === ['storage_record_purge_referenced'], 'a large purge holding a named record is refused');
    $expect($storage->purge(array_slice($many, 0, 104), 'user:1') >= 104, 'the same records but the named one are purged');

    echo "Storage record package schema references ok\n";
} finally {
    @unlink($path);
}
