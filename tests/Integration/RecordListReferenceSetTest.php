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
use Larena\Storage\Contracts\StorageRecordSearchQuery;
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
 * A schema's list narrowed to the records whose record@1 field names any of several records (CL-46, the cabinet's
 * list of clients: the main legal entity of each client and how many it has): `ref_records` in the place of
 * `ref_record` on storage.record.list and on GET /api/v1/admin/storage/records.
 * 1. The records naming any of them, and `ref_counts`: how many matched records, on every page, name each, in the
 *    order asked, 0 for one named by none; an id named twice counts once. A list without it answers no `ref_counts`.
 * 2. The counts hold the list's other conditions: the field filter, the search, the state, the page's limit apart.
 * 3. The number of queries does not grow with the number of records asked for.
 * 4. No list of 1-100 record ids, or beside ref_record, or without ref_field: refused at its parameter; the rights
 *    first, as without the filter.
 * 5. A person limited to spaces: the records of the area alone are listed and counted.
 */

$path = versionedStorageFixtureTempPath('larena-storage-record-list-reference-set-');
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
        $field('main', 'boolean'),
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
    $entity = static fn (string $name, string $client, bool $main): string => $create($entitiesId, ['name' => $name, 'client' => $client, 'main' => $main]);
    $acmeOne = $entity('Acme One', $acme, true);
    $entity('Acme Two', $acme, false);
    $entity('Acme Three', $acme, false);
    $boltOne = $entity('Bolt One', $bolt, true);
    $boltTwo = $entity('Bolt Two', $bolt, false);
    $other = $create('server_registration.client', ['name' => 'Other']);
    $entity('Other One', $other, true);
    $create($entitiesId, ['name' => 'Nobody\'s', 'main' => true]);
    $counts = static fn (array $page): array => array_column($page['ref_counts'] ?? [], 'total', 'ref_record');
    $set = ['ref_field' => 'client', 'ref_records' => [$bolt, $idle, $acme]];

    // 1. The records naming any of them, and how many name each.
    $all = $list($set + ['sort' => 'name']);
    $expect($names($all) === ['Acme One', 'Acme Three', 'Acme Two', 'Bolt One', 'Bolt Two'] && $all['total'] === 5 && $all['total_exact'] === true
        && $all['has_more'] === false, 'the legal entities of the three clients: ' . json_encode($all));
    $expect($counts($all) === [$bolt => 2, $idle => 0, $acme => 3], 'how many each client has, in the order asked: ' . json_encode($all['ref_counts'] ?? null));
    $twice = $list(['ref_field' => 'client', 'ref_records' => [$acme, $acme]]);
    $expect($counts($twice) === [$acme => 3] && $twice['total'] === 3, 'a client named twice counts once');
    $expect($counts($list(['ref_field' => 'client', 'ref_records' => ['record-' . str_repeat('0', 32)]])) === ['record-' . str_repeat('0', 32) => 0],
        'a record that is not there counts 0, not a refusal');
    $expect(!array_key_exists('ref_counts', $list()) && !array_key_exists('ref_counts', $list(['ref_field' => 'client', 'ref_record' => $acme])),
        'a list not asked by ref_records answers as before');

    // 2. With the list's other conditions; the counts are of every page.
    $main = $list($set + ['filter_field' => 'main', 'filter_value' => 'true', 'sort' => 'name']);
    $expect($names($main) === ['Acme One', 'Bolt One'] && $counts($main) === [$bolt => 1, $idle => 0, $acme => 1], 'the main legal entity of each client: ' . json_encode($main));
    $first = $list($set + ['sort' => 'name', 'limit' => '1']);
    $last = $list($set + ['sort' => 'name', 'limit' => '2', 'page' => '3']);
    $expect($names($first) === ['Acme One'] && $first['total'] === 5 && $first['has_more'] === true && $counts($first) === $counts($all), 'a page of one counts them all');
    $expect($names($last) === ['Bolt Two'] && $last['total'] === 5 && $last['has_more'] === false && $counts($last) === $counts($all), 'and so does the last page');
    $expect($counts($list($set + ['search' => 'two'])) === [$bolt => 1, $idle => 0, $acme => 1], 'the counts hold the search');
    $call(RecordApiHandlers::ARCHIVE, ['path' => ['record_id' => $boltTwo], 'body' => ['schema_id' => $entitiesId, 'expected_revision' => 1, 'reason' => 'Closed']]);
    $expect($counts($list($set)) === [$bolt => 1, $idle => 0, $acme => 3] && $counts($list($set + ['state' => 'archived'])) === [$bolt => 1, $idle => 0, $acme => 0]
        && $counts($list($set + ['state' => 'all'])) === [$bolt => 2, $idle => 0, $acme => 3], 'the counts hold the state');

    // 3. A hundred records asked for take the queries one takes.
    $queries = static function (array $ids) use ($connection, $list): int {
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $page = $list(['ref_field' => 'client', 'ref_records' => $ids, 'limit' => '1']);
        $connection->disableQueryLog();
        if (count($page['ref_counts'] ?? []) !== count($ids)) {
            throw new RuntimeException('not counted: ' . json_encode($page));
        }

        return count($connection->getQueryLog());
    };
    $many = static fn (int $count): array => array_map(static fn (int $i): string => 'record-' . sprintf('%032x', $i), range(1, $count));
    $expect($queries([$acme]) === $queries([$acme, ...$many(99)]), 'the number of queries does not grow with the set');

    // 4. Refused at its parameter, after the rights.
    $invalid = DatabaseStorageRecordSearch::REFERENCE_RECORDS_INVALID;
    $refused($list(['ref_field' => 'client', 'ref_records' => ['acme']]), 'query.ref_records', $invalid, 'a value that is no record id');
    $refused($list(['ref_field' => 'client', 'ref_records' => [$acme, strtoupper($bolt)]]), 'query.ref_records', $invalid, 'a record id in capitals');
    $refused($list($set + ['ref_record' => $acme]), 'query.ref_records', $invalid, 'ref_records beside ref_record');
    $refused($list(['ref_records' => [$acme]]), 'query.ref_field', DatabaseStorageRecordSearch::REFERENCE_FIELD_INVALID, 'ref_records without ref_field');
    $refused($list(['ref_field' => 'name', 'ref_records' => [$acme]]), 'query.ref_field', DatabaseStorageRecordSearch::REFERENCE_FIELD_INVALID, 'a string field is no record@1');
    foreach ([[], $many(101)] as $ids) {
        $answer = $list(['ref_field' => 'client', 'ref_records' => $ids]);
        $expect(($answer['error'] ?? null) === 'request_validation_failed' && ($answer['paths'] ?? null) === ['query.ref_records'],
            count($ids) . ' ids fail the declared request: ' . json_encode($answer));
    }
    foreach ([['storage.record.read'], ['storage.record.list']] as $allowed) {
        $authorizer->allowed = $allowed;
        $plain = $list();
        $expect(($plain['status'] ?? null) === 403 && $list($set) === $plain && $list(['ref_field' => 'client', 'ref_records' => ['x']]) === $plain,
            'the same refusal with the set as without: ' . json_encode($plain));
    }
    $authorizer->allowed = null;
    $expect($list($set, $entitiesId, $limited) === $list([], $entitiesId, $limited) && ($list($set, $entitiesId, $limited)['status'] ?? null) === 403,
        'a schema closed to the short token is refused with the set');
    $run = static fn (array $metadata): array => $records->handle(RecordOperationHandlers::descriptors()[RecordOperationHandlers::LIST],
        new OperationContext('user:1', bin2hex(random_bytes(16)), metadata: $metadata + ['schema_id' => $entitiesId]));
    $expect($counts($run($set)) === [$bolt => 1, $idle => 0, $acme => 3], 'the registry operation counts the same');
    foreach ([[], $many(101), 'acme', [7], ['a' => $acme]] as $ids) {
        try {
            $run(['ref_field' => 'client', 'ref_records' => $ids]);
            $reason = 'not refused';
        } catch (StorageRejected $refusal) {
            $reason = $refusal->reasonCode;
        }
        $expect($reason === $invalid, 'the operation refuses ' . substr((string) json_encode($ids), 0, 60) . ': ' . $reason);
    }

    // 5. The area narrows the page and the counts (what a person's spaces hand to the search as its record ids).
    $area = $search->search(new StorageRecordSearchQuery($entitiesId, recordIds: [$acmeOne, $boltOne], referenceField: 'client', referenceRecords: [$acme, $bolt, $other]), 'user:1');
    $expect($area->total === 2 && $area->referenceCounts === [$acme => 1, $bolt => 1, $other => 0],
        'a record outside the area is neither listed nor counted: ' . json_encode($area->referenceCounts));

    echo "RecordListReferenceSetTest passed.\n";
} finally {
    @unlink($path);
}
