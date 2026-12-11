<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Contracts\StorageRecordVersionRef;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Exceptions\StorageRuleViolations;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\SchemaEvolution\DatabaseStorageSchemaEvolution;
use Larena\Storage\SchemaEvolution\SchemaDefinitionNormalizer;
use Larena\Storage\SchemaEvolution\StorageSchemaEvolutionOwnerPolicyRegistry;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * The write rules a schema declares (larena-specs storage write rules «Состав 1»: create_only, unique, uniques,
 * primary, target_same), on a storage with no admin:
 * 1. The definition: a schema without rules normalizes (and hashes) as before; each rule is checked against the
 *    fields, a bad one is storage_schema_rule_invalid.
 * 2. create_only: set at creation, kept when a change does not send it (В-8 в), refused when changed or cleared.
 * 3. unique: one record holds a value; a record without it holds none; the database index decides (a second writer
 *    that passed nothing first is refused by it); an archived record holds its key (В-2 в) unless the rule frees it;
 *    the purge frees it. A composite rule, the same.
 * 4. primary: at most one main record per group (В-3 а); a second main is primary_taken; «Сделать основным» switches
 *    within the group the schema declares.
 * 5. A rule switched on over data that breaks it is refused with a report (В-5), and nothing changes; over clean data
 *    it builds the keys and rewrites no record.
 * 6. References and target_same (В-7 б): the target is a record of the target structure in the scope and not archived;
 *    it has the same owner; while the owner is archived the record takes no write but its archiving.
 * 7. An import of a record's history keeps its keys: a duplicate is refused.
 */

