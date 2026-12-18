<?php

declare(strict_types=1);

namespace Larena\Storage\Compatibility\Audit;

use Larena\Audit\Contracts\AuditHistoryArea;
use Larena\Storage\SitePage\SpaceRecordArea;

/**
 * The pages whose changes the history shows a person whose rights come only from a space (T-041, the journal by area,
 * admin by scope «Э1»): Storage writes a page's changes under `storage-record:<id>`, and the pages open to the person are
 * those of the spaces where a role of theirs holds the history's read right (SpaceRecordArea::openRecordsOfArea(), the
 * same area the workbench narrows to), a space nested in theirs included. Null for a person who is not limited (the
 * administrator of the whole site). Declared in `larena-audit.history_areas` by Storage's provider.
 */
final readonly class SpaceAuditHistoryArea implements AuditHistoryArea
{
    /** The history's read right (larena/audit). */
    public const string READ = 'audit.history.read';

    /** How Storage names a record in the journal (VersionedStorage, the publication, the relations). */
    public const string SUBJECT = 'storage-record:';

    public function __construct(private SpaceRecordArea $area)
    {
    }

    public function subjects(string $actor): ?array
    {
        $open = $this->area->openRecordsOfArea($actor, self::READ);

        return $open === null ? null : array_map(static fn (string $recordId): string => self::SUBJECT . $recordId, $open);
    }
}
