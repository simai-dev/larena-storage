<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use InvalidArgumentException;
use Larena\Storage\Contracts\StorageRecordSearchQuery;
use Larena\Storage\Contracts\StorageWorkbench;
use Larena\Storage\Contracts\StorageWorkbenchRecord;
use Larena\Storage\Contracts\StorageWorkbenchRecordBatch;
use Larena\Storage\Contracts\StorageWorkbenchRecordQuery;
use Larena\Storage\Contracts\StorageWorkbenchStructure;
use Larena\Storage\Enums\StorageWorkbenchCountMode;
use Larena\Storage\Exceptions\StorageRejected;
use Throwable;

/**
 * Labels and choices for record@1 fields: records of the field's target structure, read through
 * the Storage workbench as the current actor in the current scope. A label is the target's title
 * (a field named title or name, else its first string field); the raw identifier never is one, except for a
 * record whose title field is encrypted: its value is never shown, so the record is named by its ID.
 *
 * A reference to a package's schema (`target_schema_id`, a schema a package declares for the admin,
 * {@see StorageSchemaScreens}) is labelled by the same rule over the fields the schema's screen shows, its records read
 * as the schema's own list reads them ({@see StorageSchemaRecords}: storage.record.list and .read, and through another
 * server's short token only a schema its package opened). A schema no screen declares, or one the person may not read,
 * gives no label.
 */
final class StorageRecordReferences
{
    /** @var array<string, StorageWorkbenchStructure|null> */
    private array $structures = [];

    /** @var array<string, string|null> */
    private array $labels = [];

    /** @var array<string, StorageWorkbenchStructure|null> the declared schemas, read as a list's structure */
    private array $schemaStructures = [];

    /** @var array<string, string|null> the labels of records of declared schemas */
    private array $schemaLabels = [];

    public function __construct(
        private readonly StorageWorkbench $workbench,
        private readonly ?StorageSchemaRecords $schemas = null,
    ) {}

    public function label(string $actorRef, string $scopeRef, string $targetStructureId, string $recordId): ?string
    {
        $key = $actorRef."\n".$scopeRef."\n".$targetStructureId."\n".$recordId;
        if (array_key_exists($key, $this->labels)) {
            return $this->labels[$key];
        }
        $structure = $this->structure($actorRef, $scopeRef, $targetStructureId);
        $label = null;
        if ($structure !== null && preg_match('/\Arecord-[0-9a-f]{32}\z/D', $recordId) === 1) {
            try {
                $label = $this->title($structure, $this->workbench->readRecord($scopeRef, $targetStructureId, $recordId, $actorRef));
            } catch (Throwable) {
                $label = null;
            }
        }

        return $this->labels[$key] = $label;
    }

    /**
     * The labels of several records of one target structure, read together: the target's scope and rights are asked
     * once and its records come in one query, where the workbench reads them so ({@see StorageWorkbenchRecordBatch}).
     * Each label is the one {@see self::label()} gives, and is remembered for it; a list reads the labels of a whole
     * page this way before it shows its rows.
     *
     * @param list<string> $recordIds
     * @return array<string, string|null> by record id
     */
    public function labels(string $actorRef, string $scopeRef, string $targetStructureId, array $recordIds): array
    {
        $prefix = $actorRef."\n".$scopeRef."\n".$targetStructureId."\n";
        $missing = [];
        foreach (array_unique($recordIds) as $recordId) {
            if (array_key_exists($prefix.$recordId, $this->labels)) {
                continue;
            }
            if (preg_match('/\Arecord-[0-9a-f]{32}\z/D', $recordId) !== 1) {
                $this->labels[$prefix.$recordId] = null;
                continue;
            }
            $missing[] = $recordId;
        }
        if ($missing !== []) {
            $structure = $this->structure($actorRef, $scopeRef, $targetStructureId);
            $found = [];
            if ($structure !== null && $this->workbench instanceof StorageWorkbenchRecordBatch) {
                foreach (array_chunk($missing, StorageWorkbenchRecordBatch::MAX_RECORDS) as $chunk) {
                    try {
                        $found += $this->workbench->readRecords($scopeRef, $targetStructureId, $chunk, $actorRef);
                    } catch (Throwable) {
                        // Refused or unavailable: these records have no label, as when each is read alone.
                    }
                }
            }
            foreach ($missing as $recordId) {
                if ($structure !== null && !$this->workbench instanceof StorageWorkbenchRecordBatch) {
                    $this->label($actorRef, $scopeRef, $targetStructureId, $recordId);
                    continue;
                }
                $this->labels[$prefix.$recordId] = $structure !== null && isset($found[$recordId]) ? $this->title($structure, $found[$recordId]) : null;
            }
        }
        $labels = [];
        foreach ($recordIds as $recordId) {
            $labels[$recordId] = $this->labels[$prefix.$recordId] ?? null;
        }

        return $labels;
    }

