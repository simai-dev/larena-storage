<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Contracts\OperationProposalHandler;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Core\Enums\OperationRiskClass;
use Larena\Storage\Audit\RelationAuditEventCatalog;
use Larena\Storage\Contracts\RecordReadVisibility;
use Larena\Storage\Contracts\RecordRelations;
use Larena\Storage\Contracts\RelationRecord;
use Larena\Storage\Contracts\RelationTraversalPage;
use Larena\Storage\Contracts\RelationDescriptor;
use Larena\Storage\Enums\RelationDeletePolicy;
use Larena\Storage\Enums\RelationKind;
use Larena\Storage\Exceptions\RelationRejected;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\SitePage\SpaceRecordArea;
use Larena\Storage\Sites\OperationSites;

/**
 * The six relation operations.
 *
 * A subtree move is declared `bulk`, so the confirmation policy always asks
 * before it runs: it rewrites the path of every descendant, and an editor who
 * dragged the wrong branch should find out before the write rather than after.
 */
final readonly class RelationOperationHandlers implements OperationProposalHandler
{
    private const MANAGE = 'storage.relation.manage';

    public function __construct(
        private RecordRelations $relations,
        private RecordReadVisibility $visibility = new AllRecordsVisible(),
        // A person limited to spaces (stage «Э1»): moves a page of their area under another page of it only; defines
        // and deletes no edge (a page made with its parent is placed by its own write). Without it nobody is limited.
        private ?SpaceRecordArea $area = null,
        // A person who works in one site: the operation's targets are of that site.
        private OperationSites $sites = new OperationSites(),
        // What the person is told beside a change of the tree that was made (SitePageAddressChanges::filesNotice()).
        /** @var (\Closure(): ?string)|null */
        private ?\Closure $notice = null,
    ) {
    }

    /**
     * @return array<string, OperationDescriptor>
     */
    public static function descriptors(): array
    {
        $manage = self::MANAGE;
        $read = 'storage.relation.read';

        $descriptors = [
            new OperationDescriptor(
                name: 'storage.relation.define',
                executionMode: OperationExecutionMode::Sync,
                accessScope: $manage,
                auditEvent: RelationAuditEventCatalog::DEFINED,
                idempotencyKey: 'relation_id',
                transactional: true,
                riskClass: OperationRiskClass::Change,
                reversible: true,
            ),
            new OperationDescriptor(
                name: 'storage.relation.resolve',
                executionMode: OperationExecutionMode::Sync,
                accessScope: $read,
                riskClass: OperationRiskClass::Read,
                reversible: true,
            ),
            new OperationDescriptor(
                name: 'storage.tree.children',
                executionMode: OperationExecutionMode::Sync,
                accessScope: $read,
                riskClass: OperationRiskClass::Read,
                reversible: true,
            ),
            new OperationDescriptor(
                name: 'storage.tree.ancestors',
                executionMode: OperationExecutionMode::Sync,
                accessScope: $read,
                riskClass: OperationRiskClass::Read,
                reversible: true,
            ),
            new OperationDescriptor(
                name: 'storage.tree.move',
                executionMode: OperationExecutionMode::Sync,
                accessScope: $manage,
                auditEvent: RelationAuditEventCatalog::MOVED,
                idempotencyKey: 'relation_id',
                transactional: true,
                riskClass: OperationRiskClass::Bulk,
                reversible: true,
            ),
            new OperationDescriptor(
                name: 'storage.relation.delete_record',
                executionMode: OperationExecutionMode::Sync,
                accessScope: $manage,
                auditEvent: RelationAuditEventCatalog::DELETED,
                idempotencyKey: 'record_id',
                transactional: true,
                riskClass: OperationRiskClass::Irreversible,
                reversible: false,
            ),
            new OperationDescriptor(
                name: 'storage.relation.explain',
                executionMode: OperationExecutionMode::Sync,
                accessScope: $read,
                riskClass: OperationRiskClass::Read,
                reversible: true,
            ),
        ];

        $indexed = [];
        foreach ($descriptors as $descriptor) {
            $indexed[$descriptor->name] = $descriptor;
        }

        return $indexed;
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(OperationDescriptor $descriptor, OperationContext $context): array
    {
        $this->sites->assert($descriptor, $context);
        $this->assertInArea($descriptor, $context);

        return match ($descriptor->name) {
            'storage.relation.define' => ['relation' => $this->define($context)->toArray()] + $this->notice($this->string($context, 'kind') === RelationKind::TreeParent->value),
            'storage.relation.resolve' => ['relations' => $this->resolved($context)],
            'storage.tree.children' => $this->traversed($context, fn (?int $budget): RelationTraversalPage => $this->relations->children(
                $this->string($context, 'relation_key'),
                $this->string($context, 'parent_record_id'),
                $budget,
                $this->recordFilter($context),
            )),
            'storage.tree.ancestors' => $this->traversed($context, fn (?int $budget): RelationTraversalPage => $this->relations->ancestors(
                $this->string($context, 'relation_key'),
                $this->string($context, 'record_id'),
                $budget,
                $this->recordFilter($context),
            )),
            'storage.relation.delete_record' => $this->relations->deleteRecord(
                $this->string($context, 'relation_key'),
                $this->string($context, 'record_id'),
                $context->actorId,
                $context->correlationId,
            ),
            'storage.tree.move' => $this->relations->move(
                $this->string($context, 'relation_key'),
                $this->string($context, 'record_id'),
                $this->optionalString($context, 'new_parent_record_id'),
                $context->actorId,
                $this->optionalInt($context, 'order_index'),
                $context->correlationId,
            )->toArray() + $this->notice(true),
            'storage.relation.explain' => $this->explained($context),
            default => throw new RelationRejected(
                'unknown_operation',
                sprintf('Operation "%s" is not a relation operation.', $descriptor->name),
            ),
        };
    }

    /**
     * Describe the change without making it.
     *
     * For a move this is the current subtree: the set of records whose path the
     * move would rewrite, which is exactly what an editor needs to see before
     * dragging a branch.
     *
     * @return array<string, mixed>
     */
    public function propose(OperationDescriptor $descriptor, OperationContext $context): array
    {
        $this->sites->assert($descriptor, $context);
        $this->assertInArea($descriptor, $context);

        return match ($descriptor->name) {
            'storage.relation.define' => [
                'kind' => 'define_relation',
                'relation_key' => $this->string($context, 'relation_key'),
                'from_record_id' => $this->string($context, 'from_record_id'),
                'to_record_id' => $this->string($context, 'to_record_id'),
                'existing' => $this->resolved($context),
            ],
            'storage.tree.move' => [
                'kind' => 'move_subtree',
                'record_id' => $this->string($context, 'record_id'),
                'new_parent_record_id' => $this->optionalString($context, 'new_parent_record_id'),
                'current' => $this->explained($context),
                'subtree' => $this->subtree($context),
            ],
            default => throw new RelationRejected(
                'proposal_unsupported',
                sprintf('Operation "%s" has nothing to propose.', $descriptor->name),
            ),
        };
    }

    /**
     * Every change of the tree by a person limited to spaces is narrowed to their area (the rule of access's
     * NodeGrantAdmission: storage.relation.manage opens to such a person only because every answer here is narrowed):
     * a move takes a page of the area under another page of it, never to the top or into another space; an edge is not
     * defined or deleted at all. A person who is not limited is not checked here.
     */
    private function assertInArea(OperationDescriptor $descriptor, OperationContext $context): void
    {
        if ($this->area === null || $descriptor->accessScope !== self::MANAGE || !$this->area->isLimited($context->actorId, self::MANAGE)) {
            return;
        }
        if ($descriptor->name !== 'storage.tree.move') {
            throw new RelationRejected(SpaceRecordArea::OUTSIDE, 'A person limited to spaces changes the tree by moves only.');
        }
        $parent = $this->optionalString($context, 'new_parent_record_id');
        if ($parent === null) {
            throw new RelationRejected(SpaceRecordArea::OUTSIDE, 'A person limited to spaces does not move a page to the top.');
        }
        try {
            $this->area->assertSameSpace($context->actorId, $this->string($context, 'record_id'), $parent, self::MANAGE);
        } catch (StorageRejected $refused) {
            throw new RelationRejected($refused->reasonCode, 'The page or its new parent is outside the person\'s spaces, or in another space.');
        }
    }

    /** @return array{notice?: string} */
    private function notice(bool $tree): array
    {
        $notice = $tree && $this->notice !== null ? ($this->notice)() : null;

        return $notice === null ? [] : ['notice' => $notice];
    }

    private function define(OperationContext $context): RelationRecord
    {
        $kind = RelationKind::tryFrom($this->string($context, 'kind'))
            ?? throw new RelationRejected('invalid_input', 'Unknown relation kind.');
        $policy = RelationDeletePolicy::tryFrom($this->string($context, 'delete_policy'))
            ?? throw new RelationRejected('invalid_input', 'Unknown delete policy.');

        $descriptor = new RelationDescriptor(
            relationKey: $this->string($context, 'relation_key'),
            kind: $kind,
            deletePolicy: $policy,
            targetSchemaId: $this->optionalString($context, 'target_schema_id'),
            targetRoleCode: $this->optionalString($context, 'target_role_code'),
        );

        return $this->relations->define(
            $descriptor,
            $this->string($context, 'schema_id'),
            $this->string($context, 'from_record_id'),
            $this->string($context, 'to_record_id'),
            $context->actorId,
            $this->optionalInt($context, 'order_index'),
            $context->correlationId,
        );
    }

    /**
     * The caller's record filter, applied to the record each edge leads from.
     *
     * @return (callable(RelationRecord): bool)|null
     */
    private function recordFilter(OperationContext $context): ?callable
    {
        $filter = $this->visibility->filterFor($context->actorId, $this->string($context, 'relation_key'));
        $theirs = $this->sites->recordFilter($context->actorId);
        if ($filter === null && $theirs === null) {
            return null;
        }

        return static fn (RelationRecord $record): bool => ($filter === null || $filter($record->fromRecordId))
            && ($theirs === null || $theirs($record->fromRecordId, $record->schemaId));
    }

    /**
     * The edges of a walk. To a person who works in some of the sites the answer is that of their records alone: the
     * budget is counted over them, and nothing says that there are others.
     *
     * @param \Closure(?int): RelationTraversalPage $walk
     * @return array<string, mixed>
     */
    private function traversed(OperationContext $context, \Closure $walk): array
    {
        $budget = $this->optionalInt($context, 'budget');
        if ($this->sites->recordFilter($context->actorId) === null) {
            return $walk($budget)->toArray();
        }
        if ($budget !== null && $budget < 1) {
            // Refused by the walk itself.
            return $walk($budget)->toArray();
        }
        $page = $walk(null);
        $limit = min($budget ?? $page->budget, $page->budget);

        return (new RelationTraversalPage(
            array_slice($page->records, 0, $limit),
            count($page->records) > $limit || $page->truncated,
            0,
            $limit,
        ))->toArray();
    }

    /** @return array<string, mixed> the edges a move rewrites first: the record's children */
    private function subtree(OperationContext $context): array
    {
        $theirs = $this->sites->recordFilter($context->actorId);
        $page = $this->relations->children(
            $this->string($context, 'relation_key'),
            $this->string($context, 'record_id'),
            null,
            $theirs === null ? null : static fn (RelationRecord $record): bool => $theirs($record->fromRecordId, $record->schemaId),
        );

        return ($theirs === null ? $page : new RelationTraversalPage($page->records, $page->truncated, 0, $page->budget))->toArray();
    }

    /** @return list<array<string, mixed>> the record's relations to the records of the caller's sites */
    private function resolved(OperationContext $context): array
    {
        $relations = $this->relations->resolve($this->string($context, 'relation_key'), $this->string($context, 'from_record_id'));
        $theirs = $this->sites->recordFilter($context->actorId, array_map(static fn (RelationRecord $relation): string => $relation->toRecordId, $relations));
        if ($theirs !== null) {
            $relations = array_values(array_filter($relations, static fn (RelationRecord $relation): bool => $theirs($relation->toRecordId)));
        }

        return array_map(static fn (RelationRecord $relation): array => $relation->toArray(), $relations);
    }

    /**
     * The record's place in the tree. An ancestor of another site is `*` in the path, as in a walk, and a reference to
     * a record of another site is not counted.
     *
     * @return array<string, mixed>
     */
    private function explained(OperationContext $context): array
    {
        $relationKey = $this->string($context, 'relation_key');
        $recordId = $this->string($context, 'record_id');
        $explained = $this->relations->explain($relationKey, $recordId);
        if ($this->sites->recordFilter($context->actorId) === null) {
            return $explained;
        }
        $relations = $this->relations->resolve($relationKey, $recordId);
        $above = is_string($explained['path'] ?? null) ? RelationPath::parse($explained['path'])->segments : [];
        $theirs = $this->sites->recordFilter($context->actorId, [...$above, ...array_map(static fn (RelationRecord $relation): string => $relation->toRecordId, $relations)])
            ?? static fn (string $id): bool => true;
        $shown = static fn (string $id): string => $theirs($id) ? $id : '*';
        if (is_string($explained['path'] ?? null)) {
            $explained['path'] = implode(RelationPath::SEPARATOR, array_map($shown, $above));
        }
        if (is_string($explained['parent_record_id'] ?? null)) {
            $explained['parent_record_id'] = $shown($explained['parent_record_id']);
        }
        $explained['reference_count'] = count(array_filter(
            $relations,
            static fn (RelationRecord $relation): bool => !$relation->kind->isTree() && $theirs($relation->toRecordId),
        ));

        return $explained;
    }

    private function string(OperationContext $context, string $key): string
    {
        $value = $context->metadata[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new RelationRejected('invalid_input', sprintf('Relation operations require a non-empty "%s".', $key));
        }

        return $value;
    }

    private function optionalString(OperationContext $context, string $key): ?string
    {
        $value = $context->metadata[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private function optionalInt(OperationContext $context, string $key): ?int
    {
        $value = $context->metadata[$key] ?? null;

        return is_int($value) ? $value : null;
    }
}
