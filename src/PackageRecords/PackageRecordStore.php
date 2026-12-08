<?php

declare(strict_types=1);

namespace Larena\Storage\PackageRecords;

use Larena\Storage\Contracts\StoragePackageRecords;
use Larena\Storage\Contracts\StoragePackageSchemas;
use Larena\Storage\Contracts\StorageRecordHistoryPage;
use Larena\Storage\Contracts\StorageRecordSearch;
use Larena\Storage\Contracts\StorageRecordSearchPage;
use Larena\Storage\Contracts\StorageRecordSearchQuery;
use Larena\Storage\Contracts\StorageRecordVersion;
use Larena\Storage\Contracts\StorageRecordVersionRef;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Contracts\StorageWriteResult;
use Larena\Storage\Contracts\VersionedStorage;
use Larena\Storage\Exceptions\StoragePersistenceFailed;
use Larena\Storage\Exceptions\StorageRejected;
use stdClass;
use Throwable;

/**
 * StoragePackageRecords over a versioned storage and a search of its own, both built with PackageRecordAuthorizer (the
 * provider does that; they are never the application's). Every call first checks that the schema is the package's own.
 * Not bound to any route, operation or command.
 */
final readonly class PackageRecordStore implements StoragePackageRecords
{
    /** The owner of the storages people make in the admin: their records are people's, never a package's own. */
    public const PEOPLE_STORAGES_OWNER = 'larena/storage';

    public function __construct(private VersionedStorage $storage, private ?StorageRecordSearch $search = null)
    {
    }

    public function importRecord(
        string $package,
        string $ownerRef,
        StorageSchemaVersionRef $schema,
        ?string $recordId,
        #[\SensitiveParameter] array $versions,
        bool $archived = false,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult {
        return $this->storage->importRecord($ownerRef, $schema, $recordId, $versions, $archived, $this->actor($package, $schema->schemaId), $correlationId, $reason);
    }

    public function create(
        string $package,
        string $ownerRef,
        StorageSchemaVersionRef $schema,
        #[\SensitiveParameter] array $values,
        ?string $correlationId = null,
    ): StorageWriteResult {
        return $this->storage->create($ownerRef, $schema, $values, $this->actor($package, $schema->schemaId), $correlationId);
    }

    public function update(
        string $package,
        string $ownerRef,
        StorageRecordVersionRef $expected,
        StorageSchemaVersionRef $schema,
        #[\SensitiveParameter] array $values,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult {
        return $this->storage->compareAndSwap($ownerRef, $expected, $schema, $values, $this->actor($package, $schema->schemaId, $expected->schemaId), $correlationId, $reason);
    }

    public function archive(
        string $package,
        string $ownerRef,
        StorageRecordVersionRef $expected,
        StorageSchemaVersionRef $schema,
        #[\SensitiveParameter] array $values,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult {
        return $this->storage->transition($ownerRef, $expected, $schema, $values, 'delete', $this->actor($package, $schema->schemaId, $expected->schemaId), $correlationId, $reason);
    }

    public function restore(
        string $package,
        string $ownerRef,
        StorageRecordVersionRef $expected,
        StorageSchemaVersionRef $schema,
        #[\SensitiveParameter] array $values,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult {
        return $this->storage->transition($ownerRef, $expected, $schema, $values, 'restore', $this->actor($package, $schema->schemaId, $expected->schemaId), $correlationId, $reason);
    }

    public function switchPrimary(
        string $package,
        StorageSchemaVersionRef $schema,
        string $flagField,
        ?StorageRecordVersionRef $from,
        StorageRecordVersionRef $to,
        ?string $groupField = null,
        ?string $correlationId = null,
        ?string $reason = null,
    ): array {
        return $this->storage->switchPrimary($schema, $flagField, $from, $to, $this->actor($package, $schema->schemaId, $to->schemaId, $from?->schemaId), $groupField, $correlationId, $reason);
    }

    public function read(string $package, string $schemaId, string $ownerRef, bool $forUpdate = false): ?StorageRecordVersion
    {
        return $this->storage->readAdminCurrentVersion($schemaId, $ownerRef, $this->actor($package, $schemaId), $forUpdate);
    }

    public function readVersion(string $package, StorageRecordVersionRef $ref, bool $forUpdate = false): StorageRecordVersion
    {
        return $this->storage->readAdminVersion($ref, $this->actor($package, $ref->schemaId), $forUpdate);
    }

    public function history(string $package, string $schemaId, string $recordId, ?int $before = null, int $limit = 20): StorageRecordHistoryPage
    {
        return $this->storage->readRecordHistory($schemaId, $recordId, $this->actor($package, $schemaId), $before, $limit);
    }

    public function search(string $package, StorageRecordSearchQuery $query): StorageRecordSearchPage
    {
        $actor = $this->actor($package, $query->schemaId);
        if ($this->search === null) {
            throw new StorageRejected('storage_view_unavailable');
        }

        return $this->search->search($query, $actor);
    }

    /**
     * The package's actor, once the schema the call names is the package's own (every ref of the call must name that
     * one schema). A schema's owner never changes, so the check holds for the write that follows.
     */
    private function actor(string $package, string $schemaId, ?string ...$sameSchema): string
    {
        // The name rule of StoragePackageSchemas::register().
        if (preg_match('#\A[a-z0-9][a-z0-9_.-]{0,63}/[a-z0-9][a-z0-9_.-]{0,63}\z#D', $package) !== 1) {
            throw new StorageRejected('storage_package_record_package_invalid');
        }
        // Storage's own name owns every storage people made: under it this contract would open them all with no right asked.
        if ($package === self::PEOPLE_STORAGES_OWNER) {
            throw new StorageRejected('storage_package_record_package_reserved');
        }
        foreach ($sameSchema as $other) {
            if ($other !== null && $other !== $schemaId) {
                throw new StorageRejected('storage_package_record_schema_mismatch');
            }
        }
        if (preg_match('/\A[a-z][a-z0-9_.:-]{1,119}\z/D', $schemaId) !== 1) {
            throw new StorageRejected('storage_package_record_schema_unknown');
        }
        try {
            $head = $this->storage->connection()->table('larena_storage_schemas')->where('schema_id', $schemaId)->first();
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
        if (!$head instanceof stdClass) {
            throw new StorageRejected('storage_package_record_schema_unknown');
        }
        // The owner is read from the current version as the storage reads it (its definition hash is checked).
        $owner = $this->storage->schemaVersion(new StorageSchemaVersionRef($schemaId, (int) $head->current_version))->ownerPackage;
        if (!hash_equals($owner, $package)) {
            throw new StorageRejected('storage_package_record_schema_foreign');
        }

        return StoragePackageSchemas::ACTOR_PREFIX . $package;
    }
}
