<?php

declare(strict_types=1);

use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\PackageSchemas\PackageSchemaAuthorizer;
use Larena\Storage\PackageSchemas\PackageSchemaRegistration;
use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\SchemaEvolution\DatabaseStorageSchemaEvolution;
use Larena\Storage\SchemaEvolution\SchemaDefinitionNormalizer;
use Larena\Storage\SchemaEvolution\StorageSchemaEvolutionOwnerPolicyRegistry;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * The write rule `required_on_create` (RecordWriteRules) on a storage with no admin:
 * 1. The definition: without the rule it normalizes and hashes as before; the rule is a flag, is not said together
 *    with `required`, and goes with every other rule and kind of field.
 * 2. A new record holds a value: null, an empty string, spaces and an empty list are none; false and 0 are values.
 *    The refusal names the field, never the value.
 * 3. A value is replaced, not erased; a write that does not send the field keeps it (as create_only), so an earlier
 *    version returned without it erases nothing. Archiving and restoring keep it.
 * 4. Switched on over records without the value, in one change with create_only and primary: the class write_rules, no
 *    record is rewritten or refused; such a record is changed as any other and stays empty until a write fills it.
 * 5. An import of a record: what it is now holds the value, its earlier versions are history. Only a package's transfer
 *    into its own schema may bring a record without it (which one is: PackageSchemaTransfersTest); neither the actor nor
 *    the rights do.
 *    Such a record is then changed without the field.
 * 6. A package moves its schema: the rule on with a new field, a `required` field made one with the rule and back, the
 *    rule and the field removed.
 */

