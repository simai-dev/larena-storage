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
use Larena\Storage\Contracts\StorageRecordSearch;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\ShortTokenSchemas;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\View\SqliteStorageViewDdl;
use Larena\Storage\View\StorageViewRegistry;
use Larena\Storage\View\StorageViewSync;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

/*
 * A schema's list narrowed to the records whose record@1 field names a record (T-039, Servers: the legal entities and
 * the contacts of one client on the registration server): `ref_field` and `ref_record` on storage.record.list and on
 * GET /api/v1/admin/storage/records (the token API's path as well).
 * 1. Only the records naming the record, with the list's paging, state and search; a record named by none is an empty
 *    page.
 * 2. The filter is an equality in SQL on the field's indexed column of the витрина (the admin's related lists' path),
 *    not a pass over the records in PHP.
 * 3. A field the schema has not, one that is no record@1, a value that is no record id, or one of the
 *    two sent alone: 422 storage_record_list_invalid naming query.ref_field or query.ref_record.
 * 4. The rights are those of the list: a caller without storage.record.list or .read, or a short token's person on a
 *    schema closed to it, is refused as without the filter, whatever the filter says.
 * 5. The registry operation takes the same input (ref_field, ref_record) and refuses the same reasons.
 */

$path = versionedStorageFixtureTempPath('larena-storage-record-list-reference-');
$expect = versionedStorageFixtureExpect(...);
$root = dirname(__DIR__, 2);
$field = static fn (string $key, string $type, array $constraints = []): array => [
    'key' => $key, 'type' => $type, 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => $constraints,
];
$package = 'larena/server-registration';

