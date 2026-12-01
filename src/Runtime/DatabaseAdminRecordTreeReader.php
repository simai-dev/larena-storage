<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Illuminate\Database\ConnectionInterface;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Storage\Contracts\AdminRecordTreeReader;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\SchemaEvolution\StorageRecordConverter;
use Larena\Storage\SitePage\SpaceRecordArea;

/**
 * Reads the current head of every record of a structure and its active tree
 * parent in two queries; a record written under an older schema version reads
 * through the converter. An editor needs storage.record.read.
 *
 * A person whose roles come only from a space (stage «Э1», SpaceRecordArea) reads the pages of the spaces of the area
 * and the pages above them (the path the site pages tree shows, not opened, with their title, slug and state only),
 * never the rest of the tree: their right is
 * storage.workbench.record.list, which a node grant opens because every answer of it is narrowed to the area.
 */
final readonly class DatabaseAdminRecordTreeReader implements AdminRecordTreeReader
{
    /** What a page above a person's area shows in the tree's path. */
    private const PATH_VALUES = ['title' => true, 'slug' => true, 'larena_record_state' => true];

    private StorageRecordConverter $converter;

    public function __construct(
        private ConnectionInterface $connection,
        private ActorOperationAuthorizer $authorizer,
        ?StorageRecordConverter $converter = null,
        private ?SpaceRecordArea $area = null,
    ) {
        $this->converter = $converter ?? new StorageRecordConverter($connection);
    }

    public function tree(string $schemaId, string $relationKey, string $actor, int $limit = 500): array
    {
        if ($limit < 1 || $limit > 2000) {
            throw new StorageRejected('storage_record_tree_limit_invalid');
        }
        $open = $this->area?->openRecords($actor, $schemaId);
        $this->authorizer->assertAllowed($actor, $open === null ? 'storage.record.read' : 'storage.workbench.record.list');

        $records = $this->connection->table('larena_storage_records as r')
            ->join('larena_storage_record_versions as v', static function ($join): void {
                $join->on('v.schema_id', '=', 'r.schema_id')
                    ->on('v.record_id', '=', 'r.record_id')
                    ->on('v.revision', '=', 'r.current_revision');
            })
            ->where('r.schema_id', $schemaId)
            ->orderBy('r.created_at')
            ->orderBy('r.record_id')
            ->limit($limit)
            ->select(['r.record_id', 'r.owner_ref', 'r.current_revision', 'r.current_schema_version', 'v.values_json'])
            // The schema's current version, in the same query.
            ->selectSub(fn ($query) => $query->from('larena_storage_schema_versions')->selectRaw('max(version)')->where('schema_id', $schemaId), 'latest_schema_version')
            ->get();

        $parents = [];
        foreach ($this->connection->table('larena_storage_record_relations')
            ->where('relation_key', $relationKey)
            ->where('schema_id', $schemaId)
            ->where('kind', 'tree_parent')
            ->where('status', 'active')
            ->get(['from_record_id', 'to_record_id', 'order_index']) as $relation) {
            $parents[(string) $relation->from_record_id] = [(string) $relation->to_record_id, (int) $relation->order_index];
        }

        $rows = [];
        foreach ($records as $record) {
            $decoded = json_decode((string) $record->values_json, true);
            $values = [];
            foreach (is_array($decoded) ? $decoded : [] as $key => $value) {
                $values[(string) $key] = $value;
            }
            $recordId = (string) $record->record_id;
            $version = (int) $record->current_schema_version;
            $currentVersion = (int) $record->latest_schema_version;
            if ($version < $currentVersion) {
                $values = $this->converter->convert($schemaId, $version, $currentVersion, $values);
            }
            $rows[] = [
                'record_id' => $recordId,
                'parent_record_id' => $parents[$recordId][0] ?? null,
                'order_index' => $parents[$recordId][1] ?? 0,
                'revision' => (int) $record->current_revision,
                'schema_version' => (int) $record->current_schema_version,
                'owner_ref' => (string) $record->owner_ref,
                'values' => $values,
            ];
        }
        if ($open !== null) {
            $rows = self::withinArea($rows, $open);
        }
        usort($rows, static fn (array $a, array $b): int => [$a['order_index'], $a['record_id']] <=> [$b['order_index'], $b['record_id']]);

        return $rows;
    }

    /**
     * The rows of the open records and of the pages above them, which the tree shows as the path to a space; a page above
     * keeps only its title, its slug and its state (PATH_VALUES), never its other fields.
     *
     * @param list<array{record_id: string, parent_record_id: ?string, order_index: int, revision: int, schema_version: int, owner_ref: string, values: array<string, mixed>}> $rows
     * @param list<string> $open
     * @return list<array{record_id: string, parent_record_id: ?string, order_index: int, revision: int, schema_version: int, owner_ref: string, values: array<string, mixed>}>
     */
    private static function withinArea(array $rows, array $open): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $byId[$row['record_id']] = $row;
        }
        $kept = [];
        foreach ($open as $recordId) {
            for ($id = $recordId; $id !== null && isset($byId[$id]) && !isset($kept[$id]); $id = $byId[$id]['parent_record_id']) {
                $kept[$id] = true;
            }
        }

        $open = array_fill_keys($open, true);
        $rows = array_values(array_filter($rows, static fn (array $row): bool => isset($kept[$row['record_id']])));
        foreach ($rows as $index => $row) {
            if (!isset($open[$row['record_id']])) {
                // A page above the area is a step of the path only: its title, its address and whether it is archived.
                $rows[$index]['values'] = array_intersect_key($row['values'], self::PATH_VALUES);
            }
        }

        return $rows;
    }
}
