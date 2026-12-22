<?php

declare(strict_types=1);

namespace Larena\Storage\PackageSchemas;

use Illuminate\Database\ConnectionInterface;
use Larena\Storage\Contracts\StoragePackageRecordStates;
use Larena\Storage\Enums\StoragePackageRecordState;
use Larena\Storage\Exceptions\StoragePersistenceFailed;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\RecordWriteRules;
use stdClass;
use Throwable;

/**
 * StoragePackageRecordStates over the tables of the versioned storage. It selects no value, author or time, and holds
 * no authorizer: nothing here can be used to read or write a record.
 */
final readonly class DatabasePackageRecordStates implements StoragePackageRecordStates
{
    private const RECORDS = 'larena_storage_records';
    private const VERSIONS = 'larena_storage_record_versions';
    private const HEAD = ['record_id', 'owner_ref', 'current_revision', 'current_schema_version', 'current_hash'];

    public function __construct(private ConnectionInterface $database)
    {
    }

    public function states(string $package, string $schemaId, array $ownerRefs): array
    {
        PackageSchemaOwnership::assertPackage($package);
        // The form schema ids are registered in; a database's collation would also take another case for it.
        if (preg_match('/\A[a-z][a-z0-9_.:-]{1,119}\z/D', $schemaId) !== 1) {
            throw new StorageRejected('storage_schema_id_invalid');
        }
        if (str_starts_with($schemaId, PackageSchemaOwnership::PEOPLE_SCHEMA_PREFIX)) {
            throw new StorageRejected('storage_package_schema_owner_mismatch');
        }
        if ($ownerRefs === [] || count($ownerRefs) > self::MAX_OWNER_REFS) {
            throw new StorageRejected('storage_package_record_refs_invalid');
        }
        foreach ($ownerRefs as $ownerRef) {
            // The form every record's owner ref is written in (VersionedStorage).
            if (preg_match('/\A[a-z][a-z0-9_.:-]{1,190}\z/D', $ownerRef) !== 1) {
                throw new StorageRejected('storage_owner_ref_invalid');
            }
        }
        $ownerRefs = array_values(array_unique($ownerRefs));

        try {
            $locked = $this->database->transactionLevel() > 0;
            $this->assertOwned($package, $schemaId, $locked);
            $states = array_fill_keys($ownerRefs, StoragePackageRecordState::Missing);
            $found = [];
            foreach ($locked ? $this->lockedRows($schemaId, $ownerRefs) : $this->rows($schemaId, $ownerRefs) as $row) {
                $ownerRef = (string) $row->owner_ref;
                // A collation may take another ref for the one asked, and a lost index may keep two: never guessed.
                if (!isset($states[$ownerRef]) || isset($found[$ownerRef])
                    || $row->version_owner_ref !== $row->owner_ref
                    || (int) $row->schema_version !== (int) $row->current_schema_version
                    || !hash_equals((string) $row->current_hash, (string) $row->content_hash)) {
                    throw new StorageRejected('storage_record_head_corrupt');
                }
                $found[$ownerRef] = true;
                $states[$ownerRef] = $row->operation === RecordWriteRules::ARCHIVING_OPERATION
                    ? StoragePackageRecordState::Archived
                    : StoragePackageRecordState::Active;
            }

            return $states;
        } catch (StorageRejected $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
    }

    /**
     * The schema is the package's. In a transaction its head is locked first, shared, as a write of a record does: a
     * schema evolution takes it for update before the records, so the two never wait for each other in a circle.
     */
    private function assertOwned(string $package, string $schemaId, bool $locked): void
    {
        $head = $this->database->table('larena_storage_schemas')->where('schema_id', $schemaId);
        $version = $locked ? $head->sharedLock()->value('current_version') : $head->value('current_version');
        if ($version === null) {
            throw new StorageRejected('storage_schema_unknown');
        }
        $owner = $this->database->table('larena_storage_schema_versions')->where('schema_id', $schemaId)->where('version', (int) $version);
        PackageSchemaOwnership::assertOwner($package, $locked ? $owner->sharedLock()->value('owner_package') : $owner->value('owner_package'));
    }

    /**
     * The heads with their current versions, one query, so of one moment. A head without its version answers nulls.
     *
     * @param list<string> $ownerRefs
     * @return list<stdClass>
     */
    private function rows(string $schemaId, array $ownerRefs): array
    {
        return array_values($this->database->table(self::RECORDS . ' as heads')
            ->leftJoin(self::VERSIONS . ' as versions', static function ($join): void {
                $join->on('versions.schema_id', '=', 'heads.schema_id')
                    ->on('versions.record_id', '=', 'heads.record_id')
                    ->on('versions.revision', '=', 'heads.current_revision');
            })
            ->where('heads.schema_id', $schemaId)
            ->whereIn('heads.owner_ref', $ownerRefs)
            ->get(['heads.owner_ref', 'heads.current_schema_version', 'heads.current_hash',
                'versions.owner_ref as version_owner_ref', 'versions.schema_version', 'versions.content_hash', 'versions.operation'])
            ->all());
    }

    /**
     * The same rows under lock. The row locked is the record's head in larena_storage_records, for update and by its
     * primary key, as VersionedStorage::writeNextVersionWithin() locks it: archiving waits there. One record at a
     * time, by record id, the order every write of several records takes them in, and each by a full unique key, so no
     * other row is locked on the way. The version is a locking read too: a plain one would answer from the
     * transaction's snapshot, without the version whose writer this call has just waited for.
     *
     * @param list<string> $ownerRefs
     * @return list<stdClass>
     */
    private function lockedRows(string $schemaId, array $ownerRefs): array
    {
        $ids = [];
        foreach ($this->database->table(self::RECORDS)->where('schema_id', $schemaId)->whereIn('owner_ref', $ownerRefs)->get(['record_id', 'owner_ref']) as $row) {
            $ids[(string) $row->record_id] = (string) $row->owner_ref;
        }
        ksort($ids, SORT_STRING);
        $heads = [];
        $unanswered = array_fill_keys($ownerRefs, true);
        foreach ($ids as $recordId => $ownerRef) {
            $head = $this->database->table(self::RECORDS)->where('record_id', $recordId)->where('schema_id', $schemaId)->lockForUpdate()->first(self::HEAD);
            // Purged since the ids were read: asked again below, by its owner ref.
            if ($head instanceof stdClass) {
                $heads[] = $head;
                unset($unanswered[$ownerRef]);
            }
        }
        // The snapshot may not know a record committed since: «missing» is said by a locking read as well.
        $unanswered = array_map('strval', array_keys($unanswered));
        sort($unanswered, SORT_STRING);
        foreach ($unanswered as $ownerRef) {
            foreach ($this->database->table(self::RECORDS)->where('schema_id', $schemaId)->where('owner_ref', $ownerRef)->lockForUpdate()->get(self::HEAD) as $head) {
                $heads[] = $head;
            }
        }
        foreach ($heads as $head) {
            $version = $this->database->table(self::VERSIONS)
                ->where('schema_id', $schemaId)->where('record_id', $head->record_id)->where('revision', $head->current_revision)
                ->sharedLock()
                ->first(['owner_ref', 'schema_version', 'content_hash', 'operation']);
            $head->version_owner_ref = $version?->owner_ref;
            $head->schema_version = $version?->schema_version;
            $head->content_hash = $version?->content_hash;
            $head->operation = $version?->operation;
        }

        return $heads;
    }
}
