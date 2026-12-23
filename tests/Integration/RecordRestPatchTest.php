<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Larena\Access\ValueObjects\AdminArea;
use Larena\Access\ValueObjects\AdminAreaRoot;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Core\Registry\CoreOperationProvider;
use Larena\Core\Registry\DeclaredOperationRegistry;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Rest\Contracts\ApiOperationDescriptor;
use Larena\Rest\Exceptions\ApiOperationException;
use Larena\Rest\Persistence\PersistentIdempotencyStore;
use Larena\Rest\Registry\CoreOperationParityChecker;
use Larena\Rest\Registry\MutableOperationHandlerRegistry;
use Larena\Rest\Registry\PackageApiContractLoader;
use Larena\Rest\Runtime\IdempotencyRequestHasher;
use Larena\Rest\Runtime\RequestSchemaValidator;
use Larena\Storage\Compatibility\Rest\RecordApiHandlers;
use Larena\Storage\PackageSchemas\PackageSchemaAuthorizer;
use Larena\Storage\PackageSchemas\PackageSchemaRegistration;
use Larena\Storage\Registry\StorageOperationProvider;
use Larena\Storage\Runtime\DatabaseLocalizedValues;
use Larena\Storage\Runtime\DatabaseReadContracts;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\SitePage\SitePageTree;
use Larena\Storage\SitePage\SpaceRecordArea;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';
require_once __DIR__ . '/../Support/held-record.php';

/*
 * A partial update over the record API (PATCH /api/v1/admin/storage/records/{record_id}, T-039): only the fields sent
 * change, each replaced as a whole (a list by the list sent); every other field keeps the value of the revision read.
 * It is the registry update under another endpoint: the same right (storage.record.update), the same Audit event
 * (storage.record.updated), the same compare-and-swap on expected_revision and reason, the same Idempotency-Key and the
 * same narrowing of a person limited to spaces. The request passes the declared schema of api.yaml, the registered
 * handler runs as REST's dispatcher runs it, and its answer is checked against the declared response; the replay of a
 * key runs through REST's own idempotency store. Encrypted fields: RecordRestEncryptedFieldTest.
 */

