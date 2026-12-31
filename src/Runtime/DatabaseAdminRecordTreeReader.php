<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Storage\Contracts\AdminRecordTreeLevels;
use Larena\Storage\Contracts\AdminRecordTreeReader;
use Larena\Storage\Exceptions\RelationRejected;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\ShortTokenSchemas;
use Larena\Storage\SchemaEvolution\StorageRecordConverter;
use Larena\Storage\SitePage\SpaceRecordArea;
use Larena\Storage\View\StorageViewQueryCompiler;
use stdClass;

/**
 * Reads the current head of every record of a structure and its active tree
 * parent in two queries; a record written under an older schema version reads
 * through the converter. An editor needs storage.record.read.
 *
 * A person whose roles come only from a space (stage «Э1», SpaceRecordArea) reads the pages of the spaces of the area
 * and the pages above them (the path the site pages tree shows, not opened, with their title, slug and state only),
 * never the rest of the tree: their right is
 * storage.workbench.record.list, which a node grant opens because every answer of it is narrowed to the area.
 *
 * A structure bigger than one tree() read is read in parts (AdminRecordTreeLevels): a record with the records above
 * it, a level of the tree a page at a time, the records whose title or slug holds a text, by the same heads, converter,
 * rights and narrowing; and how many live records stand under a record.
 */
