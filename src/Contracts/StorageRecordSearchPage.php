<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/**
 * One page of a StorageRecordSearch: the records in list order (their current versions, values converted to the
 * schema's current version), the page asked for, how many records the search matches and whether that number is exact.
 */
final readonly class StorageRecordSearchPage
{
    /** @param list<StorageRecordVersion> $records */
    public function __construct(
        public array $records,
        public int $page,
        public int $perPage,
        public int $total,
        public bool $totalExact,
    ) {
    }

    public function pages(): int
    {
        return max(1, (int) ceil($this->total / max(1, $this->perPage)));
    }
}