$path = versionedStorageFixtureTempPath('larena-storage-record-patch-');
$expect = versionedStorageFixtureExpect(...);
$root = dirname(__DIR__, 2);

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    (require $root . '/database/migrations/platform/2026_09_26_000001_create_larena_storage_structure_role_tables.php')->up();
    $audit = new VersionedStorageFixtureAuditSink();
    $authorizer = new VersionedStorageFixtureAuthorizer();
    $storage = versionedStorageFixtureStorage($connection, $authorizer, $audit);
    $schemas = new PackageSchemaRegistration(
        new \Larena\Storage\Runtime\VersionedStorage(
            $connection,
            PropertyTypeRegistry::builtIns(),
            new PackageSchemaAuthorizer(),
            new \Larena\Audit\Runtime\AuditEventPipeline(new \Larena\Audit\Runtime\DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]),
        ),
        PropertyTypeRegistry::builtIns(),
    );
    $field = static fn (string $key, string $type, bool $required = false, array $constraints = []): array
        => ['key' => $key, 'type' => $type, 'type_version' => 1, 'required' => $required, 'visibility' => 'admin', 'constraints' => $constraints];
    $options = ['options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B'], ['value' => 'c', 'label' => 'C']]];
    $fields = [
        $field('name', 'string', true, ['min_length' => 1, 'max_length' => 200]),
        $field('email', 'email'),
        $field('note', 'text'),
        $field('count', 'integer'),
        $field('tags', 'choices', false, $options),
    ];
    $schemas->register('larena/server-registration', ['schema_id' => 'server_registration.client', 'owner_package' => 'larena/server-registration', 'fields' => $fields]);
    $schemas->register('larena/server-registration', ['schema_id' => 'server_registration.contact', 'owner_package' => 'larena/server-registration', 'reason_required' => true, 'fields' => $fields]);

    // 1. api.yaml declares PATCH beside PUT: the same path, the same registry update, right and Audit event; a
    //    mutation with a required Idempotency-Key, open to a token.
    $contract = (new PackageApiContractLoader())->loadFile($root . '/api.yaml', 'larena/storage');
    /** @var array<string, ApiOperationDescriptor> $operations */
    $operations = [];
    foreach ($contract->operations as $operation) {
        $operations[$operation->operationKey] = $operation;
    }
    $patchOp = $operations[RecordApiHandlers::PATCH] ?? null;
    $putOp = $operations[RecordApiHandlers::UPDATE];
    $expect($patchOp instanceof ApiOperationDescriptor && $patchOp->method->value === 'PATCH' && $patchOp->path === $putOp->path && $patchOp->responseStatus === 200,
        'PATCH is declared on the path of PUT');
    $expect($patchOp->handlerReference === RecordApiHandlers::UPDATE && $patchOp->accessOperations === ['storage.record.update']
        && $patchOp->auditEvent === $putOp->auditEvent && $patchOp->idempotencyRequired && $patchOp->idempotencyTtlSeconds === $putOp->idempotencyTtlSeconds
        && $patchOp->isMutation() && !$patchOp->usesAuthenticationBoundary()
        && $patchOp->authChannels === [ApiOperationDescriptor::AUTH_CHANNEL_ADMIN_SESSION]
        && $patchOp->accessMode === ApiOperationDescriptor::ACCESS_MODE_ACCESS_OPERATIONS, 'PATCH runs the registry update with its right, Audit event and idempotency');
    $registry = DeclaredOperationRegistry::fromProviders([new CoreOperationProvider(), new StorageOperationProvider()]);
    $expect(!$registry->has(RecordApiHandlers::PATCH), 'no new registry operation: PATCH is a REST endpoint of the update');
    $parity = (new CoreOperationParityChecker($registry))->check([$contract], ['larena/storage' => $root]);
    $expect($parity['status'] === 'passed', 'api.yaml agrees with operations.yaml and access.yaml: ' . json_encode($parity['findings']));

    // A person limited to spaces (their roles come from a space only) and the site's administrator.
    $limited = 'user:admin_identity:10';
    $area = new SpaceRecordArea(
        static fn (string $actor, ?string $operation = null): AdminArea => $actor === $limited
            ? AdminArea::nodes($actor, [new AdminAreaRoot('space:docs', 'plane-docs', 'node-docs', 'node-docs', 'space_author', 'storage.record:*', 'space_author')])
            : AdminArea::whole($actor),
        new SitePageTree($connection, new DatabaseReadContracts($connection, new DatabaseLocalizedValues($connection))),
        new DatabaseScopeRegistry($connection),
    );
    $handlers = new MutableOperationHandlerRegistry();
    RecordApiHandlers::register(
        $handlers,
        static fn (): RecordOperationHandlers => new RecordOperationHandlers($storage, null, $area, $connection),
        static fn (): \Larena\Storage\Contracts\VersionedStorage => $storage,
    );
    $validator = new RequestSchemaValidator();

    // REST's idempotency store, as the dispatcher runs a transactional write through it.
    $connection->getSchemaBuilder()->create('larena_rest_idempotency_records', static function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->char('actor_hash', 64);
        $table->string('operation_key', 160);
        $table->char('key_hash', 64);
        $table->char('request_hash', 64);
        $table->string('request_hash_version', 64);
        $table->string('status', 16);
        $table->longText('response_payload')->nullable();
        $table->dateTime('reserved_at');
        $table->dateTime('completed_at')->nullable();
        $table->dateTime('expires_at');
        $table->timestamps();
        $table->unique(['actor_hash', 'operation_key', 'key_hash']);
    });
    $idempotency = new PersistentIdempotencyStore($connection);
    $hasher = new IdempotencyRequestHasher('test-v1', str_repeat('record-patch-secret-', 2));

    /**
     * @param array{path?: array<string, mixed>, query?: array<string, mixed>, body?: array<string, mixed>} $input
     * @return array<string, mixed> the answer's data (with `replayed` under a key), or ['error' => code, 'status' => HTTP status]
     */
    $call = static function (string $key, array $input, string $actor = 'service:registration', ?string $idempotencyKey = null)
        use ($operations, $handlers, $validator, $expect, $connection, $idempotency, $hasher): array {
        $operation = $operations[$key];
        $request = $validator->validate($operation, $input, $operation->idempotencyRequired ? ($idempotencyKey ?? 'record-patch-test-' . bin2hex(random_bytes(6))) : null);
        if (!$request->isValid()) {
            return ['error' => 'request_validation_failed', 'status' => 422, 'paths' => array_column($request->errors, 'path')];
        }
        $handler = $handlers->get($operation->handlerReference);
        $descriptor = new OperationDescriptor(name: $operation->operationKey, executionMode: OperationExecutionMode::Sync, accessScope: $operation->accessOperations[0]);
        $context = new OperationContext($actor, bin2hex(random_bytes(16)), metadata: ['rest.input' => $request->input]);
        try {
            if ($idempotencyKey === null) {
                $payload = $handler($request->input, $descriptor, $context);
            } else {
                $result = $connection->transaction(static fn () => $idempotency->execute($actor, $operation->operationKey, $idempotencyKey,
                    $hasher->fingerprint((string) json_encode($request->input)), $operation->idempotencyTtlSeconds,
                    static fn (): array => $handler($request->input, $descriptor, $context), true));
                $payload = ($result->payload ?? []) + ['replayed' => $result->replayed];
            }
        } catch (ApiOperationException $refusal) {
            // What a log of the refusal would hold.
            $expect(!str_contains((string) $refusal, 'Sent while held'), 'the refusal repeats a value');

            return ['error' => $refusal->errorCode, 'status' => $refusal->httpStatus, 'details' => $refusal->answeredDetails()];
        }
        $replayed = $payload['replayed'] ?? null;
        unset($payload['replayed']);
        $response = $validator->validateResponse($operation, $payload);
        $expect($response->isValid(), $key . ' answers within its declared response: ' . json_encode($response->errors));

        return $response->payload + ($replayed === null ? [] : ['replayed' => $replayed]);
    };
    $pairs = static fn (array $values): array => array_map(static fn (string $key, mixed $value): array => ['key' => $key, 'value' => $value], array_keys($values), array_values($values));
    $violations = static fn (array $answer): array => array_column($answer['details']['violations'] ?? [], 'code', 'path');
    $refused = static function (array $answer, int $status, string $code, string $message, ?array $named = null) use ($expect, $violations): void {
        $expect(($answer['status'] ?? null) === $status && ($answer['error'] ?? null) === $code && ($named === null || $violations($answer) === $named), $message . ': ' . json_encode($answer));
    };
    $versions = static fn (): int => $connection->table('larena_storage_record_versions')->count();
    /** @return array<string, mixed> the stored values of the record's current version, by key */
    $stored = static function (string $recordId) use ($connection): array {
        $values = json_decode((string) $connection->table('larena_storage_record_versions')->where('record_id', $recordId)->orderByDesc('revision')->value('values_json'), true, 512, JSON_THROW_ON_ERROR);
        ksort($values);

        return $values;
    };
    $revision = static fn (string $recordId): int => (int) $connection->table('larena_storage_records')->where('record_id', $recordId)->value('current_revision');
    $patch = static fn (string $recordId, array $values, array $more = [], string $actor = 'service:registration', string $schema = 'server_registration.client', ?int $expected = null): array
        => $call(RecordApiHandlers::PATCH, ['path' => ['record_id' => $recordId], 'body' => [
            'schema_id' => $schema, 'expected_revision' => $expected ?? $revision($recordId), 'values' => $pairs($values),
        ] + $more], $actor);

    $full = ['count' => 3, 'email' => 'office@acme.test', 'name' => 'Acme', 'note' => "Line one\nLine two", 'tags' => ['a', 'b']];
    $created = $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:cli_1', 'values' => $pairs($full)]]);
    $recordId = (string) ($created['record']['record_id'] ?? '');
    $expect($recordId !== '' && $stored($recordId) === $full, 'a record with every field is created: ' . json_encode($created));

    // 2. Only the fields sent change; every other field keeps its value, as stored.
    $changed = $patch($recordId, ['email' => 'billing@acme.test'], ['reason' => 'New address']);
    $expect(($changed['record']['revision'] ?? null) === 2 && array_keys($changed['record']) === ['schema_id', 'record_id', 'revision', 'owner_ref', 'updated_at']
        && $changed['record']['owner_ref'] === 'client:cli_1', 'PATCH answers the next revision as PUT does: ' . json_encode($changed));
    $expect($stored($recordId) === array_replace($full, ['email' => 'billing@acme.test']), 'only the field sent changed: ' . json_encode($stored($recordId)));
    $read = $call(RecordApiHandlers::READ, ['query' => ['schema_id' => 'server_registration.client', 'record_id' => $recordId]]);
    $expect(array_column($read['record']['values'] ?? [], 'value', 'key') === array_replace($full, ['email' => 'billing@acme.test']), 'the record reads with every other field');
    $events = $audit->ofType('storage.record.updated');
    $expect(count($events) === 1 && $events[0]->actor === 'service:registration' && ($events[0]->payload['reason'] ?? null) === 'New address'
        && ($events[0]->payload['record_id'] ?? null) === $recordId, 'the Audit event of an update names the caller and carries the reason');
    $expect(in_array('storage.record.update', $authorizer->asked, true), 'Storage asked the right to update');
    $several = $patch($recordId, ['name' => 'Acme Ltd', 'count' => 0]);
    $expect(isset($several['record']['revision']) && $stored($recordId) === ['count' => 0, 'email' => 'billing@acme.test', 'name' => 'Acme Ltd', 'note' => $full['note'], 'tags' => ['a', 'b']],
        'several fields change at once, 0 is a value: ' . json_encode($stored($recordId)));

    // 3. A list is replaced by the list sent, as a whole: nothing is merged inside it.
    $patch($recordId, ['tags' => ['c']]);
    $expect($stored($recordId)['tags'] === ['c'], 'the list sent replaces the stored list: ' . json_encode($stored($recordId)));
    $patch($recordId, ['tags' => ['a', 'c']]);
    $expect($stored($recordId)['tags'] === ['a', 'c'], 'a list sent again is stored as sent');

    // 4. A field sent with no value is cleared, in each form; the others stay.
    $expectedRest = static fn (array $without): array => array_diff_key($stored($recordId), $without);
    foreach (['null' => null, 'an empty string' => '', 'an empty list' => []] as $form => $empty) {
        $patch($recordId, ['note' => 'Some note']);
        $keep = $expectedRest(['note' => 1]);
        $cleared = $patch($recordId, ['note' => $empty]);
        $expect(isset($cleared['record']['revision']) && !array_key_exists('note', $stored($recordId)) && $stored($recordId) === $keep, 'note sent as ' . $form . ' is cleared, the others stay');
    }
    $patch($recordId, ['tags' => null, 'email' => null]);
    $expect($stored($recordId) === ['count' => 0, 'name' => 'Acme Ltd'], 'several fields are cleared at once: ' . json_encode($stored($recordId)));

    // 5. Refused, and nothing is written: a required field cleared, fields the schema has not (all named at once), an
    //    empty list of values, a stale revision, a field named twice, a reason the schema needs.
    $before = $versions();
    $kept = $stored($recordId);
    foreach (['null' => null, 'an empty string' => '', 'an empty list' => []] as $form => $empty) {
        $refused($patch($recordId, ['name' => $empty]), 422, 'storage_record_required_field_missing', 'the required field sent as ' . $form, ['body.values.name' => 'required_field_missing']);
    }
    $refused($patch($recordId, ['phone' => '1', 'fax' => '2', 'email' => 'not an address', 'note' => 'fine']), 422, 'storage_record_unknown_field', 'fields the schema has not',
        ['body.values.phone' => 'unknown_field', 'body.values.fax' => 'unknown_field', 'body.values.email' => 'property_email_invalid']);
    $refused($patch($recordId, []), 422, 'request_invalid', 'a PATCH that names no field', ['body.values' => 'values_empty']);
    $refused($patch($recordId, ['name' => 'Late'], [], 'service:registration', 'server_registration.client', 1), 409, 'storage_record_revision_conflict', 'a stale revision');
    $refused($patch($recordId, ['name' => 'Ahead'], [], 'service:registration', 'server_registration.client', 99), 409, 'storage_record_revision_conflict', 'a revision the record has not');
    $refused($call(RecordApiHandlers::PATCH, ['path' => ['record_id' => $recordId], 'body' => ['schema_id' => 'server_registration.client', 'expected_revision' => $revision($recordId),
        'values' => [['key' => 'name', 'value' => 'X'], ['key' => 'name', 'value' => 'Y']]]]), 422, 'storage_record_values_invalid', 'a field named twice', ['body.values.name' => 'field_duplicate']);
    $refused($patch('record-' . str_repeat('0', 32), ['name' => 'X'], [], 'service:registration', 'server_registration.client', 1), 404, 'storage_record_unknown', 'a record that is not there');
    $refused($patch($recordId, ['name' => 'X'], [], 'service:registration', 'server_registration.contact'), 404, 'storage_record_unknown', 'a record of another schema');
    $refused($patch($recordId, ['name' => 'X'], [], 'service:registration', 'server_registration.none'), 404, 'storage_schema_unknown', 'an unknown schema');
    $bad = $call(RecordApiHandlers::PATCH, ['path' => ['record_id' => $recordId], 'body' => ['schema_id' => 'server_registration.client', 'expected_revision' => 1, 'values' => ['name' => 'X']]]);
    $refused($bad, 422, 'request_validation_failed', 'values as a map, outside the declared request');
    $expect($versions() === $before && $stored($recordId) === $kept, 'a refused PATCH writes nothing');

    $contact = $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.contact', 'owner_ref' => 'contact:1', 'values' => $pairs(['name' => 'Ann', 'email' => 'ann@acme.test'])]]);
    $contactId = (string) ($contact['record']['record_id'] ?? '');
    $refused($patch($contactId, ['name' => 'Anna'], [], 'service:registration', 'server_registration.contact'), 422, 'storage_record_reason_required', 'a PATCH without the reason the schema needs');
    $reasoned = $patch($contactId, ['name' => 'Anna'], ['reason' => 'Asked by the client'], 'service:registration', 'server_registration.contact');
    $expect(($reasoned['record']['revision'] ?? null) === 2 && $stored($contactId) === ['email' => 'ann@acme.test', 'name' => 'Anna'], 'a PATCH with the reason is written, the other field kept');

    // Another change holds the record: 503 storage_record_busy, nothing is written, and the same request under the same
    // Idempotency-Key is written when it is sent again.
    $held = new HeldRecord($connection);
    $before = $versions();
    $busy = static fn (string $what): Closure => static function (array $answer, string $how) use ($refused, $expect, $audit, $what): void {
        $refused($answer, 503, 'storage_record_busy', $what . ', ' . $how, []);
        $expect(!str_contains(json_encode([$answer, $audit->events], JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR), 'Sent while held'), $what . ', ' . $how . ': the answer or Audit repeats a value');
    };
    $write = 'insert into "larena_storage_record_versions"';
    $again = ['path' => ['record_id' => $recordId], 'body' => ['schema_id' => 'server_registration.client', 'expected_revision' => $revision($recordId), 'values' => $pairs(['note' => 'Sent while held'])]];
    foreach ([null, 'record-patch-busy-0001'] as $key) {
        $held->during($write, static fn (): array => $call(RecordApiHandlers::PATCH, $again, 'service:registration', $key), $busy('PATCH'));
        $held->during('update "larena_storage_records"',
            static fn (): array => $call(RecordApiHandlers::PATCH, $again, 'service:registration', $key), $busy('PATCH, the version written already'));
        $held->during($write, static fn (): array => $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'server_registration.client', 'owner_ref' => 'client:busy',
            'values' => $pairs(['name' => 'Sent while held'])]], 'service:registration', $key), $busy('POST'));
        $held->during($write, static fn (): array => $call(RecordApiHandlers::ARCHIVE, ['path' => ['record_id' => $recordId], 'body' => ['schema_id' => 'server_registration.client',
            'expected_revision' => $revision($recordId), 'reason' => 'Held']], 'service:registration', $key), $busy('archive'));
    }
    $expect($versions() === $before && $stored($recordId) === $kept, 'a busy record: nothing is written');
    $sent = $call(RecordApiHandlers::PATCH, $again, 'service:registration', 'record-patch-busy-0001');
    $expect(($sent['replayed'] ?? null) === false && $stored($recordId)['note'] === 'Sent while held', 'the same request again is written: ' . json_encode($sent));

    // 6. The same Idempotency-Key and the same request: the same answer, nothing written a second time; another
    //    request under the key is refused.
    $once = ['path' => ['record_id' => $recordId], 'body' => ['schema_id' => 'server_registration.client', 'expected_revision' => $revision($recordId), 'values' => $pairs(['note' => 'Once'])]];
    $first = $call(RecordApiHandlers::PATCH, $once, 'service:registration', 'record-patch-replay-0001');
    $count = $versions();
    $updates = count($audit->ofType('storage.record.updated'));
    $second = $call(RecordApiHandlers::PATCH, $once, 'service:registration', 'record-patch-replay-0001');
    $expect(($first['replayed'] ?? null) === false && ($second['replayed'] ?? null) === true && $second['record'] === $first['record'],
        'the same key answers the first answer again: ' . json_encode([$first, $second]));
    $expect($versions() === $count && count($audit->ofType('storage.record.updated')) === $updates && $stored($recordId)['note'] === 'Once', 'the replay writes nothing');
    $other = $once;
    $other['body']['values'] = $pairs(['note' => 'Other']);
    $refused($call(RecordApiHandlers::PATCH, $other, 'service:registration', 'record-patch-replay-0001'), 409, 'idempotency_key_conflict', 'another request under the same key');

    // 7. Without the right to update: refused, nothing written.
    $count = $versions();
    $authorizer->allowed = ['storage.record.read'];
    $refused($patch($recordId, ['note' => 'No right']), 403, 'access_denied', 'a caller without storage.record.update');
    $authorizer->allowed = null;
    $expect($versions() === $count, 'a refused caller writes nothing');

    // 8. A person limited to spaces patches only a record of their area: a storage of a package lies outside every
    //    space, so the write is refused before anything is written; the site's administrator passes.
    $refused($patch($recordId, ['note' => 'From a space'], [], $limited), 403, 'access_denied', 'a person limited to spaces outside their area');
    $expect($versions() === $count && $stored($recordId)['note'] === 'Once', 'the limited person wrote nothing');
    $admin = $patch($recordId, ['note' => 'By the admin'], [], 'user:admin_identity:1');
    $expect(isset($admin['record']['revision']) && $stored($recordId)['note'] === 'By the admin' && $stored($recordId)['name'] === 'Acme Ltd', 'the site\'s administrator patches the record');

    // 9. PUT still replaces the values as a whole: a field it does not send loses its value.
    $put = $call(RecordApiHandlers::UPDATE, ['path' => ['record_id' => $recordId], 'body' => [
        'schema_id' => 'server_registration.client', 'expected_revision' => $revision($recordId), 'values' => $pairs(['name' => 'Acme Ltd']),
    ]]);
    $expect(isset($put['record']['revision']) && $stored($recordId) === ['name' => 'Acme Ltd'], 'PUT replaces every value: ' . json_encode($stored($recordId)));

    echo "RecordRestPatchTest passed.\n";
} finally {
    @unlink($path);
}
