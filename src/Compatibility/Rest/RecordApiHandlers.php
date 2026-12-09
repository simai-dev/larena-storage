<?php

declare(strict_types=1);

namespace Larena\Storage\Compatibility\Rest;

use Closure;
use InvalidArgumentException;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Rest\Contracts\FieldViolation;
use Larena\Rest\Contracts\OperationHandlerRegistry;
use Larena\Rest\Exceptions\ApiOperationException;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Contracts\VersionedStorage;
use Larena\Storage\Encryption\StorageEncryptionPolicy;
use Larena\Storage\Encryption\StorageFieldEnvelope;
use Larena\Storage\Encryption\StorageFieldReveal;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\Licensing\StorageDataWrites;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\SitePage\SitePageSpaces;
use Larena\Storage\SitePage\SpaceRecordArea;
use stdClass;
use Throwable;

/**
 * One record over the administration API: create, read, update (`api.yaml`, /api/v1/admin/storage/…), for a schema of
 * any package. An outside system reaches them with a bearer token on the token API, as its subject: Access decides for
 * that subject, and Storage's Audit events name it.
 *
 * Each endpoint runs its registry operation through RecordOperationHandlers, with the caller of the request as the
 * actor; nothing is written or read past it. What REST adds is what a caller without Storage's code cannot know: the
 * schema's current version when none is named, and the owner ref of a record named by its id.
 *
 * Record values travel as key and value pairs, as in the site reads: the REST schema is closed at every level, and a
 * record's fields depend on its schema.
 *
 * A refusal keeps Storage's reason code as the error code: 404 for a schema or a record that is not there, 409 for a
 * stale revision, a taken owner ref or a schema version that is no longer current, 422 for values the schema refuses
 * and for a reason that is missing or unfit.
 *
 * Values the schema refuses are answered with every refused field (`error.details.violations`, REST's FieldViolation):
 * the path is `body.values.<field key>` — the key of the field, not its place in the list of pairs, since a field key
 * is always a legal path segment (a lowercase letter, then letters, digits and `_`, 64 at most) — and the code is the
 * rule: `unknown_field`, `required_field_missing`, or, for a value its type refuses, the Property type's own code
 * (`property_email_invalid`, `property_string_max_length`, …; `field_invalid` when the type gives none). The value itself
 * is never answered.
 *
 * An encrypted field never travels as its ciphertext. A read answers, for each encrypted field of the record's schema,
 * the sign `{"encrypted": true, "present": true|false}` in place of a value; the plaintext is answered only for the
 * fields the read names in `reveal`, to a caller that holds the right the admin's card reveals with
 * (`storage.workbench.record.decrypt`, StorageFieldReveal: critical, audited as `storage.field.revealed`). A write
 * that sends an encryption envelope as a value — the object, or its JSON text — is refused
 * (`storage_record_encrypted_envelope_rejected`), told by the envelope's strict structure, so a text that only
 * mentions one is a text. In an update an encrypted field is kept unless the caller says otherwise: a field that is
 * not sent, and a field sent back as its sign, keep the stored value; a plaintext replaces it; `null`, an empty string
 * and an empty list clear it, as for any field. So a record read and sent back keeps its secrets.
 */
final class RecordApiHandlers
{
    public const CREATE = RecordOperationHandlers::CREATE;

    public const UPDATE = RecordOperationHandlers::UPDATE;

    public const READ = RecordOperationHandlers::READ;

    /** A write sent an encryption envelope as a value: ciphertext is never taken from a caller. */
    public const ENVELOPE_REJECTED = 'storage_record_encrypted_envelope_rejected';

    /** The violation code of a sign sent for a field that is not an encrypted one. */
    public const SIGN_UNEXPECTED = 'encrypted_sign_unexpected';

    /** A refusal's reason code => the HTTP status it is answered with (and the code shown, when another). */
    private const REFUSALS = [
        'storage_record_unknown' => [404, null],
        'storage_record_version_unknown' => [404, 'storage_record_unknown'],
        SpaceRecordArea::OUTSIDE => [404, 'storage_record_unknown'],
        SpaceRecordArea::DENIED => [403, 'access_denied'],
        'storage_record_schema_not_current' => [409, null],
        // The record lies in an archived space: it is written again once the space is restored.
        SitePageSpaces::ARCHIVED => [409, null],
        // The schema is there (its head was read): the named version is not one of its versions, so not the current one.
        'storage_schema_version_unknown' => [409, 'storage_record_schema_not_current'],
        'storage_record_reason_required' => [422, null],
        'storage_record_reason_invalid' => [422, null],
        'storage_record_values_invalid' => [422, null],
        'storage_record_unknown_field' => [422, null],
        'storage_record_required_field_missing' => [422, null],
        'storage_record_field_invalid' => [422, null],
        self::ENVELOPE_REJECTED => [422, null],
        StorageFieldReveal::REASON_INVALID => [422, null],
        'invalid_input' => [422, 'request_invalid'],
    ];