$path = versionedStorageFixtureTempPath('larena-storage-required-on-create-');
$expect = versionedStorageFixtureExpect(...);
$rule = RecordWriteRules::REQUIRED_ON_CREATE;
/** @return list<string> the refused fields with their rules, `field:rule` */
$refused = static function (callable $call, string $message) use ($expect): array {
    try {
        $call();
    } catch (StorageValuesRejected $exception) {
        $expect(!str_contains(json_encode([$exception->getMessage(), $exception->violations], JSON_THROW_ON_ERROR), 'example.test'), $message . ': the refusal tells a value');

        return array_map(static fn (array $violation): string => $violation['field'] . ':' . $violation['rule'], $exception->violations);
    } catch (StorageRejected $exception) {
        return [$exception->reasonCode];
    }
    throw new RuntimeException($message . ': not refused');
};
$field = static fn (string $key, string $type, array $more = [], array $constraints = []): array => $more + [
    'key' => $key, 'type' => $type, 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => $constraints,
];
$options = ['options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']]];

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    (require __DIR__ . '/../../database/migrations/2026_07_14_000002_create_larena_storage_schema_migration_tables.php')->up();
    (require __DIR__ . '/../../database/migrations/platform/2026_12_11_000001_create_larena_storage_record_keys_table.php')->up();
    $types = PropertyTypeRegistry::builtIns();
    $audit = new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]);
    $storageOf = static fn (?Closure $transfer): VersionedStorage => new VersionedStorage($connection, $types, new VersionedStorageFixtureAuthorizer(), $audit,
        rules: new RecordWriteRules(null, $transfer));
    // As a request writes: no transfer.
    $storage = $storageOf(static fn (): bool => false);
    $normalizer = new SchemaDefinitionNormalizer($types);
    $versions = static fn (string $schemaId): int => $connection->table('larena_storage_record_versions')->where('schema_id', $schemaId)->count();

    // 1. The definition.
    $plain = ['schema_id' => 'held.plain', 'owner_package' => 'larena/example', 'fields' => [$field('email', 'email')]];
    $hash = static fn (array $definition): string => hash('sha256', $normalizer->canonicalJson($normalizer->normalize($definition)));
    // The hash this definition had before the rule existed.
    $expect($hash($plain) === hash('sha256', '{"fields":[{"constraints":[],"key":"email","required":false,"type":"email","type_version":1,"visibility":"admin"}],"owner_package":"larena/example","schema_id":"held.plain"}'),
        'a definition without the rule hashes as before');
    $with = static fn (array $more, string $type = 'email', array $constraints = [], array $definition = []): array => $definition + ['fields' => [$field('email', $type, $more, $constraints)]] + $plain;
    $expect($hash($with([$rule => false])) === $hash($plain), 'the rule set to false is not stored');
    $expect($hash($with([$rule => true])) !== $hash($plain) && $normalizer->normalize($with([$rule => true]))['fields'][0][$rule] === true, 'the rule is part of the definition');
    $expect($refused(static fn () => $normalizer->normalize($with([$rule => 'yes'])), 'a word') === ['storage_schema_field_invalid'], 'the rule is a flag');
    $expect($refused(static fn () => $normalizer->normalize($with([$rule => true, 'required' => true])), 'with required') === [SchemaDefinitionNormalizer::RULE_INVALID],
        'a required field does not say it');
    foreach ([[['create_only' => true, 'unique' => true]], [['localized' => true]], [[], 'choices', $options], [['target_same' => ['name']], 'record', ['target_schema_id' => 'held.plain'],
        ['fields' => [$field('email', 'record', [$rule => true, 'target_same' => ['name']], ['target_schema_id' => 'held.plain']), $field('name', 'string')]]]] as $combination) {
        $normalized = $normalizer->normalize($with([$rule => true] + $combination[0], $combination[1] ?? 'email', $combination[2] ?? [], $combination[3] ?? []));
        $expect($normalized['fields'][0][$rule] === true, 'the rule goes with ' . json_encode($combination));
    }

    // 2. A new record holds a value.
    $friends = $storage->registerSchemaVersion($plain, null, 'user:1')->ref;
    $people = $storage->registerSchemaVersion(['schema_id' => 'held.person', 'owner_package' => 'larena/example', 'fields' => [
        $field('email', 'email', [$rule => true]),
        $field('nick', 'string', [$rule => true]),
        $field('tags', 'choices', [$rule => true], $options),
        $field('agreed', 'boolean', [$rule => true]),
        $field('visits', 'integer', [$rule => true]),
        $field('friend', 'record', [$rule => true], ['target_schema_id' => 'held.plain']),
        $field('phone', 'string'),
    ]], null, 'user:1')->ref;
    $friend = $storage->create('friend:1', $friends, [], 'user:1')->ref()->recordId;
    $other = $storage->create('friend:2', $friends, [], 'user:1')->ref()->recordId;
    $full = ['email' => 'anna@example.test', 'nick' => 'anna', 'tags' => ['a'], 'agreed' => false, 'visits' => 0, 'friend' => $friend, 'phone' => '100'];
    $all = ['email:' . $rule, 'nick:' . $rule, 'tags:' . $rule, 'agreed:' . $rule, 'visits:' . $rule, 'friend:' . $rule];
    $expect($refused(static fn () => $storage->create('person:none', $people, ['phone' => '1'], 'user:1'), 'nothing given') === $all, 'every field without a value is named');
    $empty = ['email' => '', 'nick' => " \t\u{00A0}", 'tags' => [], 'agreed' => null, 'visits' => null, 'friend' => ''];
    $expect($refused(static fn () => $storage->create('person:empty', $people, $empty, 'user:1'), 'empty values') === $all, 'an empty value is none');
    try {
        $storage->create('person:code', $people, ['nick' => ' '] + $full, 'user:1');
        throw new RuntimeException('spaces were taken for a value');
    } catch (StorageValuesRejected $exception) {
        $expect($exception->reasonCode === 'storage_record_required_on_create' && in_array($exception->reasonCode, RecordWriteRules::REFUSALS, true), 'the reason code');
    }
    $expect($refused(static fn () => $storage->create('person:bad', $people, ['email' => 'not-an-address', 'nick' => ''] + $full, 'user:1'), 'two reasons')
        === ['email:field_invalid', 'nick:' . $rule], 'a missing value is named beside the other refusals');
    $expect($versions('held.person') === 0, 'a refused create writes nothing');
    $anna = $storage->create('person:anna', $people, $full, 'user:1')->version;
    $expect(($anna->values['agreed'] ?? null) === false && ($anna->values['visits'] ?? null) === 0, 'false and 0 are values');

    // 3. A value is replaced, not erased; not sent, it is kept.
    $write = static fn (object $record, array $values, string $owner = 'person:anna') => $storage->compareAndSwap($owner, $record->ref, $people, $values, 'user:1')->version;
    foreach (['email' => ['', null, "\n "], 'nick' => ['', null, '   '], 'tags' => [[], null], 'agreed' => [null, ''], 'visits' => [null, ''], 'friend' => ['', null]] as $key => $empties) {
        foreach ($empties as $value) {
            $expect($refused(static fn () => $write($anna, [$key => $value] + $full), 'erasing ' . $key) === [$key . ':' . $rule], $key . ' is not erased with ' . json_encode($value));
        }
    }
    $expect($versions('held.person') === 1, 'a refused change writes nothing');
    $changed = $write($anna, ['email' => 'anna2@example.test', 'tags' => ['b'], 'agreed' => true, 'friend' => $other]);
    $expect($changed->values['email'] === 'anna2@example.test' && $changed->values['tags'] === ['b'] && $changed->values['friend'] === $other, 'a value is replaced');
    $expect($changed->values['nick'] === 'anna' && $changed->values['visits'] === 0, 'a field that is not sent keeps its value');
    $expect(!isset($changed->values['phone']), 'a field without the rule is cleared by leaving it out, as before');
    $archived = $storage->transition('person:anna', $changed->ref, $people, [], 'delete', 'user:1')->version;
    $restored = $storage->transition('person:anna', $archived->ref, $people, [], 'restore', 'user:1')->version;
    $expect($restored->values === $changed->values, 'archiving and restoring keep the values');

    // 4. Switched on over records without the value, with create_only and primary in one change.
    $policies = new StorageSchemaEvolutionOwnerPolicyRegistry();
    $policies->seal();
    $evolution = new DatabaseStorageSchemaEvolution($connection, $types, new VersionedStorageFixtureAuthorizer(), $audit, $policies);
    $teamFields = static fn (array $email = [], array $code = []): array => [$field('email', 'email', $email), $field('code', 'string', $code), $field('main', 'boolean'), $field('note', 'string')];
    $team = $storage->registerSchemaVersion(['schema_id' => 'held.team', 'owner_package' => 'larena/example', 'fields' => $teamFields()], null, 'user:1')->ref;
    $blank = $storage->create('team:blank', $team, ['code' => 'B', 'note' => 'one'], 'user:1');
    $bare = $storage->create('team:bare', $team, [], 'user:1');
    $filled = $storage->create('team:filled', $team, ['email' => 'filled@example.test', 'code' => 'F', 'main' => true], 'user:1');
    $before = [$versions('held.team'), $connection->table('larena_storage_records')->where('schema_id', 'held.team')->orderBy('record_id')->pluck('current_hash', 'record_id')->all()];
    $ruled = ['schema_id' => 'held.team', 'owner_package' => 'larena/example', 'fields' => $teamFields([$rule => true], ['create_only' => true]), 'primary' => ['field' => 'main']];
    $plan = $evolution->plan($team, $ruled, 'user:1');
    $expect($plan->compatibilityClass === 'write_rules', 'the rule is a change of the rules: ' . $plan->compatibilityClass);
    $evolution->apply($plan->planRef, $plan->planHash, 'user:1');
    $expect([$versions('held.team'), $connection->table('larena_storage_records')->where('schema_id', 'held.team')->orderBy('record_id')->pluck('current_hash', 'record_id')->all()] === $before,
        'switching the rule on rewrites no record');
    $team = new StorageSchemaVersionRef('held.team', 2);
    $write = static fn (string $owner, object $record, array $values) => $storage->compareAndSwap($owner, $record->ref, $team, $values, 'user:1')->version;
    $blankNow = $write('team:blank', $blank->version, ['note' => 'two']);
    $expect(!isset($blankNow->values['email']) && $blankNow->values['code'] === 'B', 'a record without the value is changed without it');
    $blankNow = $write('team:blank', $blankNow, ['email' => ' ', 'note' => 'three']);
    $expect(!isset($blankNow->values['email']), 'and may name the field as empty');
    $blankNow = $write('team:blank', $blankNow, ['email' => 'now@example.test']);
    $expect($refused(static fn () => $write('team:blank', $blankNow, ['email' => null]), 'once filled') === ['email:' . $rule], 'once filled it is not erased');
    $expect($refused(static fn () => $write('team:filled', $filled->version, ['email' => '']), 'filled before the rule') === ['email:' . $rule], 'nor is a value from before the rule');
    $expect($refused(static fn () => $storage->create('team:new', $team, ['code' => 'N'], 'user:1'), 'a new team') === ['email:' . $rule], 'a new record needs it');
    // An earlier version returned: the values it had, with no email.
    $returned = $write('team:blank', $blankNow, $blank->version->values);
    $expect($returned->values['email'] === 'now@example.test' && $returned->values['note'] === 'one', 'the return of a version without the value erases nothing');
    // «Сделать основным» rewrites a record without the value as it is.
    $switched = $storage->switchPrimary($team, 'main', $filled->ref(), $bare->ref(), 'user:1');
    $expect(!isset($switched[1]->version->values['email']) && $switched[1]->version->values['main'] === true, 'the main record may be one without the value');
    // The rule off: the value is cleared again; no record is rewritten.
    $off = ['fields' => $teamFields([], ['create_only' => true])] + $ruled;
    $plan = $evolution->plan($team, $off, 'user:1');
    $count = $versions('held.team');
    $evolution->apply($plan->planRef, $plan->planHash, 'user:1');
    $team = new StorageSchemaVersionRef('held.team', 3);
    $expect($plan->compatibilityClass === 'write_rules' && $versions('held.team') === $count, 'switching the rule off rewrites nothing either');
    $expect(!isset($storage->compareAndSwap('team:blank', $returned->ref, $team, ['email' => ''], 'user:1')->version->values['email']), 'without the rule the value is erased');

    // 5. An import of a record.
    $transfer = $storageOf(static fn (): bool => true);
    $contactFields = [$field('email', 'email', [$rule => true]), $field('name', 'string')];
    $contacts = $storage->registerSchemaVersion(['schema_id' => 'held.contact', 'owner_package' => 'larena/example', 'fields' => $contactFields], null, 'user:1')->ref;
    $history = $storage->importRecord('contact:history', $contacts, null, [['name' => 'Old'], ['name' => 'Now', 'email' => 'history@example.test']], false, 'user:1');
    $expect($history->ref()->revision === 2, 'an earlier version without the value is history');
    foreach (['user:1', 'system:console', 'system:import'] as $who) {
        $expect($refused(static fn () => $storage->importRecord('contact:' . $who, $contacts, null, [['name' => 'No mail']], false, $who), $who) === ['email:' . $rule],
            'outside a transfer an import of a record without the value is refused, whoever imports: ' . $who);
        $expect($refused(static fn () => $storageOf(null)->importRecord('contact:' . $who, $contacts, null, [['email' => ' ']], true, $who), $who) === ['email:' . $rule],
            'and where nothing says it is one');
        $expect($refused(static fn () => $transfer->create('contact:' . $who, $contacts, ['name' => 'No mail'], $who), $who) === ['email:' . $rule],
            'a create is no transfer, in a transfer either');
    }
    $expect($versions('held.contact') === 2, 'a refused import writes nothing');
    $moved = $transfer->importRecord('contact:moved', $contacts, null, [['name' => 'No mail']], false, 'system:console');
    $expect(!isset($moved->version->values['email']), 'a package transfers a record without the value');
    $expect($transfer->importRecord('contact:moved', $contacts, null, [['name' => 'No mail']], false, 'system:console')->ref() == $moved->ref() && $versions('held.contact') === 3,
        'the same transfer again writes nothing');
    $edited = $storage->compareAndSwap('contact:moved', $moved->ref(), $contacts, ['name' => 'Renamed'], 'user:1');
    $expect($edited->version->values === ['name' => 'Renamed'], 'the record is then changed without the field');
    $edited = $storage->compareAndSwap('contact:moved', $edited->ref(), $contacts, ['name' => 'Renamed', 'email' => 'moved@example.test'], 'user:1');
    $expect($refused(static fn () => $transfer->compareAndSwap('contact:moved', $edited->ref(), $contacts, ['email' => ''], 'system:console'), 'console') === ['email:' . $rule],
        'and once filled it is not erased, by a transfer either');
    foreach (['held.mine' => 'larena/storage', 'workbench.held' => 'larena/storage'] as $schemaId => $owner) {
        $mine = $storage->registerSchemaVersion(['schema_id' => $schemaId, 'owner_package' => $owner, 'fields' => $contactFields], null, 'user:1')->ref;
        $expect($refused(static fn () => $transfer->importRecord('x:1', $mine, null, [['name' => 'x']], false, 'system:console'), $schemaId) === ['email:' . $rule],
            'a storage of people has no transfer');
    }

    // 6. A package moves its schema.
    $package = 'larena/example';
    $schemas = new PackageSchemaRegistration(new VersionedStorage($connection, $types, new PackageSchemaAuthorizer(), $audit), $types,
        new DatabaseStorageSchemaEvolution($connection, $types, new PackageSchemaAuthorizer(), $audit, $policies));
    $definition = static fn (array $fields): array => ['schema_id' => 'held.moved', 'owner_package' => $package, 'fields' => $fields];
    $name = $field('name', 'string');
    $first = $schemas->register($package, $definition([$name]))->ref;
    $one = $storage->create('moved:1', $first, ['name' => 'One'], 'user:1');
    $added = $schemas->register($package, $definition([$name, $field('email', 'email', [$rule => true])]))->ref;
    $expect($added->version === 3, 'a new field with the rule: the field, then the rule');
    $current = $storage->readAdminCurrentVersion('held.moved', 'moved:1', 'user:1');
    $expect($current !== null && $current->values === ['name' => 'One'], 'the record stays without the value');
    $storage->compareAndSwap('moved:1', $current->ref, $added, ['name' => 'One', 'email' => 'one@example.test'], 'user:1');
    $required = $schemas->register($package, $definition([$name, $field('email', 'email', ['required' => true])]));
    $expect($required->fields[1]['required'] === true && !isset($required->fields[1][$rule]), 'the field made required gives up the rule');
    $back = $schemas->register($package, $definition([$name, $field('email', 'email', [$rule => true, 'create_only' => true]), $field('note', 'string')]));
    $expect($back->fields[1]['required'] === false && $back->fields[1][$rule] === true, 'a required field becomes one with the rule');
    $expect($refused(static fn () => $schemas->register($package, $definition([$name, $field('note', 'string')])), 'a filled field removed') === ['storage_package_schema_field_removal_rejected'],
        'a field some record fills is not removed, rule or not');
    $storage->purge([$storage->readAdminCurrentVersion('held.moved', 'moved:1', 'user:1')->ref], 'user:1');
    $removed = $schemas->register($package, $definition([$name, $field('note', 'string')]));
    $expect(array_column($removed->fields, 'key') === ['name', 'note'], 'a field no record fills is removed with its rules');

    echo "Storage required_on_create ok\n";
} finally {
    @unlink($path);
}
