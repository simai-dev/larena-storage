<?php

declare(strict_types=1);

use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Rest\Contracts\ApiOperationDescriptor;
use Larena\Rest\Exceptions\ApiOperationException;
use Larena\Rest\Registry\MutableOperationHandlerRegistry;
use Larena\Rest\Registry\PackageApiContractLoader;
use Larena\Rest\Runtime\RequestSchemaValidator;
use Larena\Storage\Compatibility\Rest\RecordApiHandlers;
use Larena\Storage\Encryption\StorageFieldEnvelope;
use Larena\Storage\Encryption\StorageFieldReveal;
use Larena\Storage\Encryption\StorageFieldSealer;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-encryption-fixture.php';

/*
 * An encrypted field over the record API (security decision of 2026-12-09). No ciphertext leaves: a read answers the
 * sign `{"encrypted": true, "present": …}` in place of the value, and the plaintext only for the fields named in
 * `reveal`, to a caller with the right the admin reveals with (storage.workbench.record.decrypt), audited. No
 * ciphertext is taken: a value that is an encryption envelope is refused, told by the envelope's strict structure. An
 * update keeps an encrypted field that is not sent, or is sent back as its sign: a record read and sent back keeps its
 * secrets. The key that wraps the structure's data key is made here, at random, for this run.
 */

/** Holds every right but the ones denied, and refuses as Access does. */
final class RecordRestEncryptedFieldAccess implements ActorOperationAuthorizer
{
    /** @param list<string> $denied */
    public function __construct(private array $denied)
    {
    }

    public function assertAllowed(string $actor, string $operation): void
    {
        if (in_array($operation, $this->denied, true)) {
            throw new AccessMutationRejected('access_denied');
        }
    }
}

$opened = storageViewQueueOpen();
$expect = storageViewExpect(...);
$root = dirname(__DIR__, 2);

