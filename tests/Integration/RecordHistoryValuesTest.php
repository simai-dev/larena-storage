<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\Contracts\ActorOperationRights;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Audit\Sinks\DatabaseAuditSink;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Rest\Registry\MutableOperationHandlerRegistry;
use Larena\Rest\Registry\PackageApiContractLoader;
use Larena\Rest\Runtime\RequestSchemaValidator;
use Larena\Storage\Compatibility\Rest\RecordApiHandlers;
use Larena\Storage\Contracts\StorageRecordVersionRef;
use Larena\Storage\Encryption\StorageFieldEnvelope;
use Larena\Storage\Encryption\StorageFieldSealer;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';
require_once __DIR__ . '/../Support/storage-encryption-fixture.php';

/*
 * What a version of a record's history carries (`storage.record.history`): the names of the fields it changed to
 * everyone with the history's right; its values to a person who reads the record; its reason to whoever reads the
 * record, a machine subject included. An encrypted field is named when its value changed, whatever its envelope. The
 * same over the administration API. The area of a person limited to spaces is SpaceAuthorPagesTest's.
 */

const HISTORY_VALUES_PERSON = 'user:admin_identity:7';
const HISTORY_VALUES_SERVICE = 'service:registration';

/** Answers what a person holds without a record of a refusal, as Access does; counts the refusals assertAllowed() makes. */
final class HistoryValuesRights implements ActorOperationAuthorizer, ActorOperationRights
{
    public int $refusals = 0;

    public bool $broken = false;

    /** @param list<string> $allowed */
    public function __construct(public array $allowed)
    {
    }

    public function assertAllowed(string $actor, string $operation): void
    {
        if (!in_array($operation, $this->allowed, true)) {
            ++$this->refusals;
            throw new AccessMutationRejected('access_actor_forbidden');
        }
    }

    public function holds(string $actor, string $operation): bool
    {
        if ($this->broken) {
            throw new RuntimeException('rights_unavailable');
        }

        return in_array($operation, $this->allowed, true);
    }
}

$expect = versionedStorageFixtureExpect(...);
$root = dirname(__DIR__, 2);
$operation = RecordOperationHandlers::descriptors()[RecordOperationHandlers::HISTORY];
/** @return array<string, mixed> the history as the registry operation answers it */
$historyOf = static fn (RecordOperationHandlers $records, string $actor, string $schemaId, string $recordId, array $query = []): array => $records->handle($operation,
    new OperationContext($actor, bin2hex(random_bytes(16)), metadata: ['schema_id' => $schemaId, 'record_id' => $recordId] + $query));
$both = ['storage.record.history.read', 'storage.record.read'];

