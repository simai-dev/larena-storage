<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

use Larena\Storage\Exceptions\StorageRejected;

/**
 * Several records of one storage read together: what {@see StorageWorkbench::readRecord()} answers for each, with
 * its scope and its rights asked once and the records read in one query. A list that shows the titles of the records
 * its rows point at reads them this way, so its cost does not grow with its rows.
 *
 * Nothing is opened that the single read keeps closed: the same scope check and the same rights
 * (`storage.workbench.record.read`, `storage.record.read`), the same limit of a person who works in spaces only, the
 * same verification of every record against its head. A record the single read would refuse (not there, another
 * scope's, outside the person's spaces, corrupt) is left out of the answer.
 */
interface StorageWorkbenchRecordBatch
{
    /** At most this many records in one call. */
    public const MAX_RECORDS = 500;

    /**
     * @param list<string> $recordIds
     * @return array<string, StorageWorkbenchRecord> by record id
     * @throws StorageRejected an unknown structure, a refused scope or right, more than MAX_RECORDS ids
     */
    public function readRecords(string $scopeRef, string $structureId, array $recordIds, string $actor): array;
}
