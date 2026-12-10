<?php

declare(strict_types=1);

use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Core\Registry\CoreOperationProvider;
use Larena\Core\Registry\DeclaredOperationRegistry;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Rest\Contracts\ApiOperationDescriptor;
use Larena\Rest\Exceptions\ApiOperationException;
use Larena\Rest\Registry\CoreOperationParityChecker;
use Larena\Rest\Registry\MutableOperationHandlerRegistry;
use Larena\Rest\Registry\PackageApiContractLoader;
use Larena\Rest\Runtime\RequestSchemaValidator;
use Larena\Storage\Compatibility\Rest\RecordApiHandlers;
use Larena\Storage\PackageSchemas\PackageSchemaAuthorizer;
use Larena\Storage\PackageSchemas\PackageSchemaRegistration;
use Larena\Storage\Registry\StorageOperationProvider;
use Larena\Storage\Runtime\RecordOperationHandlers;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * One record over the administration API, as an outside system reaches it with a token (the Larena server keeps its
 * «Clients» in schemas of its own package): create, read, update. The three endpoints of api.yaml are read by REST's
 * own loader, a request is checked against its declared schema, the registered handler runs, and its answer is checked
 * against the declared response — what REST's dispatcher does around a handler. The HTTP path with a bearer token is
 * the application's test.
 */

