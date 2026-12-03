<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/**
 * A workbench whose archive and restore say why (D-4 for the Larena server «Clients», larena-server-registration#22).
 * The same methods as StorageWorkbench with a last `?string $reason`, read as VersionedStorage::compareAndSwap() reads
 * it (B3): 1–500 characters after trimming (VersionedStorage::CHANGE_REASON_MAX), no control character but a line
 * break, else StorageRejected storage_record_reason_invalid before anything is written. It goes into the Audit event of
 * each change (`storage.record.deleted`, `.restored`) as `reason`; when Audit refuses the event nothing of the change
 * stays. Null writes as before.
 *
 * A separate contract so that the implementations of StorageWorkbench elsewhere (test doubles of other packages) stay
 * valid; a caller asks for it with instanceof.
 */
interface StorageWorkbenchChangeReason extends StorageWorkbench
{
    public function archiveRecord(
        string $scopeRef,
        string $structureId,
        string $recordId,
        int $expectedRevision,
        string $actor,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWorkbenchRecord;

    public function restoreRecord(
        string $scopeRef,
        string $structureId,
        string $recordId,
        int $expectedRevision,
        string $actor,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWorkbenchRecord;

    /**
     * Every record of the batch gets the same reason; a refused one leaves the whole batch unwritten.
     *
     * @param array<array-key, mixed> $expectedRevisions record id => expected revision
     * @return list<StorageWorkbenchRecord>
     */
    public function bulkArchive(
        string $scopeRef,
        string $structureId,
        array $expectedRevisions,
        string $actor,
        ?string $correlationId = null,
        ?string $reason = null,
    ): array;
}
