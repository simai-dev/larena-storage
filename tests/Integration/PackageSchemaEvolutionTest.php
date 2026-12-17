<?php

declare(strict_types=1);

use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Contracts\StoragePackageSchemas;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Exceptions\StoragePackageSchemaValuesRejected;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\PackageSchemas\PackageSchemaAuthorizer;
use Larena\Storage\PackageSchemas\PackageSchemaRegistration;
use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\SchemaEvolution\DatabaseStorageSchemaEvolution;
use Larena\Storage\SchemaEvolution\StorageSchemaEvolutionOwnerPolicyRegistry;
use Larena\Storage\View\SqliteStorageViewDdl;
use Larena\Storage\View\StorageViewRegistry;
use Larena\Storage\View\StorageViewSync;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

/*
 * T-038: a package moves its registered schema to its new definition (StoragePackageSchemas::register() again, the
 * server registration's `client` string becoming a record@1 reference):
 * 1. An empty schema just changes its definition: version 2, by the package's actor, through the schema evolution and
 *    its Audit events; the same registration again changes nothing; the earlier definition returns the head and moves
 *    nothing back.
 * 2. Records whose strings are ids of records of the target schema are carried over as they are; a change of the fields
 *    and of the write rules at once (`target_same`) is two versions, and the rules hold afterwards.
 * 3. A string that is no record of the target schema, or names one of another owner (`target_same`): refused with every
 *    record and field, and nothing is written — no version, no plan, no record revision. Mended, it moves.
 *    The витрина follows the move.
 * 4. A field the definition leaves out that some record fills: refused with every record (its own reason), nothing
 *    written; a field no record fills, or one of a schema of no records, is removed.
 * 5. A package moves only its own schema; the package's evolution plans and applies for its actor and nobody else —
 *    neither a person nor another package's actor, who may not apply a plan made there either.
 */

$path = versionedStorageFixtureTempPath('larena-storage-package-schema-evolution-');
$expect = versionedStorageFixtureExpect(...);
$package = 'larena/server-registration';
$actor = StoragePackageSchemas::ACTOR_PREFIX . $package;
$field = static fn (string $key, string $type, array $constraints = [], array $more = []): array => [
    'key' => $key, 'type' => $type, 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => $constraints,
] + $more;
$schema = static fn (string $schemaId, array $fields): array => ['schema_id' => $schemaId, 'owner_package' => $package, 'reason_required' => true, 'fields' => $fields];
$reference = static fn (string $key, string $target, array $same = []): array => $field($key, 'record', ['target_schema_id' => $target], $same === [] ? [] : ['target_same' => $same]);

