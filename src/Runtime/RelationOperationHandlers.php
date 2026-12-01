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
use Larena\Storage\Contracts\RelationDescriptor;
use Larena\Storage\Enums\RelationDeletePolicy;
use Larena\Storage\Enums\RelationKind;
use Larena\Storage\Exceptions\RelationRejected;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\SitePage\SpaceRecordArea;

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
        $this->assertInArea($descriptor, $context);

        return match ($descriptor->name) {
            'storage.relation.define' => ['relation' => $this->define($context)->toArray()],
            'storage.relation.resolve' => [
                'relations' => array_map(
                    static fn ($relation): array => $relation->toArray(),
                    $this->relations->resolve($this->string($context, 'relation_key'), $this->string($context, 'from_record_id')),
                ),
            ],
            'storage.tree.children' => $this->relations->children(
                $this->string($context, 'relation_key'),
                $this->string($context, 'parent_record_id'),
                $this->optionalInt($context, 'budget'),
                $this->recordFilter($context),
            )->toArray(),
            'storage.tree.ancestors' => $this->relations->ancestors(
                $this->string($context, 'relation_key'),
                $this->string($context, 'record_id'),
                $this->optionalInt($context, 'budget'),
                $this->recordFilter($context),
            )->toArray(),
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
            )->toArray(),
            'storage.relation.explain' => $this->relations->explain(
                $this->string($context, 'relation_key'),
                $this->string($context, 'record_id'),
            ),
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
        $this->assertInArea($descriptor, $context);

        return match ($descriptor->name) {
            'storage.relation.define' => [
                'kind' => 'define_relation',
                'relation_key' => $this->string($context, 'relation_key'),
                'from_record_id' => $this->string($context, 'from_record_id'),
                'to_record_id' => $this->string($context, 'to_record_id'),
                'existing' => array_map(
                    static fn ($relation): array => $relation->toArray(),
                    $this->relations->resolve($this->string($context, 'relation_key'), $this->string($context, 'from_record_id')),
                ),
            ],
            'storage.tree.move' => [
                'kind' => 'move_subtree',
                'record_id' => $this->string($context, 'record_id'),
                'new_parent_record_id' => $this->optionalString($context, 'new_parent_record_id'),
                'current' => $this->relations->explain(
                    $this->string($context, 'relation_key'),
                    $this->string($context, 'record_id'),
                ),
                'subtree' => $this->relations->children(
                    $this->string($context, 'relation_key'),
                    $this->string($context, 'record_id'),
                )->toArray(),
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

        return $filter === null ? null : static fn (RelationRecord $record): bool => $filter($record->fromRecordId);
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
