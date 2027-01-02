<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Larena\Access\Runtime\AccessOperationRegistry;
use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Audit\Sinks\DatabaseAuditSink;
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
use Larena\Storage\Contracts\StorageRecordSearch;
use Larena\Storage\Providers\StorageServiceProvider;
use Larena\Storage\Registry\StorageOperationProvider;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\View\SqliteStorageViewDdl;
use Larena\Storage\View\StorageViewRegistry;
use Larena\Storage\View\StorageViewSync;
use Symfony\Component\Yaml\Yaml;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

/*
 * The screen of a schema's records over the administration API (T-039: the Larena server's «Clients» on another
 * server, by a token): a page of the records — active, archived or all, searched, sorted; the history of a record with
 * the reason of each version; archive and restore at the revision read, for a reason. api.yaml is read by REST's own
 * loader, a request is checked against its declared schema, the registered handler runs and its answer is checked
 * against the declared response, as REST's dispatcher does. Storage's Audit events go to the database, as in the
 * application, so the history reads the reasons where the admin's «История» reads them.
 */

$path = versionedStorageFixtureTempPath('larena-storage-records-screen-');
$expect = versionedStorageFixtureExpect(...);
$root = dirname(__DIR__, 2);

try {
    $connection = versionedStorageFixtureConnection($path);
    storageViewInstall($connection);
    Schema::swap($connection->getSchemaBuilder());
    (require $root . '/vendor/larena/audit/database/migrations/2026_07_09_000001_create_larena_audit_events_table.php')->up();
    $audit = new VersionedStorageFixtureAuditSink();
    $authorizer = new VersionedStorageFixtureAuthorizer();
    $properties = PropertyTypeRegistry::builtIns();
    $views = new StorageViewSync($connection, new StorageViewRegistry($connection, 0.0), new SqliteStorageViewDdl($connection));
    $storage = new VersionedStorage($connection, $properties, $authorizer,
        new AuditEventPipeline(new DefaultAuditRedactor(), [$audit, new DatabaseAuditSink($connection)]), views: $views);
    $search = new DatabaseStorageRecordSearch($connection, $properties, $authorizer, $storage, $views);

    $string = static fn (string $key, bool $required = false): array => ['key' => $key, 'type' => 'string', 'type_version' => 1, 'required' => $required, 'visibility' => 'admin', 'constraints' => ['max_length' => 200]];
    $fields = [$string('name', true), ['key' => 'email', 'type' => 'email', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
        ['key' => 'note', 'type' => 'text', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []]];
    $storage->registerSchemaVersion(['schema_id' => 'server_registration.client', 'owner_package' => 'larena/server-registration', 'fields' => $fields], null, 'user:1');
    $storage->registerSchemaVersion(['schema_id' => 'server_registration.contact', 'owner_package' => 'larena/server-registration', 'fields' => $fields], null, 'user:1');
    $schemaId = 'server_registration.client';

    // 1. api.yaml declares the four endpoints so that the token API lets them through, each bound to its registry
    //    operation, naming the access codes Storage asks; the risk of the archive's codes stays critical.
    $contract = (new PackageApiContractLoader())->loadFile($root . '/api.yaml', 'larena/storage');
    /** @var array<string, ApiOperationDescriptor> $operations */
    $operations = [];
    foreach ($contract->operations as $operation) {
        $operations[$operation->operationKey] = $operation;
    }
    $registry = DeclaredOperationRegistry::fromProviders([new CoreOperationProvider(), new StorageOperationProvider()]);
    foreach ([
        RecordApiHandlers::LIST => ['GET', '/api/v1/admin/storage/records', ['storage.record.list', 'storage.record.read']],
        RecordApiHandlers::HISTORY => ['GET', '/api/v1/admin/storage/records/{record_id}/history', ['storage.record.history.read']],
        RecordApiHandlers::ARCHIVE => ['POST', '/api/v1/admin/storage/records/{record_id}/archive', ['storage.record.delete']],
        RecordApiHandlers::UNARCHIVE => ['POST', '/api/v1/admin/storage/records/{record_id}/restore', ['storage.record.restore']],
    ] as $key => [$method, $route, $codes]) {
        $operation = $operations[$key] ?? null;
        $expect($operation instanceof ApiOperationDescriptor && $operation->method->value === $method && $operation->path === $route && $operation->responseStatus === 200,
            $key . ' is ' . $method . ' ' . $route);
        $expect(!$operation->usesAuthenticationBoundary()
            && $operation->sessionTransition === ApiOperationDescriptor::SESSION_TRANSITION_NONE
            && $operation->authChannels === [ApiOperationDescriptor::AUTH_CHANNEL_ADMIN_SESSION]
            && $operation->accessMode === ApiOperationDescriptor::ACCESS_MODE_ACCESS_OPERATIONS, $key . ' can be run with a token');
        $expect($operation->handlerReference === $key && $registry->has($key) && $registry->describe($key)->accessScope === $codes[0], $key . ' is bound to its registry operation');
        $expect($operation->accessOperations === $codes, $key . ' names ' . implode(', ', $codes));
        $expect($operation->isMutation() === ($method === 'POST') && $operation->idempotencyRequired === ($method === 'POST'), $key . ' is a mutation with an idempotency key, or a read');
    }
    $parity = (new CoreOperationParityChecker($registry))->check([$contract], ['larena/storage' => $root]);
    $expect($parity['status'] === 'passed' && $parity['operations_bound_to_the_registry'] >= 7, 'api.yaml agrees with operations.yaml and access.yaml: ' . json_encode($parity['findings']));
    $declared = array_column(Yaml::parseFile($root . '/access.yaml')['operations'], null, 'code');
    $access = new AccessOperationRegistry();
    (new ReflectionMethod(StorageServiceProvider::class, 'registerAccessOperations'))->invoke(null, $access);
    $risks = [];
    foreach ($access->all() as $descriptor) {
        $risks[$descriptor->code] = $descriptor->risk;
    }
    foreach (['storage.record.list' => 'high', 'storage.record.history.read' => 'high', 'storage.record.delete' => 'critical', 'storage.record.restore' => 'critical'] as $code => $risk) {
        $expect(($declared[$code]['risk'] ?? null) === $risk && ($risks[$code] ?? null) === $risk, $code . ' is declared and registered as ' . $risk);
    }
    $expect($declared['storage.record.delete']['audit'] === 'always' && $declared['storage.record.restore']['audit'] === 'always', 'the archive\'s codes are always audited');

    // 2. The handlers, as the provider registers them, called as REST's dispatcher calls them.
    $handlers = new MutableOperationHandlerRegistry();
    RecordApiHandlers::register(
        $handlers,
        static fn (): RecordOperationHandlers => new RecordOperationHandlers($storage, null, null, $connection, static fn (): StorageRecordSearch => $search, authorizer: $authorizer),
        static fn (): \Larena\Storage\Contracts\VersionedStorage => $storage,
    );
    $validator = new RequestSchemaValidator();
    $service = 'service:registration';
    $caller = $service;
    $call = static function (string $key, array $input) use ($operations, $handlers, $validator, $expect, &$caller): array {
        $operation = $operations[$key];
        $request = $validator->validate($operation, $input, $operation->idempotencyRequired ? 'records-screen-test-0001' : null);
        if (!$request->isValid()) {
            return ['error' => 'request_validation_failed', 'status' => 422, 'paths' => array_column($request->errors, 'path')];
        }
        $handler = $handlers->get($operation->handlerReference);
        $expect(is_callable($handler), $key . ' has a registered handler');
        $descriptor = new OperationDescriptor(name: $operation->operationKey, executionMode: OperationExecutionMode::Sync, accessScope: $operation->accessOperations[0]);
        $context = new OperationContext($caller, bin2hex(random_bytes(16)), metadata: ['rest.input' => $request->input]);
        try {
            $payload = $handler($request->input, $descriptor, $context);
        } catch (ApiOperationException $refusal) {
            return ['error' => $refusal->errorCode, 'status' => $refusal->httpStatus, 'details' => $refusal->answeredDetails()];
        }
        $response = $validator->validateResponse($operation, $payload);
        $expect($response->isValid(), $key . ' answers within its declared response: ' . json_encode($response->errors));

        return $response->payload;
    };
    $refused = static function (array $answer, int $status, string $code, string $message, array $named = []) use ($expect): void {
        $expect(($answer['status'] ?? null) === $status && ($answer['error'] ?? null) === $code
            && array_column($answer['details']['violations'] ?? [], 'code', 'path') === $named, $message . ': ' . json_encode($answer));
    };
    $invalid = static function (array $answer, string $path, string $message) use ($expect): void {
        $expect(($answer['error'] ?? null) === 'request_validation_failed' && in_array($path, $answer['paths'] ?? [], true), $message . ': ' . json_encode($answer));
    };
    $pairs = static fn (array $values): array => array_map(static fn (string $key, mixed $value): array => ['key' => $key, 'value' => $value], array_keys($values), array_values($values));
    $names = static fn (array $page): array => array_map(static fn (array $record): string => (string) array_column($record['values'], 'value', 'key')['name'], $page['records'] ?? []);
    $list = static fn (array $query = []): array => $call(RecordApiHandlers::LIST, ['query' => $query + ['schema_id' => $schemaId]]);
    $versions = static fn (): int => $connection->table('larena_storage_record_versions')->count();

    $ids = [];
    foreach (['Acme' => 'office@acme.test', 'Bolt' => 'bolt@bolt.test', 'Corus' => 'hi@corus.test'] as $name => $email) {
        $created = $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => $schemaId, 'owner_ref' => 'client:' . strtolower($name),
            'values' => $pairs(['name' => $name, 'email' => $email, 'note' => 'Client ' . $name]), 'reason' => 'Signed the contract']]);
        $ids[$name] = (string) ($created['record']['record_id'] ?? '');
    }
    $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.contact', 'owner_ref' => 'contact:1', 'values' => $pairs(['name' => 'Ann'])]]);

    // 3. The list: the schema's active records as a read returns them, searched, sorted, a page at a time.
    $page = $list();
    $expect(($page['total'] ?? null) === 3 && $page['total_exact'] === true && $page['page'] === 1 && $page['limit'] === 20 && $page['has_more'] === false,
        'the list holds the three clients: ' . json_encode(array_diff_key($page, ['records' => 1])));
    $acme = array_values(array_filter($page['records'], static fn (array $r): bool => $r['record_id'] === $ids['Acme']))[0] ?? [];
    $expect(array_keys($acme) === ['schema_id', 'schema_version', 'record_id', 'revision', 'owner_ref', 'archived', 'updated_at', 'updated_by', 'values']
        && $acme['owner_ref'] === 'client:acme' && $acme['archived'] === false && $acme['revision'] === 1 && $acme['updated_by'] === $service
        && $acme['values'] === $pairs(['email' => 'office@acme.test', 'name' => 'Acme', 'note' => 'Client Acme']), 'a listed record reads as a read answers it: ' . json_encode($acme));
    $read = $call(RecordApiHandlers::READ, ['query' => ['schema_id' => $schemaId, 'record_id' => $ids['Acme']]]);
    $expect($read['record'] === $acme, 'the same record a read answers');
    $expect($names($list(['sort' => 'name:desc'])) === ['Corus', 'Bolt', 'Acme'], 'sorted by name, newest last');
    $expect($names($list(['search' => 'BOL'])) === ['Bolt'], 'a part of the name, any case, in the text fields');
    $expect($names($list(['search' => 'client cor'])) === ['Corus'], 'the text fields include the text field');
    $expect($names($list(['search' => 'acme', 'search_fields' => 'note'])) === ['Acme'] && $list(['search' => 'acme.test', 'search_fields' => 'name'])['total'] === 0,
        'only the named fields are searched');
    $second = $list(['sort' => 'name', 'limit' => '2', 'page' => '2']);
    $expect($names($second) === ['Corus'] && $second['total'] === 3 && $second['page'] === 2 && $second['limit'] === 2 && $second['has_more'] === false, 'the second page of two: ' . json_encode(array_diff_key($second, ['records' => 1])));
    $expect($list(['sort' => 'name', 'limit' => '2'])['has_more'] === true, 'the first page of two says there is more');
    $expect($list(['sort' => '_created_at:desc'])['total'] === 3, 'sorted by creation');
    // A query the list refuses names its parameter.
    $refused($list(['search' => 'x', 'search_fields' => 'email']), 422, 'storage_record_list_invalid', 'an e-mail field is no text field', ['query.search_fields' => 'storage_record_search_text_field_invalid']);
    $refused($list(['search' => 'x', 'search_fields' => 'phone']), 422, 'storage_record_list_invalid', 'a field the schema has not', ['query.search_fields' => 'storage_record_search_text_field_invalid']);
    $refused($list(['sort' => 'phone']), 422, 'storage_record_list_invalid', 'a sort by a field the schema has not', ['query.sort' => 'storage_record_search_sort_not_allowed']);
    $invalid($list(['sort' => 'name:sideways']), 'query.sort', 'a sort direction that is none');
    $refused($list(['page' => '600', 'limit' => '100']), 422, 'storage_record_list_invalid', 'a page past the first 10 000 records', ['query.page' => 'storage_record_search_invalid']);
    $invalid($list(['state' => 'deleted']), 'query.state', 'a state that is none');
    $invalid($list(['limit' => '101']), 'query.limit', 'more than a hundred records a page');
    $invalid($list(['page' => '0']), 'query.page', 'page zero');
    $invalid($call(RecordApiHandlers::LIST, ['query' => []]), 'query.schema_id', 'a list without its schema');
    $refused($list(['schema_id' => 'server_registration.none']), 404, 'storage_schema_unknown', 'a list of an unknown schema');

    // 4. Archive at the revision read, for a reason: the record keeps its values and leaves the active list.
    $before = $versions();
    $archive = static fn (string $name, int $revision, ?string $reason = 'Left us', ?string $schema = null): array => $call(RecordApiHandlers::ARCHIVE, ['path' => ['record_id' => $ids[$name] ?? $name],
        'body' => ['schema_id' => $schema ?? $schemaId, 'expected_revision' => $revision] + ($reason === null ? [] : ['reason' => $reason])]);
    $restore = static fn (string $name, int $revision, ?string $reason = 'Came back'): array => $call(RecordApiHandlers::UNARCHIVE, ['path' => ['record_id' => $ids[$name] ?? $name],
        'body' => ['schema_id' => $schemaId, 'expected_revision' => $revision] + ($reason === null ? [] : ['reason' => $reason])]);
    $invalid($archive('Bolt', 1, null), 'body.reason', 'an archive without its reason');
    $refused($archive('Bolt', 1, '   '), 422, 'storage_record_reason_required', 'an archive with a blank reason');
    $refused($archive('Bolt', 1, "bad\x07reason"), 422, 'storage_record_reason_invalid', 'a reason with a control character');
    $invalid($call(RecordApiHandlers::ARCHIVE, ['path' => ['record_id' => $ids['Bolt']], 'body' => ['schema_id' => $schemaId, 'expected_revision' => 0, 'reason' => 'x']]), 'body.expected_revision', 'revision zero');
    $refused($archive('record-' . str_repeat('0', 32), 1), 404, 'storage_record_unknown', 'an archive of a record that is not there');
    $refused($archive('Bolt', 1, 'x', 'server_registration.contact'), 404, 'storage_record_unknown', 'a record of another schema is not there');
    $refused($archive('Bolt', 1, 'x', 'server_registration.none'), 404, 'storage_schema_unknown', 'an archive in an unknown schema');
    $refused($archive('Bolt', 2), 409, 'storage_record_revision_conflict', 'an archive at a revision the record has not');
    $refused($restore('Bolt', 1), 409, 'storage_record_not_archived', 'an active record is not restored');
    $expect($versions() === $before && $audit->ofType('storage.record.deleted') === [], 'a refused archive writes nothing');

    $archived = $archive('Bolt', 1);
    $expect(($archived['record'] ?? null) === ['schema_id' => $schemaId, 'record_id' => $ids['Bolt'], 'revision' => 2, 'owner_ref' => 'client:bolt', 'archived' => true,
        'updated_at' => $archived['record']['updated_at'] ?? null] && is_string($archived['record']['updated_at']), 'the archive answers revision 2: ' . json_encode($archived));
    $events = $audit->ofType('storage.record.deleted');
    $expect(count($events) === 1 && $events[0]->actor === $service && ($events[0]->payload['reason'] ?? null) === 'Left us', 'the Audit event names the caller and carries the reason');
    $expect(in_array('storage.record.delete', $authorizer->asked, true), 'Storage asked the caller\'s right to archive');
    $refused($archive('Bolt', 2), 409, 'storage_record_already_archived', 'an archived record is not archived again');
    $refused($archive('Bolt', 1), 409, 'storage_record_revision_conflict', 'an archive at the revision before');
    $bolt = $call(RecordApiHandlers::READ, ['query' => ['schema_id' => $schemaId, 'record_id' => $ids['Bolt']]]);
    $expect($bolt['record']['archived'] === true && $bolt['record']['revision'] === 2 && array_column($bolt['record']['values'], 'value', 'key')['name'] === 'Bolt', 'the archived record keeps its values');

    // 5. The list by state: the archive alone, the active records without it, or both.
    $expect($names($list(['sort' => 'name'])) === ['Acme', 'Corus'], 'the active list leaves the archived record out');
    $expect($names($list(['state' => 'active', 'sort' => 'name'])) === ['Acme', 'Corus'], 'active is the default');
    $inArchive = $list(['state' => 'archived']);
    $expect($names($inArchive) === ['Bolt'] && $inArchive['total'] === 1 && $inArchive['records'][0]['archived'] === true, 'the archive holds the archived record alone');
    $all = $list(['state' => 'all', 'sort' => 'name']);
    $expect($names($all) === ['Acme', 'Bolt', 'Corus'] && array_column($all['records'], 'archived') === [false, true, false], 'all holds both, each saying whether it is archived');
    $expect($names($list(['state' => 'archived', 'search' => 'bolt'])) === ['Bolt'] && $list(['state' => 'archived', 'search' => 'acme'])['total'] === 0, 'the archive is searched as the list is');

    // 6. Restore: the record comes back at the revision read.
    $refused($restore('Bolt', 1), 409, 'storage_record_revision_conflict', 'a restore at a stale revision');
    $invalid($restore('Bolt', 2, null), 'body.reason', 'a restore without its reason');
    $restored = $restore('Bolt', 2);
    $expect(($restored['record']['revision'] ?? null) === 3 && $restored['record']['archived'] === false, 'the restore answers revision 3: ' . json_encode($restored));
    $events = $audit->ofType('storage.record.restored');
    $expect(count($events) === 1 && $events[0]->actor === $service && ($events[0]->payload['reason'] ?? null) === 'Came back', 'the restore\'s Audit event carries the reason');
    $refused($restore('Bolt', 3), 409, 'storage_record_not_archived', 'a restored record is not restored again');
    $expect($names($list(['sort' => 'name'])) === ['Acme', 'Bolt', 'Corus'] && $list(['state' => 'archived'])['total'] === 0, 'the restored record is active again');

    // 7. History: every version newest first, a page at a time, with the reason of each (null where none was given).
    $call(RecordApiHandlers::UPDATE, ['path' => ['record_id' => $ids['Bolt']], 'body' => ['schema_id' => $schemaId, 'expected_revision' => 3,
        'values' => $pairs(['name' => 'Bolt Ltd', 'email' => 'bolt@bolt.test']), 'reason' => 'Renamed']]);
    $call(RecordApiHandlers::UPDATE, ['path' => ['record_id' => $ids['Bolt']], 'body' => ['schema_id' => $schemaId, 'expected_revision' => 4,
        'values' => $pairs(['name' => 'Bolt Ltd'])]]);
    $history = static fn (array $query = [], ?string $record = null): array => $call(RecordApiHandlers::HISTORY, ['path' => ['record_id' => $record ?? $ids['Bolt']], 'query' => $query + ['schema_id' => $schemaId]]);
    // A person who reads the records is given the values of the versions.
    $caller = 'user:admin_identity:7';
    $connection->enableQueryLog();
    $whole = $history();
    $auditReads = count(array_filter($connection->getQueryLog(), static fn (array $q): bool => str_contains($q['query'], 'from "larena_audit_events"')));
    $connection->disableQueryLog();
    $connection->flushQueryLog();
    $expect(array_column($whole['versions'] ?? [], 'revision') === [5, 4, 3, 2, 1] && $whole['before'] === null, 'five versions newest first: ' . json_encode($whole));
    $expect(array_column($whole['versions'], 'reason') === [null, 'Renamed', 'Came back', 'Left us', 'Signed the contract'], 'each version carries its reason: ' . json_encode(array_column($whole['versions'], 'reason')));
    $expect(array_column($whole['versions'], 'operation') === ['update', 'update', 'restore', 'delete', 'create'] && array_column($whole['versions'], 'archived') === [false, false, false, true, false],
        'each version says what wrote it and whether it archived the record');
    $expect(array_unique(array_column($whole['versions'], 'created_by')) === [$service] && $whole['versions'][0]['values'] === $pairs(['name' => 'Bolt Ltd'])
        && $whole['versions'][4]['values'] === $pairs(['email' => 'bolt@bolt.test', 'name' => 'Bolt', 'note' => 'Client Bolt']), 'each version names its author and its values');
    $expect(array_column($whole['versions'], 'changed') === [['email'], ['name', 'note'], [], [], ['email', 'name', 'note']],
        'each version names the fields it changed: ' . json_encode(array_column($whole['versions'], 'changed')));
    $expect($auditReads === 1, 'the reasons of a page are read in one query, got ' . $auditReads);
    $first = $history(['limit' => '2']);
    $next = $history(['limit' => '2', 'before' => (string) $first['before']]);
    $last = $history(['limit' => '2', 'before' => (string) $next['before']]);
    $expect(array_column($first['versions'], 'revision') === [5, 4] && $first['before'] === 4 && array_column($next['versions'], 'revision') === [3, 2] && $next['before'] === 2
        && array_column($last['versions'], 'revision') === [1] && $last['before'] === null && $last['versions'][0]['reason'] === 'Signed the contract', 'the history in pages of two');
    $refused($history(['before' => '1']), 422, 'storage_record_history_invalid', 'a page below the first revision', ['query.before' => 'invalid']);
    $invalid($history(['limit' => '0']), 'query.limit', 'a page of no versions');
    $invalid($history(['before' => 'x']), 'query.before', 'a before that is no revision');
    $refused($history([], 'record-' . str_repeat('0', 32)), 404, 'storage_record_unknown', 'the history of a record that is not there');
    $refused($history(['schema_id' => 'server_registration.contact']), 404, 'storage_record_unknown', 'the history of a record of another schema');
    $refused($history(['schema_id' => 'server_registration.none']), 404, 'storage_schema_unknown', 'the history in an unknown schema');

    // 8. Storage's own right checks refuse a caller who lacks them, whatever let the request in.
    $authorizer->allowed = ['storage.record.read'];
    $refused($list(), 403, 'access_denied', 'a list without storage.record.list');
    $authorizer->allowed = ['storage.record.list'];
    $refused($list(), 403, 'access_denied', 'a list without storage.record.read');
    $authorizer->allowed = ['storage.record.read', 'storage.record.list'];
    $refused($history(), 403, 'access_denied', 'a history without storage.record.history.read');
    $authorizer->allowed = ['storage.record.history.read'];
    $names = $history()['versions'] ?? [];
    $expect(count($names) === 5 && array_column($names, 'changed') === array_column($whole['versions'], 'changed'), 'the history needs its own right alone');
    $expect(array_column($names, 'values') === [[], [], [], [], []] && array_unique(array_column($names, 'reason')) === [null],
        'without storage.record.read it holds no values and no reasons');
    $authorizer->allowed = ['storage.record.history.read', 'storage.record.read'];
    $caller = $service;
    $machine = $history()['versions'] ?? [];
    $expect(array_column($machine, 'values') === [[], [], [], [], []] && array_column($machine, 'reason') === array_column($whole['versions'], 'reason'),
        'a service subject that reads the record is given the reasons, not the values');
    $authorizer->allowed = ['storage.record.read', 'storage.record.update', 'storage.record.restore'];
    $before = $versions();
    $refused($archive('Acme', 1), 403, 'access_denied', 'an archive without storage.record.delete');
    $authorizer->allowed = ['storage.record.read', 'storage.record.update', 'storage.record.delete'];
    $archive('Acme', 1);
    $refused($restore('Acme', 2), 403, 'access_denied', 'a restore without storage.record.restore');
    $expect($versions() === $before + 1, 'a refused archive or restore writes nothing');
    $authorizer->allowed = null;

    // 9. Without Audit's table (Audit kept elsewhere) the history is answered, with no reasons.
    $connection->getSchemaBuilder()->drop('larena_audit_events');
    $bare = $history();
    $expect(count($bare['versions'] ?? []) === 5 && array_unique(array_column($bare['versions'], 'reason')) === [null], 'no Audit table: the versions without their reasons');

    echo "RecordRestRecordsScreenTest passed.\n";
} finally {
    @unlink($path);
}
