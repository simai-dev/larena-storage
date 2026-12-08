<?php

declare(strict_types=1);

namespace Larena\Storage\PackageRecords;

use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Storage\Contracts\StoragePackageSchemas;
use Larena\Storage\Exceptions\StorageRejected;

/**
 * Access of the versioned storage and the search only PackageRecordStore holds: a package's actor
 * (StoragePackageSchemas::ACTOR_PREFIX and its name) may read, list, create, change, archive and restore records, and
 * nothing else is allowed to anybody — no schema, no permanent removal. Whose records they are is PackageRecordStore's
 * check (the schema's owner_package), made before it comes here. A person's rights are never asked here.
 */
final readonly class PackageRecordAuthorizer implements ActorOperationAuthorizer
{
    public const OPERATIONS = [
        'storage.record.create',
        'storage.record.update',
        'storage.record.delete',
        'storage.record.restore',
        'storage.record.read',
        'storage.record.list',
        'storage.record.history.read',
    ];

    public function assertAllowed(string $actor, string $operation): void
    {
        if (!in_array($operation, self::OPERATIONS, true) || !str_starts_with($actor, StoragePackageSchemas::ACTOR_PREFIX)) {
            throw new StorageRejected('storage_package_actor_denied');
        }
    }
}
