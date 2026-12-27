<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Illuminate\Database\Connection;
use Larena\Storage\Audit\RelationAuditEventCatalog;
use Larena\Storage\Contracts\RecordRelations;
use Larena\Storage\Contracts\RecordTreeListener;
use Larena\Storage\Contracts\RelationDescriptor;
use Larena\Storage\Contracts\RelationRecord;
use Larena\Storage\Contracts\RelationTargets;
use Larena\Storage\Contracts\RelationTraversalPage;
use Larena\Storage\Contracts\StorageSecurityEvent;
use Larena\Storage\Contracts\StorageSecurityEventSink;
use Larena\Storage\Enums\RelationDeletePolicy;
use Larena\Storage\Enums\RelationKind;
use Larena\Storage\Enums\RelationStatus;
use Larena\Storage\Exceptions\DatabaseFailure;
use Larena\Storage\Exceptions\RelationRejected;
use Throwable;

/**
 * Relations and trees on one table, with no recursive query anywhere.
 *
 * Children are read by parent; ancestors are read from the child's materialized
 * path; a subtree is a prefix match. That keeps the behaviour identical on MySQL
 * 5.7, MySQL 8 and SQLite, which is the constraint the whole design serves.
 *
 * The single parent per child is enforced by a unique index rather than by a check
 * in this class, because a check can lose a race and an index cannot.
 */
final class DatabaseRecordRelations implements RecordRelations
{
    public const TABLE = 'larena_storage_record_relations';

    public const DEFAULT_BUDGET = 2000;

    /**
     * @param RelationTargets|null $targets what the records are; without it (a package test
     *                                      of the bare table) targets are not checked
     * @param (\Closure(): ?RecordTreeListener)|null $treeListener what hears a tree's edges change, built at its first use
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly ?RelationTargets $targets = null,
        private readonly ?StorageSecurityEventSink $securityEvents = null,
        private readonly ?\Closure $treeListener = null,
        // Whether the records take a write (RecordWriteRules: an archived space): asked before an edge is made or moved,
        // with the record it is put under, so nothing is placed in or taken out of such a space.
        private readonly RecordWriteRules $rules = new RecordWriteRules(),
    ) {
    }

    /** Refuses a write to the edges of records of an archived space, before anything is written. */
    private function assertWritable(string $schemaId, string ...$recordIds): void
    {
        $why = $this->rules->whyNotWritable($schemaId, ...$recordIds);
        if ($why !== null) {
            throw new RelationRejected($why, 'The record lies in an archived space: nothing is written to it until the space is restored.');
        }
    }

