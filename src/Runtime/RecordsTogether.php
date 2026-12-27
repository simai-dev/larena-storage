<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Larena\Storage\Contracts\StorageRecordVersion;
use Larena\Storage\Contracts\StorageSchemaVersion;
use Larena\Storage\Contracts\StorageWorkbenchRecord;
use Larena\Storage\Contracts\StorageWorkbenchStructure;

/**
 * Records of one storage read and locked for a change of all of them ({@see DatabaseStorageWorkbench::lockTogether()}):
 * each at its current version, which the change is compared with.
 */
final readonly class RecordsTogether
{
    /**
     * @param array<string, StorageRecordVersion> $versions by record
     * @param array<string, string> $created when each record was created
     * @param array<string, StorageWorkbenchRecord> $records as readRecord() gives them
     */
    public function __construct(
        public StorageWorkbenchStructure $structure,
        public StorageSchemaVersion $schema,
        public array $versions,
        public array $created,
        public array $records,
    ) {
    }
}
