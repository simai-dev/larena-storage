<?php

declare(strict_types=1);

namespace Larena\Storage\PackageSchemas;

use Larena\Property\Contracts\PropertyTypeRegistry;
use Larena\Storage\Contracts\StoragePackageSchemas;
use Larena\Storage\Contracts\StorageSchemaVersion;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Contracts\VersionedStorage;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\SchemaEvolution\SchemaDefinitionNormalizer;

/**
 * StoragePackageSchemas over a versioned storage of its own, built with PackageSchemaAuthorizer (the provider does
 * that; it is never the application's VersionedStorage). Not bound to any route, operation or command.
 */
final readonly class PackageSchemaRegistration implements StoragePackageSchemas
{
    private SchemaDefinitionNormalizer $normalizer;

    public function __construct(private VersionedStorage $storage, PropertyTypeRegistry $propertyTypes)
    {
        $this->normalizer = new SchemaDefinitionNormalizer($propertyTypes);
    }

    public function register(string $package, array $definition): StorageSchemaVersion
    {
        if (preg_match('#\A[a-z0-9][a-z0-9_.-]{0,63}/[a-z0-9][a-z0-9_.-]{0,63}\z#D', $package) !== 1) {
            throw new StorageRejected('storage_package_schema_package_invalid');
        }
        if ($package === self::PEOPLE_STORAGES_OWNER) {
            throw new StorageRejected('storage_package_schema_package_reserved');
        }
        if (($definition['owner_package'] ?? null) !== $package) {
            throw new StorageRejected('storage_package_schema_owner_mismatch');
        }
        $normalized = $this->normalizer->normalize($definition);
        $hash = hash('sha256', $this->normalizer->canonicalJson($normalized));
        $registered = $this->registered($normalized['schema_id'], $hash);
        if ($registered !== null) {
            return $registered;
        }
        try {
            return $this->storage->registerSchemaVersion($definition, null, self::ACTOR_PREFIX . $package);
        } catch (StorageConflict $conflict) {
            // Another run registered it meanwhile: the same definition is that run's version.
            return $this->registered($normalized['schema_id'], $hash) ?? throw $conflict;
        }
    }

    /** The registered first version when its definition is this one; null when none is registered. */
    private function registered(string $schemaId, string $hash): ?StorageSchemaVersion
    {
        $head = $this->storage->connection()->table('larena_storage_schemas')->where('schema_id', $schemaId)->first();
        if ($head === null) {
            return null;
        }
        $first = $this->storage->schemaVersion(new StorageSchemaVersionRef($schemaId, 1));
        if ((int) $head->current_version !== 1 || !hash_equals($first->definitionHash, $hash)) {
            throw new StorageConflict('storage_package_schema_changed');
        }

        return $first;
    }
}
