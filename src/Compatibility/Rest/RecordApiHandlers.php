<?php

declare(strict_types=1);

namespace Larena\Storage\Compatibility\Rest;

use Closure;
use InvalidArgumentException;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Auth\Runtime\TokenOperationPolicy;
use Larena\Auth\ValueObjects\EntryObject;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Rest\Contracts\FieldViolation;
use Larena\Rest\Contracts\OperationContextMetadata;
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
use Larena\Storage\PackageSchemas\PackageSchemaRights;
use Larena\Storage\Runtime\StorageTransaction;
use Larena\Storage\Sites\AccessWorkingSites;
use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\SitePage\SitePageSpaces;
use Larena\Storage\SitePage\SpaceRecordArea;
use stdClass;
use Throwable;

/**
 * The records of a schema over the administration API: create, read, update (PUT, the values as a whole, and PATCH,
 * only the fields sent), and the screen of a schema's records —
 * list, history, archive and restore (`api.yaml`, /api/v1/admin/storage/…), for a schema of any package. An outside system reaches them with a bearer token on the token API, as its subject: Access decides for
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
 * stale revision, a taken owner ref, a schema version that is no longer current, an archived record that is changed
 * (storage_record_archived: only unarchive writes it) or a record of an archived space, 422 for values the schema refuses
 * and for a reason that is missing or unfit, 503 storage_record_busy when another change holds the record: nothing is
 * written, and the same request, its Idempotency-Key included, may be sent again.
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
 *
 * A list and a history answer values as a read does without `reveal`: an encrypted field is its sign, in every record
 * of a page and in every version of a history (a version's envelope is ciphertext, which never leaves). A history gives
 * its values only to a person who reads the record; to anyone else `values` is an empty list. A refused query
 * names what is wrong in `error.details.violations` (`query.sort`, `query.search_fields`, …; `body.sort` for a list
 * asked with its conditions in the body).
 */
final class RecordApiHandlers
{
    public const CREATE = RecordOperationHandlers::CREATE;

    public const UPDATE = RecordOperationHandlers::UPDATE;

    /**
     * A partial update (PATCH): a REST operation of its own that runs the registry update (its handler reference is
     * UPDATE), with the same right and the same Audit event.
     */
    public const PATCH = 'storage.record.patch';

    public const READ = RecordOperationHandlers::READ;

    public const LIST = RecordOperationHandlers::LIST;

    /**
     * The list with its conditions in the body (POST): a REST operation of its own that runs the registry list (its
     * handler reference is LIST), so that what is searched for stays out of the address and of web server logs.
     */
    public const QUERY = 'storage.record.query';

    public const HISTORY = RecordOperationHandlers::HISTORY;

    public const ARCHIVE = RecordOperationHandlers::ARCHIVE;

