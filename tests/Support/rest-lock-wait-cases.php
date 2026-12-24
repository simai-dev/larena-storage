<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Audit\Runtime\InMemoryAuditSink;
use Larena\Core\Runtime\SyncOperationRuntime;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Rest\Persistence\PersistentIdempotencyStore;
use Larena\Rest\Persistence\PersistentRateLimiter;
use Larena\Rest\Registry\CompiledApiOperationRegistry;
use Larena\Rest\Registry\MutableOperationHandlerRegistry;
use Larena\Rest\Registry\PackageApiContractLoader;
use Larena\Rest\Runtime\AccessOperationGate;
use Larena\Rest\Runtime\AdminApiGateway;
use Larena\Rest\Runtime\AuthenticatedOperationRateLimiter;
use Larena\Rest\Runtime\DatabaseOperationTransactionBoundary;
use Larena\Rest\Runtime\HandlerOutcomeStore;
use Larena\Rest\Runtime\IdempotencyRequestHasher;
use Larena\Rest\Runtime\LockWait;
use Larena\Rest\Runtime\PendingIdempotencyFinalizationStore;
use Larena\Rest\Runtime\RegisteredOperationDispatcher;
use Larena\Rest\Runtime\RequestSchemaValidator;
use Larena\Rest\Runtime\RequestValidationStore;
use Larena\Rest\Runtime\SanitizedAuditRecorder;
use Larena\Rest\Runtime\SchemaCapabilityGate;
use Larena\Storage\Compatibility\Rest\RecordApiHandlers;
use Larena\Storage\PackageSchemas\PackageSchemaAuthorizer;
use Larena\Storage\PackageSchemas\PackageSchemaRegistration;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\Runtime\VersionedStorage;

require_once __DIR__ . '/versioned-storage-fixture.php';

/*
 * Another transaction, of a connection of its own, holds what a request over REST needs: a record, a row of a package
 * that is not Storage, the counter of requests. The request goes through REST's own gateway, as the application's does.
 * It is answered 503 after LockWait::SECONDS (MySQL, $rowLocks; SQLite locks the whole file and waits as it was opened
 * to), nothing of it stays, the connection waits as long as before, and the same Idempotency-Key does the work once.
 *
 * @param Closure(): Connection $connect a new connection to the test's database, which is empty
 * @return string what the run measured, for its reader
 */