try {
    $connection = versionedStorageFixtureConnection($path);
    storageViewInstall($connection);
    (require __DIR__ . '/../../database/migrations/platform/2026_12_11_000001_create_larena_storage_record_keys_table.php')->up();
    $audit = new VersionedStorageFixtureAuditSink();
    $pipeline = new AuditEventPipeline(new DefaultAuditRedactor(), [$audit]);
    $policies = new StorageSchemaEvolutionOwnerPolicyRegistry();
    $policies->seal();
    $views = new StorageViewSync($connection, new StorageViewRegistry($connection, 0.0), new SqliteStorageViewDdl($connection));
    $packageEvolution = new DatabaseStorageSchemaEvolution($connection, PropertyTypeRegistry::builtIns(), new PackageSchemaAuthorizer(), $pipeline, $policies, $views);
    $schemas = new PackageSchemaRegistration(
        new VersionedStorage($connection, PropertyTypeRegistry::builtIns(), new PackageSchemaAuthorizer(), $pipeline),
        PropertyTypeRegistry::builtIns(),
        $packageEvolution,
        $views,
    );
    // The package's own writes of records go through the application's storage, as the server registration's do.
    $people = new VersionedStorage($connection, PropertyTypeRegistry::builtIns(), new VersionedStorageFixtureAuthorizer(), $pipeline, views: $views);
    $write = static fn (string $owner, StorageSchemaVersionRef $ref, array $values) => $people->create($owner, $ref, $values, 'user:1', null, 'test');
    $counts = static fn (string $schemaId): array => [
        $connection->table('larena_storage_schema_versions')->where('schema_id', $schemaId)->count(),
        $connection->table('larena_storage_record_versions')->where('schema_id', $schemaId)->count(),
        $connection->table('larena_storage_schema_migration_plans')->where('schema_id', $schemaId)->count(),
    ];
    $migrationEvents = static fn (string $type, string $schemaId): array => array_values(array_filter(
        $audit->ofType($type),
        static fn ($event): bool => ($event->payload['schema_id'] ?? null) === $schemaId,
    ));

    $clientV1 = $schema('server_registration.client', [$field('name', 'string')]);
    $clients = $schemas->register($package, $clientV1)->ref;

    // 1. An empty schema just changes its definition.
    $noteV1 = $schema('server_registration.note', [$field('client', 'string'), $field('text', 'string')]);
    $noteV2 = $schema('server_registration.note', [$reference('client', 'server_registration.client'), $field('text', 'string')]);
    $expect($schemas->register($package, $noteV1)->ref->version === 1, 'the note schema is registered');
    $moved = $schemas->register($package, $noteV2);
    $expect($moved->ref->version === 2 && $moved->createdBy === $actor, 'an empty schema moves to version 2 by the package actor');
    $expect(($moved->fields[0]['type'] ?? null) === 'record' && $moved->reasonRequired, 'with the new definition');
    $applied = $migrationEvents('storage.schema_migration.applied', 'server_registration.note');
    $expect(count($applied) === 1 && $applied[0]->actor === $actor && count($migrationEvents('storage.schema_migration.planned', 'server_registration.note')) === 1,
        'the evolution planned and applied it, and Audit names the package');
    $before = [$counts('server_registration.note'), count($audit->events)];
    $again = $schemas->register($package, $noteV2);
    $expect($again->ref->version === 2 && $again->definitionHash === $moved->definitionHash, 'the same registration returns version 2');
    $expect([$counts('server_registration.note'), count($audit->events)] === $before, 'and writes nothing');
    $old = $schemas->register($package, $noteV1);
    $expect($old->ref->version === 2 && $old->definitionHash === $moved->definitionHash, 'the earlier definition returns the head, not version 1');
    $expect([$counts('server_registration.note'), count($audit->events)] === $before, 'and moves nothing back');

    // 2. Records whose strings are ids of the target schema's records.
    $entityV1 = $schema('server_registration.legal_entity', [$field('client', 'string'), $field('name', 'string')]);
    $contactV1 = $schema('server_registration.contact', [$field('client', 'string'), $field('name', 'string'), $field('legal_entity', 'string')]);
    $entities = $schemas->register($package, $entityV1)->ref;
    $contacts = $schemas->register($package, $contactV1)->ref;
    // The legal entities' витрина, as the search of their records builds it.
    $views->structureCreated($people->schemaVersion($entities));
    $alpha = $write('client:alpha', $clients, ['name' => 'Альфа'])->ref()->recordId;
    $beta = $write('client:beta', $clients, ['name' => 'Бета'])->ref()->recordId;
    $alphaLlc = $write('legal-entity:alpha', $entities, ['client' => $alpha, 'name' => 'ООО «Альфа»'])->ref()->recordId;
    $betaLlc = $write('legal-entity:beta', $entities, ['client' => $beta, 'name' => 'ООО «Бета»'])->ref()->recordId;
    $vera = $write('contact:vera', $contacts, ['client' => $alpha, 'name' => 'Вера', 'legal_entity' => $alphaLlc]);
    $write('contact:oleg', $contacts, ['client' => $beta, 'name' => 'Олег']);

    $entityV2 = $schema('server_registration.legal_entity', [$reference('client', 'server_registration.client'), $field('name', 'string')]);
    $entitiesNow = $schemas->register($package, $entityV2);
    $expect($entitiesNow->ref->version === 2, 'the legal entities move to version 2');
    $alphaLlcNow = $people->readAdminCurrentVersion('server_registration.legal_entity', 'legal-entity:alpha', 'user:1');
    $expect($alphaLlcNow->ref->revision === 2 && $alphaLlcNow->schema->version === 2 && $alphaLlcNow->values['client'] === $alpha,
        'each record is carried over with its reference as it was: ' . json_encode([$alphaLlcNow->ref->revision, $alphaLlcNow->schema->version]));
    $entityView = $views->registry()->find('server_registration.legal_entity', true);
    $expect($entityView !== null && $entityView->state === 'ready' && $entityView->layout->schemaVersion === 2, 'the витрина is at version 2');
    storageViewParity($connection, $views, 'server_registration.legal_entity', 'the витрина after the move');

    $contactV2 = $schema('server_registration.contact', [
        $reference('client', 'server_registration.client'),
        $field('name', 'string'),
        $reference('legal_entity', 'server_registration.legal_entity', ['client']),
    ]);
    $contactsNow = $schemas->register($package, $contactV2);
    $expect($contactsNow->ref->version === 3, 'the fields and the rules are two versions: ' . $contactsNow->ref->version);
    $expect(($contactsNow->fields[2]['target_same'] ?? null) === ['client'], 'the head holds target_same');
    $classes = $connection->table('larena_storage_schema_migration_plans')->where('schema_id', 'server_registration.contact')->orderBy('target_version')->pluck('compatibility_class')->all();
    $expect($classes === ['declared_transform', 'write_rules'], 'the evolution\'s declared transform, then its write rules: ' . json_encode($classes));
    $veraNow = $people->readAdminCurrentVersion('server_registration.contact', 'contact:vera', 'user:1');
    $expect($veraNow->values['client'] === $alpha && $veraNow->values['legal_entity'] === $alphaLlc, 'the contact keeps its client and legal entity');
    $expect($schemas->register($package, $contactV2)->ref->version === 3, 'and registering it again returns version 3');
    try {
        $write('contact:foreign', $contactsNow->ref, ['client' => $alpha, 'name' => 'Чужой', 'legal_entity' => $betaLlc]);
        throw new RuntimeException('a legal entity of another client was written');
    } catch (StorageValuesRejected $exception) {
        $expect($exception->violations[0]['rule'] === RecordWriteRules::REFERENCE_FOREIGN, 'the rules hold from then on');
    }
    $expect($vera->ref()->recordId === $veraNow->ref->recordId, 'the same record');

    // 3. Values that do not carry over: refused with every record and field, nothing written.
    $ticketV1 = $schema('server_registration.ticket', [$field('client', 'string'), $field('legal_entity', 'string'), $field('title', 'string')]);
    $tickets = $schemas->register($package, $ticketV1)->ref;
    $ok = $write('ticket:ok', $tickets, ['client' => $alpha, 'legal_entity' => $alphaLlc, 'title' => 'Хороший']);
    $name = $write('ticket:name', $tickets, ['client' => 'Иванов', 'title' => 'Имя вместо записи']);
    $missing = $write('ticket:missing', $tickets, ['client' => 'record-' . str_repeat('0', 32), 'title' => 'Нет такой']);
    $foreign = $write('ticket:foreign', $tickets, ['client' => $alpha, 'legal_entity' => $betaLlc, 'title' => 'Чужое юрлицо']);
    $other = $write('ticket:other', $tickets, ['client' => $alphaLlc, 'title' => 'Запись другой схемы']);
    $ticketV2 = $schema('server_registration.ticket', [
        $reference('client', 'server_registration.client'),
        $reference('legal_entity', 'server_registration.legal_entity', ['client']),
        $field('title', 'string'),
    ]);
    $before = [$counts('server_registration.ticket'), $connection->table('larena_storage_schemas')->where('schema_id', 'server_registration.ticket')->value('current_version')];
    try {
        $schemas->register($package, $ticketV2);
        throw new RuntimeException('values that do not carry over were moved');
    } catch (StoragePackageSchemaValuesRejected $exception) {
        $found = [];
        foreach ($exception->violations as $violation) {
            $found[$violation['record_id']] = $violation['field'] . ':' . $violation['rule'];
        }
        ksort($found);
        $wanted = [
            $name->ref()->recordId => 'client:' . StorageValuesRejected::FIELD_INVALID,
            $missing->ref()->recordId => 'client:' . RecordWriteRules::REFERENCE_UNAVAILABLE,
            $foreign->ref()->recordId => 'legal_entity:' . RecordWriteRules::REFERENCE_FOREIGN,
            $other->ref()->recordId => 'client:' . RecordWriteRules::REFERENCE_UNAVAILABLE,
        ];
        ksort($wanted);
        $expect($exception->reasonCode === StoragePackageSchemaValuesRejected::REASON && $exception->total === 4 && $found === $wanted,
            'every record and field is named: ' . json_encode($found));
        $expect(!str_contains(json_encode($exception->violations, JSON_UNESCAPED_UNICODE) ?: '', 'Иванов'), 'never a value');
    }
    $expect([$counts('server_registration.ticket'), $connection->table('larena_storage_schemas')->where('schema_id', 'server_registration.ticket')->value('current_version')] === $before,
        'nothing is written: no version, no plan, no record revision');
    $expect($people->readAdminCurrentVersion('server_registration.ticket', 'ticket:ok', 'user:1')->ref->revision === 1, 'not even the good record');

    // Mended, the same registration moves the schema.
    foreach ([[$name, ['client' => $beta]], [$missing, ['client' => $beta]], [$foreign, ['legal_entity' => $alphaLlc]], [$other, ['client' => $alpha]]] as [$record, $mend]) {
        $people->compareAndSwap($record->version->ownerRef, $record->ref(), $tickets, $mend + $record->version->values, 'user:1', null, 'test');
    }
    $expect($schemas->register($package, $ticketV2)->ref->version === 3, 'mended records move');
    $expect($people->readAdminCurrentVersion('server_registration.ticket', 'ticket:ok', 'user:1')->values['legal_entity'] === $alphaLlc, 'and keep their values');

    // 4. A field left out that some record fills.
    $memoV1 = $schema('server_registration.memo', [$field('title', 'string'), $field('note', 'string'), $field('unused', 'string')]);
    $memos = $schemas->register($package, $memoV1)->ref;
    $kept = $write('memo:kept', $memos, ['title' => 'С заметкой', 'note' => 'секрет заметки']);
    $write('memo:plain', $memos, ['title' => 'Без заметки']);
    $before = [$counts('server_registration.memo'), count($audit->events)];
    try {
        $schemas->register($package, $schema('server_registration.memo', [$field('title', 'string')]));
        throw new RuntimeException('a field holding values was removed');
    } catch (StoragePackageSchemaValuesRejected $exception) {
        $expect($exception->reasonCode === StoragePackageSchemaValuesRejected::FIELD_REMOVAL && $exception->total === 1
            && $exception->violations === [['record_id' => $kept->ref()->recordId, 'field' => 'note', 'rule' => StoragePackageSchemaValuesRejected::FIELD_REMOVED]],
            'the removal is refused, naming the record and field: ' . json_encode($exception->violations));
        $expect(!str_contains(json_encode($exception->violations, JSON_UNESCAPED_UNICODE) ?: '', 'секрет'), 'never a value');
    }
    $expect([$counts('server_registration.memo'), count($audit->events)] === $before, 'nothing is written');
    $memoV2 = $schema('server_registration.memo', [$field('title', 'string'), $field('note', 'string')]);
    $expect($schemas->register($package, $memoV2)->ref->version === 2, 'a field no record fills is removed');
    $expect($people->readAdminCurrentVersion('server_registration.memo', 'memo:kept', 'user:1')->values['note'] === 'секрет заметки', 'the other values stay');
    $schemas->register($package, $schema('server_registration.draft', [$field('title', 'string'), $field('body', 'string')]));
    $expect($schemas->register($package, $schema('server_registration.draft', [$field('title', 'string')]))->ref->version === 2,
        'a field of a schema of no records is removed');

    // A value of spaces alone is a value too: a version written before «an empty value is no value» may keep one, alone
    // or inside a list or a value per locale. Only no value at all (`""`, null, none) lets the field go.
    $store = static function (\Larena\Storage\Contracts\StorageWriteResult $record, array $values) use ($connection): void {
        $json = (new \Larena\Storage\SchemaEvolution\SchemaDefinitionNormalizer(PropertyTypeRegistry::builtIns()))->canonicalJson($values);
        $hash = hash('sha256', $json);
        $connection->table('larena_storage_record_versions')->where('schema_id', $record->ref()->schemaId)->where('record_id', $record->ref()->recordId)
            ->where('revision', $record->ref()->revision)->update(['values_json' => $json, 'content_hash' => $hash]);
        $connection->table('larena_storage_records')->where('schema_id', $record->ref()->schemaId)->where('record_id', $record->ref()->recordId)->update(['current_hash' => $hash]);
    };
    $blanks = $schemas->register($package, $schema('server_registration.blank', [$field('title', 'string'), $field('note', 'string')]))->ref;
    $stored = [];
    foreach (['spaces' => '   ', 'list' => ['  '], 'locale' => ['ru' => " \u{00A0} "], 'empty' => ''] as $kind => $note) {
        $record = $write('blank:' . $kind, $blanks, ['title' => $kind]);
        $store($record, ['title' => $kind, 'note' => $note]);
        $stored[$kind] = $record;
    }
    $before = [$counts('server_registration.blank'), count($audit->events)];
    try {
        $schemas->register($package, $schema('server_registration.blank', [$field('title', 'string')]));
        throw new RuntimeException('a field holding spaces was removed');
    } catch (StoragePackageSchemaValuesRejected $exception) {
        $named = array_column($exception->violations, 'record_id');
        sort($named);
        $wanted = [$stored['spaces']->ref()->recordId, $stored['list']->ref()->recordId, $stored['locale']->ref()->recordId];
        sort($wanted);
        $expect($exception->reasonCode === StoragePackageSchemaValuesRejected::FIELD_REMOVAL && $exception->total === 3 && $named === $wanted,
            'spaces, alone or inside a list or a value per locale, are values: ' . json_encode($exception->violations));
    }
    $expect([$counts('server_registration.blank'), count($audit->events)] === $before, 'nothing is written');
    foreach (['spaces', 'list', 'locale'] as $kind) {
        $store($stored[$kind], ['title' => $kind, 'note' => '']);
    }
    $expect($schemas->register($package, $schema('server_registration.blank', [$field('title', 'string')]))->ref->version === 2,
        'a field holding only "" lets go');

    // 5. Only its own schema; the package's evolution does nothing else.
    $people->registerSchemaVersion(['schema_id' => 'other.item', 'owner_package' => 'larena/other', 'fields' => [$field('client', 'string')]], null, 'user:1');
    try {
        $schemas->register($package, ['schema_id' => 'other.item', 'owner_package' => $package, 'fields' => [$field('client', 'string'), $field('more', 'string')]]);
        throw new RuntimeException('a package moved another package\'s schema');
    } catch (StorageRejected $exception) {
        $expect($exception->reasonCode === 'storage_package_schema_owner_mismatch', 'another package\'s schema is refused: ' . $exception->reasonCode);
    }
    $expect($connection->table('larena_storage_schemas')->where('schema_id', 'other.item')->value('current_version') == 1, 'and stays as it was');
    foreach ([
        'a person' => static fn () => $packageEvolution->plan(new StorageSchemaVersionRef('server_registration.note', 2), $noteV1, 'user:1'),
        'the diff' => static fn () => $packageEvolution->analyze(new StorageSchemaVersionRef('server_registration.note', 2), $noteV1, $actor),
    ] as $what => $call) {
        try {
            $call();
            throw new RuntimeException($what . ' was let into the package evolution');
        } catch (StorageRejected $exception) {
            $expect($exception->reasonCode === 'storage_package_actor_denied', $what . ' is refused: ' . $exception->reasonCode);
        }
    }

    // A plan made there by the package is applied by nobody else: neither a person nor another package's actor.
    $memoV3 = $schema('server_registration.memo', [$field('title', 'string'), $field('note', 'string'), $field('extra', 'string')]);
    $plan = $packageEvolution->plan(new StorageSchemaVersionRef('server_registration.memo', 2), $memoV3, $actor, null, null, null, true);
    foreach ([
        'a person applying the plan' => [static fn () => $packageEvolution->apply($plan->planRef, $plan->planHash, 'user:1'), 'storage_package_actor_denied'],
        'another package applying the plan' => [static fn () => $packageEvolution->apply($plan->planRef, $plan->planHash, 'system:package:larena/other'), 'storage_package_schema_owner_mismatch'],
        'another package planning' => [static fn () => $packageEvolution->plan(new StorageSchemaVersionRef('server_registration.memo', 2), $memoV3, 'system:package:larena/other', null, null, null, true), 'storage_package_schema_owner_mismatch'],
    ] as $what => [$call, $code]) {
        try {
            $call();
            throw new RuntimeException($what . ' was let in');
        } catch (StorageRejected $exception) {
            $expect($exception->reasonCode === $code, $what . ' is refused: ' . $exception->reasonCode);
        }
    }
    $expect($connection->table('larena_storage_schemas')->where('schema_id', 'server_registration.memo')->value('current_version') == 2, 'and the schema stays at version 2');

    echo "PackageSchemaEvolutionTest passed.\n";
} finally {
    @unlink($path);
}