    /** The label of a record of a package's schema (`target_schema_id`); {@see self::schemaLabels()}. */
    public function schemaLabel(string $actorRef, string $scopeRef, string $schemaId, string $recordId): ?string
    {
        return $this->schemaLabels($actorRef, $scopeRef, $schemaId, [$recordId])[$recordId] ?? null;
    }

    /**
     * The labels of records of a package's schema (`target_schema_id`), read together: the schema's screen and the
     * right to list it once, its records in one query of its list's search (StorageRecordSearch by record ids, archived
     * ones too) for up to 100 records. A record the person may not read, or one the schema does not hold, has no label.
     *
     * @param list<string> $recordIds
     * @return array<string, string|null> by record id
     */
    public function schemaLabels(string $actorRef, string $scopeRef, string $schemaId, array $recordIds): array
    {
        $prefix = $actorRef."\n".$scopeRef."\n".$schemaId."\n";
        $missing = [];
        foreach (array_unique($recordIds) as $recordId) {
            if (array_key_exists($prefix.$recordId, $this->schemaLabels)) {
                continue;
            }
            if (preg_match('/\Arecord-[0-9a-f]{32}\z/D', $recordId) !== 1) {
                $this->schemaLabels[$prefix.$recordId] = null;
                continue;
            }
            $missing[] = $recordId;
        }
        if ($missing !== []) {
            $structure = $this->schemaStructure($actorRef, $scopeRef, $schemaId);
            $found = [];
            if ($structure !== null && $this->schemas !== null) {
                foreach (array_chunk($missing, 100) as $chunk) {
                    try {
                        $page = $this->schemas->search(new StorageRecordSearchQuery($schemaId, perPage: count($chunk),
                            includeArchived: true, recordIds: $chunk), $actorRef);
                        foreach ($page->records as $record) {
                            $found[$record->ref->recordId] = $record->values;
                        }
                    } catch (Throwable) {
                        // Refused or unavailable: these records have no label.
                    }
                }
            }
            foreach ($missing as $recordId) {
                $this->schemaLabels[$prefix.$recordId] = $structure !== null && isset($found[$recordId])
                    ? $this->titleOf($structure, $recordId, $found[$recordId]) : null;
            }
        }
        $labels = [];
        foreach ($recordIds as $recordId) {
            $labels[$recordId] = $this->schemaLabels[$prefix.$recordId] ?? null;
        }

        return $labels;
    }

    /**
     * A structure the caller has just read through the workbench as this actor in this scope (the list's own): its
     * records' labels need no second read of it.
     */
    public function known(string $actorRef, string $scopeRef, StorageWorkbenchStructure $structure): void
    {
        $this->structures[$actorRef."\n".$scopeRef."\n".$structure->structureId] ??= $structure;
    }

