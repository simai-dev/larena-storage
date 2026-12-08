<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/**
 * A package keeps its own records with no person (the Larena server «Clients»: a server with no admin and no Access
 * subject at all), the way it registers its own schemas (StoragePackageSchemas): from its code, as the package actor
 * `system:package:<vendor/name>` (StoragePackageSchemas::ACTOR_PREFIX and the name).
 *
 * Only the records of the package's own schemas: every call names the package, and the schema it touches must have
 * that package as its `owner_package`. Another package's schema, a schema people made in the admin (its owner is
 * `larena/storage`) and an unknown one are refused before anything is read or written:
 *
 * - storage_package_record_package_invalid — the package name is not `vendor/name`;
 * - storage_package_record_package_reserved — the name is `larena/storage`, the owner of the storages people make:
 *   their records are reached only with a person's rights, never through this contract;
 * - storage_package_record_schema_unknown — no such schema;
 * - storage_package_record_schema_foreign — the schema's owner_package is not this package;
 * - storage_package_record_schema_mismatch — the refs of one call name different schemas.
 *
 * Everything else is VersionedStorage's own behaviour and refusal codes: each write emits its Audit event with the
 * package actor in the write's transaction, a schema with `reason_required` refuses a change without a reason
 * (storage_record_reason_required), the site's data rules are asked, revisions are checked. Permanent removal (purge)
 * and pruning of history are not offered to a package.
 *
 * Only code reaches it: no route, operation or command offers it. It writes through a versioned storage of its own
 * (PackageRecordAuthorizer) that nobody else holds; the application's VersionedStorage and its Access check of people
 * are untouched, so an actor named `system:package:…` that comes any other way (a REST call, an operation) gets no
 * right from here.
 *
 * Known limit: the package name is whatever the calling code says (as in StoragePackageSchemas::register()) — trust in the code of the process, not a credential.
 *
 *     $records = app(\Larena\Storage\Contracts\StoragePackageRecords::class);
 *     $written = $records->importRecord('larena/server-registration', 'client:cli_1', $schema->ref, null, [$values], false, null, 'Перенос клиентов');
 *     $client = $records->read('larena/server-registration', 'server_registration.client', 'client:cli_1');
 */
interface StoragePackageRecords
{
    /**
     * VersionedStorage::importRecord() as the package: a record a package moves into Storage under its own key
     * ($ownerRef, `client:cli_…`); the same import again writes nothing. Audit `storage.record.imported`.
     *
     * @param list<array<string, mixed>> $versions the values of each version, oldest first
     */
    public function importRecord(
        string $package,
        string $ownerRef,
        StorageSchemaVersionRef $schema,
        ?string $recordId,
        array $versions,
        bool $archived = false,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult;

    /**
     * VersionedStorage::create() as the package. Audit `storage.record.created`.
     *
     * @param array<string, mixed> $values
     */
    public function create(
        string $package,
        string $ownerRef,
        StorageSchemaVersionRef $schema,
        array $values,
        ?string $correlationId = null,
    ): StorageWriteResult;

    /**
     * VersionedStorage::compareAndSwap() as the package: the record's next version when $expected is still its
     * current revision. Audit `storage.record.updated`.
     *
     * @param array<string, mixed> $values
     */
    public function update(
        string $package,
        string $ownerRef,
        StorageRecordVersionRef $expected,
        StorageSchemaVersionRef $schema,
        array $values,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult;

    /**
     * Moves the record to the archive (VersionedStorage::transition() `delete`); $values are the archived version's
     * values, usually the current ones. Audit `storage.record.deleted`. The record and its history stay.
     *
     * @param array<string, mixed> $values
     */
    public function archive(
        string $package,
        string $ownerRef,
        StorageRecordVersionRef $expected,
        StorageSchemaVersionRef $schema,
        array $values,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult;

    /**
     * Brings an archived record back (VersionedStorage::transition() `restore`). Audit `storage.record.restored`.
     *
     * @param array<string, mixed> $values
     */
    public function restore(
        string $package,
        string $ownerRef,
        StorageRecordVersionRef $expected,
        StorageSchemaVersionRef $schema,
        array $values,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult;

    /**
     * VersionedStorage::switchPrimary() as the package: moves «the main one» among the schema's records in one
     * transaction. Audit `storage.record.updated` for each written record.
     *
     * @return list<StorageWriteResult> the write of $from (when given), then the write of $to
     */
    public function switchPrimary(
        string $package,
        StorageSchemaVersionRef $schema,
        string $flagField,
        ?StorageRecordVersionRef $from,
        StorageRecordVersionRef $to,
        ?string $groupField = null,
        ?string $correlationId = null,
        ?string $reason = null,
    ): array;

    /** The record's current version by its key in the schema (VersionedStorage::readAdminCurrentVersion()); null when none. */
    public function read(string $package, string $schemaId, string $ownerRef, bool $forUpdate = false): ?StorageRecordVersion;

    /** One saved version of a record (VersionedStorage::readAdminVersion()). */
    public function readVersion(string $package, StorageRecordVersionRef $ref, bool $forUpdate = false): StorageRecordVersion;

    /** The saved versions of a record, newest first, a page at a time (VersionedStorage::readRecordHistory()). */
    public function history(string $package, string $schemaId, string $recordId, ?int $before = null, int $limit = 20): StorageRecordHistoryPage;

    /**
     * The list: pages of the schema's current records, searched, filtered and sorted on its витрина
     * (StorageRecordSearch::search()), values as stored. Refused storage_view_unavailable where the витрина is off.
     */
    public function search(string $package, StorageRecordSearchQuery $query): StorageRecordSearchPage;
}
