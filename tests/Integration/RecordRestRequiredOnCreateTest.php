<?php

declare(strict_types=1);

use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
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
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\Runtime\VersionedStorage;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * The write rule `required_on_create` over the record API: POST without the value, and PUT or PATCH that sends it empty,
 * answer 422 and name `body.values.<field>`, never the value; PUT without the field keeps it; a request says nothing
 * of the rule, so no member of it, and no transfer that runs, writes a record without the value. The operation under
 * REST answers the same way.
 */
$path = versionedStorageFixtureTempPath('larena-storage-rest-required-on-create-');
$expect = versionedStorageFixtureExpect(...);
$root = dirname(__DIR__, 2);

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    $rule = RecordWriteRules::REQUIRED_ON_CREATE;
    $storage = new VersionedStorage($connection, PropertyTypeRegistry::builtIns(), new VersionedStorageFixtureAuthorizer(),
        new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]), rules: new RecordWriteRules(null, static fn (): bool => true));
    $field = static fn (string $key, string $type, array $more = []): array
        => $more + ['key' => $key, 'type' => $type, 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []];
    $schema = $storage->registerSchemaVersion(['schema_id' => 'example.person', 'owner_package' => 'larena/example', 'fields' => [
        $field('name', 'string', ['required' => true]), $field('email', 'email', [$rule => true]), $field('note', 'string'),
    ]], null, 'user:1')->ref;

    /** @var array<string, ApiOperationDescriptor> $operations */
    $operations = [];
    foreach ((new PackageApiContractLoader())->loadFile($root . '/api.yaml', 'larena/storage')->operations as $operation) {
        $operations[$operation->operationKey] = $operation;
    }
    $records = new RecordOperationHandlers($storage, null, null, $connection);
    $handlers = new MutableOperationHandlerRegistry();
    RecordApiHandlers::register($handlers, static fn (): RecordOperationHandlers => $records, static fn (): \Larena\Storage\Contracts\VersionedStorage => $storage);
    $validator = new RequestSchemaValidator();
    /** @param array<string, mixed> $input @return array<string, mixed> */
    $call = static function (string $key, array $input) use ($operations, $handlers, $validator): array {
        $operation = $operations[$key];
        $request = $validator->validate($operation, $input, 'record-required-test-0001');
        if (!$request->isValid()) {
            return ['error' => 'request_validation_failed', 'status' => 422];
        }
        try {
            return ($handlers->get($operation->handlerReference))($request->input,
                new OperationDescriptor(name: $key, executionMode: OperationExecutionMode::Sync, accessScope: $operation->accessOperations[0]),
                new OperationContext('service:example', bin2hex(random_bytes(16)), metadata: ['rest.input' => $request->input]));
        } catch (ApiOperationException $refusal) {
            return ['error' => $refusal->errorCode, 'status' => $refusal->httpStatus, 'details' => $refusal->answeredDetails()];
        }
    };
    $pairs = static fn (array $values): array => array_map(static fn (string $key, mixed $value): array => ['key' => $key, 'value' => $value], array_keys($values), array_values($values));
    $refused = static function (array $answer, string $message) use ($expect, $rule): void {
        $expect(($answer['status'] ?? null) === 422 && ($answer['error'] ?? null) === 'storage_record_' . $rule
            && array_column($answer['details']['violations'] ?? [], 'code', 'path') === ['body.values.email' => $rule]
            && !str_contains(json_encode($answer, JSON_THROW_ON_ERROR), 'example.test'), $message . ': ' . json_encode($answer));
    };
    $create = static fn (array $values, array $more = []): array => $call(RecordApiHandlers::CREATE,
        ['body' => $more + ['schema_id' => 'example.person', 'owner_ref' => 'person:1', 'values' => $pairs($values)]]);
    $versions = static fn (): int => $connection->table('larena_storage_record_versions')->count();

    $refused($create(['name' => 'Anna']), 'POST without the field');
    foreach (['null' => null, 'an empty string' => '', 'spaces' => " \t", 'an empty list' => []] as $form => $empty) {
        $refused($create(['name' => 'Anna', 'email' => $empty]), 'POST with ' . $form);
    }
    foreach ([$rule, 'import', 'transfer'] as $member) {
        $expect(($create(['name' => 'Anna'], [$member => true])['status'] ?? null) === 422, 'the request has no member for the rule: ' . $member);
    }
    $expect($versions() === 0, 'a refused POST writes nothing');

    $recordId = (string) ($create(['name' => 'Anna', 'email' => 'anna@example.test', 'note' => 'n'])['record']['record_id'] ?? '');
    $expect($recordId !== '', 'a full record is created');
    $change = static fn (string $operation, int $revision, array $values): array => $call($operation, ['path' => ['record_id' => $recordId],
        'body' => ['schema_id' => 'example.person', 'expected_revision' => $revision, 'values' => $pairs($values)]]);
    $values = static fn (): array => $storage->readAdminCurrentVersion('example.person', 'person:1', 'user:1')->values ?? [];
    foreach ([null, '', '  ', []] as $empty) {
        $refused($change(RecordApiHandlers::UPDATE, 1, ['name' => 'Anna', 'email' => $empty]), 'PUT with ' . json_encode($empty));
        $refused($change(RecordApiHandlers::PATCH, 1, ['email' => $empty]), 'PATCH with ' . json_encode($empty));
    }
    $expect($versions() === 1, 'a refused change writes nothing');
    $expect(isset($change(RecordApiHandlers::UPDATE, 1, ['name' => 'Anna B'])['record']) && $values() == ['name' => 'Anna B', 'email' => 'anna@example.test'],
        'PUT without the field keeps its value; a field without the rule is cleared: ' . json_encode($values()));
    $expect(isset($change(RecordApiHandlers::PATCH, 2, ['email' => 'b@example.test'])['record']) && $values()['email'] === 'b@example.test', 'PATCH replaces the value');
    try {
        $records->handle(RecordOperationHandlers::descriptors()[RecordOperationHandlers::UPDATE], new OperationContext('service:example', bin2hex(random_bytes(16)), metadata: [
            'schema_id' => 'example.person', 'schema_version' => $schema->version, 'owner_ref' => 'person:1', 'record_id' => $recordId, 'expected_revision' => 3,
            'values' => ['name' => 'Anna', 'email' => ''],
        ]));
        throw new RuntimeException('the operation erased the value');
    } catch (StorageValuesRejected $rejected) {
        $expect(array_column($rejected->violations, 'rule', 'field') === ['email' => $rule], 'the operation refuses as REST does');
    }

    echo "RecordRestRequiredOnCreateTest passed.\n";
} finally {
    @unlink($path);
}
