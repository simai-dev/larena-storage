<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Illuminate\Database\Connection;
use Larena\Storage\Enums\RelationKind;
use Larena\Storage\Enums\RelationStatus;
use Larena\Storage\Exceptions\RelationRejected;

/**
 * The materialized paths of a tree, made of its edges (child => parent) and never of another path: the edge says where
 * a record stands, the path only repeats it for fast reads. Whoever writes an edge (define, move, detach, an import)
 * has the paths below the record written here, in the same transaction. Whether the write is allowed is the caller's
 * question (RecordWriteRules): nothing but path and depth is written, and a repair puts a placed record's status right.
 *
 * @internal
 */
final readonly class RelationTreePaths
{
    private const CHUNK = 500;

    /** A batch that met somebody's move is read and written again. */
    private const ATTEMPTS = 3;

    public function __construct(private Connection $connection)
    {
    }

    /**
     * Where a record stands by the edges above it. With $held the edges are read as they are now and kept for share
     * until the transaction ends, so nobody moves a record above meanwhile.
     */
    public function pathOf(string $relationKey, string $recordId, bool $held = false): RelationPath
    {
        $chain = [$recordId => true];
        $current = $recordId;
        while (true) {
            $query = $this->connection->table(DatabaseRecordRelations::TABLE)
                ->where('relation_key', $relationKey)->where('tree_child_key', $current);
            $parent = ($held ? $query->sharedLock() : $query)->value('to_record_id');
            if (!is_string($parent) || $parent === $current) {
                break;
            }
            if (isset($chain[$parent])) {
                throw new RelationRejected('cycle_detected', 'The tree above the record is a circle.');
            }
            if (count($chain) >= RelationPath::MAX_DEPTH) {
                throw new RelationRejected('depth_exceeded', 'A relation path may not exceed ' . RelationPath::MAX_DEPTH . ' levels.');
            }
            $chain[$parent] = true;
            $current = $parent;
        }
        $ids = array_map('strval', array_reverse(array_keys($chain)));
        $path = RelationPath::root(array_shift($ids));
        foreach ($ids as $id) {
            $path = $path->child($id);
        }

        return $path;
    }

    /**
     * Writes the path of every record below one that now stands at $path; the order among siblings is untouched.
     *
     * @return list<string> the records below, a level after a level
     */
    public function rewriteBelow(string $relationKey, string $recordId, RelationPath $path, string $now): array
    {
        $below = [];
        $level = [$recordId => $path];
        $seen = [$recordId => true];
        while ($level !== []) {
            $next = [];
            foreach (array_chunk(array_map('strval', array_keys($level)), self::CHUNK) as $parents) {
                $rows = $this->connection->table(DatabaseRecordRelations::TABLE)
                    ->where('relation_key', $relationKey)
                    ->where('kind', RelationKind::TreeParent->value)
                    ->whereIn('to_record_id', $parents)
                    ->orderBy('to_record_id')->orderBy('order_index')->orderBy('from_record_id')
                    ->lockForUpdate()
                    ->get(['relation_id', 'from_record_id', 'to_record_id', 'path', 'depth']);
                foreach ($rows as $row) {
                    $child = (string) $row->from_record_id;
                    // A record at the top of its tree may name itself.
                    if ($child === (string) $row->to_record_id) {
                        continue;
                    }
                    if (isset($seen[$child])) {
                        throw new RelationRejected('cycle_detected', 'The tree below the record is a circle.');
                    }
                    $seen[$child] = true;
                    $childPath = $level[(string) $row->to_record_id]->child($child);
                    if ($row->path !== $childPath->toString() || (int) $row->depth !== $childPath->depth()) {
                        $this->connection->table(DatabaseRecordRelations::TABLE)->where('relation_id', $row->relation_id)
                            ->update(['path' => $childPath->toString(), 'depth' => $childPath->depth(), 'updated_at' => $now]);
                    }
                    $next[$child] = $childPath;
                    $below[] = $child;
                }
            }
            $level = $next;
        }

        return $below;
    }

    /**
     * Puts right the stored paths that differ from the edges, $batch rows at a time: each batch is read and written in
     * a transaction of its own that holds its rows and the edges above them, a row whose path is right is not written, and a second run finds nothing to do. A row
     * whose way up is a circle, is too long or ends at a record that is not there is left as it is and counted. A
     * detached record stands at the top by an edge to itself; one that has been moved under another record since is
     * active again.
     *
     * @param (callable(string $relationKey, string $schemaId, list<string> $recordIds): void)|null $rewritten hears of each batch after it is written
     * @return array{rewritten: int, circle: list<string>, too_deep: list<string>, parent_missing: list<string>} record ids of what is left
     */
    public function repair(int $batch = self::CHUNK, ?callable $rewritten = null): array
    {
        $report = ['rewritten' => 0, 'circle' => [], 'too_deep' => [], 'parent_missing' => []];
        $after = '';
        do {
            [$last, $changed, $left] = $this->connection->transaction(function () use ($after, $batch): array {
                $rows = $this->connection->table(DatabaseRecordRelations::TABLE)
                    ->where('kind', RelationKind::TreeParent->value)
                    ->where('relation_id', '>', $after)
                    ->orderBy('relation_id')->limit($batch)
                    ->lockForUpdate()
                    ->get(['relation_id', 'relation_key', 'schema_id', 'from_record_id', 'to_record_id', 'path', 'depth', 'status'])->all();
                $parents = $this->parentsAbove($rows);
                $missing = $this->missing($rows, $parents);
                $changed = [];
                $left = [];
                foreach ($rows as $row) {
                    $child = (string) $row->from_record_id;
                    $path = $this->standing($child, $parents[(string) $row->relation_key] ?? [], $missing);
                    if (is_string($path)) {
                        $left[$path][] = $child;
                        continue;
                    }
                    $values = $row->path === $path->toString() && (int) $row->depth === $path->depth() ? []
                        : ['path' => $path->toString(), 'depth' => $path->depth()];
                    if ($row->status === RelationStatus::Detached->value && $child !== (string) $row->to_record_id) {
                        $values['status'] = RelationStatus::Active->value;
                    }
                    if ($values !== []) {
                        $this->connection->table(DatabaseRecordRelations::TABLE)->where('relation_id', $row->relation_id)
                            ->update($values + ['updated_at' => gmdate('Y-m-d H:i:s')]);
                        $changed[$row->relation_key . "\n" . $row->schema_id][] = $child;
                    }
                }

                return [$rows === [] ? null : (string) $rows[array_key_last($rows)]->relation_id, $changed, $left];
            }, self::ATTEMPTS);
            foreach ($left as $why => $recordIds) {
                $report[$why] = [...$report[$why], ...$recordIds];
            }
            foreach ($changed as $tree => $recordIds) {
                $report['rewritten'] += count($recordIds);
                if ($rewritten !== null) {
                    $rewritten(explode("\n", (string) $tree, 2)[0], explode("\n", (string) $tree, 2)[1], $recordIds);
                }
            }
            $after = $last ?? '';
        } while ($last !== null);

        return $report;
    }

    /**
     * The edges above the rows, up to the top: relation => child => parent.
     *
     * @param list<\stdClass> $rows
     * @return array<string, array<string, string>>
     */
    private function parentsAbove(array $rows): array
    {
        $parents = [];
        foreach ($rows as $row) {
            $parents[(string) $row->relation_key][(string) $row->from_record_id] = (string) $row->to_record_id;
        }
        foreach ($parents as $relationKey => $known) {
            $asked = $known;
            $ask = array_values(array_diff(array_unique($known), array_map('strval', array_keys($known))));
            for ($level = 0; $ask !== [] && $level <= RelationPath::MAX_DEPTH; ++$level) {
                $found = [];
                foreach (array_chunk($ask, self::CHUNK) as $chunk) {
                    foreach ($this->connection->table(DatabaseRecordRelations::TABLE)->where('relation_key', $relationKey)
                        ->whereIn('tree_child_key', $chunk)->sharedLock()->get(['from_record_id', 'to_record_id']) as $row) {
                        $found[(string) $row->from_record_id] = (string) $row->to_record_id;
                    }
                }
                $known += $found;
                $asked += array_fill_keys($ask, '');
                $ask = array_values(array_filter(array_unique($found), static fn (string $id): bool => !isset($asked[$id])));
            }
            $parents[$relationKey] = $known;
        }

        return $parents;
    }

    /**
     * The records named above the rows that are not there.
     *
     * @param list<\stdClass> $rows
     * @param array<string, array<string, string>> $parents
     * @return array<string, true>
     */
    private function missing(array $rows, array $parents): array
    {
        if ($rows === [] || !$this->connection->getSchemaBuilder()->hasTable('larena_storage_records')) {
            return [];
        }
        $named = [];
        foreach ($parents as $known) {
            foreach ($known as $child => $parent) {
                $named[$child] = $named[$parent] = true;
            }
        }
        foreach (array_chunk(array_map('strval', array_keys($named)), self::CHUNK) as $chunk) {
            foreach ($this->connection->table('larena_storage_records')->whereIn('record_id', $chunk)->pluck('record_id') as $there) {
                unset($named[(string) $there]);
            }
        }

        return $named;
    }

    /**
     * @param array<string, string> $parents
     * @param array<string, true> $missing
     * @return RelationPath|string the path, or why there is none (a key of repair()'s report)
     */
    private function standing(string $recordId, array $parents, array $missing): RelationPath|string
    {
        $chain = [$recordId];
        $seen = [$recordId => true];
        for ($current = $recordId; isset($parents[$current]) && $parents[$current] !== $current; $current = $parents[$current]) {
            if (isset($seen[$parents[$current]])) {
                return 'circle';
            }
            if (count($chain) >= RelationPath::MAX_DEPTH) {
                return 'too_deep';
            }
            $seen[$parents[$current]] = true;
            array_unshift($chain, $parents[$current]);
        }
        if (array_intersect_key($seen, $missing) !== []) {
            return 'parent_missing';
        }

        return RelationPath::parse(implode(RelationPath::SEPARATOR, $chain));
    }
}
