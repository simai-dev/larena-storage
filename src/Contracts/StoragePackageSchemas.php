<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/**
 * A package registers its own schemas with no person (wave 1 of the Larena server «Clients»): from its migration or
 * its service provider, on a server where nobody signs in. The person's path — VersionedStorage::registerSchemaVersion()
 * with an actor holding `storage.schema.create` — stays as it is.
 *
 * Only code reaches it: no route, no operation and no command offers it, and the versioned storage it writes through is
 * its own, which lets nobody but its package actor (`system:package:<vendor/name>`) do anything but create a schema.
 * A package may register only a schema whose `owner_package` is its own name.
 *
 * In a migration:
 *
 *     app(\Larena\Storage\Contracts\StoragePackageSchemas::class)->register('larena/server-registration', [
 *         'schema_id' => 'server_registration.client',
 *         'owner_package' => 'larena/server-registration',
 *         'reason_required' => true, // every change of a record needs a reason (optional)
 *         'fields' => [...],
 *     ]);
 */
interface StoragePackageSchemas
{
    /** The actor the schema versions and their Audit events name: this prefix and the package name. */
    public const ACTOR_PREFIX = 'system:package:';

    /**
     * The owner of the storages people make in the admin. It is no package for this contract or for
     * StoragePackageRecords: under that name a caller would register schemas among people's storages and reach their
     * records with no right asked.
     */
    public const PEOPLE_STORAGES_OWNER = 'larena/storage';

    /**
     * Registers the schema as version 1 under the package's actor (Audit `storage.schema.created`). Registered already
     * with the same definition: that version, nothing written, so a migration or a provider may run again. Registered
     * with another definition: StorageConflict storage_package_schema_changed (a change goes through schema evolution).
     * A package name that is not `vendor/name` is storage_package_schema_package_invalid, the name `larena/storage`
     * (PEOPLE_STORAGES_OWNER) storage_package_schema_package_reserved, before anything is read or written; a definition whose
     * owner_package is another package's, storage_package_schema_owner_mismatch; a bad definition is refused as by
     * registerSchemaVersion().
     *
     * @param array<string, mixed> $definition
     */
    public function register(string $package, array $definition): StorageSchemaVersion;
}
