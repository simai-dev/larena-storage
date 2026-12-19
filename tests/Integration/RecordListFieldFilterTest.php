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
use Larena\Storage\Encryption\StorageEncryptionPolicy;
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
 * A schema's list narrowed to the records whose field equals a value (T-043, Servers Z-029: «a client with this ИНН is
 * already there» on the registration server): `filter_field` and `filter_value` on storage.record.list and on
 * GET /api/v1/admin/storage/records (the token API's path as well). The filter is the lists' own (storage#90): the
 * normalizer checks the field and normalizes the value by its Property type, the витрина compiles the equality in SQL.
 * 1. An ИНН finds its record however it is typed («77 07-083 893»); another ИНН, or one no record holds, is an empty
 *    page; with the list's paging, total, search, state and ref_field.
 * 2. The filter is an equality in SQL on the field's column of the витрина, not a pass over the records in PHP.
 * 3. A value the type refuses (no ИНН), a field the schema has not, a field whose type takes no equality, an encrypted
 *    field, or one of the two sent alone: 422 naming query.filter_field or query.filter_value.
 * 4. The rights are those of the list: a caller without storage.record.list or .read, or a short token's person on a
 *    schema closed to it, is refused as without the filter, whatever the filter says.
 * 5. The registry operation takes the same input (filter_field, filter_value) and refuses the same reasons.
 */

$path = versionedStorageFixtureTempPath('larena-storage-record-list-field-filter-');
$expect = versionedStorageFixtureExpect(...);
$root = dirname(__DIR__, 2);
$field = static fn (string $key, string $type, array $constraints = [], array $more = []): array => [
    'key' => $key, 'type' => $type, 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => $constraints,
] + $more;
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

    $clientsId = 'server_registration.client';
    $entitiesId = 'server_registration.legal_entity';
    $storage->registerSchemaVersion(['schema_id' => $clientsId, 'owner_package' => $package, 'fields' => [
        $field('name', 'string', ['max_length' => 200]),
        $field('inn', 'ru.inn'),
        $field('employees', 'integer'),
        $field('site', 'link'),
    ]], null, 'user:1');
    // A field encrypted on its own lives in an admin storage (owned by larena/storage): its value is stored sealed.
    $peopleId = 'workbench.people';
    $storage->registerSchemaVersion(['schema_id' => $peopleId, 'owner_package' => StorageEncryptionPolicy::OWNER_PACKAGE, 'fields' => [
        $field('name', 'string', ['max_length' => 200]),
        $field('passport', 'string', ['max_length' => 40], ['encrypted' => true]),
    ]], null, 'user:1');
    $storage->registerSchemaVersion(['schema_id' => $entitiesId, 'owner_package' => $package, 'fields' => [
        $field('name', 'string', ['max_length' => 200]),
        $field('inn', 'ru.inn'),
        $field('client', 'record', ['target_schema_id' => $clientsId]),
    ]], null, 'user:1');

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
    $refused = static function (array $answer, string $path, string $code, string $message, string $error = 'storage_record_list_invalid') use ($expect): void {
        $expect(($answer['status'] ?? null) === 422 && ($answer['error'] ?? null) === $error
            && array_column($answer['details']['violations'] ?? [], 'code', 'path') === [$path => $code], $message . ': ' . json_encode($answer));
    };
    $pairs = static fn (array $values): array => array_map(static fn (string $key, mixed $value): array => ['key' => $key, 'value' => $value], array_keys($values), array_values($values));
    $names = static fn (array $page): array => array_map(static fn (array $record): string => (string) array_column($record['values'], 'value', 'key')['name'], $page['records'] ?? []);
    $list = static fn (array $query = [], string $schema = 'server_registration.client', string $actor = 'service:registration'): array
        => $call(RecordApiHandlers::LIST, ['query' => $query + ['schema_id' => $schema]], $actor);
    $byInn = static fn (string $inn, array $more = [], string $schema = 'server_registration.client', string $actor = 'service:registration'): array
        => $list(['filter_field' => 'inn', 'filter_value' => $inn] + $more, $schema, $actor);
    $create = static function (string $schema, array $values) use ($call, $pairs): string {
        $created = $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => $schema, 'owner_ref' => 'test:' . bin2hex(random_bytes(4)), 'values' => $pairs($values)]]);

        return (string) ($created['record']['record_id'] ?? throw new RuntimeException('not created: ' . json_encode($created)));
    };

    // Two valid ИНН of organisations (10 digits) and one of a person (12).
    $sberInn = '7707083893';
    $yandexInn = '7736207543';
    $personInn = '500100732259';
    $acme = $create($clientsId, ['name' => 'Acme', 'inn' => $sberInn, 'employees' => 40]);
    $create($clientsId, ['name' => 'Bolt', 'inn' => $yandexInn, 'employees' => 40]);
    $create($clientsId, ['name' => 'Kate', 'inn' => $personInn]);
    $create($clientsId, ['name' => 'Nobody\'s', 'employees' => 3]);
    foreach (['Acme North', 'Acme South', 'Acme West'] as $name) {
        $create($entitiesId, ['name' => $name, 'inn' => $sberInn, 'client' => $acme]);
    }
    $create($entitiesId, ['name' => 'Acme Old', 'inn' => $yandexInn, 'client' => $acme]);

    // 1. Only the record with the ИНН, however it is typed.
    $found = $byInn($sberInn);
    $expect($names($found) === ['Acme'] && $found['total'] === 1 && $found['total_exact'] === true && $found['has_more'] === false,
        'the client with the ИНН alone: ' . json_encode($found));
    foreach (['77 07-083 893', '7707.083.893', ' 7707083893 '] as $typed) {
        $expect($names($byInn($typed)) === ['Acme'], 'the ИНН typed «' . $typed . '» finds its client');
    }
    $expect($names($byInn($yandexInn)) === ['Bolt'], 'another ИНН finds its own client');
    $expect($names($byInn($personInn)) === ['Kate'], 'a person\'s ИНН of 12 digits');
    $none = $byInn('7710140679');
    $expect($none['records'] === [] && $none['total'] === 0 && $none['has_more'] === false, 'a valid ИНН no client holds: an empty page, not a refusal');
    $expect($list()['total'] === 4, 'without the filter the list holds all four');
    $expect($names($list(['filter_field' => 'employees', 'filter_value' => '40', 'sort' => 'name'])) === ['Acme', 'Bolt'],
        'an integer field filters by its value sent as text');
    // With the list's paging, total, search, state and the reference filter.
    $first = $byInn($sberInn, ['sort' => 'name', 'limit' => '2'], $entitiesId);
    $second = $byInn($sberInn, ['sort' => 'name', 'limit' => '2', 'page' => '2'], $entitiesId);
    $expect($names($first) === ['Acme North', 'Acme South'] && $first['total'] === 3 && $first['has_more'] === true
        && $names($second) === ['Acme West'] && $second['total'] === 3 && $second['has_more'] === false, 'the filtered list in pages of two');
    $expect($names($byInn($sberInn, ['search' => 'south'], $entitiesId)) === ['Acme South'], 'the filter and the search together');
    $both = $byInn($yandexInn, ['ref_field' => 'client', 'ref_record' => $acme], $entitiesId);
    $expect($names($both) === ['Acme Old'] && $both['total'] === 1, 'the field filter and ref_field together: both hold');
    $expect($byInn($sberInn, ['ref_field' => 'client', 'ref_record' => 'record-' . str_repeat('0', 32)], $entitiesId)['total'] === 0,
        'the field filter with a ref_record no entity names: empty');
    // The same field as both filters: the reference filter refuses to stand beside a filter of its own field.
    $refused($list(['filter_field' => 'client', 'filter_value' => $acme, 'ref_field' => 'client', 'ref_record' => $acme], $entitiesId), 'query.ref_field',
        DatabaseStorageRecordSearch::REFERENCE_FIELD_INVALID, 'filter_field naming the ref_field');
    $expect($names($list(['filter_field' => 'client', 'filter_value' => $acme, 'sort' => 'name'], $entitiesId)) === ['Acme North', 'Acme Old', 'Acme South', 'Acme West'],
        'a record@1 field filters by equality through filter_field as well');
    $refused($byInn($sberInn, ['ref_field' => 'inn', 'ref_record' => $acme], $entitiesId), 'query.ref_field',
        DatabaseStorageRecordSearch::REFERENCE_FIELD_INVALID, 'ref_field names no record@1 field even beside a field filter');
    $call(RecordApiHandlers::ARCHIVE, ['path' => ['record_id' => $acme], 'body' => ['schema_id' => $clientsId, 'expected_revision' => 1, 'reason' => 'Closed']]);
    $expect($byInn($sberInn)['total'] === 0 && $names($byInn($sberInn, ['state' => 'archived'])) === ['Acme']
        && $byInn($sberInn, ['state' => 'all'])['total'] === 1, 'the filter keeps the list\'s state');

    // 2. In SQL, on the field's column of the витрина.
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    $byInn('77 07-083 893', [], $entitiesId);
    $log = $connection->getQueryLog();
    $connection->disableQueryLog();
    $paged = array_values(array_filter($log, static fn (array $q): bool => str_contains($q['query'], 'larena_storage_view_') && str_contains($q['query'], 'limit')
        && in_array($sberInn, $q['bindings'], true)));
    $expect(count($paged) === 1, 'the page is one query on the витрина bound to the normalized ИНН: ' . json_encode(array_column($log, 'query')));
    $expect(count(array_filter($log, static fn (array $q): bool => str_contains($q['query'], 'larena_storage_record_versions')
        && !str_contains($q['query'], 'archived'))) <= 1, 'the records of the page alone are read in full');

    // 3. A filter the list refuses names its parameter.
    $valueInvalid = RecordOperationHandlers::FILTER_VALUE_INVALID;
    foreach (['7707083890' => 'a wrong control digit', '770708389' => 'nine digits', '77070838931' => 'eleven digits',
        'ИНН 7707083893' => 'letters', '500100732250' => 'a person\'s ИНН with a wrong control digit'] as $wrong => $what) {
        $refused($byInn((string) $wrong), 'query.filter_value', $valueInvalid, 'no ИНН (' . $what . ')');
    }
    $refused($byInn('   '), 'query.filter_value', $valueInvalid, 'a blank value');
    $refused($list(['filter_field' => 'employees', 'filter_value' => 'many']), 'query.filter_value', $valueInvalid, 'no integer');
    $refused($list(['filter_field' => 'tax_id', 'filter_value' => $sberInn]), 'query.filter_field', RecordOperationHandlers::FILTER_FIELD_INVALID, 'a field the schema has not');
    $refused($list(['filter_field' => 'Inn!', 'filter_value' => $sberInn]), 'query.filter_field', RecordOperationHandlers::FILTER_FIELD_INVALID, 'no field key at all');
    $refused($list(['filter_field' => '_record_id', 'filter_value' => $acme]), 'query.filter_field', RecordOperationHandlers::FILTER_FIELD_INVALID, 'a system key is no field');
    $refused($list(['filter_field' => 'client', 'filter_value' => $acme]), 'query.filter_field', RecordOperationHandlers::FILTER_FIELD_INVALID, 'a field of another schema');
    $refused($list(['filter_field' => 'site', 'filter_value' => 'https://example.com']), 'query.filter_field', RecordOperationHandlers::FILTER_FIELD_UNSUPPORTED,
        'a link takes no equality filter');
    $refused($list(['filter_field' => 'passport', 'filter_value' => 'AB 123'], $peopleId), 'query.filter_field', 'invalid',
        'an encrypted field is not compared', StorageEncryptionPolicy::FILTER_UNSUPPORTED);
    $refused($list(['filter_field' => 'inn']), 'query.filter_value', $valueInvalid, 'filter_field without filter_value');
    $refused($list(['filter_value' => $sberInn]), 'query.filter_field', RecordOperationHandlers::FILTER_FIELD_INVALID, 'filter_value without filter_field');
    $expect(($list(['filter_field' => 'inn', 'filter_value' => ''])['paths'] ?? null) === ['query.filter_value'], 'an empty value fails the declared request');
    $expect(($list(['filter' => ['inn' => $sberInn]])['error'] ?? null) === 'request_validation_failed', 'the query stays closed to other parameters');

    // 4. The rights are the list's: refused as without the filter, whatever the filter says.
    $filters = [['filter_field' => 'inn', 'filter_value' => $yandexInn], ['filter_field' => 'inn', 'filter_value' => '7707083890'],
        ['filter_field' => 'tax_id', 'filter_value' => $yandexInn], ['filter_field' => 'passport', 'filter_value' => 'x'], ['filter_field' => 'inn']];
    foreach ([['storage.record.read'], ['storage.record.list']] as $allowed) {
        $authorizer->allowed = $allowed;
        $plain = $list();
        $expect(($plain['status'] ?? null) === 403, 'without ' . implode(', ', array_diff(['storage.record.list', 'storage.record.read'], $allowed)) . ' the list is refused');
        foreach ($filters as $filter) {
            $expect($list($filter) === $plain, 'the same refusal with the filter ' . json_encode($filter) . ': ' . json_encode($list($filter)));
        }
    }
    $authorizer->allowed = null;
    $closed = $list([], $clientsId, $limited);
    $expect($closed === ['error' => 'access_denied', 'status' => 403, 'details' => []], 'a schema closed to the short token is refused: ' . json_encode($closed));
    foreach ($filters as $filter) {
        $expect($list($filter, $clientsId, $limited) === $closed, 'the same refusal through the short token with the filter ' . json_encode($filter));
    }

    // 5. The registry operation: the same input, the same reasons.
    $run = static fn (array $metadata): array => $records->handle(RecordOperationHandlers::descriptors()[RecordOperationHandlers::LIST],
        new OperationContext('user:1', bin2hex(random_bytes(16)), metadata: $metadata + ['schema_id' => 'server_registration.client']));
    $reason = static function (array $metadata) use ($run): string {
        try {
            $run($metadata);
        } catch (StorageRejected $refusal) {
            return $refusal->reasonCode;
        }

        return 'not refused';
    };
    $expect(array_map(static fn (array $r): string => (string) $r['values']['name'], $run(['filter_field' => 'inn', 'filter_value' => '7736 207 543'])['records']) === ['Bolt'],
        'the operation lists the client with the ИНН alone');
    $expect($reason(['filter_field' => 'inn', 'filter_value' => '7736207540']) === $valueInvalid
        && $reason(['filter_field' => 'tax_id', 'filter_value' => $yandexInn]) === RecordOperationHandlers::FILTER_FIELD_INVALID
        && $reason(['filter_field' => 'site', 'filter_value' => 'x']) === RecordOperationHandlers::FILTER_FIELD_UNSUPPORTED
        && $reason(['filter_field' => 'passport', 'filter_value' => 'x', 'schema_id' => $peopleId]) === StorageEncryptionPolicy::FILTER_UNSUPPORTED
        && $reason(['filter_field' => 'inn']) === $valueInvalid
        && $reason(['filter_value' => $yandexInn]) === RecordOperationHandlers::FILTER_FIELD_INVALID
        && $reason(['filter_field' => ['inn'], 'filter_value' => $yandexInn]) === RecordOperationHandlers::FILTER_FIELD_INVALID
        && $reason(['filter_field' => 'inn', 'filter_value' => 7736207543]) === $valueInvalid, 'the operation refuses the same reasons');

    echo "RecordListFieldFilterTest passed.\n";
} finally {
    @unlink($path);
}
