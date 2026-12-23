<?php

declare(strict_types=1);

use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Rest\Contracts\ApiOperationDescriptor;
use Larena\Rest\Exceptions\ApiOperationException;
use Larena\Rest\Registry\MutableOperationHandlerRegistry;
use Larena\Rest\Registry\PackageApiContractLoader;
use Larena\Rest\Runtime\RequestSchemaValidator;
use Larena\Storage\Compatibility\Rest\RecordApiHandlers;
use Larena\Storage\Encryption\StorageDataKeys;
use Larena\Storage\Encryption\StorageFieldEnvelope;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-encryption-fixture.php';

/*
 * Clearing an encrypted field over the record API (storage.record.update, storage.record.create). The key that wraps
 * the structure's data key is made here, at random, for this run only; the data key is made with the structure. A
 * field sent with no value — null, an empty or blank string, an empty list — is left out of the version before
 * anything is sealed: the current version holds neither an envelope for it nor the ciphertext of the value before, it
 * is read, and the other encrypted fields stay sealed. A required encrypted field sent so is refused as a missing one.
 */

$opened = storageViewQueueOpen();
$expect = storageViewExpect(...);
$root = dirname(__DIR__, 2);

try {
    $connection = $opened['connection'];
    storageEncryptionInstall($connection);
    $admin = 'actor:admin:alpha';
    $scope = 'scope:tenant-alpha';
    // The key-encryption key of this run: random, never written anywhere.
    $runtime = storageEncryptionRuntime($connection, new SqliteStorageViewDdl($connection), [$admin => []],
        storageEncryptionWrapper('base64:' . base64_encode(random_bytes(32))));
    $workbench = $runtime['workbench'];
    $storage = $runtime['storage'];
    $marker = 'MARKER-SECRET-' . bin2hex(random_bytes(4));

    $structure = $workbench->createStructure($scope, ['structure_id' => 'workbench.people', 'label' => 'People', 'fields' => [
        storageEncryptionField('title', 10, 'string', ['max_length' => 200], true),
        storageEncryptionField('passport', 20, 'string', ['max_length' => 40], true, ['encrypted' => true]),
        storageEncryptionField('salary', 30, 'integer', ['min' => 0], false, ['encrypted' => true]),
        storageEncryptionField('born', 40, 'date', [], false, ['encrypted' => true]),
        storageEncryptionField('notes', 50, 'text', [], false, ['encrypted' => true, 'searchable' => false]),
    ]], $admin);
    $schemaId = $structure->schema->schemaId;
    $expect($connection->table(StorageDataKeys::TABLE)->where('schema_id', $schemaId)->where('status', 'active')->count() === 1, 'the structure has its data key');
    $secrets = ['passport' => $marker . '-P', 'salary' => 420017935, 'born' => '1815-12-10', 'notes' => $marker . " note\nline two"];
    $ada = $workbench->createRecord($scope, 'workbench.people', ['title' => 'Ada'] + $secrets, $admin);
    $recordId = $ada->recordId;

    $contract = (new PackageApiContractLoader())->loadFile($root . '/api.yaml', 'larena/storage');
    /** @var array<string, ApiOperationDescriptor> $operations */
    $operations = [];
    foreach ($contract->operations as $operation) {
        $operations[$operation->operationKey] = $operation;
    }
    $handlers = new MutableOperationHandlerRegistry();
    RecordApiHandlers::register(
        $handlers,
        static fn (): RecordOperationHandlers => new RecordOperationHandlers($storage, null, null, $connection),
        static fn (): \Larena\Storage\Contracts\VersionedStorage => $storage,
    );
    $validator = new RequestSchemaValidator();
    /** @return array<string, mixed> the answer's data, or ['error' => code, 'status' => HTTP status] for a refusal */
    $call = static function (string $key, array $input) use ($operations, $handlers, $validator, $expect, $admin): array {
        $operation = $operations[$key];
        $request = $validator->validate($operation, $input, $operation->idempotencyRequired ? 'record-sealed-test-0001' : null);
        if (!$request->isValid()) {
            return ['error' => 'request_validation_failed', 'status' => 422, 'paths' => array_column($request->errors, 'path')];
        }
        $handler = $handlers->get($operation->handlerReference);
        $descriptor = new OperationDescriptor(name: $operation->operationKey, executionMode: OperationExecutionMode::Sync, accessScope: $operation->accessOperations[0]);
        $context = new OperationContext($admin, bin2hex(random_bytes(16)), metadata: ['rest.input' => $request->input]);
        try {
            $payload = $handler($request->input, $descriptor, $context);
        } catch (ApiOperationException $refusal) {
            return ['error' => $refusal->errorCode, 'status' => $refusal->httpStatus, 'details' => $refusal->answeredDetails()];
        }
        $response = $validator->validateResponse($operation, $payload);
        $expect($response->isValid(), $key . ' answers within its declared response');

        return $response->payload;
    };
    $pairs = static fn (array $values): array => array_map(static fn (string $key, mixed $value): array => ['key' => $key, 'value' => $value], array_keys($values), array_values($values));
    /** @return array{0: int, 1: array<string, mixed>} the revision and the values as REST reads them */
    $read = static function () use ($call, $schemaId, $recordId): array {
        $answer = $call(RecordApiHandlers::READ, ['query' => ['schema_id' => $schemaId, 'record_id' => $recordId]]);

        return [(int) ($answer['record']['revision'] ?? 0), array_column($answer['record']['values'] ?? [], 'value', 'key')];
    };
    $update = static fn (array $values): array => $call(RecordApiHandlers::UPDATE, ['path' => ['record_id' => $recordId], 'body' => [
        'schema_id' => $schemaId, 'expected_revision' => $read()[0], 'values' => $pairs($values),
    ]]);
    /** @return array{0: array<string, mixed>, 1: string} the stored values of the current version and their raw JSON */
    $stored = static function () use ($connection, $recordId): array {
        $raw = (string) $connection->table('larena_storage_record_versions')->where('record_id', $recordId)->orderByDesc('revision')->value('values_json');

        return [json_decode($raw, true, 512, JSON_THROW_ON_ERROR), $raw];
    };
    $versions = static fn (): int => $connection->table('larena_storage_record_versions')->count();

    // What REST reads: the plain fields as they are, each encrypted one as the sign that it has a value.
    [$revision, $seen] = $read();
    $expect($revision === 1 && ($seen['title'] ?? null) === 'Ada', 'the record is read over REST');
    foreach (array_keys($secrets) as $key) {
        $expect(($seen[$key] ?? null) === ['encrypted' => true, 'present' => true], $key . ' is read as the sign of a value');
    }
    // The values a client sends for the next version: the record's own service fields as read, the secrets in plaintext.
    $plain = array_diff_key($seen, $secrets);
    $full = $plain + $secrets;

    $empties = ['null' => null, 'an empty string' => '', 'a blank string' => " \t", 'an empty list' => []];
    foreach (['salary', 'born', 'notes'] as $key) {
        foreach ($empties as $form => $empty) {
            $written = $update($full);
            $expect(isset($written['record']['revision']), $key . ': the value is written before ' . $form . ': ' . json_encode(array_intersect_key($written, ['error' => 1, 'status' => 1])));
            [$before] = $stored();
            $expect(StorageFieldEnvelope::isEnvelope($before[$key] ?? null), $key . ' is sealed before it is cleared');
            $sealed = StorageFieldEnvelope::fromValue($before[$key]);
            $cipher = $before[$key];

            $cleared = $update([$key => $empty] + $full);
            $expect(isset($cleared['record']['revision']), $key . ' sent as ' . $form . ' is written: ' . json_encode(array_intersect_key($cleared, ['error' => 1, 'status' => 1])));
            [$after, $raw] = $stored();
            $expect(!array_key_exists($key, $after), $key . ' sent as ' . $form . ' is left out of the version');
            // Nothing of the value before stays in the current version: not its ciphertext, not its nonce, no plaintext.
            $expect(!str_contains($raw, (string) $cipher['c']) && !str_contains($raw, (string) $cipher['n']), $key . ' sent as ' . $form . ' leaves no ciphertext of the value before');
            $expect(!str_contains($raw, $marker) && !str_contains($raw, '420017935') && !str_contains($raw, '1815-12-10'), $key . ' sent as ' . $form . ' leaves no plaintext');
            // The other encrypted fields stay sealed, under the structure's key.
            foreach (array_diff(array_keys($secrets), [$key]) as $other) {
                $expect(StorageFieldEnvelope::isEnvelope($after[$other] ?? null) && StorageFieldEnvelope::fromValue($after[$other])->keyId === $sealed->keyId, $other . ' stays sealed when ' . $key . ' is cleared');
            }
            // The version is read: over REST, by the storage, by the workbench.
            [, $values] = $read();
            $expect(($values[$key] ?? null) === ['encrypted' => true, 'present' => false] && array_keys($values) === array_keys($seen)
                && $values === array_replace($seen, [$key => ['encrypted' => true, 'present' => false]]), $key . ' sent as ' . $form . ' is read as an encrypted field without a value, the other fields as they were');
            $current = $storage->readAdminCurrentVersion($schemaId, (string) $connection->table('larena_storage_records')->where('record_id', $recordId)->value('owner_ref'), $admin);
            $expect($current !== null && !array_key_exists($key, $current->values), $key . ' sent as ' . $form . ': the storage reads the version');
            $expect(!array_key_exists($key, $workbench->readRecord($scope, 'workbench.people', $recordId, $admin)->values), $key . ' sent as ' . $form . ': the workbench reads the version');
        }
    }

    // The values that stayed are still the ones written: revealed with the right to decrypt.
    $update($full);
    $revealed = $runtime['reveal']->revealRecord($scope, 'workbench.people', $recordId, ['passport', 'salary'], $admin);
    $expect(($revealed['passport'] ?? null) === $secrets['passport'] && ($revealed['salary'] ?? null) === 420017935, 'the kept encrypted values are the ones written');

    // Every optional encrypted field cleared at once.
    $all = $update(['salary' => null, 'born' => '', 'notes' => []] + $full);
    [$after, $raw] = $stored();
    $expect(isset($all['record']['revision']) && array_intersect(['salary', 'born', 'notes'], array_keys($after)) === [] && StorageFieldEnvelope::isEnvelope($after['passport'] ?? null)
        && !str_contains($raw, $marker), 'every optional encrypted field is cleared at once');

    // A required encrypted field sent empty is refused as a missing one, and nothing is written.
    $before = $versions();
    foreach ($empties as $form => $empty) {
        $refusal = $update(['passport' => $empty] + $full);
        $expect(($refusal['status'] ?? null) === 422 && ($refusal['error'] ?? null) === 'storage_record_required_field_missing'
            && array_column($refusal['details']['violations'] ?? [], 'code', 'path') === ['body.values.passport' => 'required_field_missing'],
            'the required encrypted field sent as ' . $form . ' is refused: ' . json_encode(array_intersect_key($refusal, ['error' => 1, 'status' => 1])));
        $expect(!str_contains(json_encode($refusal), $marker), 'a refusal answers no value');
    }
    $expect($versions() === $before, 'a refused clearing writes nothing');

    echo "RecordRestEncryptedFieldClearTest passed.\n";
} finally {
    @unlink($opened['path']);
}