$path = versionedStorageFixtureTempPath('larena-storage-record-write-keys-');
$expect = versionedStorageFixtureExpect(...);
/** @return list<string> the rules of the refused fields, `field:rule` */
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
$field = static fn (string $key, string $type, array $more = [], array $constraints = []): array => [
    'key' => $key, 'type' => $type, 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => $constraints,
] + $more;

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    (require __DIR__ . '/../../database/migrations/2026_07_14_000002_create_larena_storage_schema_migration_tables.php')->up();
    (require __DIR__ . '/../../database/migrations/platform/2026_12_11_000001_create_larena_storage_record_keys_table.php')->up();
    // The structures a reference names its target by (DatabaseStorageWorkbench keeps them): only what the guard reads.
    $connection->getSchemaBuilder()->create('larena_storage_workbench_structures', static function (Blueprint $table): void {
        $table->string('structure_id', 120);
        $table->string('scope_ref', 80);
        $table->string('storage_schema_id', 120);
        $table->timestamp('archived_at')->nullable();
    });
    $storage = new VersionedStorage(
        $connection,
        PropertyTypeRegistry::builtIns(),
        new VersionedStorageFixtureAuthorizer(),
        new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]),
    );
    $normalizer = new SchemaDefinitionNormalizer(PropertyTypeRegistry::builtIns());

    // 1. The definition.
    $plain = ['schema_id' => 'keys.plain', 'owner_package' => 'larena/storage', 'fields' => [$field('name', 'string')]];
    $expect($normalizer->normalize($plain) === ['schema_id' => 'keys.plain', 'owner_package' => 'larena/storage', 'fields' => [
        ['key' => 'name', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
    ]], 'a definition without rules normalizes as before');
    $withFalse = $plain;
    $withFalse['fields'][0] += ['create_only' => false, 'unique' => false];
    $expect($normalizer->canonicalJson($normalizer->normalize($withFalse)) === $normalizer->canonicalJson($normalizer->normalize($plain)),
        'a rule set to false is not stored: the hash is the one without it');
    $bad = [
        'unique on a field the schema has not' => ['uniques' => [['key' => 'pair', 'fields' => ['name', 'ghost']]]],
        'a uniques name a field rule has' => ['fields' => [$field('name', 'string', ['unique' => true])], 'uniques' => [['key' => 'name', 'fields' => ['name']]]],
        'unique on a list of choices' => ['fields' => [$field('tags', 'choices', ['unique' => true], ['options' => [['value' => 'a', 'label' => 'A']]])]],
        'unique on a localized field' => ['fields' => [$field('name', 'string', ['unique' => true, 'localized' => true])]],
        'primary on a string' => ['primary' => ['field' => 'name']],
        'primary on a create_only flag' => ['fields' => [$field('name', 'string'), $field('main', 'boolean', ['create_only' => true])], 'primary' => ['field' => 'main']],
        'primary with an empty group (no group is said by leaving it out)' => ['fields' => [$field('name', 'string'), $field('main', 'boolean')], 'primary' => ['field' => 'main', 'group' => []]],
        'primary grouped by two fields' => ['fields' => [$field('name', 'string'), $field('kind', 'string'), $field('main', 'boolean')], 'primary' => ['field' => 'main', 'group' => ['name', 'kind']]],
        'target_same on a string field' => ['fields' => [$field('name', 'string', ['target_same' => ['name']])]],
        'target_same naming the reference itself' => ['fields' => [$field('ref', 'record', ['target_same' => ['ref']], ['target_structure_id' => 'workbench.clients'])]],
        'archived neither holds nor frees' => ['uniques' => [['key' => 'pair', 'fields' => ['name'], 'archived' => 'keeps']]],
    ];
    foreach ($bad as $what => $change) {
        $expect($refusedWith(static fn () => $normalizer->normalize($change + $plain), $what) === [SchemaDefinitionNormalizer::RULE_INVALID], $what . ' is refused');
    }

    // The storage of the tests: contacts of clients, each client's legal entities.
    $clients = $storage->registerSchemaVersion(['schema_id' => 'keys.client', 'owner_package' => 'larena/storage', 'fields' => [
        $field('name', 'string'),
        $field('larena_scope_ref', 'string'),
    ]], null, 'user:1')->ref;
    $entities = $storage->registerSchemaVersion(['schema_id' => 'keys.entity', 'owner_package' => 'larena/storage', 'fields' => [
        $field('title', 'string'),
        $field('client', 'record', [], ['target_structure_id' => 'workbench.clients']),
        $field('larena_scope_ref', 'string'),
    ]], null, 'user:1')->ref;
    $contacts = $storage->registerSchemaVersion(['schema_id' => 'keys.contact', 'owner_package' => 'larena/storage', 'fields' => [
        $field('email', 'email', ['create_only' => true, 'unique' => true]),
        $field('phone', 'string'),
        $field('main', 'boolean'),
        $field('client', 'record', ['create_only' => true], ['target_structure_id' => 'workbench.clients']),
        $field('entity', 'record', ['target_same' => ['client']], ['target_structure_id' => 'workbench.entities']),
        $field('larena_scope_ref', 'string'),
    ], 'uniques' => [['key' => 'client_phone', 'fields' => ['client', 'phone'], 'archived' => 'frees']],
        'primary' => ['field' => 'main', 'group' => ['client']]], null, 'user:1');
    $expect(($contacts->rules['primary'] ?? null) === ['field' => 'main', 'group' => ['client']]
        && $storage->schemaVersion($contacts->ref)->rules === $contacts->rules, 'the schema version carries its rules, stored and read');
    $contacts = $contacts->ref;
    foreach ([['workbench.clients', 'keys.client'], ['workbench.entities', 'keys.entity']] as [$structure, $schemaId]) {
        $connection->table('larena_storage_workbench_structures')->insert(['structure_id' => $structure, 'scope_ref' => 'scope:a', 'storage_schema_id' => $schemaId]);
    }
    $scope = ['larena_scope_ref' => 'scope:a'];
    $alpha = $storage->create('client:alpha', $clients, ['name' => 'Альфа'] + $scope, 'user:1')->version;
    $beta = $storage->create('client:beta', $clients, ['name' => 'Бета'] + $scope, 'user:1')->version;
    $alphaEntity = $storage->create('entity:alpha', $entities, ['title' => 'ООО Альфа', 'client' => $alpha->ref->recordId] + $scope, 'user:1')->version;
    $betaEntity = $storage->create('entity:beta', $entities, ['title' => 'ООО Бета', 'client' => $beta->ref->recordId] + $scope, 'user:1')->version;
    $keys = static fn (string $schemaId): int => $connection->table(RecordWriteRules::KEYS)->where('schema_id', $schemaId)->count();

    // 2. create_only.
    $anna = $storage->create('contact:anna', $contacts, ['email' => 'anna@example.test', 'client' => $alpha->ref->recordId,
        'entity' => $alphaEntity->ref->recordId, 'main' => true, 'phone' => '100'] + $scope, 'user:1');
    $expect($keys('keys.contact') === 3, 'a new record holds its keys: email, client and phone, main');
    $kept = $storage->compareAndSwap('contact:anna', $anna->ref(), $contacts, ['phone' => '101', 'main' => true, 'entity' => $alphaEntity->ref->recordId] + $scope, 'user:1');
    $expect(($kept->version->values['email'] ?? null) === 'anna@example.test' && ($kept->version->values['client'] ?? null) === $alpha->ref->recordId,
        'a change that does not send a create_only field keeps it: ' . json_encode($kept->version->values));
    $expect($refusedWith(static fn () => $storage->compareAndSwap('contact:anna', $kept->ref(), $contacts, ['email' => 'other@example.test'] + $kept->version->values, 'user:1'), 'a changed email')
        === ['email:' . RecordWriteRules::CREATE_ONLY], 'a create_only field is not changed');
    $expect($refusedWith(static fn () => $storage->compareAndSwap('contact:anna', $kept->ref(), $contacts, ['email' => ''] + $kept->version->values, 'user:1'), 'a cleared email')
        === ['email:' . RecordWriteRules::CREATE_ONLY], 'nor cleared');

    // 3. unique.
    $expect($refusedWith(static fn () => $storage->create('contact:anna2', $contacts, ['email' => 'anna@example.test'] + $scope, 'user:1'), 'a second anna')
        === ['email:' . RecordWriteRules::UNIQUE_TAKEN], 'a value one record holds is refused to another');
    $storage->create('contact:none1', $contacts, ['phone' => '200'] + $scope, 'user:1');
    $storage->create('contact:none2', $contacts, ['phone' => '200'] + $scope, 'user:1');
    $expect(true, 'records without the value hold no key: two without an email, two phones without a client');
    // A second writer that read nothing first (the insert is the check): the database index refuses it.
    $race = new RecordWriteRules();
    $expect($refusedWith(static fn () => $connection->transaction(static fn () => $race->writeKeys($connection, $storage->schemaVersion($contacts), 'record-' . str_repeat('b', 32), null,
        RecordWriteRules::keysOf($storage->schemaVersion($contacts), ['email' => 'anna@example.test'], false))), 'the racing key')
        === ['email:' . RecordWriteRules::UNIQUE_TAKEN], 'of two writes of one key the index lets one in');
    $before = $connection->table('larena_storage_records')->count();
    $boris = $storage->create('contact:boris', $contacts, ['email' => 'boris@example.test', 'client' => $beta->ref->recordId, 'phone' => '100'] + $scope, 'user:1');
    $expect($connection->table('larena_storage_records')->count() === $before + 1, 'the same phone under another client is another key');
    $expect($refusedWith(static fn () => $storage->create('contact:boris2', $contacts, ['email' => 'b2@example.test', 'client' => $beta->ref->recordId, 'phone' => '100'] + $scope, 'user:1'), 'a second phone')
        === ['client:' . RecordWriteRules::UNIQUE_TAKEN, 'phone:' . RecordWriteRules::UNIQUE_TAKEN], 'a composite key is refused naming its fields');
    $expect($connection->table('larena_storage_records')->count() === $before + 1, 'a refused create writes nothing');
    // Archived: the email key stays (holds), the phone key goes (frees).
    $borisArchived = $storage->transition('contact:boris', $boris->ref(), $contacts, $boris->version->values, 'delete', 'user:1');
    $expect($refusedWith(static fn () => $storage->create('contact:boris3', $contacts, ['email' => 'boris@example.test'] + $scope, 'user:1'), 'an archived email')
        === ['email:' . RecordWriteRules::UNIQUE_TAKEN], 'an archived record holds its unique value (В-2 в)');
    $vera = $storage->create('contact:vera', $contacts, ['email' => 'vera@example.test', 'client' => $beta->ref->recordId, 'phone' => '100'] + $scope, 'user:1');
    $expect($refusedWith(static fn () => $storage->transition('contact:boris', $borisArchived->ref(), $contacts, $boris->version->values, 'restore', 'user:1'), 'a restore')
        === ['client:' . RecordWriteRules::UNIQUE_TAKEN, 'phone:' . RecordWriteRules::UNIQUE_TAKEN], 'a freed key taken since refuses the restore');
    $storage->purge([$borisArchived->ref()], 'user:1');
    $storage->create('contact:boris4', $contacts, ['email' => 'boris@example.test'] + $scope, 'user:1');
    $expect(true, 'the purge gives the key back');

    // 4. primary.
    $expect($refusedWith(static fn () => $storage->create('contact:anna-main', $contacts, ['email' => 'am@example.test', 'client' => $alpha->ref->recordId, 'main' => true] + $scope, 'user:1'), 'a second main')
        === ['main:' . RecordWriteRules::PRIMARY_TAKEN], 'a second main record of the group is refused');
    $olga = $storage->create('contact:olga', $contacts, ['email' => 'olga@example.test', 'client' => $alpha->ref->recordId] + $scope, 'user:1');
    $storage->create('contact:vera-main', $contacts, ['email' => 'vm@example.test', 'client' => $beta->ref->recordId, 'main' => false] + $scope, 'user:1');
    $switched = $storage->switchPrimary($contacts, 'main', $kept->ref(), $olga->ref(), 'user:1');
    $expect(count($switched) === 2 && ($switched[1]->version->values['main'] ?? null) === true, '«Сделать основным» switches the main record of the group');
    $expect($refusedWith(static fn () => $storage->switchPrimary($contacts, 'main', null, $vera->ref(), 'user:1', 'phone'), 'another group')
        === ['storage_record_primary_invalid'], 'the group is the one the schema declares');

    // 5. A rule switched on over data: refused with a report while it is broken, built over clean data.
    $policies = new StorageSchemaEvolutionOwnerPolicyRegistry();
    $policies->seal();
    $evolution = new DatabaseStorageSchemaEvolution($connection, PropertyTypeRegistry::builtIns(), new VersionedStorageFixtureAuthorizer(),
        new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]), $policies);
    $names = $storage->registerSchemaVersion(['schema_id' => 'keys.name', 'owner_package' => 'larena/storage', 'fields' => [$field('code', 'string')]], null, 'user:1')->ref;
    $first = $storage->create('name:1', $names, ['code' => 'A'], 'user:1');
    $storage->create('name:2', $names, ['code' => 'A'], 'user:1');
    $storage->create('name:3', $names, ['code' => 'B'], 'user:1');
    $unique = ['schema_id' => 'keys.name', 'owner_package' => 'larena/storage', 'fields' => [$field('code', 'string', ['unique' => true])]];
    $report = $evolution->analyze($names, $unique, 'user:1');
    $expect(!$report->compatible && $report->reasonCodes === [StorageRuleViolations::REASON] && count($report->violations) === 1
        && $report->violations[0]['rule'] === 'code' && $report->violations[0]['keys'] === 1 && $report->violations[0]['records'] === 2,
        'the analysis reports the rule, how many keys and records break it: ' . json_encode($report->violations));
    try {
        $evolution->plan($names, $unique, 'user:1');
        throw new RuntimeException('a rule over a duplicate was planned');
    } catch (StorageRuleViolations $exception) {
        $expect(count($exception->violations[0]['sample']) === 2, 'the refusal names the records');
    }
    $storage->compareAndSwap('name:1', $first->ref(), $names, ['code' => 'C'], 'user:1');
    $versionsBefore = $connection->table('larena_storage_record_versions')->where('schema_id', 'keys.name')->count();
    $plan = $evolution->plan($names, $unique, 'user:1');
    $expect($plan->compatibilityClass === 'write_rules', 'a rule alone is a change of its own class: ' . $plan->compatibilityClass);
    $evolution->apply($plan->planRef, $plan->planHash, 'user:1');
    $expect($connection->table('larena_storage_record_versions')->where('schema_id', 'keys.name')->count() === $versionsBefore,
        'switching a rule on rewrites no record');
    $expect($keys('keys.name') === 3, 'and builds the keys of the records there are');
    $names = new StorageSchemaVersionRef('keys.name', 2);
    $expect($refusedWith(static fn () => $storage->create('name:4', $names, ['code' => 'B'], 'user:1'), 'a duplicate after')
        === ['code:' . RecordWriteRules::UNIQUE_TAKEN], 'the rule holds from then on');
    $combined = $unique;
    $combined['fields'][] = $field('note', 'string');
    $combined['fields'][0]['create_only'] = true;
    $expect($evolution->analyze($names, $combined, 'user:1')->reasonCodes === ['storage_schema_migration_rules_combined'],
        'a rule changes alone, not with a field');

    // 6. References and target_same.
    $expect($refusedWith(static fn () => $storage->create('contact:x1', $contacts, ['client' => $alpha->ref->recordId, 'entity' => $betaEntity->ref->recordId] + $scope, 'user:1'), 'a foreign entity')
        === ['entity:' . RecordWriteRules::REFERENCE_FOREIGN], 'a legal entity of another client is refused');
    $expect($refusedWith(static fn () => $storage->create('contact:x2', $contacts, ['client' => 'record-' . str_repeat('0', 32)] + $scope, 'user:1'), 'a missing client')
        === ['client:' . RecordWriteRules::REFERENCE_UNAVAILABLE], 'a reference to no record is refused');
    $expect($refusedWith(static fn () => $storage->create('contact:x3', $contacts, ['client' => $alpha->ref->recordId] + ['larena_scope_ref' => 'scope:b'], 'user:1'), 'another scope')
        === ['client:' . RecordWriteRules::REFERENCE_UNAVAILABLE], 'a reference to a record of another scope is refused');
    $gamma = $storage->create('client:gamma', $clients, ['name' => 'Гамма'] + $scope, 'user:1');
    $child = $storage->create('contact:gamma', $contacts, ['email' => 'g@example.test', 'client' => $gamma->ref()->recordId] + $scope, 'user:1');
    $storage->transition('client:gamma', $gamma->ref(), $clients, $gamma->version->values, 'delete', 'user:1');
    $expect($refusedWith(static fn () => $storage->create('contact:x4', $contacts, ['client' => $gamma->ref()->recordId] + $scope, 'user:1'), 'an archived client')
        === ['client:' . RecordWriteRules::REFERENCE_UNAVAILABLE], 'no new reference to an archived record');
    $expect($refusedWith(static fn () => $storage->compareAndSwap('contact:gamma', $child->ref(), $contacts, ['phone' => '300'] + $child->version->values, 'user:1'), 'under an archived client')
        === ['client:' . RecordWriteRules::OWNER_ARCHIVED], 'a record of an archived owner takes no change');
    $archivedChild = $storage->transition('contact:gamma', $child->ref(), $contacts, $child->version->values, 'delete', 'user:1');
    $expect($archivedChild->version->operation === 'delete', 'but it is archived');
    $expect($storage->readAdminVersion($archivedChild->ref(), 'user:1')->values['client'] === $gamma->ref()->recordId, 'and the old reference reads as it was');
    // An unchanged reference is not asked again (as the workbench did): the legal entity's client archived meanwhile.
    $storage->transition('entity:alpha', $alphaEntity->ref, $entities, $alphaEntity->values, 'delete', 'user:1');
    $olgaNow = $storage->readAdminCurrentVersion('keys.contact', 'contact:olga', 'user:1');
    $storage->compareAndSwap('contact:olga', $olgaNow->ref, $contacts, ['phone' => '555'] + $olgaNow->values, 'user:1');
    $expect(true, 'a reference the change leaves as it was is not asked');

    // 7. The import of a record's history keeps the keys.
    $expect($refusedWith(static fn () => $storage->importRecord('contact:imported', $contacts, null, [['email' => 'anna@example.test'] + $scope], false, 'system:import'), 'an imported duplicate')
        === ['email:' . RecordWriteRules::UNIQUE_TAKEN], 'an import is held to the keys');
    $imported = $storage->importRecord('contact:imported2', $contacts, null, [['email' => 'old@example.test'] + $scope, ['email' => 'new@example.test'] + $scope], false, 'system:import');
    $expect($connection->table(RecordWriteRules::KEYS)->where('record_id', $imported->ref()->recordId)->count() === 1, 'it holds the key of its last version');
    $expect(new StorageRecordVersionRef('keys.contact', $imported->ref()->recordId, 2) == $imported->ref(), 'with its whole history');

    echo "Storage record write keys ok\n";
} finally {
    @unlink($path);
}
