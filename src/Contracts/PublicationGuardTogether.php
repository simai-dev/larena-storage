<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/** A check that says beforehand whether it looks at the records of a storage in a scope at all. */
interface PublicationGuardTogether extends PublicationGuard
{
    /** False only when assertMayPublish() lets every record of the storage pass in the scope, and keeps nothing of it. */
    public function guards(string $schemaId, string $scopeRef): bool;
}
