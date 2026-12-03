<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/**
 * One page of a record's saved versions, newest first (VersionedStorage::readRecordHistory()). $before continues it:
 * the revision the next page starts below; null after the oldest version.
 */
final readonly class StorageRecordHistoryPage
{
    /** @param list<StorageRecordVersion> $versions */
    public function __construct(
        public array $versions,
        public ?int $before,
    ) {
    }
}