try {
    $connection = $opened['connection'];
    storageEncryptionInstall($connection);
    $admin = 'actor:admin:alpha';
    $person = 'user:admin_identity:7';
    $scope = 'scope:tenant-alpha';
    $runtime = storageEncryptionRuntime($connection, new SqliteStorageViewDdl($connection), [$admin => [], $person => []],
        storageEncryptionWrapper('base64:' . base64_encode(random_bytes(32))));
    $workbench = $runtime['workbench'];
    $storage = $runtime['storage'];
    $events = $runtime['events'];
    $marker = 'MARKER-SECRET-' . bin2hex(random_bytes(4));

    $structure = $workbench->createStructure($scope, ['structure_id' => 'workbench.people', 'label' => 'People', 'fields' => [
        storageEncryptionField('title', 10, 'string', ['max_length' => 200], true),
        storageEncryptionField('memo', 15, 'text'),
        storageEncryptionField('passport', 20, 'string', ['max_length' => 40], true, ['encrypted' => true]),
        storageEncryptionField('salary', 30, 'integer', ['min' => 0], false, ['encrypted' => true]),
        storageEncryptionField('notes', 50, 'text', [], false, ['encrypted' => true, 'searchable' => false]),
    ]], $admin);
    $schemaId = $structure->schema->schemaId;
    $secrets = ['passport' => $marker . '-P', 'salary' => 420017935];
    $ada = $workbench->createRecord($scope, 'workbench.people', ['title' => 'Ada', 'memo' => 'Plain memo'] + $secrets, $admin);
    $recordId = $ada->recordId;
    $grace = $workbench->createRecord($scope, 'workbench.people', ['title' => 'Grace', 'passport' => $marker . '-G'], $admin);

    $contract = (new PackageApiContractLoader())->loadFile($root . '/api.yaml', 'larena/storage');
    /** @var array<string, ApiOperationDescriptor> $operations */
    $operations = [];
    foreach ($contract->operations as $operation) {
        $operations[$operation->operationKey] = $operation;
    }
    $validator = new RequestSchemaValidator();
    $search = new \Larena\Storage\Runtime\DatabaseStorageRecordSearch($connection, \Larena\Property\Runtime\PropertyTypeRegistry::builtIns(), $runtime['access'], $storage, $runtime['views']);
    /** The record API as a caller sees it: with the right to reveal, or without it. */
    $api = static function (StorageFieldReveal $reveal, ?string $actor = null) use ($operations, $validator, $expect, $admin, $storage, $connection, $search, $runtime): Closure {
        $actor ??= $admin;
        $handlers = new MutableOperationHandlerRegistry();
        RecordApiHandlers::register(
            $handlers,
            static fn (): RecordOperationHandlers => new RecordOperationHandlers($storage, null, null, $connection, static fn (): \Larena\Storage\Contracts\StorageRecordSearch => $search,
                authorizer: $runtime['access'], sealer: static fn (): StorageFieldSealer => new StorageFieldSealer($runtime['keys'])),
            static fn (): \Larena\Storage\Contracts\VersionedStorage => $storage,
            static fn (): StorageFieldReveal => $reveal,
        );

        return static function (string $key, array $input) use ($operations, $handlers, $validator, $expect, $actor): array {
            $operation = $operations[$key];
            $request = $validator->validate($operation, $input, $operation->idempotencyRequired ? 'record-sealed-test-0001' : null);
            if (!$request->isValid()) {
                return ['error' => 'request_validation_failed', 'status' => 422, 'paths' => array_column($request->errors, 'path')];
            }
            $handler = $handlers->get($operation->handlerReference);
            $descriptor = new OperationDescriptor(name: $operation->operationKey, executionMode: OperationExecutionMode::Sync, accessScope: $operation->accessOperations[0]);
            $context = new OperationContext($actor, bin2hex(random_bytes(16)), metadata: ['rest.input' => $request->input]);
            try {
                $payload = $handler($request->input, $descriptor, $context);
            } catch (ApiOperationException $refusal) {
                return ['error' => $refusal->errorCode, 'status' => $refusal->httpStatus, 'details' => $refusal->answeredDetails()];
            }
            $response = $validator->validateResponse($operation, $payload);
            $expect($response->isValid(), $key . ' answers within its declared response: ' . json_encode($response->errors));

            return $response->payload;
        };
    };
    $call = $api($runtime['reveal']);
    $guest = $api(new StorageFieldReveal($runtime['keys'], new RecordRestEncryptedFieldAccess([StorageFieldReveal::OPERATION]), $events));

    $pairs = static fn (array $values): array => array_map(static fn (string $key, mixed $value): array => ['key' => $key, 'value' => $value], array_keys($values), array_values($values));
    $sign = static fn (bool $present): array => ['encrypted' => true, 'present' => $present];
    $refused = static function (array $answer, int $status, string $code, array $named, string $message) use ($expect): void {
        $expect(($answer['status'] ?? null) === $status && ($answer['error'] ?? null) === $code
            && array_column($answer['details']['violations'] ?? [], 'code', 'path') === $named, $message . ': ' . json_encode(array_intersect_key($answer, ['error' => 1, 'status' => 1, 'paths' => 1])));
    };
    /** @return array{0: int, 1: array<string, mixed>, 2: string} the revision, the values as REST reads them, the whole answer as JSON */
    $read = static function (?string $reveal = null, ?Closure $as = null, ?string $record = null) use ($call, $schemaId, $recordId): array {
        $answer = ($as ?? $call)(RecordApiHandlers::READ, ['query' => ['schema_id' => $schemaId, 'record_id' => $record ?? $recordId] + ($reveal === null ? [] : ['reveal' => $reveal])]);

        return [(int) ($answer['record']['revision'] ?? 0), array_column($answer['record']['values'] ?? [], 'value', 'key'), (string) json_encode($answer)];
    };
    $update = static fn (array $values, ?string $record = null): array => $call(RecordApiHandlers::UPDATE, ['path' => ['record_id' => $record ?? $recordId], 'body' => [
        'schema_id' => $schemaId, 'expected_revision' => $read(null, null, $record)[0], 'values' => $pairs($values),
    ]]);
    /** @return array<string, mixed> the stored values of the record's current version */
    $stored = static fn (?string $record = null): array => json_decode((string) $connection->table('larena_storage_record_versions')
        ->where('record_id', $record ?? $recordId)->orderByDesc('revision')->value('values_json'), true, 512, JSON_THROW_ON_ERROR);
    $versions = static fn (): int => $connection->table('larena_storage_record_versions')->count();
    $plainOf = static fn (?string $record = null): array => $runtime['reveal']->revealValues($admin, $schemaId, $record ?? $recordId, $stored($record));

    // 1. A read answers no ciphertext: each encrypted field of the schema is the sign of whether it has a value.
    [$revision, $seen, $json] = $read();
    $before = $stored();
    $expect($revision === 1 && $seen['title'] === 'Ada' && $seen['memo'] === 'Plain memo', 'the plain fields are read as they are');
    $expect($seen['passport'] === $sign(true) && $seen['salary'] === $sign(true) && $seen['notes'] === $sign(false), 'an encrypted field is read as the sign of a value: ' . json_encode(array_intersect_key($seen, ['passport' => 1, 'salary' => 1, 'notes' => 1])));
    $expect(!str_contains($json, StorageFieldEnvelope::MARKER) && !str_contains($json, $marker), 'the answer holds no envelope and no plaintext');
    foreach (['passport', 'salary'] as $key) {
        $expect(StorageFieldEnvelope::isEnvelope($before[$key]) && !str_contains($json, (string) $before[$key]['c']) && !str_contains($json, (string) $before[$key]['n'])
            && !str_contains($json, (string) $before[$key]['k']), $key . ': no ciphertext, nonce or key id is answered');
    }

    // 2. The plaintext: only what `reveal` names, only with the right the admin reveals with, and audited.
    $audited = count($events->of(StorageFieldReveal::EVENT));
    [, $shown, $json] = $read('passport');
    $expect($shown['passport'] === $secrets['passport'] && $shown['salary'] === $sign(true) && $shown['notes'] === $sign(false), 'the named field is revealed, the others stay signs');
    $expect(!str_contains($json, StorageFieldEnvelope::MARKER) && !str_contains($json, '420017935'), 'a reveal answers nothing it was not asked');
    [, $shown] = $read('passport,salary,notes');
    $expect($shown['passport'] === $secrets['passport'] && $shown['salary'] === 420017935 && $shown['notes'] === $sign(false), 'several fields are revealed; one without a value stays a sign');
    $revealed = $events->of(StorageFieldReveal::EVENT);
    $expect(count($revealed) === $audited + 2 && $revealed[$audited]->actor === $admin && $revealed[$audited]->payload['revealed_fields'] === ['passport']
        && $revealed[$audited + 1]->payload['revealed_fields'] === ['passport', 'salary'] && !str_contains((string) json_encode($revealed[$audited + 1]->payload), $marker),
        'each reveal is audited with the caller and the field keys, never a value');
    $denied = $guest(RecordApiHandlers::READ, ['query' => ['schema_id' => $schemaId, 'record_id' => $recordId, 'reveal' => 'passport']]);
    $refused($denied, 403, 'access_denied', [], 'a reveal without the right');
    $expect(!str_contains((string) json_encode($denied), $marker) && count($events->of(StorageFieldReveal::EVENT)) === $audited + 2, 'a refused reveal answers and audits nothing');
    [, $plainRead] = $read(null, $guest);
    $expect($plainRead['passport'] === $sign(true) && $plainRead['title'] === 'Ada', 'a caller without the right reads the record, with the signs');
    $refused($call(RecordApiHandlers::READ, ['query' => ['schema_id' => $schemaId, 'record_id' => $recordId, 'reveal' => 'title']]),
        422, StorageFieldReveal::REASON_INVALID, ['query.reveal' => StorageFieldReveal::REASON_INVALID], 'a reveal of a field that is not encrypted');
    $refused($call(RecordApiHandlers::READ, ['query' => ['schema_id' => $schemaId, 'record_id' => $recordId, 'reveal' => 'passport,phone']]),
        422, StorageFieldReveal::REASON_INVALID, ['query.reveal' => StorageFieldReveal::REASON_INVALID], 'a reveal of a field the schema has not');
    foreach (['passport,passport', 'Passport', 'passport, salary', ''] as $bad) {
        $answer = $call(RecordApiHandlers::READ, ['query' => ['schema_id' => $schemaId, 'record_id' => $recordId, 'reveal' => $bad]]);
        $expect(($answer['status'] ?? null) === 422 && in_array($answer['error'] ?? null, ['request_validation_failed', 'request_invalid'], true), 'a reveal that is no list of keys is refused: ' . json_encode($bad));
    }

    // 3. Read, then sent back as read (the signs in place of the secrets): the secrets are whole.
    $back = $update(['title' => 'Ada Lovelace'] + $seen);
    $expect(($back['record']['revision'] ?? null) === 2, 'a record sent back as read is written: ' . json_encode(array_intersect_key($back, ['error' => 1, 'status' => 1])));
    $after = $stored();
    $expect($after['title'] === 'Ada Lovelace' && $plainOf() === $secrets && !array_key_exists('notes', $after), 'the secrets are whole after the record is sent back: ' . json_encode(array_keys($after)));
    $expect($after['passport'] === $before['passport'] && $after['salary'] === $before['salary'], 'an unchanged secret keeps its envelope');

    // 4. A full replace that does not name the encrypted fields keeps them; the plain fields are replaced as before.
    $kept = $update(array_diff_key($seen, ['passport' => 1, 'salary' => 1, 'notes' => 1, 'memo' => 1]));
    $after = $stored();
    $expect(isset($kept['record']['revision']) && $plainOf() === $secrets && !array_key_exists('memo', $after), 'an update without the encrypted fields keeps them and clears the plain field left out: ' . json_encode(array_keys($after)));

    // 5. A plaintext replaces the value; an explicit empty value clears it; the sign of «no value» changes nothing.
    $update(['salary' => 5000, 'notes' => $marker . ' note'] + $seen);
    $expect($plainOf() === ['notes' => $marker . ' note', 'passport' => $secrets['passport'], 'salary' => 5000] || $plainOf() == ['passport' => $secrets['passport'], 'salary' => 5000, 'notes' => $marker . ' note'], 'a plaintext replaces an encrypted value');
    $update(['salary' => null, 'notes' => $sign(true)] + $seen);
    $after = $stored();
    $expect(!array_key_exists('salary', $after) && ($plainOf()['notes'] ?? null) === $marker . ' note', 'null clears an encrypted field, a sign keeps another');
    [, $now] = $read();
    $expect($now['salary'] === $sign(false) && $now['notes'] === $sign(true), 'the read says which encrypted field has a value');
    $update($now);
    $expect(!array_key_exists('salary', $stored()) && ($plainOf()['notes'] ?? null) === $marker . ' note', 'the sign of «no value» sent back leaves the field without one');
    // `present` is what the read said, not an order: a sign keeps the stored value whatever it says.
    $update(['notes' => $sign(false), 'passport' => ['encrypted' => true]] + $now);
    $expect(($plainOf()['notes'] ?? null) === $marker . ' note' && $plainOf()['passport'] === $secrets['passport'], 'a sign means «do not change», whatever its `present`');

    // 6. No ciphertext is taken: an envelope sent as a value is refused for any field, and nothing is written.
    $count = $versions();
    $own = $stored()['passport'];
    $foreign = $stored($grace->recordId)['passport'];
    foreach (['its own envelope' => $own, 'an envelope of another record' => $foreign] as $what => $envelope) {
        $text = (string) json_encode($envelope);
        foreach (['passport', 'salary', 'memo', 'title'] as $key) {
            $refused($update([$key => $text] + $now), 422, RecordApiHandlers::ENVELOPE_REJECTED, ['body.values.' . $key => 'encrypted_envelope_rejected'], $key . ' sent ' . $what . ' as JSON text');
        }
        // Spaces around it, and another order of its members, are the same envelope.
        $refused($update(['memo' => "  " . json_encode(array_reverse($envelope, true), JSON_PRETTY_PRINT) . "\n"] + $now), 422, RecordApiHandlers::ENVELOPE_REJECTED,
            ['body.values.memo' => 'encrypted_envelope_rejected'], $what . ' reformatted');
        // The object itself is outside the declared request (a value object is the sign and nothing else).
        $object = $update(['passport' => $envelope] + $now);
        $expect(($object['status'] ?? null) === 422 && in_array($object['error'] ?? null, ['request_validation_failed', RecordApiHandlers::ENVELOPE_REJECTED], true), $what . ' sent as an object is refused');
    }
    $created = $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => $schemaId, 'owner_ref' => 'people:x', 'values' => $pairs(['title' => 'X', 'passport' => json_encode($own)] + array_diff_key($now, ['title' => 1, 'passport' => 1, 'salary' => 1, 'notes' => 1]))]]);
    $refused($created, 422, RecordApiHandlers::ENVELOPE_REJECTED, ['body.values.passport' => 'encrypted_envelope_rejected'], 'a create with an envelope');
    $expect($versions() === $count && $plainOf()['passport'] === $secrets['passport'], 'a refused envelope writes nothing');

    // 7. A text that only looks like an envelope is a text: it is written as sent.
    $broken = static fn (array $change, array $drop = []): string => (string) json_encode(array_diff_key($change + $own, array_flip($drop)));
    $texts = [
        'the marker alone' => StorageFieldEnvelope::MARKER,
        'a sentence about envelopes' => 'The value is stored as {"larena_enc":1,"a":"xc20p",…} in the database.',
        'an object with the marker only' => '{"larena_enc":1}',
        'an envelope with one member more' => $broken(['extra' => 1]),
        'an envelope without its nonce' => $broken([], ['n']),
        'an envelope of another format' => $broken(['larena_enc' => 2]),
        'an envelope of another algorithm' => $broken(['a' => 'aes']),
        'an envelope with a key id out of form' => $broken(['k' => 'dk-nothex']),
        'an envelope with a cut ciphertext' => $broken(['c' => substr((string) $own['c'], 0, 8)]),
        'an envelope inside a list' => '[' . json_encode($own) . ']',
        'an envelope after a word' => 'see ' . json_encode($own),
    ];
    foreach ($texts as $what => $text) {
        $written = $update(['memo' => $text] + $now);
        $expect(isset($written['record']['revision']) && $stored()['memo'] === $text && $read()[1]['memo'] === $text, $what . ' is written as a text: ' . json_encode(array_intersect_key($written, ['error' => 1, 'status' => 1])));
    }
    $expect($plainOf()['passport'] === $secrets['passport'], 'the secrets are whole after the texts');

    // 8. The sign is for encrypted fields only, and only as the read answers it.
    $count = $versions();
    [, $now] = $read();
    $refused($update(['title' => $sign(true)] + $now), 422, 'storage_record_values_invalid', ['body.values.title' => RecordApiHandlers::SIGN_UNEXPECTED], 'a sign for a field that is not encrypted');
    $refused($update(['phone' => $sign(true)] + $now), 422, 'storage_record_unknown_field', ['body.values.phone' => 'unknown_field'], 'a sign for a field the schema has not');
    $refused($update(['passport' => ['encrypted' => false, 'present' => true]] + $now), 422, 'storage_record_values_invalid', [], 'a sign that does not say encrypted');
    $refused($update(['passport' => ['present' => true]] + $now), 422, 'storage_record_values_invalid', [], 'a sign without `encrypted`');
    $other = $update(['passport' => ['encrypted' => true, 'value' => 'x']] + $now);
    $expect(($other['error'] ?? null) === 'request_validation_failed', 'an object that is more than the sign is outside the declared request');
    $expect($versions() === $count, 'a refused sign writes nothing');

    // 9. A create has no stored value to keep: a sign names none, so a required encrypted field is missing.
    $base = array_diff_key($now, ['title' => 1, 'memo' => 1, 'passport' => 1, 'salary' => 1, 'notes' => 1]);
    $refused($call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => $schemaId, 'owner_ref' => 'people:y', 'values' => $pairs(['title' => 'Y', 'passport' => $sign(true)] + $base)]]),
        422, 'storage_record_required_field_missing', ['body.values.passport' => 'required_field_missing'], 'a create with a sign for the required encrypted field');
    $made = $call(RecordApiHandlers::CREATE, ['body' => ['schema_id' => $schemaId, 'owner_ref' => 'people:z', 'values' => $pairs(['title' => 'Z', 'passport' => $marker . '-Z', 'salary' => $sign(true)] + $base)]]);
    $madeId = (string) ($made['record']['record_id'] ?? '');
    $expect($madeId !== '' && $plainOf($madeId) === ['passport' => $marker . '-Z'] && $read(null, null, $madeId)[1]['salary'] === $sign(false), 'a create seals the plaintext and takes a sign for no value');

    // 10. The registry operation under REST still reads what Storage stores (the envelope): the sign is REST's.
    $direct = (new RecordOperationHandlers($storage, null, null, $connection))->handle(RecordOperationHandlers::descriptors()[RecordOperationHandlers::READ],
        new OperationContext($admin, bin2hex(random_bytes(16)), metadata: ['schema_id' => $schemaId, 'record_id' => $recordId]));
    $expect(StorageFieldEnvelope::isEnvelope($direct['record']['values']['passport'] ?? null), 'the operation itself answers the stored values');

    // 11. A list and a history answer no ciphertext either (T-039): every encrypted field is its sign, in every record
    //     and in every version; an admin storage's record is archived in its section, not over REST.
    $listed = $call(RecordApiHandlers::LIST, ['query' => ['schema_id' => $schemaId, 'state' => 'all']]);
    // Every encrypted field is its sign, in each record and each version (a memo that mentions an envelope is a text).
    $sealed = static function (array $records) use ($expect, $sign): void {
        foreach ($records as $record) {
            $values = array_column($record['values'] ?? [], 'value', 'key');
            foreach (['passport', 'salary', 'notes'] as $key) {
                $expect(!array_key_exists($key, $values) || in_array($values[$key], [$sign(true), $sign(false)], true), 'an encrypted field is its sign: ' . $key);
            }
        }
    };
    $expect(($listed['total'] ?? null) >= 3 && !str_contains((string) json_encode($listed), $marker),
        'a list answers no plaintext: ' . json_encode(array_intersect_key($listed, ['total' => 1, 'error' => 1, 'details' => 1])));
    $sealed($listed['records'] ?? []);
    $ada = array_values(array_filter($listed['records'] ?? [], static fn (array $r): bool => $r['record_id'] === $recordId))[0] ?? [];
    $adaValues = array_column($ada['values'] ?? [], 'value', 'key');
    $expect(($adaValues['passport'] ?? null) === $sign(true) && in_array($adaValues['notes'] ?? null, [$sign(true), $sign(false)], true)
        && in_array($adaValues['salary'] ?? null, [$sign(true), $sign(false)], true), 'a listed record carries the signs: ' . json_encode($adaValues));
    // The values of the versions are a person's to read.
    $history = $api($runtime['reveal'], $person)(RecordApiHandlers::HISTORY, ['path' => ['record_id' => $recordId], 'query' => ['schema_id' => $schemaId]]);
    $historyJson = (string) json_encode($history);
    $expect(count($history['versions'] ?? []) >= 2 && !str_contains($historyJson, $marker),
        'a history answers no plaintext: ' . json_encode(array_intersect_key($history, ['error' => 1, 'details' => 1])));
    $sealed($history['versions'] ?? []);
    foreach ($history['versions'] ?? [] as $version) {
        $expect((array_column($version['values'], 'value', 'key')['passport'] ?? null) === $sign(true), 'each version carries the sign of the encrypted field');
    }
    $count = $versions();
    $refused($call(RecordApiHandlers::ARCHIVE, ['path' => ['record_id' => $recordId], 'body' => ['schema_id' => $schemaId, 'expected_revision' => $read()[0], 'reason' => 'Left']]),
        409, 'storage_record_transition_unavailable', [], 'a record of an admin storage is not archived over REST');
    $expect($versions() === $count, 'the refused archive writes nothing');

    // 12. A partial update (PATCH) keeps the encrypted fields it does not name, and those sent back as their signs; a
    //     plaintext replaces one, an explicit empty value clears it. The reserved fields of the admin storage stay.
    $patch = static fn (array $values): array => $call(RecordApiHandlers::PATCH, ['path' => ['record_id' => $recordId], 'body' => [
        'schema_id' => $schemaId, 'expected_revision' => $read()[0], 'values' => $pairs($values),
    ]]);
    $update(['title' => 'Ada', 'passport' => $secrets['passport'], 'salary' => 420017935, 'notes' => $sign(true)] + array_diff_key($read()[1], ['memo' => 1]));
    $before = $stored();
    $plainBefore = $plainOf();
    $expect(StorageFieldEnvelope::isEnvelope($before['passport'] ?? null) && ($plainBefore['salary'] ?? null) === 420017935, 'the record holds its secrets before the partial updates');
    $patched = $patch(['title' => 'Ada Byron']);
    $after = $stored();
    $expect(isset($patched['record']['revision']) && $after['title'] === 'Ada Byron' && $after['passport'] === $before['passport'] && $after['salary'] === $before['salary']
        && $plainOf() === $plainBefore && array_diff_key($after, ['title' => 1]) === array_diff_key($before, ['title' => 1]),
        'a partial update without the encrypted fields keeps them, envelopes and all, and every other stored value: ' . json_encode(array_intersect_key($patched, ['error' => 1, 'status' => 1, 'details' => 1])));
    $patch(['passport' => $sign(true), 'salary' => ['encrypted' => true, 'present' => false]]);
    $expect($stored()['passport'] === $before['passport'] && $stored()['salary'] === $before['salary'], 'a partial update with the signs as read keeps the secrets');
    $patch(['salary' => 7000]);
    $expect($plainOf()['salary'] === 7000 && $plainOf()['passport'] === $secrets['passport'] && $stored()['passport'] === $before['passport'], 'a plaintext sent in a partial update replaces that secret alone');
    $patch(['salary' => null]);
    $expect(!array_key_exists('salary', $stored()) && $plainOf()['passport'] === $secrets['passport'], 'null in a partial update clears the encrypted field');
    $count = $versions();
    $refused($patch(['memo' => (string) json_encode($own)]), 422, RecordApiHandlers::ENVELOPE_REJECTED, ['body.values.memo' => 'encrypted_envelope_rejected'], 'a partial update with an envelope');
    $refused($patch(['passport' => null]), 422, 'storage_record_required_field_missing', ['body.values.passport' => 'required_field_missing'], 'a partial update clearing the required encrypted field');
    $expect($versions() === $count && !str_contains((string) json_encode($patch(['title' => 'Ada'])), $marker), 'refused partial updates write nothing; an accepted one answers no secret');

    echo "RecordRestEncryptedFieldTest passed.\n";
} finally {
    @unlink($opened['path']);
}
