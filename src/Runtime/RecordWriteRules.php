<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Closure;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\SitePage\SitePageSpaces;

/**
 * The one place a record write asks whether it may happen at all (larena-specs: storage write rules in the schema,
 * 2026-12-08, «Состав 0»). The four writers of the records — a record's version (VersionedStorage), its translations
 * (DatabaseLocalizedValues), its publication (DatabasePublicationLifecycle) and its place in the tree
 * (DatabaseRecordRelations) — ask it, and so do the admin's file upload, the document editor and the SitePack import's
 * own tree edge; nothing else asks SitePageSpaces::whyNotWritable(). The closed list of the writes past it is
 * tests/Unit/RecordTablesWritersTest.php.
 *
 * Two rules today, each a refusal of the write as a whole (a reason code, StorageRejected; REST answers 409):
 * - an archived space takes no write (SitePageSpaces::ARCHIVED, storage_record_space_archived);
 * - an archived record — its current version was written by the operation `delete` — takes no change, in every schema,
 *   but its restore (owner decision В-1 а, 2026-12-08: storage_record_archived). Purging it and pruning its history
 *   are not changes of it.
 *
 * What a value is, «an empty value is no value» among it, is the schema's normalization
 * (SchemaDefinitionNormalizer::normalizeValues()), which every one of these writes goes through.
 */
final class RecordWriteRules
{
    /** Why a write is refused: the record is archived; only its restore writes it. */
    public const ARCHIVED_RECORD = 'storage_record_archived';

    /** The operation a version that archives its record is written by. */
    public const ARCHIVING_OPERATION = 'delete';

    /**
     * @param (Closure(string, string...): ?string)|null $place why the records of a schema lie where nothing is
     *        written (a reason code), null when they do not: the site's spaces (forSpaces()); null takes every place
     */
    public function __construct(private readonly ?Closure $place = null)
    {
    }

    /**
     * The rules over the site's spaces, made at each write so a space archived or restored a moment ago is already
     * counted (SitePageSpaces::whyNotWritable(), asked here and nowhere else).
     *
     * @param Closure(): SitePageSpaces $spaces
     */
    public static function forSpaces(Closure $spaces): self
    {
        return new self(static fn (string $schemaId, string ...$recordIds): ?string => $spaces()->whyNotWritable($schemaId, ...$recordIds));
    }

    /**
     * Why the records of a schema take no write now (a reason code), null when they do. With no record named the
     * schema's own place is asked (a new record of a storage a page gives out).
     */
    public function whyNotWritable(string $schemaId, string ...$recordIds): ?string
    {
        return $this->place === null ? null : ($this->place)($schemaId, ...$recordIds);
    }

    /**
     * Refuses the write as a whole (StorageRejected with the reason code) when the records take none now.
     *
     * @throws StorageRejected
     */
    public function assertWritable(string $schemaId, string ...$recordIds): void
    {
        $why = $this->whyNotWritable($schemaId, ...$recordIds);
        if ($why !== null) {
            throw new StorageRejected($why);
        }
    }

    /**
     * Why a change of a record is refused for what the record is now, null when it is not: the operation its current
     * version was written by, and the one that would write the next (`update`, `delete`, `restore`, a translation's
     * `translate`, …). An archived record takes only its restore.
     */
    public function whyNotChangeable(?string $currentOperation, string $operation): ?string
    {
        return $currentOperation === self::ARCHIVING_OPERATION && $operation !== 'restore' ? self::ARCHIVED_RECORD : null;
    }

    /**
     * Refuses a change of an archived record (StorageRejected storage_record_archived), asked in the write's transaction
     * once the record's head is read.
     *
     * @throws StorageRejected
     */
    public function assertChangeable(?string $currentOperation, string $operation): void
    {
        $why = $this->whyNotChangeable($currentOperation, $operation);
        if ($why !== null) {
            throw new StorageRejected($why);
        }
    }
}