final readonly class DatabaseAdminRecordTreeReader implements AdminRecordTreeReader, AdminRecordTreeLevels
{
    /** What a page above a person's area shows in the tree's path. */
    private const PATH_VALUES = ['title' => true, 'slug' => true, 'larena_record_state' => true];

    private const RECORDS = 'larena_storage_records';

    private const VERSIONS = 'larena_storage_record_versions';

    private const RELATIONS = 'larena_storage_record_relations';

    /** A record's state in its values: an archived record is not live. */
    private const STATE_FIELD = 'larena_record_state';

    private const ARCHIVED = 'archived';

    /** How far up a record's parents are followed: deeper than any tree, short of a loop. */
    private const DEPTH = 64;

    /** The most records one read takes, as tree() allows. */
    private const MAX_LIMIT = 2000;

    private StorageRecordConverter $converter;

    public function __construct(
        private ConnectionInterface $connection,
        private ActorOperationAuthorizer $authorizer,
        ?StorageRecordConverter $converter = null,
        private ?SpaceRecordArea $area = null,
        // Through another server's short token only the schemas their packages opened are read (T-039).
        private ShortTokenSchemas $shortTokenSchemas = new ShortTokenSchemas(),
    ) {
        $this->converter = $converter ?? new StorageRecordConverter($connection);
    }

    public function tree(string $schemaId, string $relationKey, string $actor, int $limit = 500): array
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new StorageRejected('storage_record_tree_limit_invalid');
        }
        $open = $this->openFor($actor, $schemaId);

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
            $rows[] = $this->row($schemaId, $record, $parents);
        }
        if ($open !== null) {
            $rows = self::withinArea($rows, $open);
        }
        usort($rows, static fn (array $a, array $b): int => [$a['order_index'], $a['record_id']] <=> [$b['order_index'], $b['record_id']]);

        return $rows;
    }

    public function countUpTo(string $schemaId, string $actor, int $atMost): int
    {
        if ($atMost < 1 || $atMost > self::MAX_LIMIT + 1) {
            throw new StorageRejected('storage_record_tree_limit_invalid');
        }
        $this->openFor($actor, $schemaId);

        return $this->connection->table(self::RECORDS)->where('schema_id', $schemaId)->limit($atMost)->pluck('record_id')->count();
    }

    public function lineage(string $schemaId, string $relationKey, string $actor, string $recordId): array
    {
        if ($recordId === '') {
            return [];
        }
        $open = $this->openFor($actor, $schemaId);
        $parents = [];
        $chain = [];
        for ($id = $recordId, $depth = 0; $id !== null && !isset($chain[$id]) && $depth < self::DEPTH; $depth++) {
            $chain[$id] = true;
            $edge = (array) ($this->edges($schemaId, $relationKey)->where('from_record_id', $id)->first(['to_record_id', 'order_index']) ?? []);
            $parent = isset($edge['to_record_id']) && (string) $edge['to_record_id'] !== $id ? (string) $edge['to_record_id'] : null;
            if ($parent !== null) {
                $parents[$id] = [$parent, (int) ($edge['order_index'] ?? 0)];
            }
            $id = $parent;
        }
        $heads = $this->heads($schemaId, array_map('strval', array_keys($chain)), $parents);
        if (!isset($heads[$recordId])) {
            return [];
        }
        if ($open !== null) {
            $visible = $this->visible($schemaId, $relationKey, $open);
            if (!isset($visible[$recordId])) {
                return [];
            }
            $heads = self::narrowed($heads, $visible);
        }

        return array_values($heads);
    }

    public function level(string $schemaId, string $relationKey, string $actor, ?string $parentId, int $offset, int $limit, ?array $among = null): array
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT || $offset < 0) {
            throw new StorageRejected('storage_record_tree_limit_invalid');
        }
        $open = $this->openFor($actor, $schemaId);
        $visible = $open === null ? null : $this->visible($schemaId, $relationKey, $open);
        $query = $this->childrenQuery($schemaId, $relationKey, $parentId);
        if ($among !== null) {
            $query->whereIn('r.record_id', $among);
        }
        if ($visible !== null) {
            $query->whereIn('r.record_id', array_map('strval', array_keys($visible)));
        }
        $total = $query->count('r.record_id');
        $ids = [];
        $parents = [];
        foreach ($query->offset($offset)->limit($limit)->get(['r.record_id', 'e.order_index']) as $child) {
            $id = (string) $child->record_id;
            $ids[] = $id;
            if ($parentId !== null) {
                $parents[$id] = [$parentId, (int) ($child->order_index ?? 0)];
            }
        }
        $heads = $this->heads($schemaId, $ids, $parents);
        if ($visible !== null) {
            $heads = self::narrowed($heads, $visible);
        }
        $hasChildren = [];
        if ($heads !== []) {
            $under = $this->edges($schemaId, $relationKey)
                ->whereIn('to_record_id', array_map('strval', array_keys($heads)))
                ->whereColumn('from_record_id', '!=', 'to_record_id');
            if ($visible !== null) {
                $under->whereIn('from_record_id', array_map('strval', array_keys($visible)));
            }
            $hasChildren = array_values(array_unique(array_map('strval', $under->distinct()->pluck('to_record_id')->all())));
            sort($hasChildren, SORT_STRING);
        }

        return ['rows' => array_values($heads), 'has_children' => $hasChildren, 'total' => $total];
    }

    public function ancestorIds(string $schemaId, string $relationKey, string $recordId, ?string $actor = null): array
    {
        $this->shortTokenSchemas->assertReachableBy($actor, $schemaId);
        $path = $this->edges($schemaId, $relationKey)->where('tree_child_key', $recordId)->value('path');
        if (!is_string($path) || $path === '') {
            return [];
        }

        return array_values(array_filter(array_slice(explode('/', $path), 0, -1), static fn (string $id): bool => $id !== '' && $id !== $recordId));
    }

    public function liveCountBelow(string $schemaId, string $relationKey, string $actor, string $recordId): int
    {
        if ($recordId === '') {
            return 0;
        }
        $open = $this->openFor($actor, $schemaId);
        $path = $this->edges($schemaId, $relationKey)->where('from_record_id', $recordId)->value('path');
        try {
            $prefix = (is_string($path) && $path !== '' ? RelationPath::parse($path) : RelationPath::root($recordId))->descendantPrefix();
        } catch (RelationRejected) {
            return 0;
        }
        // The edges below by their path's prefix; a removed record has no row, an archived one its head's state.
        $query = $this->connection->table(self::RELATIONS . ' as e')
            ->join(self::RECORDS . ' as r', static function (JoinClause $join): void {
                $join->on('r.schema_id', '=', 'e.schema_id')->on('r.record_id', '=', 'e.from_record_id');
            })
            ->join(self::VERSIONS . ' as v', static function (JoinClause $join): void {
                $join->on('v.schema_id', '=', 'r.schema_id')
                    ->on('v.record_id', '=', 'r.record_id')
                    ->on('v.revision', '=', 'r.current_revision');
            })
            ->where('e.relation_key', $relationKey)
            ->where('e.schema_id', $schemaId)
            ->where('e.kind', 'tree_parent')
            ->where('e.status', 'active')
            ->whereColumn('e.from_record_id', '!=', 'e.to_record_id')
            ->where('e.path', 'like', $prefix . '%')
            ->where(static function (Builder $live): void {
                $live->whereNull('v.values_json->' . self::STATE_FIELD)->orWhere('v.values_json->' . self::STATE_FIELD, '!=', self::ARCHIVED);
            });
        if ($open !== null) {
            $query->whereIn('e.from_record_id', array_map('strval', array_keys($this->visible($schemaId, $relationKey, $open))));
        }

        return (int) $query->distinct()->count('e.from_record_id');
    }

    public function search(string $schemaId, string $relationKey, string $actor, string $text, int $offset, int $limit): array
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT || $offset < 0) {
            throw new StorageRejected('storage_record_tree_limit_invalid');
        }
        $open = $this->openFor($actor, $schemaId);
        $needle = StorageViewQueryCompiler::lower(trim($text));
        if ($needle === '' || $open === []) {
            return ['rows' => [], 'more' => false];
        }
        // A plain substring: the person's % and _ are letters, not wildcards (escaped with «!», as MySQL and SQLite read it).
        $pattern = '%' . strtr($needle, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $edge = static function (JoinClause $join) use ($relationKey): void {
            $join->on('e.schema_id', '=', 'r.schema_id')
                ->on('e.from_record_id', '=', 'r.record_id')
                ->where('e.relation_key', '=', $relationKey)
                ->where('e.kind', '=', 'tree_parent')
                ->where('e.status', '=', 'active')
                ->whereColumn('e.to_record_id', '!=', 'e.from_record_id');
        };
        // The heads, their tree parent and the schema's current version, in one query.
        $query = $this->connection->table(self::RECORDS . ' as r')
            ->join(self::VERSIONS . ' as v', static function (JoinClause $join): void {
                $join->on('v.schema_id', '=', 'r.schema_id')
                    ->on('v.record_id', '=', 'r.record_id')
                    ->on('v.revision', '=', 'r.current_revision');
            })
            ->leftJoin(self::RELATIONS . ' as e', $edge)
            ->where('r.schema_id', $schemaId);
        // The field's value as the connection reads JSON (json_unquote(json_extract(…)) in MySQL), lowered, «ё» read as «е».
        $grammar = $query->getGrammar();
        $matches = static fn (string $field): string => StorageViewQueryCompiler::sqlFolded('lower(' . $grammar->wrap('v.values_json->' . $field) . ')', $pattern) . " like ? escape '!'";
        $query
            ->where(static function (Builder $found) use ($matches, $pattern): void {
                $found->whereRaw($matches('title'), [$pattern])->orWhereRaw($matches('slug'), [$pattern]);
            })
            ->where(static function (Builder $live): void {
                $live->whereNull('v.values_json->' . self::STATE_FIELD)->orWhere('v.values_json->' . self::STATE_FIELD, '!=', self::ARCHIVED);
            });
        if ($open !== null) {
            // A person of spaces finds their own pages: the path above them is shown, not searched.
            $query->whereIn('r.record_id', $open);
        }
        $found = $query->orderBy('r.created_at')->orderBy('r.record_id')
            ->offset($offset)->limit($limit + 1)
            ->select(['r.record_id', 'r.owner_ref', 'r.current_revision', 'r.current_schema_version', 'v.values_json', 'e.to_record_id', 'e.order_index'])
            ->selectSub(fn ($sub) => $sub->from('larena_storage_schema_versions')->selectRaw('max(version)')->where('schema_id', $schemaId), 'latest_schema_version')
            ->get()->all();
        $more = count($found) > $limit;
        $rows = [];
        foreach (array_slice($found, 0, $limit) as $record) {
            $id = (string) $record->record_id;
            $parents = $record->to_record_id !== null ? [$id => [(string) $record->to_record_id, (int) $record->order_index]] : [];
            $rows[] = $this->row($schemaId, $record, $parents);
        }

        return ['rows' => $rows, 'more' => $more];
    }

    /**
     * The person's open records of the structure (null when the person is not limited to spaces), after the right a
     * read of the tree asks: storage.record.read, or the narrowed storage.workbench.record.list for a person of spaces.
     *
     * @return list<string>|null
     */
    private function openFor(string $actor, string $schemaId): ?array
    {
        $open = $this->area === null || $this->area->isWhole($actor, 'storage.record.read')
            ? null : $this->area->openRecords($actor, $schemaId, 'storage.workbench.record.list');
        $this->authorizer->assertAllowed($actor, $open === null ? 'storage.record.read' : 'storage.workbench.record.list');
        // Every read of the tree comes here first: through another server's short token a closed schema is refused.
        $this->shortTokenSchemas->assertReachable($actor, $schemaId);

        return $open;
    }

    /** The active tree edges of a relation in a structure. */
    private function edges(string $schemaId, string $relationKey): Builder
    {
        return $this->connection->table(self::RELATIONS)
            ->where('relation_key', $relationKey)
            ->where('schema_id', $schemaId)
            ->where('kind', 'tree_parent')
            ->where('status', 'active');
    }

    /** The records right under a parent in sibling order, or the records with no parent by id: one level of the tree. */
    private function childrenQuery(string $schemaId, string $relationKey, ?string $parentId): Builder
    {
        $edge = static function (JoinClause $join) use ($relationKey): void {
            $join->on('e.schema_id', '=', 'r.schema_id')
                ->on('e.from_record_id', '=', 'r.record_id')
                ->where('e.relation_key', '=', $relationKey)
                ->where('e.kind', '=', 'tree_parent')
                ->where('e.status', '=', 'active')
                ->whereColumn('e.to_record_id', '!=', 'e.from_record_id');
        };
        $query = $this->connection->table(self::RECORDS . ' as r')->where('r.schema_id', $schemaId);
        if ($parentId === null) {
            return $query->leftJoin(self::RELATIONS . ' as e', $edge)->whereNull('e.from_record_id')->orderBy('r.record_id');
        }

        return $query->join(self::RELATIONS . ' as e', $edge)->where('e.to_record_id', $parentId)
            ->orderBy('e.order_index')->orderBy('r.record_id');
    }

    /**
     * The current heads of the records, as tree() reads them, in the order of $ids; a record not there is left out.
     *
     * @param list<string> $ids
     * @param array<string, array{0: string, 1: int}> $parents record id => [parent, order among its siblings]
     * @return array<string, array{record_id: string, parent_record_id: ?string, order_index: int, revision: int, schema_version: int, owner_ref: string, values: array<string, mixed>}>
     */
    private function heads(string $schemaId, array $ids, array $parents): array
    {
        $read = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($this->connection->table(self::RECORDS . ' as r')
                ->join(self::VERSIONS . ' as v', static function (JoinClause $join): void {
                    $join->on('v.schema_id', '=', 'r.schema_id')
                        ->on('v.record_id', '=', 'r.record_id')
                        ->on('v.revision', '=', 'r.current_revision');
                })
                ->where('r.schema_id', $schemaId)
                ->whereIn('r.record_id', $chunk)
                ->select(['r.record_id', 'r.owner_ref', 'r.current_revision', 'r.current_schema_version', 'v.values_json'])
                ->selectSub(fn ($query) => $query->from('larena_storage_schema_versions')->selectRaw('max(version)')->where('schema_id', $schemaId), 'latest_schema_version')
                ->get() as $record) {
                $read[(string) $record->record_id] = $this->row($schemaId, $record, $parents);
            }
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($read[$id])) {
                $ordered[$id] = $read[$id];
            }
        }

        return $ordered;
    }

    /**
     * One row of the tree: a record's current head, its values at the schema's current version, its tree parent.
     *
     * @param array<string, array{0: string, 1: int}> $parents
     * @return array{record_id: string, parent_record_id: ?string, order_index: int, revision: int, schema_version: int, owner_ref: string, values: array<string, mixed>}
     */
    private function row(string $schemaId, stdClass $record, array $parents): array
    {
        $decoded = json_decode((string) $record->values_json, true);
        $values = [];
        foreach (is_array($decoded) ? $decoded : [] as $key => $value) {
            $values[(string) $key] = $value;
        }
        $recordId = (string) $record->record_id;
        // A record moved to the top keeps its edge, which then names the record itself: it has no parent.
        $edge = ($parents[$recordId][0] ?? $recordId) === $recordId ? null : $parents[$recordId];
        $version = (int) $record->current_schema_version;
        $currentVersion = (int) $record->latest_schema_version;
        if ($version < $currentVersion) {
            $values = $this->converter->convert($schemaId, $version, $currentVersion, $values);
        }

        return [
            'record_id' => $recordId,
            'parent_record_id' => $edge[0] ?? null,
            'order_index' => $edge[1] ?? 0,
            'revision' => (int) $record->current_revision,
            'schema_version' => $version,
            'owner_ref' => (string) $record->owner_ref,
            'values' => $values,
        ];
    }

    /**
     * What a person limited to spaces reads of the tree: their open records (true) and the records above them (false),
     * the path the tree shows to a space.
     *
     * @param list<string> $open
     * @return array<string, bool>
     */
    private function visible(string $schemaId, string $relationKey, array $open): array
    {
        $parents = [];
        foreach ($this->edges($schemaId, $relationKey)->get(['from_record_id', 'to_record_id']) as $edge) {
            if ((string) $edge->from_record_id !== (string) $edge->to_record_id) {
                $parents[(string) $edge->from_record_id] = (string) $edge->to_record_id;
            }
        }
        $visible = array_fill_keys($open, true);
        foreach ($open as $recordId) {
            for ($up = $parents[$recordId] ?? null, $depth = 0; $up !== null && !isset($visible[$up]) && $depth < self::DEPTH; $up = $parents[$up] ?? null, $depth++) {
                $visible[$up] = false;
            }
        }

        return $visible;
    }

    /**
     * The rows a person limited to spaces reads: only those of $visible, a record above the area keeping its title, its
     * slug and its state only (PATH_VALUES).
     *
     * @param array<string, array{record_id: string, parent_record_id: ?string, order_index: int, revision: int, schema_version: int, owner_ref: string, values: array<string, mixed>}> $rows
     * @param array<string, bool> $visible
     * @return array<string, array{record_id: string, parent_record_id: ?string, order_index: int, revision: int, schema_version: int, owner_ref: string, values: array<string, mixed>}>
     */
    private static function narrowed(array $rows, array $visible): array
    {
        $kept = [];
        foreach ($rows as $id => $row) {
            if (!isset($visible[$id])) {
                continue;
            }
            if ($visible[$id] === false) {
                $row['values'] = array_intersect_key($row['values'], self::PATH_VALUES);
            }
            $kept[$id] = $row;
        }

        return $kept;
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
