<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\Runtime\MachineSubjectCeiling;
use Larena\Access\Runtime\ShownRight;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Contracts\OperationProposalHandler;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Core\Enums\OperationRiskClass;
use Larena\Storage\Contracts\StorageRecordSearch;
use Larena\Storage\Contracts\StorageRecordSearchQuery;
use Larena\Storage\Contracts\StorageRecordVersion;
use Larena\Storage\Contracts\StorageRecordVersionRef;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Contracts\VersionedStorage;
use Larena\Storage\Encryption\StorageEncryptionPolicy;
use Larena\Storage\Encryption\StorageFieldCipher;
use Larena\Storage\Encryption\StorageFieldEnvelope;
use Larena\Storage\Encryption\StorageFieldSealer;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\ShortTokenSchemas;
use Larena\Storage\SchemaEvolution\SchemaDefinitionNormalizer;
use Larena\Storage\SitePage\SpaceAreaRecordAuthorizer;
use Larena\Storage\SitePage\SpaceRecordArea;
use Larena\Storage\Sites\OperationSites;
use Larena\Storage\View\StorageViewProjector;
use stdClass;
use Throwable;

/**
 * Record create, update and read as registry operations, over the versioned storage
 * contract. An update is a compare-and-swap on the revision the caller read; the optional `reason` of a create or an
 * update goes to the Audit event, and a schema whose changes need a reason refuses an update without one
 * (storage_record_reason_required).
 *
 * A field sent with no value — `null`, an empty or blank string, an empty list — is a field without a value, as in the
 * admin's card and on every other way in (SchemaDefinitionNormalizer::isEmptyValue(), where the versioned storage
 * normalizes the values): it is left out of the written version, so an update clears it, and a required one is refused
 * as storage_record_required_field_missing. A field the schema has not is refused whatever its value. Values still replace
 * the record's values as a whole (a field that is not named loses its value too). A write whose every field is sent
 * empty leaves the record without values (a schema with a required field refuses it); a write that names no field at
 * all is refused as before (invalid_input).
 *
 * A partial update over REST (PATCH, RecordApiHandlers) is this same `storage.record.update`, with the same right, area
 * check and Audit event: REST puts the fields the caller did not send back from the revision read before it runs it,
 * so the update here still gets the next version's values as a whole.
 *
 * A read (`storage.record.read`) gives the current version of one record of any schema, a package's own included, by
 * its owner ref or by its id: the values as stored (an encrypted field stays its envelope), the revision an update
 * names, whether the record is in the archive, and when and by whom that version was written. A record that is not
 * there is storage_record_unknown. A write answers when its version was written (`updated_at`, as the read's).
 *
 * The screen of a schema's records (T-039, the Larena server's «Clients» over REST) adds four more:
 *
 * - `storage.record.list`: a page of the schema's current records (StorageRecordSearch: the витрина the admin's lists
 *   read), active, archived or all, searched by a part of the text in the schema's text fields, sorted, by page
 *   number. Needs `storage.record.list` and `storage.record.read`, as the search asks.
 * - `storage.record.history`: the record's saved versions newest first (VersionedStorage::readRecordHistory(), the
 *   right `storage.record.history.read`), each with the fields it changed (`changed`, names only). The values of a
 *   version (`values`) are given to a person who reads the record (`storage.record.read`, in their area), an encrypted
 *   field as the sign of whether it has a value; to anyone else, a machine subject included, `values` is empty. Why a
 *   version was made is given to whoever reads the record: the `reason` of the version's Audit event, read for the
 *   whole page in one query by the versions' correlation ids (null when none was given, the event is no longer kept,
 *   or the caller does not read the record). The reason is not a column of the versions: it lives in Audit, as the
 *   admin's «История» reads it.
 * - `storage.record.archive` and `storage.record.unarchive`: VersionedStorage::transition() `delete` / `restore` at
 *   the revision the caller read, as the admin's card of a package schema archives (StorageSchemaRecords::archive());
 *   Storage asks `storage.record.delete` / `storage.record.restore` (critical) and writes `storage.record.deleted` /
 *   `.restored` with the reason, which is required here. A record already archived is not archived again
 *   (storage_record_already_archived), one that is not archived is not restored (storage_record_not_archived); a
 *   record of an admin storage, which keeps its state in the reserved field, is archived in the admin's Storage section
 *   (storage_record_transition_unavailable).
 *
 * A person limited to spaces (stage «Э1», SpaceRecordArea) writes here as in the workbench: the right narrowed as
 * SpaceAreaRecordAuthorizer narrows it, an update only of a record of their area, and the written record kept in it,
 * checked after the write inside the write's transaction, so a refused write leaves nothing. They read a record of
 * their area only; another is not there for them. Their list holds the records of their area only, and their history,
 * archive and restore reach a record of it only.
 */