    /** @phpstan-impure */
    public function define(
        RelationDescriptor $descriptor,
        string $schemaId,
        string $fromRecordId,
        string $toRecordId,
        string $actorId,
        ?int $orderIndex = null,
        ?string $correlationId = null,
    ): RelationRecord {
        $this->assertSchema();
        $this->assertRecordId($fromRecordId);
        $this->assertRecordId($toRecordId);

        if ($fromRecordId === $toRecordId) {
            throw new RelationRejected('cycle_detected', 'A record cannot relate to itself in a tree or a reference.');
        }

        $relationId = RelationRecord::identity($descriptor->relationKey, $fromRecordId, $toRecordId);
        if (strlen($relationId) > 190) {
            throw new RelationRejected('relation_identity_too_long', 'Relation identity exceeds 190 characters.');
        }

        $this->assertTargets($descriptor, $schemaId, $fromRecordId, $toRecordId);
        // A tree edge places the record under the other one; a reference is the write of the record that holds it.
        $this->assertWritable($schemaId, $fromRecordId, ...($descriptor->kind->isTree() ? [$toRecordId] : []));
        if ($descriptor->kind->isTree()) {
            $this->listener()?->placing($descriptor->relationKey, $schemaId, $fromRecordId, $toRecordId);
        }

        $path = null;
        $depth = 0;
        $order = 0;
        $now = $this->now();

        try {
            $this->connection->transaction(function () use ($relationId, $descriptor, $schemaId, $fromRecordId, $toRecordId, $actorId, $orderIndex, $correlationId, $now, &$path, &$depth, &$order): void {
                $below = [];
                if ($descriptor->kind->isTree()) {
                    $placed = $this->placeUnder($descriptor->relationKey, $schemaId, $fromRecordId, $toRecordId);
                    $path = $placed->toString();
                    $depth = $placed->depth();
                    // The record may have a branch of its own already: it comes along.
                    $below = $this->paths()->rewriteBelow($descriptor->relationKey, $fromRecordId, $placed, $now);
                }
                $order = $orderIndex ?? $this->nextOrderIndex($descriptor->relationKey, $toRecordId);
                $this->insertAudited($relationId, $descriptor, $schemaId, $fromRecordId, $toRecordId, $actorId, $correlationId, [
                    'relation_id' => $relationId,
                    'relation_key' => $descriptor->relationKey,
                    'schema_id' => $schemaId,
                    'from_record_id' => $fromRecordId,
                    'to_record_id' => $toRecordId,
                    'kind' => $descriptor->kind->value,
                    // NULL for a reference, the child id for a tree edge: this column
                    // is the single-parent guarantee.
                    'tree_child_key' => $descriptor->kind->isTree() ? $fromRecordId : null,
                    'path' => $path,
                    'depth' => $depth,
                    'order_index' => $order,
                    'delete_policy' => $descriptor->deletePolicy->value,
                    'status' => RelationStatus::Active->value,
                    'created_by' => $actorId,
                    'correlation_id' => $correlationId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $below);
            });
        } catch (Throwable $failure) {
            if (DatabaseFailure::isUnique($failure)) {
                // Which unique index fired tells the caller what they did.
                throw new RelationRejected(
                    $descriptor->kind->isTree() && $this->treeEdgeForChild($descriptor->relationKey, $fromRecordId) !== null
                        ? 'second_tree_parent'
                        : 'duplicate_relation',
                    'The relation already exists.',
                );
            }

            throw $failure;
        }

        if ($descriptor->kind->isTree()) {
            $this->listener()?->placed($descriptor->relationKey, $schemaId, $fromRecordId, $toRecordId, $actorId, $correlationId);
        }

        return new RelationRecord(
            relationId: $relationId,
            relationKey: $descriptor->relationKey,
            schemaId: $schemaId,
            fromRecordId: $fromRecordId,
            toRecordId: $toRecordId,
            kind: $descriptor->kind,
            deletePolicy: $descriptor->deletePolicy,
            status: RelationStatus::Active,
            path: $path,
            depth: $depth,
            orderIndex: $order,
            createdBy: $actorId,
            correlationId: $correlationId,
        );
    }

    /**
     * @return list<RelationRecord>
     * @phpstan-impure
     */
    public function resolve(string $relationKey, string $fromRecordId): array
    {
        $this->assertSchema();

        $rows = $this->connection->table(self::TABLE)
            ->where('relation_key', $relationKey)
            ->where('from_record_id', $fromRecordId)
            ->where('status', RelationStatus::Active->value)
            ->orderBy('order_index')
            ->orderBy('to_record_id')
            ->get();

        $records = [];
        foreach ($rows as $row) {
            $records[] = $this->hydrate((array) $row);
        }

        return $records;
    }

    /** @phpstan-impure */
    public function children(
        string $relationKey,
        string $parentRecordId,
        ?int $budget = null,
        ?callable $visibilityFilter = null,
    ): RelationTraversalPage {
        $this->assertSchema();
        $limit = $this->budget($budget);

        $rows = $this->connection->table(self::TABLE)
            ->where('relation_key', $relationKey)
            ->where('to_record_id', $parentRecordId)
            ->where('kind', RelationKind::TreeParent->value)
            ->where('status', RelationStatus::Active->value)
            ->orderBy('order_index')
            ->orderBy('from_record_id')
            // One row beyond the budget, so truncation is observed rather than
            // guessed from a full page.
            ->limit($limit + 1)
            ->get();

        return $this->page($rows->all(), $limit, $visibilityFilter, [$parentRecordId]);
    }

    /** @phpstan-impure */
    public function ancestors(
        string $relationKey,
        string $recordId,
        ?int $budget = null,
        ?callable $visibilityFilter = null,
    ): RelationTraversalPage {
        $this->assertSchema();
        $limit = $this->budget($budget);

        $edge = $this->treeEdgeForChild($relationKey, $recordId);
        if ($edge === null || $edge->path === null) {
            return new RelationTraversalPage([], false, 0, $limit);
        }

        $ancestorIds = RelationPath::parse($edge->path)->ancestorIds();
        if ($ancestorIds === []) {
            return new RelationTraversalPage([], false, 0, $limit);
        }

        // The path already holds the ancestry, so this is one query by id set and
        // never a walk up the table.
        $rows = $this->connection->table(self::TABLE)
            ->where('relation_key', $relationKey)
            // A detached edge marks a former child that became a root: it is still
            // the ancestor of its own subtree, so its status does not filter it out.
            ->where('kind', RelationKind::TreeParent->value)
            ->whereIn('from_record_id', $ancestorIds)
            ->get()
            ->keyBy('from_record_id');

        $ordered = [];
        foreach ($ancestorIds as $ancestorId) {
            $row = $rows->get($ancestorId);
            if ($row !== null) {
                $ordered[] = $row;
            }
        }

        return $this->page(array_slice($ordered, 0, $limit + 1), $limit, $visibilityFilter, [$recordId]);
    }

    /** @phpstan-impure */
    public function move(
        string $relationKey,
        string $recordId,
        ?string $newParentRecordId,
        string $actorId,
        ?int $orderIndex = null,
        ?string $correlationId = null,
    ): RelationTraversalPage {
        $this->assertSchema();

        $edge = $this->treeEdgeForChild($relationKey, $recordId)
            ?? throw new RelationRejected('unknown_relation', 'The record has no tree edge for this relation.');

        $schemaId = $edge->schemaId;
        $parentBefore = $edge->toRecordId;
        if ($newParentRecordId === $recordId) {
            throw new RelationRejected('cycle_detected', 'A record cannot become its own parent.');
        }

        $this->assertParent($schemaId, $recordId, $newParentRecordId);
        $this->assertWritable($schemaId, $recordId, ...($newParentRecordId === null ? [] : [$newParentRecordId]));
        $this->listener()?->placing($relationKey, $schemaId, $recordId, $newParentRecordId);

        $moved = [];

        $this->connection->transaction(function () use (
            $relationKey,
            $recordId,
            $newParentRecordId,
            $parentBefore,
            $schemaId,
            $orderIndex,
            $actorId,
            $correlationId,
            &$moved,
        ): void {
            $now = $this->now();
            $newPath = $this->placeUnder($relationKey, $schemaId, $recordId, $newParentRecordId);
            // The edge as it is now: somebody else may have moved the record since the call began. Theirs stands.
            $edge = $this->treeEdgeForChild($relationKey, $recordId, true)
                ?? throw new RelationRejected('unknown_relation', 'The record has no tree edge for this relation.');
            if ($edge->toRecordId !== $parentBefore) {
                throw new RelationRejected('tree_parent_changed', 'The record was moved by somebody else meanwhile.');
            }
            $order = $orderIndex ?? $this->nextOrderIndex($relationKey, $newParentRecordId ?? $recordId);

            // The identity encodes the parent, so a move rewrites it too. Leaving
            // the old identity in place would mean a primary key that names a
            // parent the row no longer has — true of the row when it was created
            // and false of the row as it is.
            $this->connection->table(self::TABLE)
                ->where('relation_id', $edge->relationId)
                ->update([
                    'relation_id' => RelationRecord::identity(
                        $relationKey,
                        $recordId,
                        $newParentRecordId ?? $recordId,
                    ),
                    'to_record_id' => $newParentRecordId ?? $recordId,
                    'path' => $newPath->toString(),
                    'depth' => $newPath->depth(),
                    'order_index' => $order,
                    // A record detached from a deleted parent is in the tree again once it is put under another one.
                    'status' => $newParentRecordId === null ? $edge->status->value : RelationStatus::Active->value,
                    'created_by' => $edge->createdBy ?? $actorId,
                    'correlation_id' => $correlationId,
                    'updated_at' => $now,
                ]);

            // Every record below keeps its place relative to the moved one; sibling order is untouched.
            $this->paths()->rewriteBelow($relationKey, $recordId, $newPath, $now);

            $moved = $this->connection->table(self::TABLE)
                ->where('relation_key', $relationKey)
                ->where('kind', RelationKind::TreeParent->value)
                ->where(function ($query) use ($newPath): void {
                    $query->where('path', $newPath->toString())
                        ->orWhere('path', 'like', $newPath->descendantPrefix() . '%');
                })
                ->orderBy('depth')
                ->orderBy('order_index')
                ->get()
                ->all();

            // One event for the whole move, naming every record whose path changed.
            $this->emit(RelationAuditEventCatalog::MOVED, $actorId, $recordId, $correlationId, [
                'relation_key' => $relationKey,
                'record_id' => $recordId,
                'from_parent_record_id' => $edge->toRecordId === $recordId ? null : $edge->toRecordId,
                'to_parent_record_id' => $newParentRecordId,
                'moved_record_ids' => array_map(static fn ($row): string => (string) ((array) $row)['from_record_id'], $moved),
            ]);
        });

        $this->listener()?->placed($relationKey, $schemaId, $recordId, $newParentRecordId, $actorId, $correlationId);

        return $this->page($moved, $this->budget(null), null);
    }

    private function listener(): ?RecordTreeListener
    {
        return $this->treeListener === null ? null : ($this->treeListener)();
    }

    /**
     * @return array<string, mixed>
     * @phpstan-impure
     */
    public function deleteRecord(
        string $relationKey,
        string $recordId,
        string $actorId,
        ?string $correlationId = null,
    ): array {
        $this->assertSchema();

        $edge = $this->treeEdgeForChild($relationKey, $recordId);
        // A record with no edge is at the top of its tree: nothing is above it, and its schema is not asked.
        $this->assertWritable($edge === null ? '' : $edge->schemaId, $recordId);
        $policy = $edge === null ? $this->declaredPolicy($relationKey) : $edge->deletePolicy;

        $descendantQuery = fn () => $this->connection->table(self::TABLE)
            ->where('relation_key', $relationKey)
            ->where('kind', RelationKind::TreeParent->value)
            ->where('path', 'like', ($edge === null ? $recordId : (string) $edge->path) . RelationPath::SEPARATOR . '%');

        // A record at the top of its tree may have no edge of its own and records under it all the same.
        $descendantCount = $descendantQuery()->count();
        $treeSchemaId = $edge === null ? $descendantQuery()->value('schema_id') : $edge->schemaId;

        if ($policy === RelationDeletePolicy::Restrict && $descendantCount > 0) {
            throw new RelationRejected(
                'delete_restricted',
                'The record has ' . $descendantCount . ' descendant(s) and the relation restricts deletion.',
            );
        }

        $removed = [];
        $detached = [];

        $this->connection->transaction(function () use (
            $relationKey,
            $recordId,
            $policy,
            $descendantQuery,
            $actorId,
            $correlationId,
            &$removed,
            &$detached,
        ): void {
            $now = $this->now();

            if ($policy === RelationDeletePolicy::Cascade) {
                foreach ($descendantQuery()->get() as $row) {
                    $removed[] = (string) ((array) $row)['from_record_id'];
                }

                $descendantQuery()->delete();
            }

            if ($policy === RelationDeletePolicy::Detach) {
                // The descendants stay reachable: only the edge to the removed
                // record is detached, and each former child becomes a root.
                $children = $this->connection->table(self::TABLE)
                    ->where('relation_key', $relationKey)
                    ->where('to_record_id', $recordId)
                    // A detached root points at itself; it is not its own child.
                    ->where('from_record_id', '!=', $recordId)
                    ->where('kind', RelationKind::TreeParent->value)
                    ->get();

                foreach ($children as $row) {
                    $row = (array) $row;
                    $detached[] = (string) $row['from_record_id'];
                    $this->detachChild($row, $correlationId, $now);
                }
            }

            $this->emit(RelationAuditEventCatalog::DELETED, $actorId, $recordId, $correlationId, [
                'relation_key' => $relationKey,
                'record_id' => $recordId,
                'policy' => $policy->value,
                'removed_record_ids' => $removed,
                'detached_record_ids' => $detached,
            ]);

            // The record's own edges go in every policy.
            $this->connection->table(self::TABLE)
                ->where('relation_key', $relationKey)
                ->where(function ($query) use ($recordId): void {
                    $query->where('from_record_id', $recordId)->orWhere('to_record_id', $recordId);
                })
                ->when($policy === RelationDeletePolicy::Detach, function ($query) use ($recordId) {
                    // A detached child keeps its own row, rewritten above.
                    return $query->where('from_record_id', $recordId);
                })
                ->delete();
        });

        if (is_string($treeSchemaId)) {
            $this->listener()?->removed($relationKey, $treeSchemaId);
        }

        return [
            'relation_key' => $relationKey,
            'record_id' => $recordId,
            'policy' => $policy->value,
            'descendant_count' => $descendantCount,
            'removed' => $removed,
            'detached' => $detached,
        ];
    }

    /**
     * @return array<string, mixed>
     * @phpstan-impure
     */
    public function explain(string $relationKey, string $recordId): array
    {
        $this->assertSchema();

        $edge = $this->treeEdgeForChild($relationKey, $recordId);

        // Counted separately from the tree edge: an explain that folded the two
        // together would report a record with one parent and no references as
        // having one reference.
        $referenceCount = 0;
        foreach ($this->resolve($relationKey, $recordId) as $relation) {
            if (!$relation->kind->isTree()) {
                ++$referenceCount;
            }
        }

        return [
            'relation_key' => $relationKey,
            'record_id' => $recordId,
            'has_tree_edge' => $edge !== null,
            'path' => $edge === null ? null : $edge->path,
            'depth' => $edge === null ? 0 : $edge->depth,
            'parent_record_id' => $edge === null ? null : $edge->toRecordId,
            'reference_count' => $referenceCount,
            'traversal_budget' => self::DEFAULT_BUDGET,
            'audit_events' => \Larena\Storage\Audit\RelationAuditEventCatalog::all(),
        ];
    }

    /** @phpstan-impure */
    private function treeEdgeForChild(string $relationKey, string $childRecordId, bool $held = false): ?RelationRecord
    {
        $query = $this->connection->table(self::TABLE)
            ->where('relation_key', $relationKey)
            ->where('tree_child_key', $childRecordId);
        $row = ($held ? $query->lockForUpdate() : $query)->first();

        return $row === null ? null : $this->hydrate((array) $row);
    }

    /** @phpstan-impure */
    private function declaredPolicy(string $relationKey): RelationDeletePolicy
    {
        $row = $this->connection->table(self::TABLE)->where('relation_key', $relationKey)->first();
        if ($row === null) {
            // Nothing declares this relation, so nothing may be assumed about it.
            throw new RelationRejected('unknown_relation', 'No relation is declared for ' . $relationKey . '.');
        }

        return RelationDeletePolicy::from((string) ((array) $row)['delete_policy']);
    }

    /**
     * Turn rows into a page, applying the caller's visibility filter.
     *
     * Redaction is the delicate part. A materialized path spells out every
     * ancestor id and every edge names its parent, so handing those back to a
     * caller who is being filtered would leak exactly what the filter hides. But
     * blanking every identifier would also hide ancestors the caller *may* read,
     * which makes the answer useless for building a tree.
     *
     * So the filter is evaluated for the whole slice first, and only the ids it
     * rejected are masked — plus the ids the caller already supplied, which are
     * never a leak because the caller named them.
     *
     * @param list<mixed> $rows
     * @param list<string> $knownIds ids the caller passed in and therefore knows
     */
    private function page(array $rows, int $limit, ?callable $visibilityFilter, array $knownIds = []): RelationTraversalPage
    {
        $truncated = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        $hydrated = [];
        foreach ($rows as $row) {
            $hydrated[] = $this->hydrate((array) $row);
        }

        if ($visibilityFilter === null) {
            return new RelationTraversalPage($hydrated, $truncated, 0, $limit);
        }

        $visible = [];
        $filtered = 0;
        foreach ($hydrated as $record) {
            if ($visibilityFilter($record) === true) {
                $visible[] = $record;

                continue;
            }

            ++$filtered;
        }

        $knownSet = array_fill_keys($knownIds, true);
        foreach ($visible as $record) {
            $knownSet[$record->fromRecordId] = true;
        }

        $records = [];
        foreach ($visible as $record) {
            $records[] = $this->redact($record, $knownSet);
        }

        return new RelationTraversalPage($records, $truncated, $filtered, $limit);
    }

    /**
     * Replace every identifier the caller is not allowed to learn with `*`,
     * keeping the depth and the order, which are structural rather than
     * identifying.
     *
     * @param array<string, bool> $knownIds
     */
    private function redact(RelationRecord $record, array $knownIds): RelationRecord
    {
        $parentVisible = isset($knownIds[$record->toRecordId]);
        $path = $record->path;

        if ($path !== null) {
            $segments = [];
            foreach (RelationPath::parse($path)->segments as $segment) {
                $segments[] = $segment === $record->fromRecordId || isset($knownIds[$segment]) ? $segment : '*';
            }

            $path = implode(RelationPath::SEPARATOR, $segments);
        }

        $parent = $parentVisible ? $record->toRecordId : '*';

        return new RelationRecord(
            relationId: $parentVisible
                ? $record->relationId
                : RelationRecord::identity($record->relationKey, $record->fromRecordId, '*'),
            relationKey: $record->relationKey,
            schemaId: $record->schemaId,
            fromRecordId: $record->fromRecordId,
            toRecordId: $parent,
            kind: $record->kind,
            deletePolicy: $record->deletePolicy,
            status: $record->status,
            path: $path,
            depth: $record->depth,
            orderIndex: $record->orderIndex,
            createdBy: $record->createdBy,
            correlationId: $record->correlationId,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): RelationRecord
    {
        return new RelationRecord(
            relationId: (string) $row['relation_id'],
            relationKey: (string) $row['relation_key'],
            schemaId: (string) $row['schema_id'],
            fromRecordId: (string) $row['from_record_id'],
            toRecordId: (string) $row['to_record_id'],
            kind: RelationKind::from((string) $row['kind']),
            deletePolicy: RelationDeletePolicy::from((string) $row['delete_policy']),
            status: RelationStatus::from((string) $row['status']),
            path: $row['path'] === null ? null : (string) $row['path'],
            depth: (int) $row['depth'],
            orderIndex: (int) $row['order_index'],
            createdBy: $row['created_by'] === null ? null : (string) $row['created_by'],
            correlationId: $row['correlation_id'] === null ? null : (string) $row['correlation_id'],
        );
    }

    /** @phpstan-impure */
    private function nextOrderIndex(string $relationKey, string $parentRecordId): int
    {
        $max = $this->connection->table(self::TABLE)
            ->where('relation_key', $relationKey)
            ->where('to_record_id', $parentRecordId)
            ->max('order_index');

        return $max === null ? 0 : ((int) $max) + 1;
    }

    private function budget(?int $budget): int
    {
        if ($budget === null) {
            return self::DEFAULT_BUDGET;
        }

        if ($budget < 1) {
            throw new RelationRejected('invalid_budget', 'A traversal budget must be a positive integer.');
        }

        return min($budget, self::DEFAULT_BUDGET);
    }

    private function assertRecordId(string $recordId): void
    {
        if ($recordId === '' || strlen($recordId) > 39 || str_contains($recordId, RelationPath::SEPARATOR)) {
            throw new RelationRejected('invalid_record_id', 'A record id must be non-empty, at most 39 characters and contain no slash.');
        }
    }

    /** @phpstan-impure */
    private function assertSchema(): void
    {
        if (!$this->connection->getSchemaBuilder()->hasTable(self::TABLE)) {
            throw new RelationRejected('schema_missing', 'The record relations table is not migrated.');
        }
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /**
     * Applies each relation's declared delete policy to the edges that reach a set of
     * records from outside it, before those records are removed for good: restrict
     * refuses, cascade removes the edge and, for a tree, every edge beneath it, and
     * detach drops a reference or turns a tree child into a root with its subtree.
     *
     * @param list<string> $recordIds
     * @return array{removed: list<string>, detached: list<string>}
     * @phpstan-impure
     */
    public function releaseIncomingEdges(array $recordIds, string $actorId, ?string $correlationId = null): array
    {
        $this->assertSchema();
        $removed = [];
        $detached = [];
        $trees = [];
        $now = $this->now();

        foreach (array_chunk($recordIds, 500) as $chunk) {
            $incoming = $this->connection->table(self::TABLE)
                ->whereIn('to_record_id', $chunk)
                ->whereNotIn('from_record_id', $recordIds)
                ->orderBy('relation_key')
                ->orderBy('from_record_id')
                ->get();

            foreach ($incoming as $row) {
                $row = (array) $row;
                $policy = RelationDeletePolicy::from((string) $row['delete_policy']);
                $fromRecordId = (string) $row['from_record_id'];
                if ($policy === RelationDeletePolicy::Restrict) {
                    throw new RelationRejected(
                        'delete_restricted',
                        'Record ' . $fromRecordId . ' refers to a record being removed and the relation ' . $row['relation_key'] . ' restricts deletion.',
                    );
                }
                $isTree = $row['kind'] === RelationKind::TreeParent->value;
                if ($isTree) {
                    $trees[(string) $row['relation_key'] . "\n" . (string) $row['schema_id']] = [(string) $row['relation_key'], (string) $row['schema_id']];
                }
                if ($policy === RelationDeletePolicy::Detach && $isTree) {
                    $this->detachChild($row, $correlationId, $now);
                    $detached[] = $fromRecordId;
                    continue;
                }
                if ($policy === RelationDeletePolicy::Cascade && $isTree && is_string($row['path'])) {
                    foreach ($this->connection->table(self::TABLE)
                        ->where('relation_key', $row['relation_key'])
                        ->where('kind', RelationKind::TreeParent->value)
                        ->where('path', 'like', $row['path'] . RelationPath::SEPARATOR . '%')
                        ->pluck('from_record_id') as $descendant) {
                        $removed[] = (string) $descendant;
                    }
                    $this->connection->table(self::TABLE)
                        ->where('relation_key', $row['relation_key'])
                        ->where('kind', RelationKind::TreeParent->value)
                        ->where('path', 'like', $row['path'] . RelationPath::SEPARATOR . '%')
                        ->delete();
                }
                $this->connection->table(self::TABLE)->where('relation_id', $row['relation_id'])->delete();
                $removed[] = $fromRecordId;
            }
        }

        if ($removed !== [] || $detached !== []) {
            $this->emit(RelationAuditEventCatalog::DELETED, $actorId, $recordIds[0] ?? 'unknown', $correlationId, [
                'record_ids' => $recordIds,
                'policy' => 'declared',
                'removed_record_ids' => array_values(array_unique($removed)),
                'detached_record_ids' => $detached,
            ]);
        }

        foreach ($trees as [$relationKey, $schemaId]) {
            $this->listener()?->removed($relationKey, $schemaId);
        }

        return ['removed' => array_values(array_unique($removed)), 'detached' => $detached];
    }

    /**
     * Turns a tree child into a root and rewrites its whole subtree, so no
     * descendant keeps a path through the removed parent.
     *
     * @param array<string, mixed> $row
     */
    private function detachChild(array $row, ?string $correlationId, string $now): void
    {
        $childId = (string) $row['from_record_id'];
        $rootPath = RelationPath::root($childId);

        $this->connection->table(self::TABLE)
            ->where('relation_id', $row['relation_id'])
            ->update([
                'to_record_id' => $childId,
                'path' => $rootPath->toString(),
                'depth' => $rootPath->depth(),
                'status' => RelationStatus::Detached->value,
                'correlation_id' => $correlationId,
                'updated_at' => $now,
            ]);

        $this->paths()->rewriteBelow((string) $row['relation_key'], $childId, $rootPath, $now);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $below the records whose paths follow the new edge
     */
    private function insertAudited(
        string $relationId,
        RelationDescriptor $descriptor,
        string $schemaId,
        string $fromRecordId,
        string $toRecordId,
        string $actorId,
        ?string $correlationId,
        array $row,
        array $below,
    ): void {
        $this->connection->table(self::TABLE)->insert($row);
        $this->emit(RelationAuditEventCatalog::DEFINED, $actorId, $fromRecordId, $correlationId, [
            'relation_id' => $relationId,
            'relation_key' => $descriptor->relationKey,
            'kind' => $descriptor->kind->value,
            'delete_policy' => $descriptor->deletePolicy->value,
            'schema_id' => $schemaId,
            'from_record_id' => $fromRecordId,
            'to_record_id' => $toRecordId,
        ] + ($below === [] ? [] : ['moved_record_ids' => [$fromRecordId, ...$below]]));
    }

    /**
     * Where a record goes when it is put under $parentRecordId, or at the top when that is null, by the edges as they
     * are now, inside the write's transaction. The two records are held first, in the order of their ids, so an edge that places the parent and one
     * that is put under it wait for each other; then the edges above are held.
     */
    private function placeUnder(string $relationKey, string $schemaId, string $recordId, ?string $parentRecordId): RelationPath
    {
        if ($this->targets !== null && $this->connection->getSchemaBuilder()->hasTable('larena_storage_records')) {
            $there = $this->connection->table('larena_storage_records')->whereIn('record_id', array_filter([$recordId, $parentRecordId]))
                ->orderBy('record_id')->lockForUpdate()->pluck('record_id')->all();
            if ($parentRecordId !== null && !in_array($parentRecordId, array_map('strval', $there), true)) {
                throw new RelationRejected('target_not_found', 'The target record ' . $parentRecordId . ' does not exist.');
            }
        }
        if ($parentRecordId === null) {
            // At the top: the path is the record itself.
            return RelationPath::root($recordId);
        }
        $parentPath = $this->paths()->pathOf($relationKey, $parentRecordId, true);
        if ($parentPath->contains($recordId)) {
            throw new RelationRejected('cycle_detected', 'A record cannot become its own ancestor.');
        }
        $parent = $this->treeEdgeForChild($relationKey, $parentRecordId);
        if ($parent !== null && $parent->schemaId !== $schemaId) {
            throw new RelationRejected('cross_schema_parent', 'A tree parent must live in the same schema.');
        }

        return $parentPath->child($recordId);
    }

    private function paths(): RelationTreePaths
    {
        return new RelationTreePaths($this->connection);
    }

    /**
     * A relation is checked against what the records are before it is written:
     * the source belongs to the schema, the target exists and is of the declared
     * structure or role, a tree parent shares the schema and the scope, and a
     * schema version that declares its relations is followed exactly.
     */
    private function assertTargets(RelationDescriptor $descriptor, string $schemaId, string $fromRecordId, string $toRecordId): void
    {
        if ($this->targets === null) {
            return;
        }
        $fromSchema = $this->targets->schemaOf($fromRecordId);
        if ($fromSchema === null) {
            throw new RelationRejected('source_not_found', 'The record ' . $fromRecordId . ' does not exist.');
        }
        if ($fromSchema !== $schemaId) {
            throw new RelationRejected('source_schema_mismatch', 'The record ' . $fromRecordId . ' is not in ' . $schemaId . '.');
        }

        $declared = $this->targets->declaredRelations($fromRecordId);
        if ($declared !== null) {
            $own = $declared[$descriptor->relationKey]
                ?? throw new RelationRejected('relation_undeclared', $schemaId . ' does not declare the relation ' . $descriptor->relationKey . '.');
            if ($own['kind'] !== $descriptor->kind->value
                || $own['delete_policy'] !== $descriptor->deletePolicy->value
                || ($own['target_schema_id'] ?? null) !== $descriptor->targetSchemaId
                || ($own['target_role_code'] ?? null) !== $descriptor->targetRoleCode) {
                throw new RelationRejected('relation_descriptor_mismatch', 'The relation ' . $descriptor->relationKey . ' differs from what ' . $schemaId . ' declares.');
            }
        }

        $toSchema = $this->targets->schemaOf($toRecordId);
        if ($toSchema === null) {
            throw new RelationRejected('target_not_found', 'The target record ' . $toRecordId . ' does not exist.');
        }
        if ($descriptor->targetSchemaId !== null && $toSchema !== $descriptor->targetSchemaId) {
            throw new RelationRejected('target_schema_mismatch', 'The target is not in ' . $descriptor->targetSchemaId . '.');
        }
        if ($descriptor->targetRoleCode !== null && !$this->targets->playsRole($toSchema, $descriptor->targetRoleCode)) {
            throw new RelationRejected('target_role_mismatch', 'The target structure does not play the role ' . $descriptor->targetRoleCode . '.');
        }
        if ($descriptor->kind->isTree()) {
            $this->assertParent($schemaId, $fromRecordId, $toRecordId);
        }
    }

    private function assertParent(string $schemaId, string $childRecordId, ?string $parentRecordId): void
    {
        if ($this->targets === null || $parentRecordId === null) {
            return;
        }
        $parentSchema = $this->targets->schemaOf($parentRecordId);
        if ($parentSchema === null) {
            throw new RelationRejected('target_not_found', 'The parent record ' . $parentRecordId . ' does not exist.');
        }
        if ($parentSchema !== $schemaId) {
            throw new RelationRejected('cross_schema_parent', 'A tree parent must live in the same schema.');
        }
        $childScope = $this->targets->scopeOf($childRecordId);
        $parentScope = $this->targets->scopeOf($parentRecordId);
        if ($childScope !== null && $parentScope !== null && $childScope !== $parentScope) {
            throw new RelationRejected('cross_scope_parent', 'A tree parent must live in the same scope.');
        }
    }

    /** @param array<string, mixed> $payload */
    private function emit(string $type, string $actorId, string $recordId, ?string $correlationId, array $payload): void
    {
        $this->securityEvents?->emit(new StorageSecurityEvent(
            'relation',
            $type,
            $actorId,
            'storage-record:' . $recordId,
            $correlationId ?? 'storage-relation:' . bin2hex(random_bytes(16)),
            $payload,
        ));
    }
}
