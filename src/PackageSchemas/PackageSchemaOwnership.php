<?php

declare(strict_types=1);

namespace Larena\Storage\PackageSchemas;

use Larena\Storage\Contracts\StoragePackageSchemas;
use Larena\Storage\Exceptions\StorageRejected;

/**
 * Which schemas are a package's own, for what a package does with no person: registering its schemas
 * (PackageSchemaRegistration) and asking the state of their records (DatabasePackageRecordStates).
 */
final class PackageSchemaOwnership
{
    /** The ids of the storages people make in the admin. */
    public const PEOPLE_SCHEMA_PREFIX = 'workbench.';

    /** @throws StorageRejected the name is not `vendor/name`, or is the one people's storages are owned by */
    public static function assertPackage(string $package): void
    {
        if (preg_match('#\A[a-z0-9][a-z0-9_.-]{0,63}/[a-z0-9][a-z0-9_.-]{0,63}\z#D', $package) !== 1) {
            throw new StorageRejected('storage_package_schema_package_invalid');
        }
        if ($package === StoragePackageSchemas::PEOPLE_STORAGES_OWNER) {
            throw new StorageRejected('storage_package_schema_package_reserved');
        }
    }

    /** @throws StorageRejected the schema's `owner_package` is not the package */
    public static function assertOwner(string $package, mixed $ownerPackage): void
    {
        if ($ownerPackage !== $package) {
            throw new StorageRejected('storage_package_schema_owner_mismatch');
        }
    }
}
