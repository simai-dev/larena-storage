<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

use Larena\Storage\Enums\StoragePackageRecordState;

/**
 * Whether the records of a package's own schema are archived, asked by the package's code with no person: the server
 * of registrations refuses an archived client a licence whoever asks for it. A read in a person's name
 * (VersionedStorage::readAdminCurrentVersion(), the search) cannot tell «archived» from «not yours to read».
 *
 * It asks no right of anybody, so it tells the least: a state per owner ref, never a value, an author, a time or a
 * record id. What it tells is not to be handed to a person as is: the caller answers for whom it asks. Only code
 * reaches it: no route, no operation and no command offers it.
 *
 * This is no protection from other code of the same installation: the package name is taken on trust, as in
 * StoragePackageSchemas::register(), so any package installed here can name another and learn the states of its records.
 * The check of the owner keeps a package from a mistake, not from malice.
 *
 *     $states = app(\Larena\Storage\Contracts\StoragePackageRecordStates::class)
 *         ->states('larena/server-registration', 'server_registration.client', ['client:cli_1']);
 *     if ($states['client:cli_1'] !== StoragePackageRecordState::Active) { … refuse … }
 */
interface StoragePackageRecordStates
{
    /** The most owner refs one call takes. */
    public const MAX_OWNER_REFS = 100;

    /**
     * The state of the record under each owner ref, by owner ref, in the order given; a ref given twice is answered
     * once. A record is archived when its current version was written by the archiving operation
     * (RecordWriteRules::ARCHIVING_OPERATION), as everywhere in Storage. An owner ref names one record of a schema at
     * most (the unique index storage_schema_owner_unique).
     *
     * Inside a transaction of the application's connection (VersionedStorage::connection()) the records are read
     * under the lock a write of them takes, so none is archived, restored, changed or purged before that transaction
     * ends, and the answer is the one committed last, whatever snapshot the transaction reads from. The locks are taken
     * in the order of a write: the schema (shared), then the records by record id. On MySQL's default isolation an owner
     * ref with no record holds its place too: nobody creates it until the end. Outside a transaction, or in one of
     * another connection, it is a plain read: the state may change the moment after.
     *
     * Refused (StorageRejected) before a record is read: a package name of a bad form
     * (storage_package_schema_package_invalid) or `larena/storage` (storage_package_schema_package_reserved); no owner
     * ref, or more than MAX_OWNER_REFS (storage_package_record_refs_invalid); an owner ref of a bad form
     * (storage_owner_ref_invalid); a schema id of a bad form (storage_schema_id_invalid); a storage people make, `workbench.*` or owned by `larena/storage`, and a schema of
     * another package (storage_package_schema_owner_mismatch); a schema not registered (storage_schema_unknown).
     *
     * A failed read is never «missing»: StoragePersistenceFailed (storage_persistence_failed; a deadlock or a lock wait
     * that ran out too), and storage_record_head_corrupt for a record whose stored head and version disagree or an
     * owner ref answered by anything but one record.
     *
     * @param list<string> $ownerRefs 1 to MAX_OWNER_REFS
     * @return array<string, StoragePackageRecordState>
     */
    public function states(string $package, string $schemaId, array $ownerRefs): array;
}