try {
    $connection = versionedStorageFixtureConnection($path);
    storageViewInstall($connection);
    versionedStorageFixtureMigrate();
    $authorizer = new VersionedStorageFixtureAuthorizer();
    $properties = PropertyTypeRegistry::builtIns();
    $limited = 'user:cabinet_staff';
    $shortTokens = new ShortTokenSchemas($connection, static fn (string $actor): ?string => $actor === $limited ? 'service:cabinet' : null);
    $views = new StorageViewSync($connection, new StorageViewRegistry($connection, 0.0), new SqliteStorageViewDdl($connection));
    $storage = new VersionedStorage($connection, $properties, $authorizer,
        new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]), views: $views, shortTokenSchemas: $shortTokens);
    $search = new DatabaseStorageRecordSearch($connection, $properties, $authorizer, $storage, $views, shortTokenSchemas: $shortTokens);
    $records = new RecordOperationHandlers($storage, null, null, $connection, static fn (): StorageRecordSearch => $search, $shortTokens);

    $client = ['target_schema_id' => 'server_registration.client'];
    $storage->registerSchemaVersion(['schema_id' => 'server_registration.client', 'owner_package' => $package,
        'fields' => [$field('name', 'string', ['max_length' => 200])]], null, 'user:1');
    $storage->registerSchemaVersion(['schema_id' => 'server_registration.legal_entity', 'owner_package' => $package, 'fields' => [
        $field('name', 'string', ['max_length' => 200]),
        $field('client', 'record', $client),
        $field('previous_client', 'record', $client),
    ]], null, 'user:1');
    $storage->registerSchemaVersion(['schema_id' => 'server_registration.contact', 'owner_package' => $package,
        'fields' => [$field('name', 'string', ['max_length' => 200]), $field('client', 'record', $client)]], null, 'user:1');
    $entitiesId = 'server_registration.legal_entity';

    // The REST handlers as the provider registers them, called as REST's dispatcher calls them (RecordRestRecordsScreenTest).
    $operations = [];
    foreach ((new PackageApiContractLoader())->loadFile($root . '/api.yaml', 'larena/storage')->operations as $operation) {
        $operations[$operation->operationKey] = $operation;
    }
    $handlers = new MutableOperationHandlerRegistry();
    RecordApiHandlers::register($handlers, static fn (): RecordOperationHandlers => $records, static fn (): VersionedStorage => $storage);
    $validator = new RequestSchemaValidator();
    $call = static function (string $key, array $input, string $actor = 'service:registration') use ($operations, $handlers, $validator, $expect): array {
        /** @var ApiOperationDescriptor $operation */
        $operation = $operations[$key];
        $request = $validator->validate($operation, $input, $operation->idempotencyRequired ? bin2hex(random_bytes(8)) : null);
        if (!$request->isValid()) {
            return ['error' => 'request_validation_failed', 'status' => 422, 'paths' => array_column($request->errors, 'path')];
        }
        $handler = $handlers->get($operation->handlerReference);
        $descriptor = new OperationDescriptor(name: $operation->operationKey, executionMode: OperationExecutionMode::Sync, accessScope: $operation->accessOperations[0]);
        try {
            $payload = $handler($request->input, $descriptor, new OperationContext($actor, bin2hex(random_bytes(16)), metadata: ['rest.input' => $request->input]));
        } catch (ApiOperationException $refusal) {
            return ['error' => $refusal->errorCode, 'status' => $refusal->httpStatus, 'details' => $refusal->answeredDetails()];
        }
        $response = $validator->validateResponse($operation, $payload);
        $expect($response->isValid(), $key . ' answers within its declared response: ' . json_encode($response->errors));

        return $response->payload;
    };
    $refused = static function (array $answer, string $path, string $code, string $message) use ($expect): void {
        $expect(($answer['status'] ?? null) === 422 && ($answer['error'] ?? null) === 'storage_record_list_invalid'
            && array_column($answer['details']['violations'] ?? [], 'code', 'path') === [$path => $code], $message . ': ' . json_encode($answer));
    };
    $pairs = static fn (array $values): array => array_map(static fn (string $key, mixed $value): array => ['key' => $key, 'value' => $value], array_keys($values), array_values($values));
    $names = static fn (array $page): array => array_map(static fn (array $record): string => (string) array_column($record['values'], 'value', 'key')['name'], $page['records'] ?? []);
    $list = static fn (array $query = [], string $schema = 'server_registration.legal_entity', string $actor = 'service:registration'): array
        => $call(RecordApiHandlers::LIST, ['query' => $query + ['schema_id' => $schema]], $actor);
    $create = static function (string $schema, array $values) use ($call, $pairs): string {
        $created = $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => $schema, 'owner_ref' => 'test:' . bin2hex(random_bytes(4)), 'values' => $pairs($values)]]);

        return (string) ($created['record']['record_id'] ?? throw new RuntimeException('not created: ' . json_encode($created)));
    };

    $acme = $create('server_registration.client', ['name' => 'Acme']);
    $bolt = $create('server_registration.client', ['name' => 'Bolt']);
    $idle = $create('server_registration.client', ['name' => 'Idle']);
    foreach (['Acme One', 'Acme Two', 'Acme Three'] as $name) {
        $create($entitiesId, ['name' => $name, 'client' => $acme, 'previous_client' => $bolt]);
    }
    $boltEntity = $create($entitiesId, ['name' => 'Bolt One', 'client' => $bolt]);
    $create($entitiesId, ['name' => 'Nobody\'s']);
    $create('server_registration.contact', ['name' => 'Ann', 'client' => $acme]);
    $create('server_registration.contact', ['name' => 'Ben', 'client' => $bolt]);

    // 1. Only the records naming the record.
    $acmes = $list(['ref_field' => 'client', 'ref_record' => $acme, 'sort' => 'name']);
    $expect($names($acmes) === ['Acme One', 'Acme Three', 'Acme Two'] && $acmes['total'] === 3 && $acmes['total_exact'] === true && $acmes['has_more'] === false,
        'the legal entities of Acme alone: ' . json_encode($names($acmes)));
    $expect($names($list(['ref_field' => 'client', 'ref_record' => $bolt])) === ['Bolt One'], 'the legal entity of Bolt alone');
    $expect($names($list(['ref_field' => 'previous_client', 'ref_record' => $bolt, 'sort' => 'name'])) === ['Acme One', 'Acme Three', 'Acme Two'],
        'another record@1 field of the same schema filters by its own values');
    $expect($names($list(['ref_field' => 'client', 'ref_record' => $acme], 'server_registration.contact')) === ['Ann'], 'the contacts of Acme alone');
    $none = $list(['ref_field' => 'client', 'ref_record' => $idle]);
    $expect($none['records'] === [] && $none['total'] === 0 && $none['has_more'] === false, 'a client named by no legal entity: an empty page');
    $expect($list(['ref_field' => 'client', 'ref_record' => 'record-' . str_repeat('0', 32)])['total'] === 0, 'a record that is not there: an empty page, not a refusal');
    $expect($list()['total'] === 5, 'without the filter the list holds all five');
    // With the list's paging, search and state.
    $first = $list(['ref_field' => 'client', 'ref_record' => $acme, 'sort' => 'name', 'limit' => '2']);
    $second = $list(['ref_field' => 'client', 'ref_record' => $acme, 'sort' => 'name', 'limit' => '2', 'page' => '2']);
    $expect($names($first) === ['Acme One', 'Acme Three'] && $first['total'] === 3 && $first['has_more'] === true
        && $names($second) === ['Acme Two'] && $second['total'] === 3 && $second['has_more'] === false, 'the filtered list in pages of two');
    $expect($names($list(['ref_field' => 'client', 'ref_record' => $acme, 'search' => 'two'])) === ['Acme Two'], 'the filter and the search together');
    $call(RecordApiHandlers::ARCHIVE, ['path' => ['record_id' => $boltEntity], 'body' => ['schema_id' => $entitiesId, 'expected_revision' => 1, 'reason' => 'Closed']]);
    $expect($list(['ref_field' => 'client', 'ref_record' => $bolt])['total'] === 0
        && $names($list(['ref_field' => 'client', 'ref_record' => $bolt, 'state' => 'archived'])) === ['Bolt One']
        && $list(['ref_field' => 'client', 'ref_record' => $bolt, 'state' => 'all'])['total'] === 1, 'the filter keeps the list\'s state');

    // 2. In SQL, on the field's indexed column of the витрина.
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    $list(['ref_field' => 'client', 'ref_record' => $acme]);
    $log = $connection->getQueryLog();
    $connection->disableQueryLog();
    $paged = array_values(array_filter($log, static fn (array $q): bool => str_contains($q['query'], 'larena_storage_view_') && str_contains($q['query'], 'limit')
        && in_array($acme, $q['bindings'], true)));
    $expect(count($paged) === 1, 'the page is one query on the витрина bound to the record: ' . json_encode(array_column($log, 'query')));
    $plan = implode(' | ', array_map(static fn (object $row): string => (string) $row->detail,
        $connection->select('EXPLAIN QUERY PLAN ' . $paged[0]['query'], $paged[0]['bindings'])));
    $expect(preg_match('/USING (COVERING )?INDEX \S+/', $plan) === 1 && !str_starts_with($plan, 'SCAN'), 'the page reads the field\'s index: ' . $plan);
    $expect(count(array_filter($log, static fn (array $q): bool => str_contains($q['query'], 'larena_storage_record_versions')
        && !str_contains($q['query'], 'archived'))) <= 1, 'the records of the page alone are read in full');

    // 3. A filter the list refuses names its parameter.
    $refused($list(['ref_field' => 'phone', 'ref_record' => $acme]), 'query.ref_field', DatabaseStorageRecordSearch::REFERENCE_FIELD_INVALID, 'a field the schema has not');
    $refused($list(['ref_field' => 'name', 'ref_record' => $acme]), 'query.ref_field', DatabaseStorageRecordSearch::REFERENCE_FIELD_INVALID, 'a string field is no record@1');
    $refused($list(['ref_field' => 'Client!', 'ref_record' => $acme]), 'query.ref_field', DatabaseStorageRecordSearch::REFERENCE_FIELD_INVALID, 'no field key at all');
    $refused($list(['ref_field' => 'client', 'ref_record' => 'acme']), 'query.ref_record', DatabaseStorageRecordSearch::REFERENCE_RECORD_INVALID, 'a value that is no record id');
    $refused($list(['ref_field' => 'client', 'ref_record' => strtoupper($acme)]), 'query.ref_record', DatabaseStorageRecordSearch::REFERENCE_RECORD_INVALID, 'a record id in capitals');
    $refused($list(['ref_field' => 'client']), 'query.ref_record', DatabaseStorageRecordSearch::REFERENCE_RECORD_INVALID, 'ref_field without ref_record');
    $refused($list(['ref_record' => $acme]), 'query.ref_field', DatabaseStorageRecordSearch::REFERENCE_FIELD_INVALID, 'ref_record without ref_field');
    $refused($list(['ref_field' => 'client', 'ref_record' => $acme], 'server_registration.client'), 'query.ref_field', DatabaseStorageRecordSearch::REFERENCE_FIELD_INVALID,
        'a field of another schema, not of this one');
    $expect(($list(['ref_field' => 'client', 'ref_record' => $acme, 'extra' => 'x'])['error'] ?? null) === 'request_validation_failed', 'the query stays closed to other parameters');

    // 4. The rights are the list's: refused as without the filter, whatever the filter says.
    foreach ([['storage.record.read'], ['storage.record.list']] as $allowed) {
        $authorizer->allowed = $allowed;
        $plain = $list();
        $expect(($plain['status'] ?? null) === 403, 'without ' . implode(', ', array_diff(['storage.record.list', 'storage.record.read'], $allowed)) . ' the list is refused');
        foreach ([['ref_field' => 'client', 'ref_record' => $acme], ['ref_field' => 'name', 'ref_record' => $acme], ['ref_field' => 'client', 'ref_record' => 'x'], ['ref_field' => 'client']] as $filter) {
            $expect($list($filter) === $plain, 'the same refusal with the filter ' . json_encode($filter) . ': ' . json_encode($list($filter)));
        }
    }
    $authorizer->allowed = null;
    $closed = $list([], $entitiesId, $limited);
    $expect($closed === ['error' => 'access_denied', 'status' => 403, 'details' => []], 'a schema closed to the short token is refused: ' . json_encode($closed));
    foreach ([['ref_field' => 'client', 'ref_record' => $acme], ['ref_field' => 'phone', 'ref_record' => 'x']] as $filter) {
        $expect($list($filter, $entitiesId, $limited) === $closed, 'the same refusal through the short token with the filter ' . json_encode($filter));
    }

    // 5. The registry operation: the same input, the same reasons.
    $run = static fn (array $metadata): array => $records->handle(RecordOperationHandlers::descriptors()[RecordOperationHandlers::LIST],
        new OperationContext('user:1', bin2hex(random_bytes(16)), metadata: $metadata + ['schema_id' => 'server_registration.contact']));
    $reason = static function (array $metadata) use ($run): string {
        try {
            $run($metadata);
        } catch (StorageRejected $refusal) {
            return $refusal->reasonCode;
        }

        return 'not refused';
    };
    $expect(array_map(static fn (array $r): string => (string) $r['values']['name'], $run(['ref_field' => 'client', 'ref_record' => $bolt])['records']) === ['Ben'],
        'the operation lists the contacts of Bolt alone');
    $expect($reason(['ref_field' => 'name', 'ref_record' => $bolt]) === DatabaseStorageRecordSearch::REFERENCE_FIELD_INVALID
        && $reason(['ref_field' => 'client', 'ref_record' => 'bolt']) === DatabaseStorageRecordSearch::REFERENCE_RECORD_INVALID
        && $reason(['ref_field' => 'client']) === DatabaseStorageRecordSearch::REFERENCE_RECORD_INVALID
        && $reason(['ref_record' => $bolt]) === DatabaseStorageRecordSearch::REFERENCE_FIELD_INVALID
        && $reason(['ref_field' => ['client'], 'ref_record' => $bolt]) === DatabaseStorageRecordSearch::REFERENCE_FIELD_INVALID
        && $reason(['ref_field' => 'client', 'ref_record' => 7]) === DatabaseStorageRecordSearch::REFERENCE_RECORD_INVALID, 'the operation refuses the same reasons');

    echo "RecordListReferenceFilterTest passed.\n";
} finally {
    @unlink($path);
}