$path = versionedStorageFixtureTempPath('larena-storage-history-values-');
$sealedPath = null;
try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    Schema::swap($connection->getSchemaBuilder());
    (require $root . '/vendor/larena/audit/database/migrations/2026_07_09_000001_create_larena_audit_events_table.php')->up();
    $writer = new VersionedStorage($connection, PropertyTypeRegistry::builtIns(), new VersionedStorageFixtureAuthorizer(),
        new AuditEventPipeline(new DefaultAuditRedactor(), [new DatabaseAuditSink($connection)]));
    $field = static fn (string $key, string $type, bool $required = false): array
        => ['key' => $key, 'type' => $type, 'type_version' => 1, 'required' => $required, 'visibility' => 'admin', 'constraints' => []];
    $schemaId = 'registration.client';
    $schema = $writer->registerSchemaVersion(['schema_id' => $schemaId, 'owner_package' => 'larena/registration',
        'fields' => [$field('name', 'string', true), $field('note', 'text'), $field('count', 'integer'), $field('active', 'boolean')]], null, 'user:1')->ref;
    $write = $writer->create('client:1', $schema, ['name' => 'Acme', 'note' => 'First'], 'user:1', null, 'Signed the contract');
    foreach ([
        2 => ['name' => 'Acme Ltd', 'note' => 'First'],
        3 => ['name' => 'Acme Ltd', 'count' => 0, 'active' => false],
        4 => ['name' => 'Acme Ltd', 'count' => 0, 'active' => false],
        5 => ['name' => 'Acme Group', 'count' => 5, 'active' => false],
    ] as $revision => $values) {
        $write = $writer->compareAndSwap('client:1', $write->ref(), $schema, $values, 'user:1', null, 'Reason ' . $revision);
    }
    $write = $writer->transition('client:1', $write->ref(), $schema, ['name' => 'Acme Group', 'count' => 5, 'active' => false], 'delete', 'user:1', null, 'Left us');
    $recordId = $write->ref()->recordId;
    // Newest first: the archive changes no field; a field that got or lost its value is named; `0` and `false` are values.
    $changed = [[], ['count', 'name'], [], ['active', 'count', 'note'], ['name'], ['name', 'note']];

    /** @return array{0: RecordOperationHandlers, 1: HistoryValuesRights} */
    $reader = static function (array $allowed) use ($connection): array {
        $rights = new HistoryValuesRights($allowed);
        $storage = new VersionedStorage($connection, PropertyTypeRegistry::builtIns(), $rights,
            new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]));

        return [new RecordOperationHandlers($storage, null, null, $connection, authorizer: $rights), $rights];
    };
    $none = array_fill(0, 6, null);
    $empty = array_fill(0, 6, []);

    // 1. A person with both rights: the values, the reasons, and what each version changed.
    [$records] = $reader($both);
    $whole = $historyOf($records, HISTORY_VALUES_PERSON, $schemaId, $recordId);
    $expect(array_column($whole['versions'], 'revision') === [6, 5, 4, 3, 2, 1] && $whole['before'] === null, 'six versions newest first');
    $expect(array_keys($whole['versions'][0]) === ['revision', 'schema_version', 'operation', 'archived', 'created_at', 'created_by', 'reason', 'changed', 'values'],
        'a version keeps every key it had, and has `changed`');
    $expect(array_column($whole['versions'], 'changed') === $changed, 'what each version changed: ' . json_encode(array_column($whole['versions'], 'changed')));
    $expect($whole['versions'][5]['values'] == ['name' => 'Acme', 'note' => 'First'] && $whole['versions'][1]['values'] == ['name' => 'Acme Group', 'count' => 5, 'active' => false],
        'a person who reads the record is given the values');
    $expect(array_column($whole['versions'], 'reason') === ['Left us', 'Reason 5', 'Reason 4', 'Reason 3', 'Reason 2', 'Signed the contract'], 'and the reasons');

    // 2. The history's right alone: the names of the fields, no value and no reason; asking is not a refusal.
    [$records, $rights] = $reader(['storage.record.history.read']);
    $names = $historyOf($records, HISTORY_VALUES_PERSON, $schemaId, $recordId);
    $expect(array_column($names['versions'], 'values') === $empty && array_column($names['versions'], 'reason') === $none, 'without the reading of the record: no values, no reasons');
    $expect(array_column($names['versions'], 'changed') === $changed, 'the names of the changed fields are given');
    $bare = static fn (array $page): array => array_map(static fn (array $version): array => array_diff_key($version, ['values' => 1, 'reason' => 1]), $page['versions']);
    $expect($bare($names) === $bare($whole), 'everything else is the same');
    $json = (string) json_encode($names);
    $expect(!str_contains($json, 'Acme') && !str_contains($json, 'Signed'), 'no value and no reason anywhere in the answer');
    $expect($rights->refusals === 0, 'a history answered without its values records no refusal');

    // 3. A machine subject that reads the record: the reasons, never the values; without the reading — neither.
    [$records] = $reader($both);
    foreach ([HISTORY_VALUES_SERVICE, 'api_client:outside', 'ai_agent:helper', 'system:scheduler'] as $machine) {
        $seen = $historyOf($records, $machine, $schemaId, $recordId);
        $expect(array_column($seen['versions'], 'values') === $empty && array_column($seen['versions'], 'reason') === array_column($whole['versions'], 'reason')
            && array_column($seen['versions'], 'changed') === $changed, $machine . ' is given the reasons and the names, no values');
    }
    [$records] = $reader(['storage.record.history.read']);
    $seen = $historyOf($records, HISTORY_VALUES_SERVICE, $schemaId, $recordId);
    $expect(array_column($seen['versions'], 'values') === $empty && array_column($seen['versions'], 'reason') === $none, 'a machine that does not read the record is given neither');

    // 4. What cannot be told is a no: rights that cannot be read, and handlers that were given none to ask.
    [$records, $rights] = $reader($both);
    $rights->broken = true;
    $unread = $historyOf($records, HISTORY_VALUES_PERSON, $schemaId, $recordId);
    $unasked = $historyOf(new RecordOperationHandlers($writer, null, null, $connection), HISTORY_VALUES_PERSON, $schemaId, $recordId);
    foreach ([$unread, $unasked] as $page) {
        $expect(array_column($page['versions'], 'values') === $empty && array_column($page['versions'], 'reason') === $none, 'no values where the reading cannot be told');
    }
    [$records] = $reader(['storage.record.read']);
    try {
        $historyOf($records, HISTORY_VALUES_PERSON, $schemaId, $recordId);
        $expect(false, 'the history was read without its right');
    } catch (AccessMutationRejected) {
    }

    // 5. Pages: the oldest version of a page is told against the one below it, which the page does not show.
    [$records] = $reader($both);
    foreach ([1, 2, 4, 5] as $limit) {
        $paged = [];
        $before = null;
        do {
            $page = $historyOf($records, HISTORY_VALUES_PERSON, $schemaId, $recordId, ['limit' => $limit] + ($before === null ? [] : ['before' => $before]));
            $expect(count($page['versions']) <= $limit, 'a page holds no more than was asked');
            array_push($paged, ...$page['versions']);
            $before = $page['before'];
        } while ($before !== null);
        $expect($paged === $whole['versions'], 'pages of ' . $limit . ' are the whole history');
    }
    $expect($historyOf($records, HISTORY_VALUES_PERSON, $schemaId, $recordId, ['limit' => 100])['versions'] === $whole['versions'], 'the largest page is answered');

    // 6. The queries do not grow with the versions.
    $queries = static function (string $recordId, int $limit) use ($connection, $records, $historyOf, $schemaId): int {
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $page = $historyOf($records, HISTORY_VALUES_PERSON, $schemaId, $recordId, ['limit' => $limit]);
        $count = count($connection->getQueryLog());
        $connection->disableQueryLog();
        versionedStorageFixtureExpect(count($page['versions']) === $limit && $page['before'] !== null, 'a full page of ' . $limit);

        return $count;
    };
    $long = $writer->create('client:2', $schema, ['name' => 'Bolt 1'], 'user:1');
    for ($revision = 2; $revision <= 42; ++$revision) {
        $long = $writer->compareAndSwap('client:2', $long->ref(), $schema, ['name' => 'Bolt ' . $revision], 'user:1', null, 'Reason ' . $revision);
    }
    $few = $queries($long->ref()->recordId, 2);
    $many = $queries($long->ref()->recordId, 40);
    $expect($few === $many, 'two versions and forty take as many queries: ' . $few . ' and ' . $many);

    // 7. Over the administration API: `values` is a list of pairs for everyone, empty for who is given none.
    $contract = (new PackageApiContractLoader())->loadFile($root . '/api.yaml', 'larena/storage');
    $declared = null;
    foreach ($contract->operations as $candidate) {
        $declared = $candidate->operationKey === RecordApiHandlers::HISTORY ? $candidate : $declared;
    }
    $expect($declared !== null, 'api.yaml declares the history');
    $validator = new RequestSchemaValidator();
    $rest = static function (RecordOperationHandlers $records, \Larena\Storage\Contracts\VersionedStorage $storage, string $actor, string $schemaId, string $recordId, array $metadata = []) use ($declared, $validator, $expect): array {
        $handlers = new MutableOperationHandlerRegistry();
        RecordApiHandlers::register($handlers, static fn (): RecordOperationHandlers => $records, static fn (): \Larena\Storage\Contracts\VersionedStorage => $storage);
        $handler = $handlers->get(RecordApiHandlers::HISTORY);
        $expect(is_callable($handler), 'the history has a handler');
        $payload = $handler(['path' => ['record_id' => $recordId], 'query' => ['schema_id' => $schemaId]],
            new OperationDescriptor(name: RecordApiHandlers::HISTORY, executionMode: OperationExecutionMode::Sync, accessScope: 'storage.record.history.read'),
            new OperationContext($actor, bin2hex(random_bytes(16)), metadata: $metadata));
        $response = $validator->validateResponse($declared, $payload);
        $expect($response->isValid(), 'the history answers within its declared response: ' . json_encode($response->errors));

        return $response->payload['versions'];
    };
    $answer = $rest($records, $writer, HISTORY_VALUES_PERSON, $schemaId, $recordId);
    $expect($answer[5]['values'] === [['key' => 'name', 'value' => 'Acme'], ['key' => 'note', 'value' => 'First']] && $answer[5]['reason'] === 'Signed the contract'
        && array_column($answer, 'changed') === $changed, 'a person who reads the record: pairs, reasons and names');
    [$records] = $reader(['storage.record.history.read']);
    $answer = $rest($records, $writer, HISTORY_VALUES_PERSON, $schemaId, $recordId);
    $expect(str_contains((string) json_encode($answer[0]), '"values":[]') && array_column($answer, 'values') === $empty && array_column($answer, 'reason') === $none
        && array_column($answer, 'changed') === $changed, 'who does not read it: an empty list, and the names');

    // What the caller came in with narrows the answer too: a token that does not list the reading gives the names alone.
    [$records, $rights] = $reader($both);
    $entry = static fn (string $assurance, array $operations): \Larena\Auth\ValueObjects\EntryObject => \Larena\Auth\ValueObjects\EntryObject::create(
        \Larena\Auth\Enums\EntryObjectType::User, HISTORY_VALUES_PERSON, 'api', $assurance, constraints: array_map(static fn (string $key): string => 'operation:' . $key, $operations));
    $token = \Larena\Auth\Runtime\AuthTokenService::ASSURANCE;
    foreach ([
        'a token with both' => [$entry($token, $both), true],
        'a session' => [$entry('session', []), true],
        'a token with the history alone' => [$entry($token, ['storage.record.history.read']), false],
        'a token that lists nothing' => [$entry($token, []), false],
        'an entry nobody knows' => [new stdClass(), false],
    ] as $case => [$came, $given]) {
        $answer = $rest($records, $writer, HISTORY_VALUES_PERSON, $schemaId, $recordId, [\Larena\Rest\Contracts\OperationContextMetadata::AUTHENTICATED_ACTOR => $came]);
        $expect((array_column($answer, 'values') !== $empty) === $given && (array_column($answer, 'reason') !== $none) === $given
            && array_column($answer, 'changed') === $changed, $case . ($given ? ': the whole history' : ': the names alone'));
    }
    $expect($rights->refusals === 0, 'a narrowed history records no refusal');
    // It never widens: who does not read the record is given no more by a token that lists the reading.
    [$records] = $reader(['storage.record.history.read']);
    $answer = $rest($records, $writer, HISTORY_VALUES_PERSON, $schemaId, $recordId, [\Larena\Rest\Contracts\OperationContextMetadata::AUTHENTICATED_ACTOR => $entry($token, $both)]);
    $expect(array_column($answer, 'values') === $empty && array_column($answer, 'reason') === $none, 'a token gives nothing the person has not');

    // 8. Encrypted fields: never a value; named when the value changed, not when the same value has a new envelope.
    ['connection' => $sealedConnection, 'path' => $sealedPath] = storageViewQueueOpen();
    storageEncryptionInstall($sealedConnection);
    $scope = 'scope:tenant-alpha';
    $runtime = storageEncryptionRuntime($sealedConnection, new SqliteStorageViewDdl($sealedConnection),
        [HISTORY_VALUES_PERSON => [], HISTORY_VALUES_SERVICE => [], 'user:admin_identity:8' => ['storage.record.read']],
        storageEncryptionWrapper('base64:' . base64_encode(random_bytes(32))));
    $storage = $runtime['storage'];
    $secret = 'SECRET-' . bin2hex(random_bytes(4));
    $structure = $runtime['workbench']->createStructure($scope, ['structure_id' => 'workbench.people', 'label' => 'People', 'fields' => [
        storageEncryptionField('title', 10, 'string', ['max_length' => 200], true),
        storageEncryptionField('passport', 20, 'string', ['max_length' => 40], false, ['encrypted' => true]),
        storageEncryptionField('salary', 30, 'integer', ['min' => 0], false, ['encrypted' => true]),
    ]], HISTORY_VALUES_PERSON);
    $people = $structure->schema->schemaId;
    $ada = $runtime['workbench']->createRecord($scope, 'workbench.people', ['title' => 'Ada', 'passport' => $secret], HISTORY_VALUES_PERSON)->recordId;
    $ownerRef = (string) $sealedConnection->table('larena_storage_records')->where('record_id', $ada)->value('owner_ref');
    $stored = static fn (int $revision): array => json_decode((string) $sealedConnection->table('larena_storage_record_versions')
        ->where('record_id', $ada)->where('revision', $revision)->value('values_json'), true, 512, JSON_THROW_ON_ERROR);
    $change = static fn (int $revision, array $values) => $storage->compareAndSwap($ownerRef, new StorageRecordVersionRef($people, $ada, $revision), $structure->schema,
        array_filter($values + $stored($revision), static fn (mixed $value): bool => $value !== null), HISTORY_VALUES_PERSON);
    $change(1, ['title' => 'Ada Lovelace']);
    // Another key: the same value is sealed again, its envelope is another.
    $runtime['keys']->rotate($people);
    $change(2, ['title' => 'Ada Byron']);
    $change(3, ['passport' => $secret . '-2']);
    $change(4, ['passport' => null, 'salary' => 420017935]);
    $expect(StorageFieldEnvelope::isEnvelope($stored(1)['passport']) && $stored(1)['passport'] === $stored(2)['passport'] && $stored(2)['passport'] !== $stored(3)['passport'],
        'the third version holds the same value in another envelope');

    $sealed = new RecordOperationHandlers($storage, null, null, $sealedConnection, authorizer: $runtime['access'],
        sealer: static fn (): StorageFieldSealer => new StorageFieldSealer($runtime['keys']));
    $page = $historyOf($sealed, HISTORY_VALUES_PERSON, $people, $ada);
    $fields = array_column($page['versions'], 'changed', 'revision');
    $expect($fields[2] === ['title'] && $fields[3] === ['title'], 'an encrypted field whose value is the same is not named: ' . json_encode($fields));
    $expect($fields[4] === ['passport'] && $fields[5] === ['passport', 'salary'], 'a new value, a cleared one and a first one are named: ' . json_encode($fields));
    $expect(in_array('passport', $fields[1], true) && in_array('title', $fields[1], true) && !in_array('salary', $fields[1], true), 'the oldest version names every field with a value');
    $sign = static fn (bool $present): array => ['encrypted' => true, 'present' => $present];
    $values = array_column($page['versions'], 'values', 'revision');
    $expect($values[1]['title'] === 'Ada' && $values[1]['passport'] === $sign(true) && $values[1]['salary'] === $sign(false)
        && $values[5]['passport'] === $sign(false) && $values[5]['salary'] === $sign(true), 'an encrypted field is the sign of whether it has a value');
    $clean = static function (array $page) use ($expect, $secret): void {
        $json = (string) json_encode($page);
        $expect(!str_contains($json, StorageFieldEnvelope::MARKER) && !str_contains($json, $secret) && !str_contains($json, '420017935'), 'no envelope and no plaintext leaves');
    };
    $clean($page);
    foreach ([HISTORY_VALUES_SERVICE, 'user:admin_identity:8'] as $actor) {
        $held = $historyOf($sealed, $actor, $people, $ada);
        $expect(array_column($held['versions'], 'values') === array_fill(0, 5, []) && array_column($held['versions'], 'changed', 'revision') === $fields, $actor . ': the names alone');
        $clean($held);
        $expect(array_column($rest($sealed, $storage, $actor, $people, $ada), 'values') === array_fill(0, 5, []), $actor . ': an empty list over REST, without the signs');
    }
    $answer = array_column($rest($sealed, $storage, HISTORY_VALUES_PERSON, $people, $ada), 'values', 'revision');
    $pairs = array_column($answer[1], 'value', 'key');
    $expect($pairs['passport'] === $sign(true) && $pairs['salary'] === $sign(false) && $pairs['title'] === 'Ada', 'over REST the signs are as they were');
    // Without the means to open an envelope the history is still answered, a new envelope told as a change.
    $closed = new RecordOperationHandlers($storage, null, null, $sealedConnection, authorizer: $runtime['access'],
        sealer: static fn (): StorageFieldSealer => throw new StorageRejected('storage_field_encryption_unavailable'));
    $fields = array_column($historyOf($closed, HISTORY_VALUES_PERSON, $people, $ada)['versions'], 'changed', 'revision');
    $expect($fields[2] === ['title'] && $fields[3] === ['passport', 'title'], 'envelopes that do not open are told apart as they are');

    echo "RecordHistoryValuesTest passed.\n";
} finally {
    @unlink($path);
    if ($sealedPath !== null) {
        @unlink($sealedPath);
    }
}
