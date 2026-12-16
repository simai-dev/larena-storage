<?php

declare(strict_types=1);

namespace Larena\Storage\PackageSchemas;

use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Storage\Contracts\StoragePackageSchemas;
use Larena\Storage\Exceptions\StorageRejected;

/**
 * Access of the versioned storage and the schema evolution only PackageSchemaRegistration holds: a package's actor
 * (StoragePackageSchemas::ACTOR_PREFIX and its name) may create a schema, and plan and apply the move of its own schema
 * to a new definition (the registration checks the schema is the package's and the records' values carry over), and
 * nothing else is allowed to anybody, so neither can be used to write or read records or reach other data. A person's
 * rights are never asked here.
 */
final readonly class PackageSchemaAuthorizer implements ActorOperationAuthorizer
{
    /** What a package's actor may do here: nothing that reads or writes a record. */
    public const OPERATIONS = ['storage.schema.create', 'storage.schema_migration.plan', 'storage.schema_migration.dispatch'];

    public function assertAllowed(string $actor, string $operation): void
    {
        if (!in_array($operation, self::OPERATIONS, true) || !str_starts_with($actor, StoragePackageSchemas::ACTOR_PREFIX)) {
            throw new StorageRejected('storage_package_actor_denied');
        }
    }
}
