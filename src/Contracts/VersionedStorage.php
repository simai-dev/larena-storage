<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

use Illuminate\Database\ConnectionInterface;

interface VersionedStorage
{
    /** The Access operation the history of a record is read by (readRecordHistory()). */
    public const HISTORY_READ_OPERATION = 'storage.record.history.read';

    /** The most saved versions of a record a «keep» setting may ask for. */
    public const HISTORY_KEEP_LIMIT = 1000;

    /**
     * @param array<string, mixed> $definition
     */
    public function registerSchemaVersion(
        array $definition,
        ?int $expectedHeadVersion,
        string $actor,
        ?string $correlationId = null,
    ): StorageSchemaVersion;

    /**
     * Writes a new record as revision 1 under $ownerRef, its key in the schema (StorageConflict
     * storage_record_owner_conflict when the schema has a record under it). The Audit event `storage.record.created`
     * is written in the same transaction.
     *
     * $reason is why the record is made, read as compareAndSwap() reads it, and goes into the Audit event's payload as
     * `reason`; null leaves the payload as it was. A record is created without one whatever the schema says:
     * `reason_required` asks a reason for a change of a record, not for a new one.
     *
     * @param array<string, mixed> $values
     */
    public function create(
        string $ownerRef,
        StorageSchemaVersionRef $schema,
        array $values,
        string $actor,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult;

    /**
     * Writes the record's next version when its current revision is still $expected (StorageConflict
     * storage_record_revision_conflict otherwise). The Audit event `storage.record.updated` is written in the same
     * transaction: when Audit refuses it, nothing of the write stays (StoragePersistenceFailed).
     *
     * $reason is why the change is made, as a person gave it: 1–500 characters after trimming, no control characters
     * but a line break (StorageRejected storage_record_reason_invalid otherwise, before anything is written). It goes
     * into the Audit event's payload as `reason`; null leaves the payload as it was. A schema whose changes need a
     * reason (`reason_required: true` in its definition, registerSchemaVersion()) refuses a write without one with
     * storage_record_reason_required, before anything is written; so do transition(), switchPrimary() and
     * importRecord().
     *
     * @param array<string, mixed> $values
     */
    public function compareAndSwap(
        string $ownerRef,
        StorageRecordVersionRef $expected,
        StorageSchemaVersionRef $schema,
        array $values,
        string $actor,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult;

    /**
     * Archives (`delete`) or restores (`restore`) the record as its next version, as compareAndSwap() does: the
     * expected revision is checked, the Audit event (`storage.record.deleted` / `.restored`) is written in the same
     * transaction and carries $reason, read as compareAndSwap() reads it.
     *
     * @param array<string, mixed> $values
     */
    public function transition(
        string $ownerRef,
        StorageRecordVersionRef $expected,
        StorageSchemaVersionRef $schema,
        array $values,
        string $operation,
        string $actor,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult;

    /**
     * Moves «the main one» among records of one schema in one transaction (B2 of larena-server-registration#22: the
     * main legal entity of a client). $to gets the boolean field $flagField set to true and $from, the main record
     * until now, gets it set to false; every other value of both stays. Both expected revisions are checked: a stale
     * one is StorageConflict storage_record_revision_conflict and nothing is written.
     *
     * The group is the records of the schema whose $groupField holds the same value as $to's (every record of the
     * schema when null). The group's heads are locked for the change, so two switches in one group run one after the
     * other, and the second sees the first: it must name the new main record as $from. An archived record is no main one:
     * before writing, the group must have exactly one main record that is not archived and it must be $from (none when
     * $from is null), else StorageConflict storage_record_primary_conflict. A main record that is in the archive may be
     * named as $from too, while the group has no other: it is not written and stays there as it is, mark included. $to
     * must not be archived (storage_record_archived), must be in the group and not the main one already
     * (storage_record_primary_invalid). A group of more than PRIMARY_GROUP_LIMIT records is refused
     * (storage_record_primary_group_too_large). Needs `storage.record.update`; each write emits
     * `storage.record.updated` with $reason (read as compareAndSwap() reads it), in the same transaction.
     *
     * @return list<StorageWriteResult> the write of $from (when given and not archived), then the write of $to
     */
    public function switchPrimary(
        StorageSchemaVersionRef $schema,
        string $flagField,
        ?StorageRecordVersionRef $from,
        StorageRecordVersionRef $to,
        string $actor,
        ?string $groupField = null,
        ?string $correlationId = null,
        ?string $reason = null,
    ): array;

    /**
     * Writes one record an import brings (a SitePack, larena-specs docs/architecture/2026-10-22-storage-sitepack.md, or
     * a package moving its own rows into Storage): its versions, oldest first, become revisions 1..n under $schema, the
     * last one current. Every version is normalized as any write; the first is a `create`, the others `update`, and the
     * last a `delete` when $archived says the record arrives archived. The record id is $recordId when given (a
     * SitePack's planned id, `record-` and 32 hex digits), else a new one.
     *
     * The owner ref is the record's key in its schema, so a source's own id goes there (`client:cli_…`), and the
     * record is found by it later (readAdminCurrentVersion()). The same import again — the same owner ref, as many
     * versions, the same last values and archive state, and the same id when one is given — writes nothing and
     * returns the record as it is; a different record under that owner ref is StorageConflict
     * storage_record_import_owner_taken.
     *
     * Each imported record emits the Audit event `storage.record.imported` (record id and revision, operation,
     * owner_ref, archived, and $reason when given, read as compareAndSwap() reads it) in the same transaction, and
     * its витрина row is written as any write's. Needs `storage.record.create`. Refused with
     * storage_record_import_invalid (no versions, a bad id), storage_record_schema_not_current,
     * storage_record_reason_required (a schema whose changes need a reason, given none), or StorageConflict
     * storage_record_import_id_taken.
     *
     * The last version holds the schema's `required_on_create` values, as a new record does (StorageValuesRejected
     * storage_record_required_on_create). Only a package's transfer into its own schema, by the console command it
     * named (PackageSchemas\PackageSchemaTransfers), brings a record without one; the record then stays without it until a write fills the field.
     *
     * @param list<array<string, mixed>> $versions the values of each version, oldest first
     */
    public function importRecord(
        string $ownerRef,
        StorageSchemaVersionRef $schema,
        ?string $recordId,
        array $versions,
        bool $archived,
        string $actor,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult;

    /**
     * Removes records permanently: every version, the head, localized values,
     * publication rows and relation edges. Each ref must name the current
     * revision of one record of one schema. Refused while a record outside the
     * set references a record inside it. One audit event per record.
     *
     * @param array<array-key, mixed> $current a list of StorageRecordVersionRef, validated
     * @return int record versions removed
     */
    public function purge(array $current, string $actor, ?string $correlationId = null): int;

    /**
     * Removes the oldest saved versions of these records of one schema so that each keeps
     * its newest $keep. The current revision, and any revision a publication state or its
     * log names, are never removed; their localized values go with the removed versions.
     * One audit event when anything was removed.
     *
     * @param list<string> $recordIds
     * @return int record versions removed
     */
    public function pruneHistory(string $schemaId, array $recordIds, int $keep, string $actor, ?string $correlationId = null): int;

    /**
     * What pruneHistory() with $keep would remove from every record of one schema now, removing nothing:
     * the versions older than each record's newest $keep that no publication state or log names, and
     * how many records have such versions. The plan a lowered «Хранить изменений» is confirmed on.
     *
     * @return array{versions: int, records: int}
     */
    public function historyPruneCount(string $schemaId, int $keep): array;

    /**
     * A locking read is effective only inside an ambient database transaction.
     */
    public function schemaVersion(
        StorageSchemaVersionRef $ref,
        bool $forUpdate = false,
    ): StorageSchemaVersion;

    /**
     * A locking read is effective only inside an ambient database transaction.
     */
    public function readAdminVersion(
        StorageRecordVersionRef $ref,
        string $actor,
        bool $forUpdate = false,
    ): StorageRecordVersion;

    /**
     * The current versions of several records of one schema, read together under one check of the right to read a
     * record: what readAdminVersion() answers for each record's current revision. A record that is not there, or
     * whose version does not agree with its head, is left out.
     *
     * @param list<string> $recordIds at most 500
     * @return array<string, StorageRecordVersion> by record id
     */
    public function readAdminCurrentVersions(string $schemaId, array $recordIds, string $actor): array;

    /**
     * A locking read is effective only inside an ambient database transaction.
     */
    public function readAdminCurrentVersion(
        string $schemaId,
        string $ownerRef,
        string $actor,
        bool $forUpdate = false,
    ): ?StorageRecordVersion;

    /**
     * Lists public projections of current record heads after Access has resolved
     * the caller's exact query scope. Missing or invalid scope fails closed.
     */
    public function listCurrentRecords(
        StorageRecordListQuery $query,
        string $actor,
    ): StorageRecordListPage;

    /**
     * The saved versions of one record, newest first, a page at a time (B4 of larena-server-registration#22: the
     * history of a client). Needs `storage.record.history.read` only: reading the history asks neither the right to
     * change the record nor `storage.record.read`, so a role may be given the history without changes.
     * $before is the revision the page starts below (null: from the current one), $limit 1–100; the page's `before`
     * continues it. Values are as stored: an encrypted field stays its envelope. Each version's hash is checked.
     * This is a read for code on the server: whoever gives the values on checks first that the person reads the record
     * (`storage.record.read`, in their area); the operation `storage.record.history` does.
     * Refused with storage_record_history_invalid (a bad id, limit or before) or storage_record_unknown.
     */
    public function readRecordHistory(
        string $schemaId,
        string $recordId,
        string $actor,
        ?int $before = null,
        int $limit = 20,
    ): StorageRecordHistoryPage;

    /**
     * A locking projection is effective only inside an ambient database transaction.
     */
    public function projectPublicVersion(
        StorageRecordVersionRef $ref,
        bool $forUpdate = false,
    ): StoragePublicProjection;

    public function connection(): ConnectionInterface;
}
