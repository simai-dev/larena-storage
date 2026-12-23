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
 * The list of a schema's records asked with its conditions in the body (POST …/records/query) is the list of
 * GET …/records: for every condition, page and refusal the two answer the same, the place of a refused condition
 * aside (`body.` for `query.`), and nothing is written. Requests are checked, run and answered as REST does it.
 */

$path = versionedStorageFixtureTempPath('larena-storage-list-in-body-');
$expect = versionedStorageFixtureExpect(...);
$root = dirname(__DIR__, 2);
$field = static fn (string $key, string $type, array $constraints = []): array => [
    'key' => $key, 'type' => $type, 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => $constraints,
];

try {
    $connection = versionedStorageFixtureConnection($path);
    storageViewInstall($connection);
    versionedStorageFixtureMigrate();
    $authorizer = new VersionedStorageFixtureAuthorizer();
    $properties = PropertyTypeRegistry::builtIns();
    $audit = new VersionedStorageFixtureAuditSink();
    $limited = 'user:cabinet_staff';
    $service = 'service:registration';
    $shortTokens = new ShortTokenSchemas($connection, static fn (string $actor): ?string => $actor === $limited ? 'service:cabinet' : null);
    $views = new StorageViewSync($connection, new StorageViewRegistry($connection, 0.0), new SqliteStorageViewDdl($connection));
    $storage = new VersionedStorage($connection, $properties, $authorizer, new AuditEventPipeline(new DefaultAuditRedactor(), [$audit]), views: $views, shortTokenSchemas: $shortTokens);
    $search = new DatabaseStorageRecordSearch($connection, $properties, $authorizer, $storage, $views, shortTokenSchemas: $shortTokens);
    $records = new RecordOperationHandlers($storage, null, null, $connection, static fn (): StorageRecordSearch => $search, $shortTokens);

    $clients = 'server_registration.client';
    $contacts = 'server_registration.contact';
    $storage->registerSchemaVersion(['schema_id' => $clients, 'owner_package' => 'larena/server-registration', 'fields' => [
        $field('name', 'string', ['max_length' => 200]), $field('inn', 'ru.inn'), $field('email', 'email'), $field('site', 'link'),
    ]], null, 'user:1');
    $storage->registerSchemaVersion(['schema_id' => $contacts, 'owner_package' => 'larena/server-registration', 'fields' => [
        $field('name', 'string', ['max_length' => 200]), $field('client', 'record', ['target_schema_id' => $clients]),
    ]], null, 'user:1');

    /** @var array<string, ApiOperationDescriptor> $operations */
    $operations = [];
    foreach ((new PackageApiContractLoader())->loadFile($root . '/api.yaml', 'larena/storage')->operations as $operation) {
        $operations[$operation->operationKey] = $operation;
    }

    // 1. The endpoint: a read by POST, of the GET it stands beside.
    $post = $operations[RecordApiHandlers::QUERY];
    $get = $operations[RecordApiHandlers::LIST];
    $expect($post->method->value === 'POST' && $post->path === '/api/v1/admin/storage/records/query' && $post->readOf === RecordApiHandlers::LIST
        && $post->handlerReference === RecordApiHandlers::LIST && $post->accessOperations === $get->accessOperations, 'the list by POST is the read of the GET');
    $expect(!$post->isMutation() && !$post->idempotencyRequired && !$post->transactional && $post->rateLimitKey() === $get->rateLimitKey(), 'it changes nothing, needs no key and shares the limit');

    foreach (['storage.read.resolve_key', 'storage.read.published_list'] as $public) {
        $expect(str_contains((string) ($operations[$public]->documentation['description'] ?? ''), 'keep in their logs'), $public . ' warns that its address is kept in logs');
    }

    $handlers = new MutableOperationHandlerRegistry();
    RecordApiHandlers::register($handlers, static fn (): RecordOperationHandlers => $records, static fn (): VersionedStorage => $storage);
    $validator = new RequestSchemaValidator();
    /** @var list<string> $told Everything REST is given of a refusal. */
    $told = [];
    $call = static function (string $key, array $input, string $actor) use ($operations, $handlers, $validator, $expect, &$told): array {
        $operation = $operations[$key];
        $request = $validator->validate($operation, $input, $operation->idempotencyRequired ? bin2hex(random_bytes(8)) : null);
        if (!$request->isValid()) {
            return ['status' => 422, 'error' => 'request_validation_failed', 'violations' => array_column($request->errors, 'code', 'path')];
        }
        $descriptor = new OperationDescriptor(name: $operation->operationKey, executionMode: OperationExecutionMode::Sync, accessScope: $operation->accessOperations[0]);
        try {
            $payload = $handlers->get($operation->handlerReference)($request->input, $descriptor, new OperationContext($actor, bin2hex(random_bytes(16)), metadata: ['rest.input' => $request->input]));
        } catch (ApiOperationException $refusal) {
            $told[] = $refusal->getMessage() . ' ' . $refusal->safeMessage . ' ' . json_encode([$refusal->details, $refusal->answeredDetails()]);
            return ['status' => $refusal->httpStatus, 'error' => $refusal->errorCode, 'violations' => array_column($refusal->answeredDetails()['violations'] ?? [], 'code', 'path')];
        }
        $response = $validator->validateResponse($operation, $payload);
        $expect($response->isValid(), $key . ' answers within its declared response: ' . json_encode($response->errors));

        return $response->payload;
    };
    $create = static function (string $schema, array $values) use ($call, $service): string {
        $pairs = array_map(static fn (string $key, mixed $value): array => ['key' => $key, 'value' => $value], array_keys($values), array_values($values));

        return (string) ($call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => $schema, 'owner_ref' => 'test:' . bin2hex(random_bytes(4)), 'values' => $pairs]], $service)['record']['record_id'] ?? '');
    };
    $acme = $create($clients, ['name' => 'Acme', 'inn' => '7707083893', 'email' => 'office@acme.test']);
    $bolt = $create($clients, ['name' => 'Bolt', 'inn' => '7736207543']);
    $corus = $create($clients, ['name' => 'Corus']);
    $create($contacts, ['name' => 'Ann', 'client' => $acme]);
    $create($contacts, ['name' => 'Ben', 'client' => $acme]);
    $call(RecordApiHandlers::ARCHIVE, ['path' => ['record_id' => $corus], 'body' => ['schema_id' => $clients, 'expected_revision' => 1, 'reason' => 'Left us']], $service);

    $written = static fn (): array => array_map(static fn (string $table): int => $connection->table($table)->count(), ['larena_storage_records', 'larena_storage_record_versions']);
    // The same conditions both ways: the GET's answer, once the POST is seen to answer it too.
    $both = static function (array $conditions, string $message, string $actor = 'service:registration') use ($call, $expect, $clients): array {
        $conditions += ['schema_id' => $clients];
        $byAddress = $call(RecordApiHandlers::LIST, ['query' => $conditions], $actor);
        $byBody = $call(RecordApiHandlers::QUERY, ['body' => $conditions], $actor);
        $expected = $byAddress;
        if (isset($expected['violations'])) {
            $expected['violations'] = array_combine(array_map(static fn (string $place): string => (string) preg_replace('/^query\b/', 'body', $place), array_keys($expected['violations'])), $expected['violations']);
        }
        $expect($byBody === $expected, $message . ': ' . json_encode([$byAddress, $byBody]));

        return $byAddress;
    };
    $before = $written();
    $events = count($audit->events);

    // 2. Every condition finds the same records.
    foreach ([
        [2, []], [1, ['state' => 'archived']], [3, ['state' => 'all', 'sort' => 'name:desc,_created_at']],
        [1, ['search' => 'acm']], [0, ['search' => 'acm', 'state' => 'archived']], [1, ['search' => 'Bolt', 'search_fields' => 'name']],
        [1, ['filter_field' => 'inn', 'filter_value' => '77 07-083 893']], [1, ['filter_field' => 'email', 'filter_value' => 'office@acme.test']], [0, ['filter_field' => 'email', 'filter_value' => 'nobody@acme.test']],
        [2, ['search' => 'Acme', 'also_record_ids' => [$bolt]]], [1, ['also_record_ids' => [$bolt]]],
        [2, ['schema_id' => $contacts, 'ref_field' => 'client', 'ref_record' => $acme]],
        [2, ['schema_id' => $contacts, 'ref_field' => 'client', 'ref_records' => [$acme, $bolt], 'limit' => '1']],
    ] as [$total, $conditions]) {
        $answer = $both($conditions, 'the list by ' . json_encode($conditions));
        $expect(($answer['total'] ?? null) === $total, 'it finds ' . $total . ': ' . json_encode($answer));
    }

    // 3. The pages are the same, by numbers as by their digits.
    foreach ([1 => ['Acme', true], 2 => ['Bolt', false], 3 => [null, false]] as $page => [$name, $more]) {
        $answer = $both(['sort' => 'name', 'limit' => '1', 'page' => (string) $page], 'page ' . $page);
        $expect((array_column($answer['records'][0]['values'] ?? [], 'value', 'key')['name'] ?? null) === $name && $answer['has_more'] === $more, 'page ' . $page . ': ' . json_encode($answer));
        $expect($call(RecordApiHandlers::QUERY, ['body' => ['schema_id' => $clients, 'sort' => 'name', 'limit' => 1, 'page' => $page]], $service) === $answer, 'page ' . $page . ' by numbers');
    }

    // 4. The refusals are the same.
    foreach ([
        ['schema_id' => 'server_registration.none'], ['state' => 'deleted'], ['page' => '0'], ['limit' => '101'], ['page' => '600', 'limit' => '100'], ['sort' => 'phone'], ['sort' => 'name:sideways'],
        ['search' => ''], ['search' => str_repeat('x', 201)], ['search' => 'x', 'search_fields' => 'email'], ['filter_field' => 'inn', 'filter_value' => '7707083890'], ['filter_field' => 'inn'], ['filter_value' => 'x'],
        ['filter_field' => 'site', 'filter_value' => 'x'], ['filter_field' => 'phone', 'filter_value' => 'x'], ['ref_field' => 'name', 'ref_record' => $acme], ['ref_record' => $acme],
        ['also_record_ids' => []], ['also_record_ids' => ['x']], ['also_record_ids' => array_fill(0, 201, $acme)], ['ref_records' => $acme], ['unknown' => 'x'],
    ] as $conditions) {
        $expect(isset($both($conditions, 'a refusal of ' . substr((string) json_encode($conditions), 0, 80))['error']), 'it is a refusal: ' . json_encode($conditions));
    }
    // A refused value is told by its place and its rule, never repeated, whichever type refuses it and wherever it was sent.
    foreach ([['inn', '7707083890', 'filter_value'], ['email', '7707083890 at home', 'filter_value'], ['phone', '7707083890', 'filter_field'], ['site', '7707083890', 'filter_field'],
        [null, '7707083890', null], ['name', '7707083890' . str_repeat('x', 1000), 'filter_value']] as [$by, $value, $place]) {
        $answer = $both(array_filter(['filter_field' => $by, 'filter_value' => $value]), 'a refused value of ' . $by);
        $expect($answer['status'] === 422 && ($place === null || array_keys($answer['violations']) === ['query.' . $place]), 'the place of the refusal: ' . json_encode($answer));
        $expect(!str_contains((string) json_encode($answer), '7707083890') && !in_array(false, array_map(static fn (string $said): bool => !str_contains($said, '7707083890'), $told), true), 'the value is not repeated: ' . json_encode([$answer, $told]));
    }
    $expect($call(RecordApiHandlers::QUERY, ['body' => []], $service)['violations'] === ['body.schema_id' => 'schema_required'], 'a list without its schema');
    foreach ([0, 100000, -1, 1.5, true, null, []] as $page) {
        $expect(array_keys($call(RecordApiHandlers::QUERY, ['body' => ['schema_id' => $clients, 'page' => $page]], $service)['violations'] ?? []) === ['body.page'], 'a page that is none: ' . json_encode($page));
    }
    $expect(array_keys($call(RecordApiHandlers::QUERY, ['body' => ['schema_id' => $clients, 'limit' => 101]], $service)['violations'] ?? []) === ['body.limit'], 'more than a hundred records a page');

    // 5. A condition in the address is refused, never read: alone, beside the body, or the same one in both.
    foreach ([['schema_id' => $clients], ['search' => 'acme'], ['filter_value' => '7707083893'], ['page' => '1']] as $query) {
        $answer = $call(RecordApiHandlers::QUERY, ['query' => $query, 'body' => ['schema_id' => $clients] + $query], $service);
        $expect(($answer['violations'] ?? null) === ['query.' . key($query) => 'schema_unknown_property'], 'a condition in the address: ' . json_encode($answer));
    }

    // 6. The rights come first and are the same: Access's two, and through a short token only the schemas opened to it.
    foreach (['storage.record.read', 'storage.record.list'] as $held) {
        $authorizer->allowed = [$held];
        $expect($both(['filter_field' => 'phone', 'filter_value' => 'x'], 'a list with ' . $held . ' alone')['status'] === 403, 'refused before the conditions');
    }
    $authorizer->allowed = null;
    $closed = $both(['search' => 'acme'], 'a closed schema through a short token', $limited);
    $expect($closed['status'] === 403 && $closed === $both(['schema_id' => 'server_registration.none', 'search' => 'acme'], 'a schema that is not there through a short token', $limited), 'a closed schema tells nothing: ' . json_encode($closed));

    // 7. Nothing was written, and no condition reached Audit.
    $expect($written() === $before && count($audit->events) === $events, 'a list writes neither a record nor an Audit event of Storage');

    echo "RecordRestListInBodyTest passed.\n";
} finally {
    @unlink($path);
}
