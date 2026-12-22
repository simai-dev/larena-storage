<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

use Closure;

/**
 * A workbench that writes a record over what it holds: StorageWorkbench::updateRecord() whose values are answered by the
 * caller from the values of the revision the write is made over, read and locked by the write itself. A caller that keeps
 * or compares stored values (the admin's section: a field only its editor changes) needs no read of its own, so the write
 * asks the rights updateRecord() asks and no other, and nothing comes between the comparison and the write.
 *
 * A separate contract so that the implementations of StorageWorkbench elsewhere (test doubles of other packages) stay
 * valid; a caller asks for it with instanceof.
 */
interface StorageWorkbenchRecordChange
{
    /**
     * @param Closure(array<string, mixed>): array<string, mixed> $change the stored values in, the record's new values
     *        out; asked once, after the expected revision and the state are checked; what it throws leaves nothing written
     */
    public function changeRecord(
        string $scopeRef,
        string $structureId,
        string $recordId,
        int $expectedRevision,
        Closure $change,
        string $actor,
        ?string $correlationId = null,
    ): StorageWorkbenchRecord;
}
