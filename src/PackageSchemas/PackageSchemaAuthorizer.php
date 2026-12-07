<?php

declare(strict_types=1);

namespace Larena\Storage\PackageSchemas;

use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Storage\Contracts\StoragePackageSchemas;
use Larena\Storage\Exceptions\StorageRejected;

/**
 * Access of the versioned storage only PackageSchemaRegistration holds: a package's actor
 * (StoragePackageSchemas::ACTOR_PREFIX and its name) may create a schema, and nothing else is allowed to anybody, so
 * that storage cannot be used to write records or reach other data. A person's rights are never asked here.
 */
final readonly class PackageSchemaAuthorizer implements ActorOperationAuthorizer
{
    public function assertAllowed(string $actor, string $operation): void
    {
        if ($operation !== 'storage.schema.create' || !str_starts_with($actor, StoragePackageSchemas::ACTOR_PREFIX)) {
            throw new StorageRejected('storage_package_actor_denied');
        }
    }
}
