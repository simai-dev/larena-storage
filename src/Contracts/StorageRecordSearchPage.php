<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/**
 * One page of a StorageRecordSearch: the records in list order (their current versions, values converted to the
 * schema's current version), the page asked for, how many records the search matches and whether that number is exact;
 * for a search by several references, how many of those records name each of them.
 */
final readonly class StorageRecordSearchPage
{
    /**
     * @param list<StorageRecordVersion> $records
     * @param array<string, int>|null $referenceCounts record id => the matched records (of every page) naming it, 0 for
     *        one named by none, in the order asked; null unless the query sent $referenceRecords
     * @param bool $totalExact whether $total is counted, not estimated: of everything the caller may read. A source left
     *        out does not change it, $skippedRelated says that
     * @param list<string> $skippedRelated the schemas of $alsoRelated the caller may not read: their records were not
     *        looked at, and nothing here says whether any would have matched. Whoever shows the number says so in words
     */
    public function __construct(
        public array $records,
        public int $page,
        public int $perPage,
        public int $total,
        public bool $totalExact,
        public ?array $referenceCounts = null,
        public array $skippedRelated = [],
    ) {
    }

    public function pages(): int
    {
        return max(1, (int) ceil($this->total / max(1, $this->perPage)));
    }
}
