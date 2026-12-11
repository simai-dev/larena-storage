<?php

declare(strict_types=1);

use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Rest\Contracts\ApiOperationDescriptor;
use Larena\Rest\Exceptions\ApiOperationException;
use Larena\Rest\Registry\MutableOperationHandlerRegistry;
use Larena\Rest\Registry\PackageApiContractLoader;
use Larena\Rest\Runtime\RequestSchemaValidator;
use Larena\Storage\Compatibility\Rest\RecordApiHandlers;
use Larena\Storage\PackageSchemas\PackageSchemaAuthorizer;
use Larena\Storage\PackageSchemas\PackageSchemaRegistration;
use Larena\Storage\Runtime\RecordOperationHandlers;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * Clearing a field over the record API (storage.record.create, storage.record.update): a field sent with no value —
 * null, an empty or blank string, an empty list — is left out of the written version, whatever its type, as the admin's
 * card does; a required field sent so is refused as required_field_missing; a field the schema has not is refused
 * whatever its value; a value that is not empty (false, 0, "0" among them) is written as before. The request passes
 * the declared schema of api.yaml first, as in RecordRestApiTest, so the schema is checked to let the empty forms in.
 */

$path = versionedStorageFixtureTempPath('larena-storage-record-clear-');
$expect = versionedStorageFixtureExpect(...);
$root = dirname(__DIR__, 2);

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    $audit = new VersionedStorageFixtureAuditSink();
    $storage = versionedStorageFixtureStorage($connection, new VersionedStorageFixtureAuthorizer(), $audit);
    $schemas = new PackageSchemaRegistration(
        new \Larena\Storage\Runtime\VersionedStorage(
            $connection,
            PropertyTypeRegistry::builtIns(),
            new PackageSchemaAuthorizer(),
            new \Larena\Audit\Runtime\AuditEventPipeline(new \Larena\Audit\Runtime\DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]),
        ),
        PropertyTypeRegistry::builtIns(),
    );
    $field = static fn (string $key, string $type, bool $required = false, array $constraints = []): array
        => ['key' => $key, 'type' => $type, 'type_version' => 1, 'required' => $required, 'visibility' => 'admin', 'constraints' => $constraints];
    $options = ['options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']]];
    // One optional field of every type the «Clients» of the registration server use, beside a required name.
    $card = $schemas->register('larena/server-registration', ['schema_id' => 'server_registration.card', 'owner_package' => 'larena/server-registration', 'fields' => [
        $field('name', 'string', true, ['min_length' => 1, 'max_length' => 200]),
        $field('title', 'string'),
        $field('note', 'text'),
        $field('amount', 'number'),
        $field('count', 'integer'),
        $field('active', 'boolean'),
        $field('email', 'email'),
        $field('stage', 'choice', false, $options),
        $field('tags', 'choices', false, $options),
        $field('starts_at', 'datetime'),
        $field('document', 'file'),
        $field('section', 'record', false, ['target_structure_id' => 'workbench.sections']),
    ]]);
    // Every field required, one per kind of value: a string, a list, a date and time, a reference.
    $schemas->register('larena/server-registration', ['schema_id' => 'server_registration.strict', 'owner_package' => 'larena/server-registration', 'fields' => [
        $field('name', 'string', true),
        $field('tags', 'choices', true, $options),
        $field('starts_at', 'datetime', true),
        $field('section', 'record', true, ['target_structure_id' => 'workbench.sections']),
    ]]);
    // The section the references name: a reference names a record there is (RecordWriteRules, «Состав 1»).
    versionedStorageFixtureReferenceTarget($connection, $storage, 'workbench.sections', 'record-' . str_repeat('0a', 16));
    // No required field at all.
    $schemas->register('larena/server-registration', ['schema_id' => 'server_registration.memo', 'owner_package' => 'larena/server-registration', 'fields' => [
        $field('note', 'text'),
        $field('title', 'string'),
    ]]);

    $contract = (new PackageApiContractLoader())->loadFile($root . '/api.yaml', 'larena/storage');
    /** @var array<string, ApiOperationDescriptor> $operations */
    $operations = [];
    foreach ($contract->operations as $operation) {
        $operations[$operation->operationKey] = $operation;
    }
    $records = new RecordOperationHandlers($storage, null, null, $connection);
    $handlers = new MutableOperationHandlerRegistry();
    RecordApiHandlers::register(
        $handlers,
        static fn (): RecordOperationHandlers => $records,
        static fn (): \Larena\Storage\Contracts\VersionedStorage => $storage,
    );
    $validator = new RequestSchemaValidator();
    /**
     * @param array{path?: array<string, mixed>, query?: array<string, mixed>, body?: array<string, mixed>} $input
     * @return array<string, mixed> the answer's data, or ['error' => code, 'status' => HTTP status] for a refusal
     */
    $call = static function (string $key, array $input) use ($operations, $handlers, $validator, $expect): array {
        $operation = $operations[$key];
        $request = $validator->validate($operation, $input, $operation->idempotencyRequired ? 'record-clear-test-0001' : null);
        if (!$request->isValid()) {
            return ['error' => 'request_validation_failed', 'status' => 422, 'paths' => array_column($request->errors, 'path')];
        }
        $handler = $handlers->get($operation->handlerReference);
        $descriptor = new OperationDescriptor(name: $operation->operationKey, executionMode: OperationExecutionMode::Sync, accessScope: $operation->accessOperations[0]);
        $context = new OperationContext('service:registration', bin2hex(random_bytes(16)), metadata: ['rest.input' => $request->input]);
        try {
            $payload = $handler($request->input, $descriptor, $context);
        } catch (ApiOperationException $refusal) {
            return ['error' => $refusal->errorCode, 'status' => $refusal->httpStatus, 'details' => $refusal->answeredDetails()];
        }
        $response = $validator->validateResponse($operation, $payload);
        $expect($response->isValid(), $key . ' answers within its declared response: ' . json_encode($response->errors));

        return $response->payload;
    };
    $pairs = static fn (array $values): array => array_map(static fn (string $key, mixed $value): array => ['key' => $key, 'value' => $value], array_keys($values), array_values($values));
    $violations = static fn (array $answer): array => array_column($answer['details']['violations'] ?? [], 'code', 'path');
    $refused = static function (array $answer, string $code, array $named, string $message) use ($expect, $violations): void {
        $expect(($answer['status'] ?? null) === 422 && ($answer['error'] ?? null) === $code && $violations($answer) === $named, $message . ': ' . json_encode($answer));
    };
    $versions = static fn (): int => $connection->table('larena_storage_record_versions')->count();
    /** @return array{0: array<string, mixed>, 1: string} the stored values of the record's current version and their hash */
    $stored = static function (string $recordId) use ($connection): array {
        $row = $connection->table('larena_storage_record_versions')->where('record_id', $recordId)->orderByDesc('revision')->first(['values_json', 'content_hash']);

        $values = json_decode((string) $row->values_json, true, 512, JSON_THROW_ON_ERROR);
        ksort($values);

        return [$values, (string) $row->content_hash];
    };
    $create = static fn (string $schema, string $owner, array $values): array => $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => $schema, 'owner_ref' => $owner, 'values' => $pairs($values)]]);
    $read = static function (string $schema, string $recordId) use ($call): array {
        $answer = $call(RecordApiHandlers::READ, ['query' => ['schema_id' => $schema, 'record_id' => $recordId]]);

        return [(int) ($answer['record']['revision'] ?? 0), array_column($answer['record']['values'] ?? [], 'value', 'key')];
    };
    $update = static function (string $schema, string $recordId, array $values) use ($call, $read, $pairs): array {
        return $call(RecordApiHandlers::UPDATE, ['path' => ['record_id' => $recordId], 'body' => [
            'schema_id' => $schema, 'expected_revision' => $read($schema, $recordId)[0], 'values' => $pairs($values),
        ]]);
    };

    // What «no value» is sent as, for a field of any type.
    $empties = ['null' => null, 'an empty string' => '', 'a blank string' => " \t", 'an empty list' => []];
    $full = [
        'name' => 'Acme', 'title' => 'Client', 'note' => "Line one\nLine two", 'amount' => '12.5', 'count' => 3, 'active' => true,
        'email' => 'office@acme.test', 'stage' => 'a', 'tags' => ['a', 'b'], 'starts_at' => '2026-12-08T10:15:00',
        'document' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479', 'section' => 'record-' . str_repeat('0a', 16),
    ];

    // 1. Values that are not empty are written as before, every type.
    $created = $create('server_registration.card', 'card:1', $full);
    $recordId = (string) ($created['record']['record_id'] ?? '');
    $expect(($created['record']['revision'] ?? null) === 1, 'a record with a value of every type is created: ' . json_encode($created));
    [, $values] = $read('server_registration.card', $recordId);
    ksort($full);
    $expect($values === $full, 'every value is stored as sent: ' . json_encode($values));

    // 2. Update: each optional field, sent in each empty form, is left out of the next version; the others stay. The
    //    version is the one a request without the field writes (the same stored values and hash).
    $optional = array_values(array_diff(array_keys($full), ['name']));
    foreach ($optional as $key) {
        $left = $update('server_registration.card', $recordId, array_diff_key($full, [$key => true]));
        $expect(isset($left['record']['revision']), $key . ' left out is written: ' . json_encode($left));
        [$leftValues, $leftHash] = $stored($recordId);
        $expect(!array_key_exists($key, $leftValues), $key . ' left out is not in the version');
        foreach ($empties as $form => $empty) {
            $cleared = $update('server_registration.card', $recordId, [$key => $empty] + $full);
            $expect(isset($cleared['record']['revision']), $key . ' sent as ' . $form . ' is written: ' . json_encode($cleared));
            [$clearedValues, $clearedHash] = $stored($recordId);
            $expect($clearedValues === $leftValues && $clearedHash === $leftHash, $key . ' sent as ' . $form . ' is left out of the version: ' . json_encode($clearedValues));
            [, $values] = $read('server_registration.card', $recordId);
            $expect($values === array_diff_key($full, [$key => true]), $key . ' sent as ' . $form . ' is not read back, the other fields are: ' . json_encode($values));
            // The value is put back, so the next form clears a field that has one.
            $back = $update('server_registration.card', $recordId, $full);
            $expect(isset($back['record']['revision']) && $read('server_registration.card', $recordId)[1] === $full, $key . ' is written again after ' . $form);
        }
    }

    // 3. Values that only look empty are values: false, 0 and "0" are written.
    $falsy = $update('server_registration.card', $recordId, ['name' => 'Acme', 'title' => '0', 'count' => 0, 'active' => false, 'amount' => '0']);
    $expect(isset($falsy['record']['revision']), 'false, 0 and "0" are written: ' . json_encode($falsy));
    $expect($stored($recordId)[0] === ['active' => false, 'amount' => '0', 'count' => 0, 'name' => 'Acme', 'title' => '0'], 'false, 0 and "0" are stored: ' . json_encode($stored($recordId)[0]));

    // 4. Several fields cleared at once, the required one kept.
    $several = $update('server_registration.card', $recordId, ['name' => 'Acme', 'title' => null, 'count' => '', 'active' => null, 'amount' => [], 'tags' => []]);
    $expect(isset($several['record']['revision']) && $stored($recordId)[0] === ['name' => 'Acme'], 'every field sent empty is cleared: ' . json_encode($stored($recordId)[0]));

    // 5. A required field sent empty is refused as a missing one, in any form, and nothing is written.
    $before = $versions();
    foreach ($empties as $form => $empty) {
        $refused($update('server_registration.card', $recordId, ['name' => $empty, 'title' => 'T']), 'storage_record_required_field_missing',
            ['body.values.name' => 'required_field_missing'], 'an update with the required field sent as ' . $form);
        $refused($create('server_registration.card', 'card:x', ['name' => $empty]), 'storage_record_required_field_missing',
            ['body.values.name' => 'required_field_missing'], 'a create with the required field sent as ' . $form);
    }
    $strict = ['name' => 'N', 'tags' => ['a'], 'starts_at' => '2026-12-08T10:15:00', 'section' => 'record-' . str_repeat('0a', 16)];
    foreach (array_keys($strict) as $key) {
        foreach ($empties as $form => $empty) {
            $refused($create('server_registration.strict', 'strict:x', [$key => $empty] + $strict), 'storage_record_required_field_missing',
                ['body.values.' . $key => 'required_field_missing'], 'a required ' . $key . ' sent as ' . $form);
        }
    }
    // Every empty required field is named at once, in the schema's order.
    $refused($create('server_registration.strict', 'strict:x', ['name' => '', 'tags' => [], 'starts_at' => null, 'section' => null]), 'storage_record_required_field_missing',
        ['body.values.name' => 'required_field_missing', 'body.values.tags' => 'required_field_missing',
            'body.values.starts_at' => 'required_field_missing', 'body.values.section' => 'required_field_missing'], 'every required field sent empty');
    $expect($versions() === $before, 'a refused clearing writes nothing');

    // 6. A field the schema has not is refused whatever its value: an empty one is not passed over.
    foreach ($empties as $form => $empty) {
        $refused($update('server_registration.card', $recordId, ['name' => 'Acme', 'phone' => $empty]), 'storage_record_unknown_field',
            ['body.values.phone' => 'unknown_field'], 'an unknown field sent as ' . $form);
    }
    // A value its type refuses is still refused: only the empty forms are «no value».
    $refused($update('server_registration.card', $recordId, ['name' => 'Acme', 'count' => 'many', 'email' => 'not an address', 'tags' => ['z']]), 'storage_record_field_invalid',
        ['body.values.count' => 'property_integer_not_canonical', 'body.values.email' => 'property_email_invalid', 'body.values.tags' => 'property_choices_not_in_options'],
        'values their types refuse');
    $expect($versions() === $before, 'a refused update writes nothing');

    // 7. Create: a field sent empty is not stored either.
    $sparse = $create('server_registration.card', 'card:2', ['name' => 'Second', 'title' => '', 'note' => null, 'tags' => [], 'email' => 'second@acme.test']);
    $expect(isset($sparse['record']['record_id']) && $stored((string) $sparse['record']['record_id'])[0] === ['email' => 'second@acme.test', 'name' => 'Second'],
        'a create stores no empty field: ' . json_encode($sparse));

    // 8. A schema with no required field: a write whose every field is sent empty clears the record of all its values
    //    (it stays, and reads with no values), while a write that names no field at all stays refused.
    $memo = $create('server_registration.memo', 'memo:1', ['note' => 'Kept', 'title' => 'T']);
    $memoId = (string) ($memo['record']['record_id'] ?? '');
    $emptied = $update('server_registration.memo', $memoId, ['note' => null, 'title' => '']);
    $expect(($emptied['record']['revision'] ?? null) === 2 && $stored($memoId)[0] === [] && $read('server_registration.memo', $memoId) === [2, []],
        'a record is cleared of every field and read back: ' . json_encode($emptied));
    $refilled = $update('server_registration.memo', $memoId, ['note' => 'Again']);
    $expect(($refilled['record']['revision'] ?? null) === 3 && $read('server_registration.memo', $memoId) === [3, ['note' => 'Again']], 'a cleared record is written over: ' . json_encode($refilled));
    $bare = $create('server_registration.memo', 'memo:2', ['note' => [], 'title' => ' ']);
    $expect(($bare['record']['revision'] ?? null) === 1 && $read('server_registration.memo', (string) $bare['record']['record_id']) === [1, []], 'a record is created with no values: ' . json_encode($bare));
    $before = $versions();
    $requestInvalid = static function (array $answer, string $message) use ($expect): void {
        $expect(($answer['status'] ?? null) === 422 && ($answer['error'] ?? null) === 'request_invalid', $message . ': ' . json_encode($answer));
    };
    $requestInvalid($call(RecordApiHandlers::UPDATE, ['path' => ['record_id' => $memoId], 'body' => ['schema_id' => 'server_registration.memo', 'expected_revision' => 3, 'values' => []]]),
        'an update that names no field');
    $requestInvalid($create('server_registration.memo', 'memo:x', []), 'a create that names no field');
    $expect($versions() === $before, 'a write that names no field writes nothing');

    // 9. The declared request schema lets every empty form in, and still wants `value` in each pair.
    $operation = $operations[RecordApiHandlers::UPDATE];
    foreach ($empties as $form => $empty) {
        $request = $validator->validate($operation, ['path' => ['record_id' => $memoId], 'body' => [
            'schema_id' => 'server_registration.memo', 'expected_revision' => 2, 'values' => [['key' => 'note', 'value' => $empty]],
        ]], 'record-clear-test-0001');
        $expect($request->isValid(), 'api.yaml lets a value sent as ' . $form . ' in: ' . json_encode($request->errors));
    }
    $keyOnly = $call(RecordApiHandlers::UPDATE, ['path' => ['record_id' => $memoId], 'body' => ['schema_id' => 'server_registration.memo', 'expected_revision' => 2, 'values' => [['key' => 'note']]]]);
    $expect(($keyOnly['error'] ?? null) === 'request_validation_failed', 'a pair without `value` is outside the declared request: ' . json_encode($keyOnly));

    // 10. The registry operation itself (any transport, a field map in place of pairs) clears the same way.
    $direct = $records->handle(RecordOperationHandlers::descriptors()[RecordOperationHandlers::UPDATE], new OperationContext('service:registration', bin2hex(random_bytes(16)), metadata: [
        'schema_id' => 'server_registration.card', 'schema_version' => $card->ref->version, 'owner_ref' => 'card:2',
        'record_id' => (string) $sparse['record']['record_id'], 'expected_revision' => 1, 'values' => ['name' => 'Second', 'email' => null],
    ]));
    $expect(($direct['record']['revision'] ?? null) === 2 && $stored((string) $sparse['record']['record_id'])[0] === ['name' => 'Second'], 'the operation clears a field sent as null');
    try {
        $records->handle(RecordOperationHandlers::descriptors()[RecordOperationHandlers::UPDATE], new OperationContext('service:registration', bin2hex(random_bytes(16)), metadata: [
            'schema_id' => 'server_registration.card', 'schema_version' => $card->ref->version, 'owner_ref' => 'card:2',
            'record_id' => (string) $sparse['record']['record_id'], 'expected_revision' => 2, 'values' => ['name' => null],
        ]));
        throw new RuntimeException('a required field sent as null was written');
    } catch (\Larena\Storage\Exceptions\StorageValuesRejected $rejected) {
        $expect($rejected->reasonCode === 'storage_record_required_field_missing' && array_column($rejected->violations, 'rule', 'field') === ['name' => 'required_field_missing'],
            'the operation refuses a required field sent as null');
    }

    // 11. The rule is the versioned storage's own now (RecordWriteRules «Состав 0»: one definition of «empty» in
    //     SchemaDefinitionNormalizer::normalizeValues()), so what a package writes through it directly is read the same
    //     way as REST: an empty string is no value.
    $written = $storage->create('memo:3', new \Larena\Storage\Contracts\StorageSchemaVersionRef('server_registration.memo', 1), ['title' => ''], 'user:admin');
    $expect($written->version->values === [], 'the storage under the operations keeps an empty string as a value');

    echo "RecordRestFieldClearTest passed.\n";
} finally {
    @unlink($path);
}