$path = versionedStorageFixtureTempPath('larena-storage-record-rest-');
$expect = versionedStorageFixtureExpect(...);
$root = dirname(__DIR__, 2);

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    $audit = new VersionedStorageFixtureAuditSink();
    $authorizer = new VersionedStorageFixtureAuthorizer();
    $storage = versionedStorageFixtureStorage($connection, $authorizer, $audit);

    // The schemas are a package's own, registered with no person (StoragePackageSchemas), not a workbench structure.
    $schemas = new PackageSchemaRegistration(
        new \Larena\Storage\Runtime\VersionedStorage(
            $connection,
            PropertyTypeRegistry::builtIns(),
            new PackageSchemaAuthorizer(),
            new \Larena\Audit\Runtime\AuditEventPipeline(new \Larena\Audit\Runtime\DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]),
        ),
        PropertyTypeRegistry::builtIns(),
    );
    $fields = [
        ['key' => 'name', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'admin', 'constraints' => ['min_length' => 1, 'max_length' => 200]],
        ['key' => 'email', 'type' => 'email', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
    ];
    $client = $schemas->register('larena/server-registration', ['schema_id' => 'server_registration.client', 'owner_package' => 'larena/server-registration', 'fields' => $fields]);
    $contact = $schemas->register('larena/server-registration', ['schema_id' => 'server_registration.contact', 'owner_package' => 'larena/server-registration', 'reason_required' => true, 'fields' => $fields]);
    $expect($client->ownerPackage === 'larena/server-registration' && $contact->reasonRequired, 'two schemas of a package, one whose changes need a reason');

    // 1. api.yaml declares the three endpoints so that the token API lets them through, and binds each to a registry
    //    operation whose access code the endpoint names.
    $contract = (new PackageApiContractLoader())->loadFile($root . '/api.yaml', 'larena/storage');
    /** @var array<string, ApiOperationDescriptor> $operations */
    $operations = [];
    foreach ($contract->operations as $operation) {
        $operations[$operation->operationKey] = $operation;
    }
    $declared = [
        RecordApiHandlers::CREATE => ['POST', '/api/v1/admin/storage/records', 201],
        RecordApiHandlers::READ => ['GET', '/api/v1/admin/storage/record', 200],
        RecordApiHandlers::UPDATE => ['PUT', '/api/v1/admin/storage/records/{record_id}', 200],
    ];
    $registry = DeclaredOperationRegistry::fromProviders([new CoreOperationProvider(), new StorageOperationProvider()]);
    foreach ($declared as $key => [$method, $route, $status]) {
        $operation = $operations[$key] ?? null;
        $expect($operation instanceof ApiOperationDescriptor, $key . ' is declared in api.yaml');
        $expect($operation->method->value === $method && $operation->path === $route && $operation->responseStatus === $status, $key . ' is ' . $method . ' ' . $route);
        // What RequireTokenChannel asks of an operation a token may run.
        $expect(!$operation->usesAuthenticationBoundary()
            && $operation->sessionTransition === ApiOperationDescriptor::SESSION_TRANSITION_NONE
            && $operation->authChannels === [ApiOperationDescriptor::AUTH_CHANNEL_ADMIN_SESSION]
            && $operation->accessMode === ApiOperationDescriptor::ACCESS_MODE_ACCESS_OPERATIONS, $key . ' can be run with a token');
        $expect($operation->handlerReference === $key && $registry->has($key), $key . ' is bound to its registry operation');
        $expect($operation->accessOperations === [$registry->describe($key)->accessScope], $key . ' names the operation\'s access code');
        $expect($operation->isMutation() === ($method !== 'GET') && $operation->idempotencyRequired === ($method !== 'GET'), $key . ' is a mutation with an idempotency key, or a read');
    }
    $expect($registry->describe(RecordApiHandlers::READ)->isRead() && $registry->describe(RecordApiHandlers::READ)->auditEvent === null, 'the read is a read in the registry');
    $parity = (new CoreOperationParityChecker($registry))->check([$contract], ['larena/storage' => $root]);
    $expect($parity['status'] === 'passed' && $parity['operations_bound_to_the_registry'] >= 3, 'api.yaml agrees with operations.yaml and access.yaml: ' . json_encode($parity['findings']));
    $expect(array_diff(['DELETE'], array_map(static fn (ApiOperationDescriptor $o): string => $o->method->value, $contract->operations)) === ['DELETE'], 'no removal over REST');

    // 2. The handlers, registered as the provider registers them, called as REST's dispatcher calls them.
    $handlers = new MutableOperationHandlerRegistry();
    RecordApiHandlers::register(
        $handlers,
        static fn (): RecordOperationHandlers => new RecordOperationHandlers($storage, null, null, $connection),
        static fn (): \Larena\Storage\Contracts\VersionedStorage => $storage,
    );
    $validator = new RequestSchemaValidator();
    $service = 'service:registration';
    /**
     * @param array{path?: array<string, mixed>, query?: array<string, mixed>, body?: array<string, mixed>} $input
     * @return array<string, mixed> the answer's data, or ['error' => code, 'status' => HTTP status] for a refusal
     */
    $call = static function (string $key, array $input, string $actor = 'service:registration') use ($operations, $handlers, $validator, $expect): array {
        $operation = $operations[$key];
        $request = $validator->validate($operation, $input, $operation->idempotencyRequired ? 'record-rest-test-0001' : null);
        if (!$request->isValid()) {
            return ['error' => 'request_validation_failed', 'status' => 422, 'paths' => array_column($request->errors, 'path')];
        }
        $handler = $handlers->get($operation->handlerReference);
        $expect(is_callable($handler), $key . ' has a registered handler');
        // REST's own descriptor and context: the operation key, the caller as the actor.
        $descriptor = new OperationDescriptor(name: $operation->operationKey, executionMode: OperationExecutionMode::Sync, accessScope: $operation->accessOperations[0]);
        $context = new OperationContext($actor, bin2hex(random_bytes(16)), metadata: ['rest.input' => $request->input]);
        try {
            $payload = $handler($request->input, $descriptor, $context);
        } catch (ApiOperationException $refusal) {
            return ['error' => $refusal->errorCode, 'status' => $refusal->httpStatus, 'details' => $refusal->answeredDetails()];
        }
        $response = $validator->validateResponse($operation, $payload);
        $expect($response->isValid(), $key . ' answers within its declared response: ' . json_encode($response->errors));

        return $response->payload;
    };
    $refused = static function (array $answer, int $status, string $code, string $message) use ($expect): void {
        $expect(($answer['status'] ?? null) === $status && ($answer['error'] ?? null) === $code, $message . ': ' . json_encode($answer));
    };
    $pairs = static fn (array $values): array => array_map(static fn (string $key, mixed $value): array => ['key' => $key, 'value' => $value], array_keys($values), array_values($values));
    // What the caller gets beside the code: path => code of every refused field (the message is REST's fixed text).
    $violations = static function (array $answer) use ($expect): array {
        $named = [];
        foreach ($answer['details']['violations'] ?? [] as $violation) {
            $expect(array_keys($violation) === ['code', 'path', 'message'] && $violation['message'] === 'The value was rejected.', 'a violation is {code, path, message}: ' . json_encode($violation));
            $named[$violation['path']] = $violation['code'];
        }

        return $named;
    };
    $time = static fn (mixed $value): bool => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $value) === 1
        && abs(time() - (int) strtotime($value)) < 300;
    $versions = static fn (): int => $connection->table('larena_storage_record_versions')->count();

    // 3. Create: the record and its first revision, written as the caller; the schema's current version by default.
    $created = $call(RecordApiHandlers::CREATE, ['body' => [
        'schema_id' => 'server_registration.client', 'owner_ref' => 'client:cli_1',
        'values' => $pairs(['name' => 'Acme', 'email' => 'office@acme.test']), 'reason' => 'Signed the contract',
    ]]);
    $record = $created['record'] ?? [];
    $expect(($record['revision'] ?? null) === 1 && ($record['owner_ref'] ?? null) === 'client:cli_1' && ($record['schema_id'] ?? null) === 'server_registration.client'
        && preg_match('/^record-[a-f0-9]{32}$/', (string) ($record['record_id'] ?? '')) === 1, 'create answers the record and revision 1: ' . json_encode($created));
    $recordId = (string) $record['record_id'];
    $expect($time($record['updated_at'] ?? null) && array_keys($record) === ['schema_id', 'record_id', 'revision', 'owner_ref', 'updated_at'],
        'create answers when the version was written, with its offset: ' . json_encode($record));
    $events = $audit->ofType('storage.record.created');
    $expect(count($events) === 1 && $events[0]->actor === $service && ($events[0]->payload['reason'] ?? null) === 'Signed the contract'
        && ($events[0]->payload['record_id'] ?? null) === $recordId, 'the Audit event names the caller and carries the reason');
    $expect(in_array('storage.record.create', $authorizer->asked, true), 'Storage asked the caller\'s right to create');
    $named = $call(RecordApiHandlers::CREATE, ['body' => [
        'schema_id' => 'server_registration.client', 'schema_version' => 1, 'owner_ref' => 'client:cli_2', 'values' => $pairs(['name' => 'Second']),
    ]]);
    $expect(($named['record']['revision'] ?? null) === 1, 'create with the named current schema version');

    $before = $versions();
    $refused($call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.none', 'owner_ref' => 'client:x', 'values' => $pairs(['name' => 'X'])]]),
        404, 'storage_schema_unknown', 'an unknown schema');
    $refused($call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.client', 'schema_version' => 7, 'owner_ref' => 'client:x', 'values' => $pairs(['name' => 'X'])]]),
        409, 'storage_record_schema_not_current', 'a schema version that is not the current one');
    $refused($call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:cli_1', 'values' => $pairs(['name' => 'Again'])]]),
        409, 'storage_record_owner_conflict', 'a taken owner ref');
    // The schema refuses the values: the code names the rule.
    // and every refused field is named by its key (not its place in the list) with its rule.
    $missing = $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:x', 'values' => $pairs(['email' => 'a@b.test'])]]);
    $refused($missing, 422, 'storage_record_required_field_missing', 'a required field left out');
    $expect($violations($missing) === ['body.values.name' => 'required_field_missing'], 'the missing field is named: ' . json_encode($missing));
    $unknown = $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:x', 'values' => $pairs(['name' => 'X', 'phone' => '1'])]]);
    $refused($unknown, 422, 'storage_record_unknown_field', 'a field the schema has not');
    $expect($violations($unknown) === ['body.values.phone' => 'unknown_field'], 'the unknown field is named: ' . json_encode($unknown));
    $invalid = $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:x', 'values' => $pairs(['name' => 'X', 'email' => 'not an address'])]]);
    $refused($invalid, 422, 'storage_record_field_invalid', 'a value its type refuses');
    $expect($violations($invalid) === ['body.values.email' => 'property_email_invalid'], 'the refused value is named with its type\'s rule: ' . json_encode($invalid));
    $expect(!str_contains(json_encode($invalid), 'not an address'), 'the refused value is not answered');
    $long = $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:x', 'values' => $pairs(['name' => str_repeat('n', 201)])]]);
    $expect($violations($long) === ['body.values.name' => 'property_string_max_length'],
        'a value too long says so: ' . json_encode($long));
    // All of them at once, in the order they are found: the fields the schema has not, then the schema's own; the error code is the first one's.
    $several = $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:x',
        'values' => $pairs(['email' => 'not an address', 'phone' => '1', 'fax' => '2'])]]);
    $refused($several, 422, 'storage_record_unknown_field', 'several refused fields');
    $expect($violations($several) === ['body.values.phone' => 'unknown_field', 'body.values.fax' => 'unknown_field',
        'body.values.name' => 'required_field_missing', 'body.values.email' => 'property_email_invalid'], 'every refused field is named: ' . json_encode($several));
    $twice = $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:x',
        'values' => [['key' => 'name', 'value' => 'X'], ['key' => 'name', 'value' => 'Y']]]]);
    $refused($twice, 422, 'storage_record_values_invalid', 'a field named twice');
    $expect($violations($twice) === ['body.values.name' => 'field_duplicate'], 'the field named twice is named: ' . json_encode($twice));
    // The same refusal outside REST is what it was: a StorageRejected with the first field's reason code.
    try {
        $storage->create('client:x', $client->ref, ['email' => 'not an address', 'phone' => '1'], 'user:admin');
        throw new RuntimeException('values the schema refuses were written');
    } catch (\Larena\Storage\Exceptions\StorageRejected $rejected) {
        $expect($rejected->reasonCode === 'storage_record_unknown_field' && $rejected->getMessage() === 'storage_record_unknown_field'
            && $rejected instanceof \Larena\Storage\Exceptions\StorageValuesRejected && array_column($rejected->violations, 'rule', 'field') === [
                'phone' => 'unknown_field', 'name' => 'required_field_missing', 'email' => 'field_invalid',
            ], 'the storage refusal keeps its reason code and names the fields');
    }
    $refused($call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:x', 'values' => []]]),
        422, 'request_invalid', 'no values');
    // The declared request schema refuses a field map and an unknown property before the handler runs.
    $bad = $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:x', 'values' => ['name' => 'X'], 'archived' => true]]);
    $refused($bad, 422, 'request_validation_failed', 'a request outside the declared schema');
    $expect(in_array('body.values', $bad['paths'], true) && in_array('body.archived', $bad['paths'], true), 'the violated paths are named: ' . json_encode($bad['paths']));
    $expect($versions() === $before, 'a refused create writes nothing');

    // 4. Read: by the owner ref and by the record id, the values, the revision and the archive state.
    $expected = [['key' => 'email', 'value' => 'office@acme.test'], ['key' => 'name', 'value' => 'Acme']];
    $byOwner = $call(RecordApiHandlers::READ, ['query' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:cli_1']]);
    $byId = $call(RecordApiHandlers::READ, ['query' => ['schema_id' => 'server_registration.client', 'record_id' => $recordId]]);
    $expect($byOwner === $byId && $byId['record'] === [
        'schema_id' => 'server_registration.client', 'schema_version' => 1, 'record_id' => $recordId, 'revision' => 1,
        'owner_ref' => 'client:cli_1', 'archived' => false, 'updated_at' => $record['updated_at'], 'updated_by' => $service, 'values' => $expected,
    ], 'the record reads the same by its owner ref and by its id: ' . json_encode($byId));
    $expect(in_array('storage.record.read', $authorizer->asked, true), 'Storage asked the caller\'s right to read');
    $refused($call(RecordApiHandlers::READ, ['query' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:none']]), 404, 'storage_record_unknown', 'no record under the owner ref');
    $refused($call(RecordApiHandlers::READ, ['query' => ['schema_id' => 'server_registration.client', 'record_id' => 'record-' . str_repeat('0', 32)]]), 404, 'storage_record_unknown', 'no record of that id');
    $refused($call(RecordApiHandlers::READ, ['query' => ['schema_id' => 'server_registration.contact', 'record_id' => $recordId]]), 404, 'storage_record_unknown', 'a record of another schema is not there');
    $refused($call(RecordApiHandlers::READ, ['query' => ['schema_id' => 'server_registration.none', 'owner_ref' => 'client:cli_1']]), 404, 'storage_schema_unknown', 'a read of an unknown schema');
    $refused($call(RecordApiHandlers::READ, ['query' => ['schema_id' => 'server_registration.client']]), 422, 'request_invalid', 'a read that names no record');
    $refused($call(RecordApiHandlers::READ, ['query' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:cli_1', 'record_id' => $recordId]]), 422, 'request_invalid', 'a read that names the record twice');

    // 5. Update: a compare-and-swap on the revision read, as the caller, the values replaced.
    $updated = $call(RecordApiHandlers::UPDATE, ['path' => ['record_id' => $recordId], 'body' => [
        'schema_id' => 'server_registration.client', 'expected_revision' => 1, 'values' => $pairs(['name' => 'Acme Ltd']), 'reason' => 'Renamed',
    ]]);
    $expect($time($updated['record']['updated_at'] ?? null) && $updated['record'] === ['schema_id' => 'server_registration.client', 'record_id' => $recordId, 'revision' => 2,
        'owner_ref' => 'client:cli_1', 'updated_at' => $updated['record']['updated_at']], 'update answers revision 2 and its time: ' . json_encode($updated));
    $events = $audit->ofType('storage.record.updated');
    $expect(count($events) === 1 && $events[0]->actor === $service && ($events[0]->payload['reason'] ?? null) === 'Renamed', 'the update\'s Audit event names the caller and carries the reason');
    $after = $call(RecordApiHandlers::READ, ['query' => ['schema_id' => 'server_registration.client', 'record_id' => $recordId]]);
    $expect($after['record']['revision'] === 2 && $after['record']['values'] === [['key' => 'name', 'value' => 'Acme Ltd']], 'the values are replaced: ' . json_encode($after));

    $before = $versions();
    $stale = ['path' => ['record_id' => $recordId], 'body' => ['schema_id' => 'server_registration.client', 'expected_revision' => 1, 'values' => $pairs(['name' => 'Late'])]];
    $refused($call(RecordApiHandlers::UPDATE, $stale), 409, 'storage_record_revision_conflict', 'a stale revision');
    $refused($call(RecordApiHandlers::UPDATE, ['path' => ['record_id' => 'record-' . str_repeat('0', 32)], 'body' => $stale['body']]), 404, 'storage_record_unknown', 'an update of a record that is not there');
    $refused($call(RecordApiHandlers::UPDATE, ['path' => ['record_id' => $recordId], 'body' => ['schema_id' => 'server_registration.contact'] + $stale['body']]),
        404, 'storage_record_unknown', 'an update of a record of another schema');
    $refused($call(RecordApiHandlers::UPDATE, ['path' => ['record_id' => $recordId], 'body' => ['schema_id' => 'server_registration.none'] + $stale['body']]),
        404, 'storage_schema_unknown', 'an update in an unknown schema');
    $partial = $call(RecordApiHandlers::UPDATE, ['path' => ['record_id' => $recordId], 'body' => ['schema_id' => 'server_registration.client', 'expected_revision' => 2, 'values' => $pairs(['email' => 'x@y.test'])]]);
    $refused($partial, 422, 'storage_record_required_field_missing', 'an update the schema refuses');
    $expect($violations($partial) === ['body.values.name' => 'required_field_missing'], 'an update names the refused field: ' . json_encode($partial));
    $expect($versions() === $before && count($audit->ofType('storage.record.updated')) === 1, 'a refused update writes nothing');

    // A schema whose changes need a reason refuses an update without one; creating needs none.
    $person = $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.contact', 'owner_ref' => 'contact:1', 'values' => $pairs(['name' => 'Ann'])]]);
    $contactId = (string) ($person['record']['record_id'] ?? '');
    $change = ['path' => ['record_id' => $contactId], 'body' => ['schema_id' => 'server_registration.contact', 'expected_revision' => 1, 'values' => $pairs(['name' => 'Anna'])]];
    $refused($call(RecordApiHandlers::UPDATE, $change), 422, 'storage_record_reason_required', 'an update without the reason the schema needs');
    $refused($call(RecordApiHandlers::UPDATE, ['body' => ['reason' => "bad\x07reason"] + $change['body']] + $change), 422, 'storage_record_reason_invalid', 'a reason with a control character');
    $reasoned = $call(RecordApiHandlers::UPDATE, ['body' => ['reason' => 'Asked by the client'] + $change['body']] + $change);
    $expect(($reasoned['record']['revision'] ?? null) === 2, 'the update with a reason is written: ' . json_encode($reasoned));

    // 6. An archived record reads as archived (archived here directly; RecordRestRecordsScreenTest archives over REST).
    $current = $storage->readAdminCurrentVersion('server_registration.client', 'client:cli_1', 'user:admin');
    $storage->transition('client:cli_1', $current->ref, $client->ref, $current->values, 'delete', 'user:admin');
    $archived = $call(RecordApiHandlers::READ, ['query' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:cli_1']]);
    $expect($archived['record']['archived'] === true && $archived['record']['revision'] === 3, 'the archive state is read: ' . json_encode($archived));
    $expect($archived['record']['updated_by'] === 'user:admin' && $time($archived['record']['updated_at']), 'the last version\'s author and time are read');

    // 7. Storage's own right check refuses a caller who lacks it, whatever let the request in.
    $authorizer->allowed = ['storage.record.read'];
    $refused($call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:cli_9', 'values' => $pairs(['name' => 'N'])]]),
        403, 'access_denied', 'a caller without the right to create');
    $refused($call(RecordApiHandlers::UPDATE, $stale), 403, 'access_denied', 'a caller without the right to update');
    $authorizer->allowed = [];
    $refused($call(RecordApiHandlers::READ, ['query' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:cli_2']]), 403, 'access_denied', 'a caller without the right to read');
    $authorizer->allowed = null;

    // 8. The provider registers the handlers where REST is composed, by name.
    $provider = (string) file_get_contents($root . '/src/Providers/StorageServiceProvider.php');
    $expect(str_contains($provider, 'RecordApiHandlers::register(') && str_contains($provider, "interface_exists(\$restHandlers) && \$this->app->bound(\$restHandlers)"),
        'the provider registers the record handlers only with REST');

    echo "RecordRestApiTest passed.\n";
} finally {
    @unlink($path);
}