    /**
     * One page of the target structure's active records, ordered by their title.
     *
     * @return array{items:list<array{value:string,label:string}>,next_cursor:?string}
     */
    public function page(string $actorRef, string $scopeRef, string $targetStructureId, ?string $cursor, int $limit): array
    {
        // The cursor is Storage's own continuation, passed back as it came.
        if ($cursor !== null && preg_match('/\A[A-Za-z0-9_-]{1,2048}\z/D', $cursor) !== 1) {
            throw new InvalidArgumentException('record_filter_options_cursor_invalid');
        }
        $structure = $this->structure($actorRef, $scopeRef, $targetStructureId);
        if ($structure === null) {
            throw new InvalidArgumentException('record_filter_options_field_invalid');
        }
        $titleKey = $this->titleKey($structure);
        // Storage sorts by no encrypted field.
        if ($titleKey !== null && $this->encrypted($structure, $titleKey)) {
            $titleKey = null;
        }
        try {
            $result = $this->workbench->listRecords(new StorageWorkbenchRecordQuery(
                $scopeRef,
                $targetStructureId,
                sort: $titleKey === null ? [] : [['field' => $titleKey, 'direction' => 'asc']],
                limit: $limit,
                continuation: $cursor,
                // An option picker pages on; it never shows a total.
                countMode: StorageWorkbenchCountMode::Skip,
            ), $actorRef);
        } catch (StorageRejected $rejected) {
            if ($rejected->reasonCode === 'storage_workbench_record_continuation_invalid') {
                throw new InvalidArgumentException('record_filter_options_cursor_invalid');
            }
            throw $rejected;
        }
        $items = [];
        foreach ($result->items as $record) {
            $label = $this->title($structure, $record);
            if ($label !== null) {
                $items[] = ['value' => $record->recordId, 'label' => $label];
            }
        }

        return ['items' => $items, 'next_cursor' => $result->continuation];
    }

    private function structure(string $actorRef, string $scopeRef, string $structureId): ?StorageWorkbenchStructure
    {
        $key = $actorRef."\n".$scopeRef."\n".$structureId;
        if (!array_key_exists($key, $this->structures)) {
            try {
                $this->structures[$key] = $this->workbench->readStructure($scopeRef, $structureId, $actorRef);
            } catch (Throwable) {
                $this->structures[$key] = null;
            }
        }

        return $this->structures[$key];
    }

    /** A declared schema as its list reads it (the screen's fields; storage.record.list); null when not readable. */
    private function schemaStructure(string $actorRef, string $scopeRef, string $schemaId): ?StorageWorkbenchStructure
    {
        $key = $actorRef."\n".$scopeRef."\n".$schemaId;
        if (!array_key_exists($key, $this->schemaStructures)) {
            try {
                $this->schemaStructures[$key] = $this->schemas?->structure($scopeRef, $schemaId, $actorRef);
            } catch (Throwable) {
                $this->schemaStructures[$key] = null;
            }
        }

        return $this->schemaStructures[$key];
    }

    private function encrypted(StorageWorkbenchStructure $structure, string $key): bool
    {
        return in_array($key, StorageEncryptedFields::keys($structure->fields), true);
    }

    private function titleKey(StorageWorkbenchStructure $structure): ?string
    {
        return self::titleField($structure->fields);
    }

    /**
     * The field a record is named by: `title`, `name`, else its first field of words; null — it has none.
     *
     * @param list<array<string, mixed>> $fields
     */
    public static function titleField(array $fields): ?string
    {
        $strings = [];
        foreach ($fields as $field) {
            if (in_array($field['type'] ?? null, ['string', 'text'], true) && is_string($field['key'] ?? null)) {
                $strings[(string) $field['key']] = (int) ($field['position'] ?? 0);
            }
        }
        foreach (['title', 'name'] as $preferred) {
            if (isset($strings[$preferred])) {
                return $preferred;
            }
        }
        asort($strings);

        return array_key_first($strings);
    }

    private function title(StorageWorkbenchStructure $structure, StorageWorkbenchRecord $record): ?string
    {
        return $this->titleOf($structure, $record->recordId, $record->values);
    }

    /** @param array<array-key, mixed> $values */
    private function titleOf(StorageWorkbenchStructure $structure, string $recordId, array $values): ?string
    {
        $key = $this->titleKey($structure);
        if ($key !== null && $this->encrypted($structure, $key)) {
            return $recordId;
        }
        $value = $key === null ? null : ($values[$key] ?? null);
        if (!is_string($value)) {
            return null;
        }
        $value = trim(str_replace(["\r", "\n", "\t"], ' ', $value));

        return $value === '' ? null : mb_substr($value, 0, 200);
    }
}
