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
     * The owner of the storages people make in the admin. It is no package for this contract: under that name a
     * caller would register schemas among people's storages.
     */
    public const PEOPLE_STORAGES_OWNER = 'larena/storage';

    /**
     * Registers the schema as version 1 under the package's actor (Audit `storage.schema.created`). Registered already
     * with the same definition: that version, nothing written, so a migration or a provider may run again. With the
     * definition of an earlier version: the head, nothing written (a package's older code never moves its schema back).
     * With another definition (T-038): the schema moves to it through the schema evolution, as the package's actor
     * (Audit `storage.schema_migration.planned` and `.applied`), and the new head is returned — a change of the fields
     * by the evolution's declared transform, a change of the write rules after it as a version of its own. Every
     * record's values are checked first, and the move is refused as a whole with nothing written when one does not
     * carry over: StoragePackageSchemaValuesRejected (storage_package_schema_values_rejected) names every record and
     * field — a value a retyped field cannot take, a string that is no id of a record of the schema a new reference
     * names (`target_schema_id`), one whose record holds other values in the `target_same` fields — and
     * StorageRuleViolations a unique or «one main» rule the records break. A definition that leaves out a field some
     * record holds a value in is refused the same way, under storage_package_schema_field_removal_rejected (rule
     * `field_removed`): a package never erases values; an empty field, or a schema of no records, is removed freely.
     * A schema of no records just moves. A schema
     * whose owner_package is another's: storage_package_schema_owner_mismatch. Without the evolution bound (a storage
     * built by hand): StorageConflict storage_package_schema_changed.
     *
     * The package name is trusted: it is said by code of the same process (a package's migration or provider), which
     * holds this service as any code does, and is checked only for its form, its reserved name and against the
     * definition's owner_package. The evolution lets a package's actor move only its own package's schemas.
     * A package name that is not `vendor/name` is storage_package_schema_package_invalid, the name `larena/storage`
     * (PEOPLE_STORAGES_OWNER) storage_package_schema_package_reserved, before anything is read or written; a definition whose
     * owner_package is another package's, storage_package_schema_owner_mismatch; a bad definition is refused as by
     * registerSchemaVersion().
     *
     * @param array<string, mixed> $definition
     */
    public function register(string $package, array $definition): StorageSchemaVersion;
}
