<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Closure;
use Larena\Storage\Contracts\StorageSecurityEvent;
use Larena\Storage\Contracts\StorageSecurityEventSink;

/**
 * The audit of a write past the archive (methodologist's check 2026-12-09). An archived space takes no write
 * (SitePageSpaces::whyNotWritable()), with three exceptions decided on 2026-12-08: a schema migration, a fields'
 * re-encryption and the rollback of a SitePack import change how the records are kept, or take back what a run wrote,
 * for the records of an archived space as for everybody else's. Each of them says so here: one event,
 * `storage.record.archived_space_maintained`, with the operation and the archived spaces whose records it wrote.
 * Nothing is recorded when no archived space holds a record of the storage.
 */
final readonly class ArchivedSpaceMaintenance
{
    public const EVENT = 'storage.record.archived_space_maintained';

    public const SCHEMA_MIGRATION = 'schema_migration';

    public const FIELD_ENCRYPTION = 'field_encryption';

    public const IMPORT_ROLLBACK = 'sitepack_import_rollback';

    /** @param Closure(string, list<string>|null): list<string> $spacesOf SitePageSpaces::archivedSpacesOf(), read afresh */
    public function __construct(private Closure $spacesOf, private StorageSecurityEventSink $events)
    {
    }

    /**
     * The archived spaces that hold the records: asked before a write that removes them.
     *
     * @param list<string>|null $recordIds null: every record of the schema
     * @return list<string>
     */
    public function spaces(string $schemaId, ?array $recordIds = null): array
    {
        return ($this->spacesOf)($schemaId, $recordIds);
    }

    /**
     * @param list<string> $spaces
     * @param array<string, int|string|null> $refs what names the run: a plan, a result, a run
     */
    public function record(string $operation, array $spaces, string $actor, string $schemaId, string $correlationId, array $refs = []): void
    {
        if ($spaces === []) {
            return;
        }
        $this->events->emit(new StorageSecurityEvent(
            'version',
            self::EVENT,
            $actor,
            'storage-schema:' . $schemaId,
            $correlationId,
            ['schema_id' => $schemaId, 'operation' => $operation, 'archived_spaces' => $spaces] + $refs,
        ));
    }
}
