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
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\View\SqliteStorageViewDdl;
use Larena\Storage\View\StorageViewQuery;
use Larena\Storage\View\StorageViewRegistry;
use Larena\Storage\View\StorageViewSync;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

/*
 * A schema's list whose search takes the records of a set of ids besides its text matches (CL-12–18, the registration
 * server's client search: the cabinet finds the ids of clients by their ИНН, contacts and e-mail itself, and asks one
 * page of «the text matches OR these ids»): `also_record_ids` on storage.record.list and GET /api/v1/admin/storage/records.
 * 1. search OR set: the clients whose name holds the text and the clients of the set, each once, total the union.
 * 2. Without search: the clients of the set alone.
 * 3. An id of another schema, or one no record has, is neither listed nor counted (a person's spaces: the area narrows
 *    the union the same way — RecordListInnFilterTest, step 6).
 * 4. Paging and total count the union; with filter_field (AND) the filter holds for the text matches and the set alike.
 * 5. One SQL page query: the ids sit in the search's own OR (… LIKE ? OR record_id IN (…)).
 * 6. 201 ids or none: the declared request refuses them; a value that is no record id, something not a list: 422 naming query.also_record_ids; 200 pass.
 * 7. The rights come first: a caller the list refuses is refused the same with any set.
 */

$path = versionedStorageFixtureTempPath('larena-storage-record-list-also-ids-');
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
    $views = new StorageViewSync($connection, new StorageViewRegistry($connection, 0.0), new SqliteStorageViewDdl($connection));
    $storage = new VersionedStorage($connection, $properties, $authorizer,
        new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]), views: $views);
    $search = new DatabaseStorageRecordSearch($connection, $properties, $authorizer, $storage, $views);
    $records = new RecordOperationHandlers($storage, null, null, $connection, static fn (): StorageRecordSearch => $search);

    $clientsId = 'server_registration.client';
    $entitiesId = 'server_registration.legal_entity';
    $storage->registerSchemaVersion(['schema_id' => $clientsId, 'owner_package' => $package, 'fields' => [
        $field('name', 'string', ['max_length' => 200]),
        $field('manager', 'string', ['max_length' => 200]),
        $field('employees', 'integer'),
    ]], null, 'user:1');
    $storage->registerSchemaVersion(['schema_id' => $entitiesId, 'owner_package' => $package, 'fields' => [
        $field('name', 'string', ['max_length' => 200]),
        $field('inn', 'ru.inn'),
        $field('client', 'record', ['target_schema_id' => $clientsId]),
    ]], null, 'user:1');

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
    $invalid = DatabaseStorageRecordSearch::ALSO_RECORD_IDS_INVALID;
    $refused = static function (array $answer, string $message) use ($expect, $invalid): void {
        $expect(($answer['status'] ?? null) === 422 && ($answer['error'] ?? null) === 'storage_record_list_invalid'
            && array_column($answer['details']['violations'] ?? [], 'code', 'path') === ['query.also_record_ids' => $invalid], $message . ': ' . json_encode($answer));
    };
    $pairs = static fn (array $values): array => array_map(static fn (string $key, mixed $value): array => ['key' => $key, 'value' => $value], array_keys($values), array_values($values));
    $names = static fn (array $page): array => array_map(static fn (array $record): string => (string) array_column($record['values'], 'value', 'key')['name'], $page['records'] ?? []);
    $list = static fn (array $query = [], string $schema = 'server_registration.client', string $actor = 'service:registration'): array
        => $call(RecordApiHandlers::LIST, ['query' => $query + ['schema_id' => $schema]], $actor);
    $create = static function (string $schema, array $values) use ($call, $pairs): string {
        $created = $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => $schema, 'owner_ref' => 'test:' . bin2hex(random_bytes(4)), 'values' => $pairs($values)]]);

        return (string) ($created['record']['record_id'] ?? throw new RuntimeException('not created: ' . json_encode($created)));
    };

    // The target client holds the ИНН in its legal entity only; a control client is named by the ИНН itself.
    $inn = '7707083893';
    $target = $create($clientsId, ['name' => 'Romashka', 'manager' => 'Sinitsyn', 'employees' => 40]);
    $control = $create($clientsId, ['name' => $inn, 'manager' => 'Ivanov', 'employees' => 3]);
    $other = $create($clientsId, ['name' => 'Bolt', 'manager' => 'Petrov', 'employees' => 40]);
    $acmes = [];
    foreach (['Acme One' => 40, 'Acme Two' => 3, 'Acme Three' => 40] as $name => $employees) {
        $acmes[] = $create($clientsId, ['name' => $name, 'manager' => 'Orlov', 'employees' => $employees]);
    }
    $entity = $create($entitiesId, ['name' => 'Romashka North', 'inn' => $inn, 'client' => $target]);
    $nobody = 'record-' . str_repeat('0', 32);
    $sorted = static function (array $values): array {
        sort($values);

        return $values;
    };

    // 1. search OR set: the control client by its name, the target client by the set; each once, total the union.
    $union = $list(['search' => $inn, 'search_fields' => 'name', 'also_record_ids' => [$target]]);
    $expect($sorted($names($union)) === $sorted([$inn, 'Romashka']) && $union['total'] === 2 && $union['total_exact'] === true && $union['has_more'] === false,
        'search OR set: the name match and the client of the set: ' . json_encode($union));
    $expect($names($list(['search' => $inn, 'search_fields' => 'name']))  === [$inn], 'the search alone finds the name match only');
    $twice = $list(['search' => $inn, 'search_fields' => 'name', 'also_record_ids' => [$target, $control, $target], 'sort' => 'name']);
    $expect($names($twice) === [$inn, 'Romashka'] && $twice['total'] === 2,
        'a record matched by the text and named in the set, or named twice, is listed and counted once: ' . json_encode($twice));
    $expect($sorted($names($list(['search' => 'sinitsyn', 'also_record_ids' => [$other]]))) === ['Bolt', 'Romashka'],
        'search OR set over every text field of the schema when none is named');

    // 2. Without search: the set alone.
    $only = $list(['also_record_ids' => [$target, $other], 'sort' => 'name']);
    $expect($names($only) === ['Bolt', 'Romashka'] && $only['total'] === 2, 'the set alone without search: ' . json_encode($only));

    // 3. An id of another schema, or one no record has: neither listed nor counted.
    $foreign = $list(['search' => $inn, 'search_fields' => 'name', 'also_record_ids' => [$target, $entity, $nobody]]);
    $expect($sorted($names($foreign)) === $sorted([$inn, 'Romashka']) && $foreign['total'] === 2,
        'a legal entity\'s id and an id nobody has add nothing to the clients: ' . json_encode($foreign));
    $none = $list(['also_record_ids' => [$entity, $nobody]]);
    $expect($none['records'] === [] && $none['total'] === 0 && $none['has_more'] === false, 'a set of foreign ids alone is an empty page: ' . json_encode($none));
    $expect($none === $list(['also_record_ids' => ['record-' . str_repeat('f', 32)]]), 'a foreign id answers as an id nobody has');

    // 4. Paging over the union: three Acme by the text, the target and the control by the set — five in pages of two.
    $seen = [];
    $totals = [];
    for ($page = 1; $page <= 3; ++$page) {
        $answer = $list(['search' => 'acme', 'search_fields' => 'name', 'also_record_ids' => [$target, $control], 'sort' => 'name', 'limit' => '2', 'page' => (string) $page]);
        $seen = [...$seen, ...$names($answer)];
        $totals[] = [$answer['total'], $answer['has_more']];
    }
    $expect($seen === [$inn, 'Acme One', 'Acme Three', 'Acme Two', 'Romashka'] && $totals === [[5, true], [5, true], [5, false]],
        'the union in pages of two: ' . json_encode([$seen, $totals]));
    // With filter_field (AND): the filter holds for the text matches and the set alike.
    $filtered = $list(['search' => 'acme', 'search_fields' => 'name', 'also_record_ids' => [$target, $control], 'filter_field' => 'employees', 'filter_value' => '40', 'sort' => 'name']);
    $expect($names($filtered) === ['Acme One', 'Acme Three', 'Romashka'] && $filtered['total'] === 3,
        '(search OR set) AND filter_field: ' . json_encode($filtered));
    $expect($names($list(['also_record_ids' => [$target, $control], 'filter_field' => 'employees', 'filter_value' => '3'])) === [$inn],
        'set AND filter_field without search');
    $expect($list(['state' => 'archived', 'also_record_ids' => [$target]])['total'] === 0, 'the set keeps the list\'s state');

    // 5. One page query on the витрина, the ids in the search's own OR.
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    $list(['search' => $inn, 'search_fields' => 'name', 'also_record_ids' => [$target]]);
    $log = $connection->getQueryLog();
    $connection->disableQueryLog();
    $paged = array_values(array_filter($log, static fn (array $q): bool => str_contains($q['query'], 'larena_storage_view_') && str_contains($q['query'], 'limit')
        && in_array($target, $q['bindings'], true)));
    $expect(count($paged) === 1 && preg_match('/like \? escape \'!\' or "' . StorageViewQuery::ALIAS . '"\."record_id" in \(\?\)\)/i', $paged[0]['query']) === 1,
        'the ids join the LIKE in one OR of the page query: ' . json_encode(array_column($log, 'query')));

    // 6. A set the list refuses names its parameter.
    $many = static fn (int $count): array => array_map(static fn (int $i): string => 'record-' . str_pad(dechex($i), 32, '0', STR_PAD_LEFT), range(1, $count));
    // The declared request (maxItems: 200) refuses more than 200 ids before the list is asked; the list's own check
    // stays behind it for callers of the registry operation.
    $tooMany = static fn (array $answer): bool => ($answer['error'] ?? null) === 'request_validation_failed' && ($answer['paths'] ?? null) === ['query.also_record_ids'];
    $expect($tooMany($list(['also_record_ids' => $many(201)])), '201 ids');
    $expect($tooMany($list(['search' => 'acme', 'also_record_ids' => [...$many(200), $target]])), '201 ids beside a search');
    $expect($tooMany($list(['also_record_ids' => [...array_fill(0, 201, $target)]])), '201 ids counted as sent, before folding');
    $expect($tooMany($list(['also_record_ids' => []])), 'an empty set (minItems: 1)');
    $expect($list(['also_record_ids' => [...$many(199), $target]])['total'] === 1, '200 ids pass');
    foreach (['record-xyz' => 'too short', 'record-' . str_repeat('A', 32) => 'upper case', 'client-' . str_repeat('0', 32) => 'another prefix',
        ' record-' . str_repeat('0', 32) => 'a space', '' => 'empty', "record-" . str_repeat('0', 31) . "\n" => 'a line break'] as $wrong => $what) {
        $refused($list(['also_record_ids' => [$target, (string) $wrong]]), 'no record id (' . $what . ')');
    }
    $expect(($list(['also_record_ids' => $target])['paths'] ?? null) === ['query.also_record_ids'], 'one id not in a list fails the declared request');
    $expect(($list(['also_record_ids' => ['a' => $target]])['paths'] ?? null) === ['query.also_record_ids'], 'a map fails the declared request');
    $expect(($list(['also_record_ids' => ['record-' . str_repeat('0', 60)]])['paths'] ?? null) === ['query.also_record_ids.0'], 'an id over 64 characters fails the declared request');

    // 7. The rights first: refused as without the set, whatever the set holds.
    foreach ([['storage.record.read'], ['storage.record.list']] as $allowed) {
        $authorizer->allowed = $allowed;
        $plain = $list();
        $expect(($plain['status'] ?? null) === 403, 'without the list\'s rights the list is refused');
        foreach ([[$target], [$entity], ['record-xyz'], $many(200)] as $set) {
            $expect($list(['also_record_ids' => $set]) === $plain, 'the same refusal with the set ' . json_encode(array_slice($set, 0, 2)));
        }
    }
    $authorizer->allowed = null;

    // The registry operation: the same input, the same reasons.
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
    $opNames = static fn (array $page): array => $sorted(array_map(static fn (array $r): string => (string) $r['values']['name'], $page['records']));
    $expect($opNames($run(['search' => $inn, 'search_fields' => ['name'], 'also_record_ids' => [$target]])) === $sorted([$inn, 'Romashka']),
        'the operation lists search OR set');
    $expect($reason(['also_record_ids' => []]) === $invalid && $reason(['also_record_ids' => $target]) === $invalid
        && $reason(['also_record_ids' => [42]]) === $invalid && $reason(['also_record_ids' => ['x' => $target]]) === $invalid
        && $reason(['also_record_ids' => $many(201)]) === $invalid, 'the operation refuses the same reasons');

    echo "RecordListAlsoRecordIdsTest passed.\n";
} finally {
    @unlink($path);
}