    /**
     * @param Closure(): RecordOperationHandlers $records resolved lazily so registering at boot touches no database
     * @param Closure(): VersionedStorage $storage resolved lazily as well
     * @param (Closure(): StorageFieldReveal)|null $reveal the one way to a plaintext; without it nothing is revealed
     */
    public static function register(OperationHandlerRegistry $handlers, Closure $records, Closure $storage, ?Closure $reveal = null): void
    {
        $handlers->register(
            self::CREATE,
            static fn (array $input, OperationDescriptor $descriptor, OperationContext $context): array => self::create($records(), $storage(), $context, $input),
        );
        $handlers->register(
            self::UPDATE,
            static fn (array $input, OperationDescriptor $descriptor, OperationContext $context): array => self::update($records(), $storage(), $context, $input),
        );
        $handlers->register(
            self::READ,
            static fn (array $input, OperationDescriptor $descriptor, OperationContext $context): array => self::read($records(), $storage(), $context, $input, $reveal),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function create(RecordOperationHandlers $records, VersionedStorage $storage, OperationContext $context, array $input): array
    {
        $body = self::part($input, 'body');
        $schemaId = self::text($body, 'schema_id');

        $schemaVersion = self::schemaVersion($storage, $schemaId, $body['schema_version'] ?? null);

        return self::run($records, self::CREATE, $context, [
            'schema_id' => $schemaId,
            'schema_version' => $schemaVersion,
            'owner_ref' => self::text($body, 'owner_ref'),
            // A new record has no stored value to keep: a sign sent for an encrypted field names no value.
            'values' => self::withKept($storage, $schemaId, $schemaVersion, null, 0, self::values($body['values'] ?? null)),
        ] + self::reason($body));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function update(RecordOperationHandlers $records, VersionedStorage $storage, OperationContext $context, array $input): array
    {
        $body = self::part($input, 'body');
        $schemaId = self::text($body, 'schema_id');
        $recordId = self::text(self::part($input, 'path'), 'record_id');
        $schemaVersion = self::schemaVersion($storage, $schemaId, $body['schema_version'] ?? null);
        $expected = $body['expected_revision'] ?? null;
        if (!is_int($expected) || $expected < 1) {
            throw self::invalid();
        }
        // The record's key in its schema, which the write names beside the id.
        $ownerRef = $storage->connection()->table('larena_storage_records')
            ->where('schema_id', $schemaId)->where('record_id', $recordId)->value('owner_ref');
        if (!is_string($ownerRef)) {
            throw new ApiOperationException('storage_record_unknown', 404);
        }

        return self::run($records, self::UPDATE, $context, [
            'schema_id' => $schemaId,
            'schema_version' => $schemaVersion,
            'owner_ref' => $ownerRef,
            'record_id' => $recordId,
            'expected_revision' => $expected,
            'values' => self::withKept($storage, $schemaId, $schemaVersion, $recordId, $expected, self::values($body['values'] ?? null)),
        ] + self::reason($body));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function read(RecordOperationHandlers $records, VersionedStorage $storage, OperationContext $context, array $input, ?Closure $reveal = null): array
    {
        $query = self::part($input, 'query');
        $schemaId = self::text($query, 'schema_id');
        $named = array_intersect_key($query, ['owner_ref' => true, 'record_id' => true]);
        if (count($named) !== 1) {
            throw self::invalid();
        }
        $asked = self::revealKeys($query['reveal'] ?? null);
        // A schema that is not there is told apart from a record that is not.
        self::schemaVersion($storage, $schemaId, null);

        $read = self::run($records, self::READ, $context, ['schema_id' => $schemaId, key($named) => self::text($named, (string) key($named))]);
        $record = is_array($read['record'] ?? null) ? $read['record'] : [];
        $values = is_array($record['values'] ?? null) ? $record['values'] : [];
        $encrypted = self::encryptedKeys($storage, $schemaId, (int) ($record['schema_version'] ?? 0));
        $revealed = [];
        if ($asked !== []) {
            // Only an encrypted field (or a value still sealed while a decrypt run opens its field) is revealed.
            foreach ($asked as $key) {
                if (!in_array($key, $encrypted, true) && !StorageFieldEnvelope::isEnvelope($values[$key] ?? null)) {
                    throw new ApiOperationException(StorageFieldReveal::REASON_INVALID, 422, violations: [new FieldViolation('query.reveal', StorageFieldReveal::REASON_INVALID)]);
                }
            }
            if ($reveal === null) {
                throw new ApiOperationException('access_denied', 403);
            }
            $revealed = self::guarded(static fn (): array => $reveal()->revealValues(
                $context->actorId,
                $schemaId,
                (string) ($record['record_id'] ?? ''),
                array_intersect_key($values, array_flip($asked)),
                null,
                $context->correlationId,
            ));
        }
        // No ciphertext leaves: an encrypted field answers whether it has a value, and its plaintext when revealed.
        foreach (array_unique(array_merge($encrypted, array_keys(array_filter($values, StorageFieldEnvelope::isEnvelope(...))))) as $key) {
            $key = (string) $key;
            $values[$key] = array_key_exists($key, $revealed)
                ? $revealed[$key]
                : ['encrypted' => true, 'present' => array_key_exists($key, $values) && $values[$key] !== null];
        }
        $record['values'] = self::pairs($values);

        return ['record' => $record];
    }

    /**
     * Runs the registry operation as the request's caller, under the request's correlation id.
     *
     * @param array<string, mixed> $metadata the operation's input
     * @return array<string, mixed>
     */
    private static function run(RecordOperationHandlers $records, string $operation, OperationContext $context, array $metadata): array
    {
        return self::guarded(static fn (): array => $records->handle(
            RecordOperationHandlers::descriptors()[$operation],
            new OperationContext($context->actorId, $context->correlationId, metadata: $metadata),
        ));
    }

    /**
     * What Storage answers, with its refusals as REST tells them to the caller.
     *
     * @param Closure(): array<string, mixed> $call
     * @return array<string, mixed>
     */
    private static function guarded(Closure $call): array
    {
        try {
            return $call();
        } catch (StorageValuesRejected $refusal) {
            throw new ApiOperationException($refusal->reasonCode, 422, violations: self::violations($refusal));
        } catch (StorageRejected $refusal) {
            throw self::refusal($refusal);
        } catch (AccessMutationRejected) {
            // The right Storage asks in place of the endpoint's (a person limited to spaces, a reveal) is not held.
            throw new ApiOperationException('access_denied', 403);
        } catch (Throwable $failure) {
            if (is_a($failure, StorageDataWrites::REFUSAL_CLASS)) {
                // The site's data rules (a plan's limit, a removed addon's storage): the message is the reason code.
                $code = $failure->getMessage();

                throw new ApiOperationException(preg_match('/^[a-z][a-z0-9_]{2,79}$/', $code) === 1 ? $code : 'storage_data_write_refused', 409);
            }

            throw $failure;
        }
    }

    /**
     * The refused fields as REST answers them. A key that is no legal path segment (it cannot be a field of a schema,
     * and the declared request refuses it) is left out rather than cut short: the error code still says what is wrong.
     *
     * @return list<FieldViolation>
     */
    private static function violations(StorageValuesRejected $refusal): array
    {
        $violations = [];
        foreach ($refusal->violations as $violation) {
            // A Property code may carry a place inside the value after a colon (a cell of a table): the rule is before it.
            $detail = rtrim(explode(':', (string) $violation['detail'], 2)[0], '_');
            try {
                $violations[] = new FieldViolation(
                    'body.values.' . $violation['field'],
                    $violation['rule'] === StorageValuesRejected::FIELD_INVALID && preg_match('/^[a-z][a-z0-9_]{2,79}$/', $detail) === 1
                        ? $detail
                        : $violation['rule'],
                );
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return $violations;
    }

    /** A refusal REST may tell the caller; any other fails closed as an internal error. */
    private static function refusal(StorageRejected $refusal): Throwable
    {
        [$status, $code] = self::REFUSALS[$refusal->reasonCode] ?? [$refusal instanceof StorageConflict ? 409 : null, null];
        if ($status === null) {
            return $refusal;
        }

        return new ApiOperationException($code ?? $refusal->reasonCode, $status);
    }

    /**
     * The schema version a write names: the given one, else the schema's current one. A schema that is not there is
     * storage_schema_unknown; a given version that is no longer current is refused by the write itself.
     */
    private static function schemaVersion(VersionedStorage $storage, string $schemaId, mixed $given): int
    {
        $head = $storage->connection()->table('larena_storage_schemas')->where('schema_id', $schemaId)->first();
        if (!$head instanceof stdClass) {
            throw new ApiOperationException('storage_schema_unknown', 404);
        }
        if ($given === null) {
            return (int) $head->current_version;
        }
        if (!is_int($given) || $given < 1) {
            throw self::invalid();
        }

        return $given;
    }

    /**
     * The values of a write, from key and value pairs to the field map Storage takes.
     *
     * @return array<string, mixed>
     */
    private static function values(mixed $pairs): array
    {
        if (!is_array($pairs) || !array_is_list($pairs)) {
            throw self::invalid();
        }
        $values = [];
        foreach ($pairs as $pair) {
            $key = is_array($pair) ? ($pair['key'] ?? null) : null;
            if (!is_array($pair) || !is_string($key) || $key === '' || !array_key_exists('value', $pair)) {
                throw new ApiOperationException('storage_record_values_invalid', 422);
            }
            if (array_key_exists($key, $values)) {
                // A field named twice has no one value.
                $named = preg_match('/^[A-Za-z0-9_-]{1,64}$/', $key) === 1 ? [new FieldViolation('body.values.' . $key, 'field_duplicate')] : [];

                throw new ApiOperationException('storage_record_values_invalid', 422, violations: $named);
            }
            $value = $pair['value'];
            if (self::isEnvelopeValue($value)) {
                // Ciphertext is never taken from a caller, for any field: the stored value is kept by the sign.
                $named = preg_match('/^[A-Za-z0-9_-]{1,64}$/', $key) === 1 ? [new FieldViolation('body.values.' . $key, 'encrypted_envelope_rejected')] : [];

                throw new ApiOperationException(self::ENVELOPE_REJECTED, 422, violations: $named);
            }
            if (is_array($value) && $value !== [] && !array_is_list($value)) {
                // The only object a value may be is the sign a read answers for an encrypted field.
                if (array_diff(array_keys($value), ['encrypted', 'present']) !== [] || ($value['encrypted'] ?? null) !== true) {
                    throw new ApiOperationException('storage_record_values_invalid', 422);
                }
                $value = new EncryptedValueSign();
            }
            $values[$key] = $value;
        }

        return $values;
    }

    /**
     * The values of a write with the encrypted fields the caller does not change: a field of the schema that is
     * encrypted and not sent, and a field sent back as its sign, take the stored value of the version the update
     * expects (its envelope, which Storage opens and seals again unchanged), or nothing when it has none. A sign for a
     * field the schema has not is left to be refused as an unknown field; one for a field that is not encrypted is
     * refused here. $recordId null: a create, nothing stored to keep.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function withKept(VersionedStorage $storage, string $schemaId, int $schemaVersion, ?string $recordId, int $expectedRevision, #[\SensitiveParameter] array $values): array
    {
        $signed = array_keys(array_filter($values, static fn (mixed $value): bool => $value instanceof EncryptedValueSign));
        try {
            $fields = $storage->schemaVersion(new StorageSchemaVersionRef($schemaId, $schemaVersion))->fields;
        } catch (StorageRejected) {
            // The write refuses a schema version that is not there, in its own order; a sign names no value meanwhile.
            return array_map(static fn (mixed $value): mixed => $value instanceof EncryptedValueSign ? null : $value, $values);
        }
        $known = array_filter(array_map(static fn (array $field): mixed => $field['key'] ?? null, $fields), 'is_string');
        $encrypted = StorageEncryptionPolicy::encryptedKeys($fields);
        $stored = [];
        if ($recordId !== null) {
            $json = $storage->connection()->table('larena_storage_record_versions')
                ->where('schema_id', $schemaId)->where('record_id', $recordId)->where('revision', $expectedRevision)->value('values_json');
            $decoded = is_string($json) ? json_decode($json, true) : null;
            $stored = is_array($decoded) ? $decoded : [];
        }
        foreach ($signed as $key) {
            $key = (string) $key;
            if (!in_array($key, $known, true)) {
                $values[$key] = null;
                continue;
            }
            if (!in_array($key, $encrypted, true) && !StorageFieldEnvelope::isEnvelope($stored[$key] ?? null)) {
                $named = preg_match('/^[A-Za-z0-9_-]{1,64}$/', $key) === 1 ? [new FieldViolation('body.values.' . $key, self::SIGN_UNEXPECTED)] : [];

                throw new ApiOperationException('storage_record_values_invalid', 422, violations: $named);
            }
            unset($values[$key]);
        }
        foreach (array_unique(array_merge($encrypted, $signed)) as $key) {
            $key = (string) $key;
            if (!array_key_exists($key, $values) && in_array($key, $known, true) && array_key_exists($key, $stored) && $stored[$key] !== null) {
                $values[$key] = $stored[$key];
            }
        }

        return $values;
    }

    /**
     * An encryption envelope, as the object or as its JSON text: told by the strict structure the envelope's own
     * parser accepts (its members and nothing else, the format, the algorithm, the key id, the lengths), so a text
     * that mentions an envelope, or looks like one and is not, is a text.
     */
    private static function isEnvelopeValue(mixed $value): bool
    {
        if (is_string($value)) {
            if (!str_contains($value, StorageFieldEnvelope::MARKER) || !str_starts_with(ltrim($value), '{')) {
                return false;
            }
            $value = json_decode($value, true);
        }
        if (!StorageFieldEnvelope::isEnvelope($value)) {
            return false;
        }
        try {
            StorageFieldEnvelope::fromValue($value);
        } catch (StorageRejected) {
            return false;
        }

        return true;
    }

    /**
     * The encrypted fields of a schema version; none when it cannot be read.
     *
     * @return list<string>
     */
    private static function encryptedKeys(VersionedStorage $storage, string $schemaId, int $schemaVersion): array
    {
        try {
            return $schemaVersion < 1 ? [] : StorageEncryptionPolicy::encryptedKeys($storage->schemaVersion(new StorageSchemaVersionRef($schemaId, $schemaVersion))->fields);
        } catch (StorageRejected) {
            return [];
        }
    }

    /**
     * The fields a read asks to reveal (`reveal`: field keys, comma-separated), each once.
     *
     * @return list<string>
     */
    private static function revealKeys(mixed $given): array
    {
        if ($given === null) {
            return [];
        }
        $keys = is_string($given) ? explode(',', $given) : null;
        if ($keys === null || count($keys) > 50 || count(array_unique($keys)) !== count($keys)
            || array_filter($keys, static fn (string $key): bool => preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key) !== 1) !== []) {
            throw self::invalid();
        }

        return $keys;
    }

    /**
     * Stored values as key and value pairs, by key. A list of plain values stays a list, the sign of an encrypted field
     * (`{encrypted, present}`, put by read()) stays an object; any other structured value travels as its JSON text.
     *
     * @param array<array-key, mixed> $values
     * @return list<array{key: string, value: mixed}>
     */
    private static function pairs(array $values): array
    {
        ksort($values);
        $pairs = [];
        foreach ($values as $key => $value) {
            $plainList = is_array($value) && array_is_list($value)
                && array_filter($value, static fn (mixed $item): bool => !is_scalar($item) && $item !== null) === [];
            $sign = is_array($value) && array_keys($value) === ['encrypted', 'present'];
            if (!is_scalar($value) && $value !== null && !$plainList && !$sign) {
                $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }
            $pairs[] = ['key' => (string) $key, 'value' => $value];
        }

        return $pairs;
    }

    /**
     * @param array<string, mixed> $body
     * @return array{reason?: string}
     */
    private static function reason(array $body): array
    {
        $reason = $body['reason'] ?? null;
        if ($reason !== null && !is_string($reason)) {
            throw self::invalid();
        }

        return $reason === null ? [] : ['reason' => $reason];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function part(array $input, string $location): array
    {
        $part = $input[$location] ?? null;

        /** @var array<string, mixed> */
        return is_array($part) ? $part : [];
    }

    /** @param array<array-key, mixed> $from */
    private static function text(array $from, string $key): string
    {
        $value = $from[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw self::invalid();
        }

        return $value;
    }

    private static function invalid(): ApiOperationException
    {
        return new ApiOperationException('request_invalid', 422);
    }
}