    public const UNARCHIVE = RecordOperationHandlers::UNARCHIVE;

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
        // The schema's admin screen only reads (StorageSchemaScreens `readonly`, T-040): no write of its records here.
        'storage_schema_readonly' => [403, null],
        'storage_record_schema_not_current' => [409, null],
        // The record lies in an archived space: it is written again once the space is restored.
        SitePageSpaces::ARCHIVED => [409, null],
        // The record is archived: only its restore (unarchive) writes it (RecordWriteRules).
        RecordWriteRules::ARCHIVED_RECORD => [409, null],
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
        // A list's search (StorageRecordSearch).
        'storage_record_search_schema_unknown' => [404, 'storage_schema_unknown'],
        'storage_schema_unknown' => [404, null],
        // The package that owns the schema has not named the right this takes: until it does, one who works in every site.
        PackageSchemaRights::UNDECLARED => [403, null],
        // Access is older than this Storage: nobody's records until it is brought up.
        AccessWorkingSites::UNAVAILABLE => [409, null],
        DatabaseStorageRecordSearch::NOT_READY => [409, null],
        'storage_record_list_area_too_large' => [422, null],
        // Another change holds what this one needs: nothing is written, the same request may be sent again.
        StorageTransaction::BUSY => [503, null],
    ];

    /** A refused query of a list or a history => the parameter it names (`error.details.violations`), and the code shown. */
    private const QUERY_REFUSALS = [
        'storage_record_search_invalid' => ['query.page', 'storage_record_list_invalid'],
        'storage_record_search_text_invalid' => ['query.search', 'storage_record_list_invalid'],
        'storage_record_search_text_field_invalid' => ['query.search_fields', 'storage_record_list_invalid'],
        StorageEncryptionPolicy::SEARCH_UNSUPPORTED => ['query.search_fields', StorageEncryptionPolicy::SEARCH_UNSUPPORTED],
        'storage_record_search_fields_required' => ['query.search_fields', 'storage_record_search_fields_required'],
        'storage_record_search_sort_not_allowed' => ['query.sort', 'storage_record_list_invalid'],
        'storage_record_search_sortable_invalid' => ['query.sort', 'storage_record_list_invalid'],
        'storage_workbench_record_sort_invalid' => ['query.sort', 'storage_record_list_invalid'],
        'storage_workbench_record_search_invalid' => ['query.search', 'storage_record_list_invalid'],
        DatabaseStorageRecordSearch::REFERENCE_FIELD_INVALID => ['query.ref_field', 'storage_record_list_invalid'],
        DatabaseStorageRecordSearch::REFERENCE_RECORD_INVALID => ['query.ref_record', 'storage_record_list_invalid'],
        DatabaseStorageRecordSearch::REFERENCE_RECORDS_INVALID => ['query.ref_records', 'storage_record_list_invalid'],
        RecordOperationHandlers::FILTER_FIELD_INVALID => ['query.filter_field', 'storage_record_list_invalid'],
        RecordOperationHandlers::FILTER_FIELD_UNSUPPORTED => ['query.filter_field', 'storage_record_list_invalid'],
        StorageEncryptionPolicy::FILTER_UNSUPPORTED => ['query.filter_field', StorageEncryptionPolicy::FILTER_UNSUPPORTED],
        RecordOperationHandlers::FILTER_VALUE_INVALID => ['query.filter_value', 'storage_record_list_invalid'],
        DatabaseStorageRecordSearch::ALSO_RECORD_IDS_INVALID => ['query.also_record_ids', 'storage_record_list_invalid'],
        'storage_record_history_invalid' => ['query.before', 'storage_record_history_invalid'],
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
            // PUT and PATCH share the registry update; REST's descriptor names the endpoint that was called.
            static fn (array $input, OperationDescriptor $descriptor, OperationContext $context): array => self::update($records(), $storage(), $context, $input, $descriptor->name === self::PATCH),
        );
        $handlers->register(
            self::READ,
            static fn (array $input, OperationDescriptor $descriptor, OperationContext $context): array => self::read($records(), $storage(), $context, $input, $reveal),
        );
        $handlers->register(
            self::LIST,
            // GET and POST …/query share the registry list; REST's descriptor names the endpoint that was called.
            static fn (array $input, OperationDescriptor $descriptor, OperationContext $context): array => self::listRecords($records(), $storage(), $context, $input, $descriptor->name === self::QUERY ? 'body' : 'query'),
        );
        $handlers->register(
            self::HISTORY,
            static fn (array $input, OperationDescriptor $descriptor, OperationContext $context): array => self::history($records(), $storage(), $context, $input),
        );
        foreach ([self::ARCHIVE, self::UNARCHIVE] as $operation) {
            $handlers->register(
                $operation,
                static fn (array $input, OperationDescriptor $descriptor, OperationContext $context): array => self::transition($records(), $storage(), $operation, $context, $input),
            );
        }
    }

    /**
     * A page of the schema's current records: `state` active (default), archived or all; `search` in `search_fields`
     * (comma-separated; every text field of the schema that is not encrypted when not named); `sort` up to three keys
     * `field[:asc|:desc]` (a field of the schema or `_created_at`); `page` and `limit` (at most 100); `ref_field` with
     * `ref_record`: only the records whose record@1 field of that key names that record; `filter_field` with
     * `filter_value`: only the records whose field of that key equals the value (an ИНН by its digits);
     * `also_record_ids` (a list of 1–200 record ids): those records as well as the search's matches, or alone; `ref_records` (a list of
     * 1–100 record ids) in the place of `ref_record`: the records naming any of them, with `ref_counts` for each.
     *
     * @param array<string, mixed> $input
     * @param 'query'|'body' $part where the request carries the conditions
     * @return array<string, mixed>
     */
    private static function listRecords(RecordOperationHandlers $records, VersionedStorage $storage, OperationContext $context, array $input, string $part): array
    {
        $query = self::part($input, $part);
        $schemaId = self::text($query, 'schema_id');
        self::reachable($records, $context, $schemaId);
        $metadata = [
            'schema_id' => $schemaId,
            'state' => $query['state'] ?? 'active',
            'page' => self::number($query, 'page', 1),
            'limit' => self::number($query, 'limit', RecordOperationHandlers::LIST_PAGE),
        ];
        if (array_key_exists('search', $query)) {
            $metadata['search'] = self::text($query, 'search');
        }
        if (array_key_exists('search_fields', $query)) {
            $metadata['search_fields'] = explode(',', self::text($query, 'search_fields'));
        }
        // Only the records whose record@1 field `ref_field` names `ref_record`, and those whose field `filter_field`
        // equals `filter_value` (normalized by the field's type): each pair both or neither, checked by Storage.
        foreach (['ref_field', 'ref_record', 'filter_field', 'filter_value'] as $key) {
            if (array_key_exists($key, $query)) {
                $metadata[$key] = is_string($query[$key]) ? $query[$key] : throw self::invalid();
            }
        }
        // The records found elsewhere that join the search's matches (search OR id): checked by Storage.
        if (array_key_exists('also_record_ids', $query)) {
            $metadata['also_record_ids'] = $query['also_record_ids'];
        }
        // Several records in the place of `ref_record`: checked by Storage.
        if (array_key_exists('ref_records', $query)) {
            $metadata['ref_records'] = $query['ref_records'];
        }
        $sort = [];
        foreach (isset($query['sort']) ? explode(',', self::text($query, 'sort')) : [] as $key) {
            [$field, $direction] = array_pad(explode(':', $key, 2), 2, 'asc');
            $sort[] = ['field' => $field, 'direction' => $direction];
        }
        $metadata['sort'] = $sort;
        self::schemaVersion($storage, $schemaId, null);

        $page = self::queried(static fn (): array => self::run($records, self::LIST, $context, $metadata), $part);
        $listed = [];
        foreach (is_array($page['records'] ?? null) ? $page['records'] : [] as $record) {
            $record['values'] = self::pairs(self::signed($storage, $schemaId, (int) ($record['schema_version'] ?? 0), is_array($record['values'] ?? null) ? $record['values'] : []));
            $listed[] = $record;
        }
        $page['records'] = $listed;

        return $page;
    }

    /**
     * Whether what the caller came in with reaches the reading of records: a token lists it among its operations, a
     * session has no list. Access is asked about the person besides; this only narrows. What cannot be told is a no.
     */
    private static function entryReadsRecords(OperationContext $context): bool
    {
        $entry = $context->metadata[OperationContextMetadata::AUTHENTICATED_ACTOR] ?? null;
        if ($entry === null) {
            return true;
        }
        if (!class_exists(TokenOperationPolicy::class) || !$entry instanceof EntryObject) {
            return false;
        }
        $grant = TokenOperationPolicy::grantOf($entry);

        return $grant === null || in_array('storage.record.read', $grant['operations'], true);
    }

    /**
     * The record's saved versions newest first: `before` (a revision; the page's `before` continues it) and `limit`.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function history(RecordOperationHandlers $records, VersionedStorage $storage, OperationContext $context, array $input): array
    {
        $query = self::part($input, 'query');
        $schemaId = self::text($query, 'schema_id');
        self::reachable($records, $context, $schemaId);
        $metadata = [
            'schema_id' => $schemaId,
            'record_id' => self::text(self::part($input, 'path'), 'record_id'),
            'limit' => self::number($query, 'limit', RecordOperationHandlers::LIST_PAGE),
            RecordOperationHandlers::NAMES_ONLY => !self::entryReadsRecords($context),
        ];
        if (array_key_exists('before', $query)) {
            $metadata['before'] = self::number($query, 'before', 0);
        }
        self::schemaVersion($storage, $schemaId, null);

        $page = self::queried(static fn (): array => self::run($records, self::HISTORY, $context, $metadata));
        $versions = [];
        foreach (is_array($page['versions'] ?? null) ? $page['versions'] : [] as $version) {
            // The operation answers an encrypted field as its sign already, and no values to a caller who is given none.
            $version['values'] = self::pairs(is_array($version['values'] ?? null) ? $version['values'] : []);
            $versions[] = $version;
        }
        $page['versions'] = $versions;

        return $page;
    }

    /**
     * Archives (`storage.record.archive`) or restores (`storage.record.unarchive`) the record at `expected_revision`,
     * for the `reason` given.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function transition(RecordOperationHandlers $records, VersionedStorage $storage, string $operation, OperationContext $context, array $input): array
    {
        $body = self::part($input, 'body');
        $schemaId = self::text($body, 'schema_id');
        self::reachable($records, $context, $schemaId, $operation);
        $expected = $body['expected_revision'] ?? null;
        if (!is_int($expected) || $expected < 1) {
            throw self::invalid();
        }
        $reason = $body['reason'] ?? null;
        if (!is_string($reason)) {
            throw new ApiOperationException('storage_record_reason_required', 422, violations: [new FieldViolation('body.reason', 'required')]);
        }
        self::schemaVersion($storage, $schemaId, null);

        return self::run($records, $operation, $context, [
            'schema_id' => $schemaId,
            'record_id' => self::text(self::part($input, 'path'), 'record_id'),
            'expected_revision' => $expected,
            'reason' => $reason,
        ]);
    }

    /**
     * A list's or a history's refusal of its query, with the parameter it names; any other as run() tells it.
     *
     * @param Closure(): array<string, mixed> $call
     * @param 'query'|'body' $part where the request carried the parameters
     * @return array<string, mixed>
     */
    private static function queried(Closure $call, string $part = 'query'): array
    {
        try {
            return $call();
        } catch (StorageRejected $refusal) {
            // run() lets through, as they are, the refusals it does not answer itself: a query's among them.
            [$path, $code] = self::QUERY_REFUSALS[$refusal->reasonCode] ?? [null, null];
            if ($path === null) {
                throw $refusal;
            }
            $path = $part . substr($path, strlen('query'));

            throw new ApiOperationException($code, 422, violations: [new FieldViolation($path, $refusal->reasonCode === $code ? 'invalid' : $refusal->reasonCode)]);
        }
    }

    /**
     * A listed record's values as a read answers them without `reveal`: each encrypted field of the schema version (and any value still
     * sealed) as its sign, never its envelope.
     *
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private static function signed(VersionedStorage $storage, string $schemaId, int $schemaVersion, array $values): array
    {
        $encrypted = self::encryptedKeys($storage, $schemaId, $schemaVersion);
        foreach (array_unique(array_merge($encrypted, array_keys(array_filter($values, StorageFieldEnvelope::isEnvelope(...))))) as $key) {
            $key = (string) $key;
            $values[$key] = ['encrypted' => true, 'present' => array_key_exists($key, $values) && $values[$key] !== null];
        }

        return $values;
    }

    /** @param array<array-key, mixed> $from a query's number, sent as its digits; $default when not sent */
    private static function number(array $from, string $key, int $default): int
    {
        if (!array_key_exists($key, $from)) {
            return $default;
        }
        $value = $from[$key];
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || preg_match('/\A[1-9][0-9]{0,17}\z/', $value) !== 1) {
            throw self::invalid();
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function create(RecordOperationHandlers $records, VersionedStorage $storage, OperationContext $context, array $input): array
    {
        $body = self::part($input, 'body');
        $schemaId = self::text($body, 'schema_id');
        self::reachable($records, $context, $schemaId, 'storage.record.create');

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
     * An update (PUT): the values sent are the next version's values as a whole. A partial update (PATCH, $partial):
     * only the fields sent change, each replaced as a whole (a list by the list sent), and every other field keeps
     * the value of the version the update expects; a field sent with no value is cleared, as in PUT.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function update(RecordOperationHandlers $records, VersionedStorage $storage, OperationContext $context, array $input, bool $partial = false): array
    {
        $body = self::part($input, 'body');
        $schemaId = self::text($body, 'schema_id');
        self::reachable($records, $context, $schemaId, 'storage.record.update');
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
        $values = self::values($body['values'] ?? null);
        if ($partial) {
            if ($values === []) {
                // Nothing to change: a partial update names at least one field.
                throw new ApiOperationException('request_invalid', 422, violations: [new FieldViolation('body.values', 'values_empty')]);
            }
            $values = self::withCurrent($storage, $schemaId, $schemaVersion, $recordId, $expected, $values);
        }

        return self::run($records, self::UPDATE, $context, [
            'schema_id' => $schemaId,
            'schema_version' => $schemaVersion,
            'owner_ref' => $ownerRef,
            'record_id' => $recordId,
            'expected_revision' => $expected,
            'values' => self::withKept($storage, $schemaId, $schemaVersion, $recordId, $expected, $values),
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
        self::reachable($records, $context, $schemaId);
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
     * Through another server's short token a schema its package did not open is refused first, before the schema's head
     * or a record is looked up (T-039): the answer (403 access_denied) is the same whether the schema or the record is
     * there or not, so a closed schema tells such a caller nothing about what it holds.
     */
    private static function reachable(RecordOperationHandlers $records, OperationContext $context, string $schemaId, string $operation = RecordOperationHandlers::READ): void
    {
        self::guarded(static function () use ($records, $context, $schemaId, $operation): array {
            $records->assertSchemaReachable($context->actorId, $schemaId, $operation);

            return [];
        });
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
            return StorageTransaction::told($call);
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
        $stored = $recordId === null ? [] : self::stored($storage, $schemaId, $recordId, $expectedRevision);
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
     * A partial update's values: the fields sent, over the values of the version the update expects. A field of the
     * schema version that is not sent keeps its stored value as it is (an encrypted one its envelope, which Storage
     * opens and seals again unchanged); a field sent replaces it as a whole, and one sent with no value clears it. A
     * stored value of a field the schema version has not is not carried (it would be refused as an unknown field the
     * caller never sent). An expected revision that is not the record's (stale or not there) carries what it holds,
     * if anything, and the write refuses it as a revision conflict.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function withCurrent(VersionedStorage $storage, string $schemaId, int $schemaVersion, string $recordId, int $expectedRevision, #[\SensitiveParameter] array $values): array
    {
        try {
            $fields = $storage->schemaVersion(new StorageSchemaVersionRef($schemaId, $schemaVersion))->fields;
        } catch (StorageRejected) {
            // The write refuses a schema version that is not there, in its own order.
            return $values;
        }
        $known = array_filter(array_map(static fn (array $field): mixed => $field['key'] ?? null, $fields), 'is_string');

        return $values + array_intersect_key(self::stored($storage, $schemaId, $recordId, $expectedRevision), array_flip($known));
    }

    /**
     * The stored values of one version of a record; none when it is not there.
     *
     * @return array<string, mixed>
     */
    private static function stored(VersionedStorage $storage, string $schemaId, string $recordId, int $revision): array
    {
        $json = $storage->connection()->table('larena_storage_record_versions')
            ->where('schema_id', $schemaId)->where('record_id', $recordId)->where('revision', $revision)->value('values_json');
        $decoded = is_string($json) ? json_decode($json, true) : null;

        /** @var array<string, mixed> */
        return is_array($decoded) && ($decoded === [] || !array_is_list($decoded)) ? $decoded : [];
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