function restLockWaitCases(Closure $connect, bool $rowLocks): string
{
    $expect = versionedStorageFixtureExpect(...);
    $other = $connect();
    $connection = $connect();
    Schema::swap($connection->getSchemaBuilder());
    DB::swap($connection);
    versionedStorageFixtureMigrate();
    (require __DIR__ . '/../../database/migrations/platform/2026_09_26_000001_create_larena_storage_structure_role_tables.php')->up();
    foreach (glob(dirname((string) (new ReflectionClass(PersistentIdempotencyStore::class))->getFileName(), 3) . '/database/migrations/*.php') ?: [] as $migration) {
        (require $migration)->up();
    }
    $connection->statement('CREATE TABLE things (id INTEGER PRIMARY KEY, name VARCHAR(80) NOT NULL)');
    $connection->table('things')->insert(['id' => 1, 'name' => 'As it was']);

    $sink = new InMemoryAuditSink();
    $events = new AuditEventPipeline(new DefaultAuditRedactor(), [$sink]);
    $storage = versionedStorageFixtureStorage($connection);
    (new PackageSchemaRegistration(new VersionedStorage($connection, PropertyTypeRegistry::builtIns(), new PackageSchemaAuthorizer(), $events), PropertyTypeRegistry::builtIns()))
        ->register('larena/server-registration', ['schema_id' => 'server_registration.client', 'owner_package' => 'larena/server-registration', 'fields' => [
            ['key' => 'name', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'admin', 'constraints' => ['max_length' => 200]]]]);
    $handlers = new MutableOperationHandlerRegistry();
    RecordApiHandlers::register($handlers, static fn (): RecordOperationHandlers => new RecordOperationHandlers($storage, null, null, $connection),
        static fn (): \Larena\Storage\Contracts\VersionedStorage => $storage);
    $setting = static fn (Connection $of): int => $rowLocks ? (int) $of->scalar('select @@session.innodb_lock_wait_timeout', [], false) : 0;
    /** @var ArrayObject<int, int> $inside how long the connection waited while the handler ran */
    $inside = new ArrayObject();
    /** @var ArrayObject<int, Closure(): mixed> $during what happens once in the middle of the handler's work */
    $during = new ArrayObject();
    /** @var ArrayObject<int, array{string, array<string, int|string|null>}> $lines what went to the log */
    $lines = new ArrayObject();
    $handlers->register('things.change', static function (array $input) use ($connection, $setting, $inside, $during): array {
        $inside[] = $setting($connection);
        $connection->table('things')->where('id', 1)->update(['name' => $input['body']['name']]);
        $steps = $during->getArrayCopy();
        $during->exchangeArray([]);
        foreach ($steps as $step) {
            $step();
        }
        $connection->table('things')->where('id', 1)->update(['name' => $input['body']['name']]);

        return ['done' => true];
    });

    $path = versionedStorageFixtureTempPath('larena-rest-lock-wait-');
    file_put_contents($path, <<<'YAML'
        schema: larena.api.contract.v1
        package: larena/things
        version: 1.0.0
        operations:
          - key: things.change
            method: POST
            path: /api/v1/admin/things
            handler: {operation_ref: things.change}
            auth: {channels: [admin_session]}
            csrf: {required: true}
            access: {operations: [things.change]}
            request:
              path: &empty {type: object, additionalProperties: false, properties: {}, required: []}
              query: *empty
              body: {type: object, additionalProperties: false, properties: {name: {type: string}}, required: [name]}
            response:
              status: 200
              schema: {type: object, additionalProperties: false, properties: {done: {type: boolean}}, required: [done]}
            execution: {mode: sync, timeout_seconds: 30, transactional: true}
            idempotency: {required: true, header: Idempotency-Key, ttl_seconds: 86400}
            rate_limit: {max_attempts: 1000, decay_seconds: 60}
            audit: {event: things.change, summary_fields: []}
            lifecycle: {state: stable, version: v1}
            docs: {summary: Change a thing, description: Changes a thing., tags: [Things]}
        YAML);
    $loader = new PackageApiContractLoader();
    $registry = new CompiledApiOperationRegistry([$loader->loadFile(dirname(__DIR__, 2) . '/api.yaml', 'larena/storage'), $loader->loadFile($path, 'larena/things')]);
    unlink($path);
    $authorizer = new class implements ActorOperationAuthorizer {
        public function assertAllowed(string $actorRef, string $operation): void
        {
        }
    };
    [$validator, $validations, $outcomes, $pending] = [new RequestSchemaValidator(), new RequestValidationStore(), new HandlerOutcomeStore(), new PendingIdempotencyFinalizationStore()];
    $idempotency = new PersistentIdempotencyStore($connection);
    $audit = new SanitizedAuditRecorder($events, $validations);
    $gateway = new AdminApiGateway($registry, new SyncOperationRuntime(new AccessOperationGate($authorizer), new SchemaCapabilityGate($validator, $validations), $audit,
        new RegisteredOperationDispatcher($handlers, $validations, $idempotency, $outcomes, $validator, $pending, new \Larena\Core\Runtime\OperationFailureLog(static function (string $message, array $context) use ($lines): void {
            $lines[] = [$message, $context];
        }, 'rest_operation_failed')), new DatabaseOperationTransactionBoundary($connection)), new AuthenticatedOperationRateLimiter(new PersistentRateLimiter($connection)),
        $validations, $outcomes, $pending, $idempotency, $audit, new IdempotencyRequestHasher('test', str_repeat('lock-wait-secret-', 2)), new LockWait($connection));
    $secret = 'ivan@example.test';
    /** @return array{0: int, 1: string|null, 2: bool, 3: float, 4: array<string, mixed>} the status, the refusal, whether it is a replay, the seconds and the data */
    $ask = static function (string $key, array $input, ?string $idempotencyKey) use ($gateway, $registry, $connection, $expect, $secret): array {
        $operation = $registry->find($key) ?? throw new RuntimeException($key . ' is not declared');
        $from = microtime(true);
        $answer = $gateway->executeResolved($operation, 'service:registration', $input + ['path' => [], 'query' => [], 'body' => []], $idempotencyKey, 'request-lock-wait');
        $expect($connection->transactionLevel() === 0, $key . ' leaves a transaction open');
        $expect(!str_contains((string) json_encode([$answer->errors, $answer->meta]), $secret), $key . ': a value in the refusal');

        return [$answer->httpStatus, $answer->errors[0]->code ?? null, ($answer->meta['idempotent_replay'] ?? false) === true, microtime(true) - $from, $answer->data];
    };
    $values = static fn (string $name): array => [['key' => 'name', 'value' => $name]];
    $created = $ask(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:1', 'values' => $values('As it was')]], 'lock-wait-create-0001');
    $recordId = (string) ($created[4]['record']['record_id'] ?? '');
    $expect($created[0] === 201 && $recordId !== '', 'a record is created: ' . json_encode($created));

    // The connection waits 40 seconds of its own: neither the limit nor what the database gives a new one.
    $usual = $setting($connection);
    $own = $rowLocks ? 40 : 0;
    if ($rowLocks) {
        $expect($usual > LockWait::SECONDS, 'the database itself waits longer');
        $connection->statement('set session innodb_lock_wait_timeout = 40');
    }
    $state = static fn (): string => (string) json_encode([$connection->table('larena_storage_records')->get(), $connection->table('larena_storage_record_versions')->get(),
        $connection->table('things')->get(), $connection->table('larena_rest_idempotency_records')->get()]);
    $patch = ['path' => ['record_id' => $recordId], 'body' => ['schema_id' => 'server_registration.client', 'expected_revision' => 1, 'values' => $values($secret)]];
    $change = ['body' => ['name' => $secret]];
    $said = [];
    foreach ([
        'the record' => [RecordApiHandlers::PATCH, $patch, 'larena_storage_records', 'record_id', $recordId, 'storage_record_busy'],
        'a row of another package' => ['things.change', $change, 'things', 'id', 1, 'database_busy'],
        'the counter of requests' => ['things.change', $change, 'larena_rest_rate_limits', null, null, 'database_busy'],
    ] as $what => [$operation, $input, $table, $column, $value, $code]) {
        $key = 'lock-wait-' . substr(hash('sha256', $what), 0, 16);
        $before = $state();
        if ($rowLocks) {
            $other->beginTransaction();
            $column === null ? $other->table($table)->lockForUpdate()->get() : $other->table($table)->where($column, $value)->lockForUpdate()->get();
        } else {
            $other->unprepared('BEGIN IMMEDIATE');
        }
        $busy = $ask($operation, $input, $key);
        $rowLocks ? $other->rollBack() : $other->unprepared('ROLLBACK');
        $expect([$busy[0], $busy[1]] === [503, $rowLocks ? $code : 'database_busy'], $what . ' is held: ' . json_encode($busy));
        $expect(!$rowLocks || ($busy[3] >= LockWait::SECONDS - 0.2 && $busy[3] < LockWait::SECONDS + 3), $what . ' was waited for: ' . $busy[3]);
        $expect($setting($connection) === $own, $what . ': the connection waits as before, not ' . $setting($connection));
        $expect($state() === $before, $what . ': something of the refused request stays');
        $done = $ask($operation, $input, $key);
        $expect([$done[0], $done[2]] === [200, false], $what . ' is free, the same key: ' . json_encode($done));
        $after = $state();
        $again = $ask($operation, $input, $key);
        $expect([$again[0], $again[2], $again[4]] === [200, true, $done[4]] && $state() === $after, $what . ': the work is done once: ' . json_encode($again));
        $expect($setting($connection) === $own, $what . ' done: the connection waits as before');
        $said[] = $what . ': ' . $busy[1] . ' after ' . round($busy[3], 1) . ' s';
    }
    $expect(count($inside) > 0 && array_diff($inside->getArrayCopy(), [$rowLocks ? LockWait::SECONDS : 0]) === [], 'the wait is limited inside: ' . json_encode($inside->getArrayCopy()));
    $stale = $ask(RecordApiHandlers::PATCH, $patch, 'lock-wait-stale-0001');
    $expect([$stale[0], $stale[1]] === [409, 'storage_record_revision_conflict'] && $setting($connection) === $own, 'a refusal: the connection waits as before: ' . json_encode($stale));
    $read = static function () use ($ask, $expect, $recordId): void {
        $found = $ask(RecordApiHandlers::READ, ['query' => ['schema_id' => 'server_registration.client', 'record_id' => $recordId]], null);
        $expect($found[0] === 200, 'the record is read: ' . json_encode($found));
    };
    $read();
    $expect(count($lines) === 0, 'a busy database is no error of the log: ' . json_encode($lines->getArrayCopy()));

    if ($rowLocks) {
        // The session is ended in the middle of the operation: the next one waits as the database gives it, and is limited like any other.
        $before = $state();
        $during->append(static fn (): bool => $other->unprepared('KILL ' . (int) $connection->scalar('select connection_id()', [], false)));
        $lost = $ask('things.change', ['body' => ['name' => 'Lost']], 'lock-wait-lost-0001');
        $expect($lost[0] === 500 && $setting($connection) === $usual && $state() === $before, 'the connection is lost: ' . json_encode([$lost, $setting($connection), $usual]));
        $inside->exchangeArray([]);
        $back = $ask('things.change', ['body' => ['name' => 'Back']], 'lock-wait-lost-0001-again');
        $expect($back[0] === 200 && $inside->getArrayCopy() === [LockWait::SECONDS] && $setting($connection) === $usual, 'connected again: ' . json_encode([$back, $inside->getArrayCopy()]));
        $said[] = 'connection lost: ' . $lost[1];

        // A connection that waits less already is left as it is.
        $connection->statement('set session innodb_lock_wait_timeout = 1');
        $other->beginTransaction();
        $other->table('things')->lockForUpdate()->get();
        $short = $ask('things.change', $change, 'lock-wait-short-0001');
        $other->rollBack();
        $expect([$short[0], $short[1]] === [503, 'database_busy'] && $short[3] < LockWait::SECONDS - 1 && $setting($connection) === 1, 'a shorter wait stays: ' . json_encode($short));

        // What the two statements cost, beside a whole read.
        $limit = new LockWait($connection);
        [$from, $times] = [hrtime(true), 500];
        for ($time = 0; $time < $times; $time++) {
            $limit->limited(static fn (): null => null);
        }
        $said[] = 'the limit costs ' . round((hrtime(true) - $from) / $times / 1e6, 3) . ' ms';
        $from = hrtime(true);
        for ($time = 0; $time < 50; $time++) {
            $read();
        }
        $said[] = 'a record read with it ' . round((hrtime(true) - $from) / 50 / 1e6, 1) . ' ms';
    }
    $expect(!str_contains(serialize([$lines->getArrayCopy(), $sink->events()]), $secret), 'a value in the log or in Audit');

    return implode("\n", $said);
}
