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
use Larena\Storage\Contracts\VersionedStorage;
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
 */
final class RecordApiHandlers
{
    public const CREATE = RecordOperationHandlers::CREATE;

    public const UPDATE = RecordOperationHandlers::UPDATE;

    public const READ = RecordOperationHandlers::READ;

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
        'invalid_input' => [422, 'request_invalid'],
    ];

    /**
     * @param Closure(): RecordOperationHandlers $records resolved lazily so registering at boot touches no database
     * @param Closure(): VersionedStorage $storage resolved lazily as well
     */
    public static function register(OperationHandlerRegistry $handlers, Closure $records, Closure $storage): void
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
            static fn (array $input, OperationDescriptor $descriptor, OperationContext $context): array => self::read($records(), $storage(), $context, $input),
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

        return self::run($records, self::CREATE, $context, [
            'schema_id' => $schemaId,
            'schema_version' => self::schemaVersion($storage, $schemaId, $body['schema_version'] ?? null),
            'owner_ref' => self::text($body, 'owner_ref'),
            'values' => self::values($body['values'] ?? null),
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
            'values' => self::values($body['values'] ?? null),
        ] + self::reason($body));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function read(RecordOperationHandlers $records, VersionedStorage $storage, OperationContext $context, array $input): array
    {
        $query = self::part($input, 'query');
        $schemaId = self::text($query, 'schema_id');
        $named = array_intersect_key($query, ['owner_ref' => true, 'record_id' => true]);
        if (count($named) !== 1) {
            throw self::invalid();
        }
        // A schema that is not there is told apart from a record that is not.
        self::schemaVersion($storage, $schemaId, null);

        $read = self::run($records, self::READ, $context, ['schema_id' => $schemaId, key($named) => self::text($named, (string) key($named))]);
        $record = is_array($read['record'] ?? null) ? $read['record'] : [];
        $record['values'] = self::pairs(is_array($record['values'] ?? null) ? $record['values'] : []);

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
        try {
            return $records->handle(
                RecordOperationHandlers::descriptors()[$operation],
                new OperationContext($context->actorId, $context->correlationId, metadata: $metadata),
            );
        } catch (StorageValuesRejected $refusal) {
            throw new ApiOperationException($refusal->reasonCode, 422, violations: self::violations($refusal));
        } catch (StorageRejected $refusal) {
            throw self::refusal($refusal);
        } catch (AccessMutationRejected) {
            // The right Storage asks in place of the endpoint's (a person limited to spaces) is not held.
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
            $values[$key] = $pair['value'];
        }

        return $values;
    }

    /**
     * Stored values as key and value pairs, by key. A list of plain values stays a list; any other structured value
     * (an encrypted field's envelope among them) travels as its JSON text.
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
            if (!is_scalar($value) && $value !== null && !$plainList) {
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