final readonly class RecordOperationHandlers implements OperationProposalHandler
{
    /** The most ids of `also_record_ids`, as api.yaml declares them; the search itself takes more from a package's code. */
    private const MAX_ALSO_RECORD_IDS = 200;

    public const CREATE = 'storage.record.create';
    public const UPDATE = 'storage.record.update';
    public const READ = 'storage.record.read';
    public const LIST = 'storage.record.list';
    public const HISTORY = 'storage.record.history';
    /** Metadata of a history: true where the caller is given the names of the changed fields alone. It only narrows. */
    public const NAMES_ONLY = 'names_only';
    public const ARCHIVE = 'storage.record.archive';
    public const UNARCHIVE = 'storage.record.unarchive';

    /** A list's states: the active records (the default), the archive, or both. */
    public const LIST_STATES = ['active', 'archived', 'all'];

    /** The records one list page holds unless the caller asks for fewer, and the most it holds. */
    public const LIST_PAGE = 20;
    public const LIST_LIMIT = 100;

    /** A list's field filter (`filter_field`): no field of the schema, or sent without its value. */
    public const FILTER_FIELD_INVALID = 'storage_record_list_filter_field_invalid';
    /** A list's field filter (`filter_field`): a field whose type takes no equality filter (a link, formatted text…). */
    public const FILTER_FIELD_UNSUPPORTED = 'storage_record_list_filter_field_unsupported';
    /** A list's field filter (`filter_value`): a value the field's type refuses (no ИНН), empty, or sent without a field. */
    public const FILTER_VALUE_INVALID = 'storage_record_list_filter_value_invalid';

    /** The Audit events a version is written with, which carry its reason. */
    private const CHANGE_EVENTS = ['storage.record.created', 'storage.record.updated', 'storage.record.deleted', 'storage.record.restored', 'storage.record.imported'];

    /** The field types a list's text is looked for in when the caller names none (StorageRecordSearch's own). */
    private const TEXT_TYPES = ['string', 'text'];

    /** @param (Closure(): DatabaseLocalizedValues)|null $translations what a record's next revision keeps; without it, none */
    public function __construct(
        private VersionedStorage $storage,
        private ?Closure $translations = null,
        // The area of a person limited to spaces; without it nobody is limited.
        private ?SpaceRecordArea $area = null,
        // The write and its area check in one transaction; without it, the caller's (the operation runtime's).
        private ?ConnectionInterface $database = null,
        /** @var (Closure(): StorageRecordSearch)|null the list's search; without it the list is unavailable */
        private ?Closure $search = null,
        // Through another server's short token only the schemas their packages opened are reached (T-039).
        private ShortTokenSchemas $shortTokenSchemas = new ShortTokenSchemas(),
        /** @var (Closure(string): bool)|null whether a schema's admin screen only reads (T-040); without it none does */
        private ?Closure $readonlySchemas = null,
        // A person who works in one site: the operation's targets are of that site.
        private OperationSites $sites = new OperationSites(),
        // Whether the caller of a history reads the record; without it nobody does, and a history holds no values.
        private ?ActorOperationAuthorizer $authorizer = null,
        /** @var (Closure(): StorageFieldSealer)|null opens the encrypted values a history compares; without it a new envelope is a changed field */
        private ?Closure $sealer = null,
    ) {
    }

    /**
     * Refuses a schema closed to the caller's short token before anything about the schema or its records is read
     * (T-039): through such a token a closed schema answers the same refusal whether it, or a record in it, exists.
     *
     * @param string $operation the operation the caller asks for: a package's schema takes the right its package named for it
     * @throws \Larena\Access\Exceptions\AccessMutationRejected storage_schema_closed_to_short_token
     */
    public function assertSchemaReachable(string $actor, string $schemaId, string $operation = self::READ): void
    {
        $this->shortTokenSchemas->assertReachable($actor, $schemaId, OperationSites::actionOf($operation));
    }

    /**
     * @return array<string, OperationDescriptor>
     */
    public static function descriptors(): array
    {
        return [
            'storage.record.create' => new OperationDescriptor(
                name: 'storage.record.create',
                executionMode: OperationExecutionMode::Sync,
                accessScope: 'storage.record.create',
                auditEvent: 'storage.record.created',
                idempotencyKey: 'owner_ref',
                transactional: true,
                riskClass: OperationRiskClass::Change,
                reversible: true,
            ),
            'storage.record.update' => new OperationDescriptor(
                name: 'storage.record.update',
                executionMode: OperationExecutionMode::Sync,
                accessScope: 'storage.record.update',
                auditEvent: 'storage.record.updated',
                idempotencyKey: 'record_id',
                transactional: true,
                riskClass: OperationRiskClass::Change,
                reversible: true,
            ),
            self::READ => new OperationDescriptor(
                name: self::READ,
                executionMode: OperationExecutionMode::Sync,
                accessScope: 'storage.record.read',
                riskClass: OperationRiskClass::Read,
                reversible: true,
            ),
            self::LIST => new OperationDescriptor(
                name: self::LIST,
                executionMode: OperationExecutionMode::Sync,
                accessScope: 'storage.record.list',
                riskClass: OperationRiskClass::Read,
                reversible: true,
            ),
            self::HISTORY => new OperationDescriptor(
                name: self::HISTORY,
                executionMode: OperationExecutionMode::Sync,
                accessScope: VersionedStorage::HISTORY_READ_OPERATION,
                riskClass: OperationRiskClass::Read,
                reversible: true,
            ),
            // The access codes Storage asks for the transition itself (critical): nothing here narrows them.
            self::ARCHIVE => new OperationDescriptor(
                name: self::ARCHIVE,
                executionMode: OperationExecutionMode::Sync,
                accessScope: 'storage.record.delete',
                auditEvent: 'storage.record.deleted',
                idempotencyKey: 'record_id',
                transactional: true,
                riskClass: OperationRiskClass::Change,
                reversible: true,
            ),
            self::UNARCHIVE => new OperationDescriptor(
                name: self::UNARCHIVE,
                executionMode: OperationExecutionMode::Sync,
                accessScope: 'storage.record.restore',
                auditEvent: 'storage.record.restored',
                idempotencyKey: 'record_id',
                transactional: true,
                riskClass: OperationRiskClass::Change,
                reversible: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(OperationDescriptor $descriptor, OperationContext $context): array
    {
        // First of all, before a head or a record is looked up: a closed schema answers one refusal (T-039).
        $schemaId = $context->metadata['schema_id'] ?? null;
        if (is_string($schemaId)) {
            $this->assertSchemaReachable($context->actorId, $schemaId, $descriptor->name);
        }
        $this->sites->assert($descriptor, $context);
        if ($descriptor->name === self::READ) {
            return $this->read($context);
        }
        if ($descriptor->name === self::LIST) {
            return $this->listRecords($context);
        }
        if ($descriptor->name === self::HISTORY) {
            return $this->history($context);
        }
        // A schema whose admin screen only reads (StorageSchemaScreens `readonly`, T-040): no create, update, archive or
        // restore of its records through the registry operations or the record API, whatever the caller's rights. The
        // package writes them itself, through VersionedStorage.
        if (is_string($schemaId) && $this->readonlySchemas !== null && ($this->readonlySchemas)($schemaId) === true) {
            throw new StorageRejected('storage_schema_readonly');
        }
        $write = in_array($descriptor->name, [self::ARCHIVE, self::UNARCHIVE], true)
            ? fn (): array => $this->transition($descriptor, $context)
            : fn (): array => $this->write($descriptor, $context);

        return $this->database === null ? $write() : StorageTransaction::run($this->database, $write);
    }

    /**
     * @return array<string, mixed>
     */
    private function write(OperationDescriptor $descriptor, OperationContext $context): array
    {
        $schema = new StorageSchemaVersionRef($this->string($context, 'schema_id'), $this->positive($context, 'schema_version'));

        // The workbench's narrowed right decides whether the person is limited, as for the workbench's own writes.
        $narrowed = SpaceAreaRecordAuthorizer::NARROWED[$descriptor->accessScope] ?? null;
        $area = $narrowed !== null && $this->area?->isLimited($context->actorId, $narrowed) === true ? $this->area : null;
        if ($area !== null) {
            $descriptor->name === 'storage.record.update'
                ? $area->assertOpen($context->actorId, $schema->schemaId, $this->string($context, 'record_id'), $narrowed)
                : $area->assertStorageOpen($context->actorId, $schema->schemaId, $narrowed);
        }

        $written = match ($descriptor->name) {
            'storage.record.create' => $this->storage->create(
                $this->string($context, 'owner_ref'),
                $schema,
                $this->values($context),
                $context->actorId,
                $context->correlationId,
                $this->reason($context),
            ),
            'storage.record.update' => $this->storage->compareAndSwap(
                $this->string($context, 'owner_ref'),
                new StorageRecordVersionRef($schema->schemaId, $this->string($context, 'record_id'), $this->positive($context, 'expected_revision')),
                $schema,
                $this->values($context),
                $context->actorId,
                $context->correlationId,
                $this->reason($context),
            ),
            default => throw new StorageRejected('unknown_operation'),
        };

        if ($descriptor->name === 'storage.record.update' && $this->translations !== null) {
            ($this->translations)()->carryForward($schema->schemaId, $written->version->ref->recordId, $this->positive($context, 'expected_revision'), $written->version->ref->revision, $context->actorId, $context->correlationId);
        }

        // The written record stays in the person's area (a record does not leave it by its own values).
        if ($area !== null) {
            $area->assertOpen($context->actorId, $schema->schemaId, $written->version->ref->recordId, $narrowed);
        }

        return ['record' => [
            'schema_id' => $written->version->ref->schemaId,
            'record_id' => $written->version->ref->recordId,
            'revision' => $written->version->ref->revision,
            'owner_ref' => $this->string($context, 'owner_ref'),
            'updated_at' => self::time($written->version->createdAt),
        ]];
    }

    /**
     * The current version of one record, named by its owner ref or by its id (exactly one of them).
     *
     * @return array<string, mixed>
     */
    private function read(OperationContext $context): array
    {
        $schemaId = $this->string($context, 'schema_id');
        $byOwner = array_key_exists('owner_ref', $context->metadata);
        $byId = array_key_exists('record_id', $context->metadata);
        if ($byOwner === $byId) {
            throw new StorageRejected('invalid_input');
        }

        if ($byId) {
            $recordId = $this->string($context, 'record_id');
            // The head names the record's key in its schema, as the admin's card reads it (StorageSchemaRecords::read()).
            $ownerRef = $this->storage->connection()->table('larena_storage_records')
                ->where('schema_id', $schemaId)->where('record_id', $recordId)->value('owner_ref');
            if (!is_string($ownerRef)) {
                throw new StorageRejected('storage_record_unknown');
            }
        } else {
            $recordId = null;
            $ownerRef = $this->string($context, 'owner_ref');
        }

        $version = $this->storage->readAdminCurrentVersion($schemaId, $ownerRef, $context->actorId);
        if ($version === null || ($recordId !== null && $version->ref->recordId !== $recordId)) {
            throw new StorageRejected('storage_record_unknown');
        }

        $narrowed = SpaceAreaRecordAuthorizer::NARROWED[self::READ];
        if ($this->area?->isLimited($context->actorId, $narrowed) === true) {
            $this->area->assertOpen($context->actorId, $schemaId, $version->ref->recordId, $narrowed);
        }

        return ['record' => self::current($version)];
    }

    /**
     * One page of the schema's current records: active (the default), archived or all, a part of the text in the
     * named text fields (or in every string and text field of the schema that is not encrypted, at most eight), sorted
     * by up to three keys of the schema's fields or `_created_at`, by page number; `ref_field` with `ref_record`: only
     * the records whose record@1 field of that key names that record; `filter_field` with `filter_value`: only the
     * records whose field of that key equals the value as its type normalizes it (an ИНН «77 07-083 893» is 7707083893);
     * `also_record_ids`: the records of those ids join the text search's matches (search OR id), or alone without it;
     * `ref_records` in the place of `ref_record`: the records naming any of those (1–100), and `ref_counts` how many of
     * the listed records, on every page, name each.
     *
     * @return array<string, mixed>
     */
    private function listRecords(OperationContext $context): array
    {
        if ($this->search === null) {
            throw new StorageRejected('storage_view_unavailable');
        }
        $schemaId = $this->string($context, 'schema_id');
        $state = $context->metadata['state'] ?? 'active';
        $page = $context->metadata['page'] ?? 1;
        $limit = $context->metadata['limit'] ?? self::LIST_PAGE;
        $sort = $context->metadata['sort'] ?? [];
        if (!in_array($state, self::LIST_STATES, true) || !is_int($page) || $page < 1
            || !is_int($limit) || $limit < 1 || $limit > self::LIST_LIMIT || !is_array($sort) || !array_is_list($sort)) {
            throw new StorageRejected('invalid_input');
        }
        $text = $context->metadata['search'] ?? null;
        if ($text !== null && (!is_string($text) || trim($text) === '')) {
            throw new StorageRejected('invalid_input');
        }
        $fields = $this->currentFields($schemaId);
        $textFields = [];
        if ($text !== null) {
            $named = $context->metadata['search_fields'] ?? null;
            if ($named !== null && (!is_array($named) || $named === [] || !array_is_list($named))) {
                throw new StorageRejected('invalid_input');
            }
            $textFields = $named ?? array_values(array_map(
                static fn (array $field): string => (string) $field['key'],
                array_filter($fields, static fn (array $field): bool => in_array($field['type'] ?? null, self::TEXT_TYPES, true) && !StorageEncryptionPolicy::isEncrypted($field)),
            ));
            if ($named === null && count($textFields) > DatabaseStorageRecordSearch::MAX_TEXT_FIELDS) {
                // More text fields than one search looks in: the caller names the ones it means.
                throw new StorageRejected('storage_record_search_fields_required');
            }
        }

        // Only the records whose record@1 field names a record: both or neither, checked by the search after its rights.
        $referenceField = $context->metadata['ref_field'] ?? null;
        $referenceRecord = $context->metadata['ref_record'] ?? null;
        if ($referenceField !== null && !is_string($referenceField)) {
            throw new StorageRejected(DatabaseStorageRecordSearch::REFERENCE_FIELD_INVALID);
        }
        if ($referenceRecord !== null && !is_string($referenceRecord)) {
            throw new StorageRejected(DatabaseStorageRecordSearch::REFERENCE_RECORD_INVALID);
        }
        // Several of them at once (a page of clients asks for the legal entities of all): something not a list is
        // handed on as an empty one, which the search refuses for the same reason, after its rights.
        $referenceRecords = $context->metadata['ref_records'] ?? null;
        $referenceRecords = $referenceRecords === null || is_array($referenceRecords) ? $referenceRecords : [];

        // Only the records whose field equals a value: both or neither. The filter is the lists' own (the admin's, the
        // package screens'): StorageRecordQueryNormalizer checks the field and normalizes the value by its Property type
        // inside the search, after its rights, and the витрина compiles the equality in SQL. A pair sent incomplete is
        // handed on as a filter the normalizer refuses (no field key, or no value), so that it too is refused only
        // after the rights: a caller the list refuses learns nothing from a filter.
        $filters = [];
        $filterField = $context->metadata['filter_field'] ?? null;
        $filterValue = $context->metadata['filter_value'] ?? null;
        if ($filterField !== null || $filterValue !== null) {
            $filterField = is_string($filterField) ? $filterField : '';
            $filters[$filterField] = is_string($filterValue) && trim($filterValue) !== ''
                ? ['operator' => 'eq', 'value' => $filterValue]
                : ['operator' => 'eq'];
        }

        // The records whose text matches OR whose id is in a set the caller found elsewhere (a client by its ИНН,
        // contacts or e-mail): `also_record_ids`, 1–200 record ids, in the search's own OR; without `search`, only the
        // set. Checked by the search after its rights; no list, or a longer one, is handed on as an empty one, which the
        // search refuses for the same reason, so a caller the list refuses learns nothing from it either. The area
        // below still narrows the union: an id outside it, or of another schema, is neither listed nor counted.
        $also = $context->metadata['also_record_ids'] ?? null;
        $also = $also === null || (is_array($also) && count($also) <= self::MAX_ALSO_RECORD_IDS) ? $also : [];

        // A person limited to spaces lists the records of their area only.
        $recordIds = null;
        $narrowed = 'storage.workbench.record.list';
        if ($this->area?->isLimited($context->actorId, $narrowed) === true) {
            $recordIds = $this->area->openRecords($context->actorId, $schemaId, $narrowed);
            if ($recordIds === []) {
                return ['records' => [], 'page' => $page, 'limit' => $limit, 'total' => 0, 'total_exact' => true, 'has_more' => false]
                    + self::referenceCounts($referenceRecords === null ? null : array_fill_keys(array_filter($referenceRecords, 'is_string'), 0));
            }
            if ($recordIds !== null && count($recordIds) > DatabaseStorageRecordSearch::MAX_RECORD_IDS) {
                throw new StorageRejected('storage_record_list_area_too_large');
            }
        }

        $search = ($this->search)();
        $query = new StorageRecordSearchQuery(
            $schemaId,
            filters: $filters,
            text: $text,
            textFields: $textFields,
            sort: $sort,
            sortable: [...array_map(static fn (array $field): string => (string) $field['key'], $fields), '_created_at'],
            page: $page,
            perPage: $limit,
            includeArchived: $state !== 'active',
            recordIds: $recordIds,
            onlyArchived: $state === 'archived',
            referenceField: $referenceField,
            referenceRecord: $referenceRecord,
            alsoRecordIds: $also,
            referenceRecords: $referenceRecords,
        );
        try {
            $found = $search->search($query, $context->actorId);
        } catch (StorageRejected $refusal) {
            throw $filterField === null ? $refusal : self::filterRefusal($refusal, $filterField, $fields);
        }

        return [
            'records' => array_map(static fn (StorageRecordVersion $version): array => self::current($version), $found->records),
            'page' => $found->page,
            'limit' => $found->perPage,
            'total' => $found->total,
            'total_exact' => $found->totalExact,
            'has_more' => $found->page < $found->pages(),
        ] + self::referenceCounts($found->referenceCounts);
    }

    /**
     * `ref_counts` of a list asked by `ref_records`, in the order asked; nothing for any other list.
     *
     * @param array<string, int>|null $counts
     * @return array{ref_counts?: list<array{ref_record: string, total: int}>}
     */
    private static function referenceCounts(?array $counts): array
    {
        return $counts === null ? [] : ['ref_counts' => array_map(
            static fn (string $record, int $total): array => ['ref_record' => $record, 'total' => $total],
            array_keys($counts),
            array_values($counts),
        )];
    }

    /**
     * A refusal of the search told as the field filter's: the lists' normalizer refuses a field the schema has not and
     * a value its type refuses with one reason, a list tells them apart (the search has passed its rights by then).
     *
     * @param list<array<string, mixed>> $fields the schema's current fields, as the search reads them
     */
    private static function filterRefusal(StorageRejected $refusal, string $field, array $fields): StorageRejected
    {
        $known = in_array($field, array_map(static fn (array $definition): mixed => $definition['key'] ?? null, $fields), true);

        return match ($refusal->reasonCode) {
            'storage_workbench_record_filter_invalid' => new StorageRejected($known ? self::FILTER_VALUE_INVALID : self::FILTER_FIELD_INVALID, $refusal),
            'storage_query_filter_operator_unsupported' => new StorageRejected(self::FILTER_FIELD_UNSUPPORTED, $refusal),
            default => $refusal,
        };
    }

    /**
     * The record's saved versions newest first, a page at a time, each with the names of the fields it changed; its
     * values for a person who reads the record, and its reason for whoever reads the record.
     *
     * @return array<string, mixed>
     */
    private function history(OperationContext $context): array
    {
        $schemaId = $this->string($context, 'schema_id');
        $recordId = $this->string($context, 'record_id');
        $before = $context->metadata['before'] ?? null;
        $limit = $context->metadata['limit'] ?? self::LIST_PAGE;
        if (($before !== null && !is_int($before)) || !is_int($limit)) {
            throw new StorageRejected('invalid_input');
        }

        $narrowed = 'storage.workbench.record.history';
        if ($this->area?->isLimited($context->actorId, $narrowed) === true) {
            $this->area->assertOpen($context->actorId, $schemaId, $recordId, $narrowed);
        }
        $page = $this->storage->readRecordHistory($schemaId, $recordId, $context->actorId, $before, $limit);
        // The version below the page, which the page's oldest one is compared with.
        $below = $page->before === null ? [] : $this->storage->readRecordHistory($schemaId, $recordId, $context->actorId, $page->before, 1)->versions;
        $reads = ($context->metadata[self::NAMES_ONLY] ?? false) === false && $this->readsRecord($context->actorId, $schemaId, $recordId);
        $reasons = $reads ? $this->reasons($recordId, $page->versions) : [];
        $values = $reads && !MachineSubjectCeiling::isMachine($context->actorId) ? $this->shownValues($schemaId, $page->versions) : [];

        $versions = [];
        foreach ($page->versions as $index => $version) {
            $versions[] = [
                'revision' => $version->ref->revision,
                'schema_version' => $version->schema->version,
                'operation' => $version->operation,
                'archived' => $version->operation === 'delete',
                'created_at' => self::time($version->createdAt),
                'created_by' => $version->createdBy,
                'reason' => $reasons[$version->ref->revision] ?? null,
                'changed' => $this->changed($version, $page->versions[$index + 1] ?? $below[0] ?? null),
                'values' => $values[$version->ref->revision] ?? [],
            ];
        }

        return ['versions' => $versions, 'before' => $page->before];
    }

    /**
     * Whether the caller reads the record, by the conditions of read(): the right, and the record in the area of a
     * person limited to spaces (that the schema is open to them is asked by the history itself). The history is
     * answered either way, so a right not held is no refusal and is not recorded as one; what cannot be told is a no.
     */
    private function readsRecord(string $actor, string $schemaId, string $recordId): bool
    {
        if ($this->authorizer === null || !ShownRight::held($this->authorizer, $actor, self::READ)) {
            return false;
        }
        $narrowed = SpaceAreaRecordAuthorizer::NARROWED[self::READ];
        try {
            if ($this->area?->isLimited($actor, $narrowed) === true) {
                $this->area->assertOpen($actor, $schemaId, $recordId, $narrowed);
            }
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /**
     * The values of each version as a reader of the record is given them: a field encrypted in the version's schema, or
     * encrypted now, is the sign `{encrypted, present}` in place of its value. A schema version is read once.
     *
     * @param list<StorageRecordVersion> $versions
     * @return array<int, array<string, mixed>> revision => values
     */
    private function shownValues(string $schemaId, array $versions): array
    {
        $now = StorageEncryptionPolicy::encryptedKeys($this->currentFields($schemaId));
        $encrypted = [];
        $shown = [];
        foreach ($versions as $version) {
            $keys = $encrypted[$version->schema->version] ??= StorageEncryptionPolicy::encryptedKeys($this->storage->schemaVersion($version->schema)->fields);
            $values = $version->values;
            foreach ($values as $key => $value) {
                if (StorageFieldEnvelope::isEnvelope($value) || in_array($key, $now, true)) {
                    $keys[] = $key;
                }
            }
            foreach (array_unique($keys) as $key) {
                $values[$key] = ['encrypted' => true, 'present' => ($values[$key] ?? null) !== null];
            }
            $shown[$version->ref->revision] = $values;
        }

        return $shown;
    }

    /**
     * The names of the fields a version changed against the one before it, sorted; of the oldest version kept, every
     * field it has a value in. An empty value is none.
     *
     * @return list<string>
     */
    private function changed(StorageRecordVersion $version, ?StorageRecordVersion $previous): array
    {
        $after = SchemaDefinitionNormalizer::withoutEmptyValues($version->values);
        $before = $previous === null ? [] : SchemaDefinitionNormalizer::withoutEmptyValues($previous->values);
        $changed = [];
        foreach (array_keys($after + $before) as $key) {
            $key = (string) $key;
            if (!array_key_exists($key, $after) || !array_key_exists($key, $before)
                || !$this->sameValue($version->ref->schemaId, $version->ref->recordId, $key, $after[$key], $before[$key])) {
                $changed[] = $key;
            }
        }
        sort($changed, SORT_STRING);

        return $changed;
    }

    /**
     * Whether two versions hold one value in a field. An encrypted value is compared as it was before encryption: one
     * value has another envelope once it is sealed again (another key). Values that do not open are told apart by
     * their envelopes.
     */
    private function sameValue(string $schemaId, string $recordId, string $key, #[\SensitiveParameter] mixed $after, #[\SensitiveParameter] mixed $before): bool
    {
        if (StorageFieldCipher::canonicalJson($after) === StorageFieldCipher::canonicalJson($before)) {
            return true;
        }
        if ($this->sealer === null || (!StorageFieldEnvelope::isEnvelope($after) && !StorageFieldEnvelope::isEnvelope($before))) {
            return false;
        }
        try {
            $sealer = ($this->sealer)();
            [$opened] = $sealer->open($schemaId, [$key], $recordId, null, [$key => $after]);
            [$earlier] = $sealer->open($schemaId, [$key], $recordId, null, [$key => $before]);

            return hash_equals(StorageFieldCipher::canonicalJson($earlier[$key]), StorageFieldCipher::canonicalJson($opened[$key]));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Why each version was written: the `reason` of its Audit event (`storage.record.created`, `.updated`, `.deleted`,
     * `.restored`, `.imported`), which Storage writes in the version's transaction under the version's correlation id
     * and names the record and revision. One query for the page, by the indexed correlation ids; nothing when Audit
     * keeps no events in this database or cannot be read (the history itself never depends on it).
     *
     * @param list<StorageRecordVersion> $versions
     * @return array<int, string> revision => reason
     */
    private function reasons(string $recordId, array $versions): array
    {
        $correlations = array_values(array_unique(array_filter(
            array_map(static fn (StorageRecordVersion $version): ?string => $version->correlationId, $versions),
            static fn (?string $id): bool => $id !== null && $id !== '',
        )));
        if ($correlations === []) {
            return [];
        }
        $connection = $this->storage->connection();
        try {
            if ($connection instanceof \Illuminate\Database\Connection && !$connection->getSchemaBuilder()->hasTable('larena_audit_events')) {
                return [];
            }
            /** @var list<stdClass> $events */
            $events = $connection->table('larena_audit_events')
                ->whereIn('correlation_id', $correlations)
                ->where('subject', 'storage-record:' . $recordId)
                ->whereIn('event_type', self::CHANGE_EVENTS)
                ->get(['payload'])
                ->all();
        } catch (Throwable) {
            return [];
        }
        $reasons = [];
        foreach ($events as $event) {
            $payload = json_decode((string) $event->payload, true);
            if (is_array($payload) && ($payload['record_id'] ?? null) === $recordId
                && is_int($payload['record_revision'] ?? null) && is_string($payload['reason'] ?? null)) {
                $reasons[$payload['record_revision']] = $payload['reason'];
            }
        }

        return $reasons;
    }

    /**
     * Archives (`delete`) or restores the record at the revision the caller read, with the reason it is done for.
     *
     * @return array<string, mixed>
     */
    private function transition(OperationDescriptor $descriptor, OperationContext $context): array
    {
        $archive = $descriptor->name === self::ARCHIVE;
        $schemaId = $this->string($context, 'schema_id');
        $recordId = $this->string($context, 'record_id');
        $expected = $this->positive($context, 'expected_revision');
        $reason = $this->reason($context) ?? throw new StorageRejected('storage_record_reason_required');

        $head = $this->storage->connection()->table('larena_storage_records')
            ->where('schema_id', $schemaId)->where('record_id', $recordId)->first();
        if (!$head instanceof stdClass) {
            throw new StorageRejected('storage_record_unknown');
        }
        $narrowed = $archive ? 'storage.workbench.record.archive' : 'storage.workbench.record.restore';
        if ($this->area?->isLimited($context->actorId, $narrowed) === true) {
            $this->area->assertOpen($context->actorId, $schemaId, $recordId, $narrowed);
        }
        if ((int) $head->current_revision !== $expected) {
            throw new StorageConflict('storage_record_revision_conflict');
        }
        $current = $this->storage->connection()->table('larena_storage_record_versions')
            ->where('schema_id', $schemaId)->where('record_id', $recordId)->where('revision', $expected)->first();
        $values = $current instanceof stdClass ? json_decode((string) $current->values_json, true) : null;
        if (!$current instanceof stdClass || !is_array($values) || ($values !== [] && array_is_list($values))) {
            throw new StorageRejected('storage_record_head_corrupt');
        }
        if (array_key_exists(StorageViewProjector::STATE_FIELD, $values)) {
            // An admin storage keeps the archive in its reserved state field too: its section archives it.
            throw new StorageConflict('storage_record_transition_unavailable');
        }
        $archived = (string) $current->operation === 'delete';
        if ($archive && $archived) {
            throw new StorageConflict('storage_record_already_archived');
        }
        if (!$archive && !$archived) {
            throw new StorageConflict('storage_record_not_archived');
        }

        $schema = new StorageSchemaVersionRef($schemaId, (int) $this->storage->connection()->table('larena_storage_schemas')
            ->where('schema_id', $schemaId)->value('current_version'));
        /** @var array<string, mixed> $values */
        $written = $this->storage->transition(
            (string) $head->owner_ref,
            new StorageRecordVersionRef($schemaId, $recordId, $expected),
            $schema,
            $values,
            $archive ? 'delete' : 'restore',
            $context->actorId,
            $context->correlationId,
            $reason,
        );
        if ($this->translations !== null) {
            ($this->translations)()->carryForward($schemaId, $recordId, $expected, $written->version->ref->revision, $context->actorId, $context->correlationId);
        }

        return ['record' => [
            'schema_id' => $schemaId,
            'record_id' => $recordId,
            'revision' => $written->version->ref->revision,
            'owner_ref' => (string) $head->owner_ref,
            'archived' => $archive,
            'updated_at' => self::time($written->version->createdAt),
        ]];
    }

    /**
     * The fields of the schema's current version.
     *
     * @return list<array<string, mixed>>
     */
    private function currentFields(string $schemaId): array
    {
        $current = $this->storage->connection()->table('larena_storage_schemas')->where('schema_id', $schemaId)->value('current_version');
        if ($current === null) {
            throw new StorageRejected('storage_schema_unknown');
        }

        return array_values(array_filter($this->storage->schemaVersion(new StorageSchemaVersionRef($schemaId, (int) $current))->fields, 'is_array'));
    }

    /**
     * A record's current version as a read answers it.
     *
     * @return array<string, mixed>
     */
    private static function current(StorageRecordVersion $version): array
    {
        return [
            'schema_id' => $version->ref->schemaId,
            'schema_version' => $version->schema->version,
            'record_id' => $version->ref->recordId,
            'revision' => $version->ref->revision,
            'owner_ref' => $version->ownerRef,
            // Archived: the current version was written by transition('delete').
            'archived' => $version->operation === 'delete',
            // When the current version was written, and the subject that wrote it (`user:…`, `service:…`).
            'updated_at' => self::time($version->createdAt),
            'updated_by' => $version->createdBy,
            'values' => $version->values,
        ];
    }

    /** A version's stored time (UTC, `Y-m-d H:i:s`) as ISO 8601 with its offset: `2026-12-08T10:15:00+00:00`. */
    private static function time(string $stored): string
    {
        return (new DateTimeImmutable($stored, new DateTimeZone('UTC')))->format(DATE_ATOM);
    }

    /**
     * @return array<string, mixed>
     */
    public function propose(OperationDescriptor $descriptor, OperationContext $context): array
    {
        if (in_array($descriptor->name, [self::ARCHIVE, self::UNARCHIVE], true)) {
            return [
                'kind' => $descriptor->name === self::ARCHIVE ? 'archive_record' : 'restore_record',
                'schema_id' => $this->string($context, 'schema_id'),
                'record_id' => $this->string($context, 'record_id'),
            ];
        }

        return [
            'kind' => $descriptor->name === 'storage.record.create' ? 'create_record' : 'update_record',
            'schema_id' => $this->string($context, 'schema_id'),
            'owner_ref' => $this->string($context, 'owner_ref'),
            'fields' => array_keys($this->values($context)),
        ];
    }

    private function string(OperationContext $context, string $key): string
    {
        $value = $context->metadata[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new StorageRejected('invalid_input');
        }

        return $value;
    }

    /** Why the write is made (`reason`, optional): Storage reads it, and a schema that needs one refuses a change without. */
    private function reason(OperationContext $context): ?string
    {
        $reason = $context->metadata['reason'] ?? null;
        if ($reason !== null && !is_string($reason)) {
            throw new StorageRejected('invalid_input');
        }

        return $reason === null || trim($reason) === '' ? null : $reason;
    }

    private function positive(OperationContext $context, string $key): int
    {
        $value = $context->metadata[$key] ?? null;
        if (!is_int($value) || $value < 1) {
            throw new StorageRejected('invalid_input');
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function values(OperationContext $context): array
    {
        $values = $context->metadata['values'] ?? null;
        if (!is_array($values) || $values === [] || array_is_list($values)) {
            throw new StorageRejected('invalid_input');
        }

        /** @var array<string, mixed> $values */
        return $values;
    }
}
