<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Contracts\OperationProposalHandler;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Core\Enums\OperationRiskClass;
use Larena\Storage\Contracts\StorageWorkbench;
use Larena\Storage\Contracts\StorageWorkbenchRecord;
use Larena\Storage\Contracts\StorageWorkbenchRecordQuery;
use Larena\Storage\Contracts\StorageWorkbenchStructure;
use Larena\Storage\Exceptions\StorageRejected;

/**
 * The storage workbench's record list, record archive and restore and structure archive, restore and purge as
 * registry operations under the names of the TZ (the TZ-against-code slice 2026-12-06: the action was in the code
 * under another name). Every operation calls the workbench method the admin's Storage section calls, with the same
 * access codes, the same checks and the same audit events; nothing here decides anything of its own.
 *
 * `storage.record_list.explain` says how a list of a structure is answered, from what the structure already reports:
 * the fields and the filter operators of their types, and the state of the structure's витрина. Every list answers from
 * the витрина; a витрина that is not ready is built first (in the request for a small storage, else the list is
 * refused while the rebuild is queued). No list scans the record versions.
 */
final readonly class WorkbenchOperationHandlers implements OperationProposalHandler
{
    public const RECORD_DELETE = 'storage.record.delete';
    public const RECORD_RESTORE = 'storage.record.restore';
    public const LIST_QUERY = 'storage.record_list.query';
    public const LIST_READ = 'storage.record_list.read';
    public const LIST_EXPLAIN = 'storage.record_list.explain';
    public const STRUCTURE_ARCHIVE = 'storage.structure.archive';
    public const STRUCTURE_RESTORE = 'storage.structure.restore';
    public const STRUCTURE_PURGE = 'storage.structure.purge';

    /** The most records one list call returns, as the workbench allows. */
    public const LIST_LIMIT = 100;

    public function __construct(private StorageWorkbench $workbench)
    {
    }

    /**
     * @return array<string, OperationDescriptor>
     */
    public static function descriptors(): array
    {
        $reads = [
            self::LIST_QUERY => 'storage.workbench.record.list',
            self::LIST_READ => 'storage.workbench.record.read',
            self::LIST_EXPLAIN => 'storage.workbench.record.list',
        ];
        $descriptors = [];
        foreach ($reads as $name => $scope) {
            $descriptors[$name] = new OperationDescriptor(
                name: $name,
                executionMode: OperationExecutionMode::Sync,
                accessScope: $scope,
                riskClass: OperationRiskClass::Read,
                reversible: true,
            );
        }

        // name => [access code, audit event, idempotency key, risk, reversible]
        $writes = [
            self::RECORD_DELETE => ['storage.workbench.record.archive', 'storage.record.deleted', 'record_id', OperationRiskClass::Change, true],
            self::RECORD_RESTORE => ['storage.workbench.record.restore', 'storage.record.restored', 'record_id', OperationRiskClass::Change, true],
            self::STRUCTURE_ARCHIVE => ['storage.workbench.structure.archive', 'storage.workbench.structure.archived', 'structure_id', OperationRiskClass::Change, true],
            self::STRUCTURE_RESTORE => ['storage.workbench.structure.restore', 'storage.workbench.structure.restored', 'structure_id', OperationRiskClass::Change, true],
            self::STRUCTURE_PURGE => ['storage.workbench.structure.purge', 'storage.workbench.structure.purged', 'structure_id', OperationRiskClass::Irreversible, false],
        ];
        foreach ($writes as $name => [$scope, $event, $key, $risk, $reversible]) {
            $descriptors[$name] = new OperationDescriptor(
                name: $name,
                executionMode: OperationExecutionMode::Sync,
                accessScope: $scope,
                auditEvent: $event,
                idempotencyKey: $key,
                transactional: true,
                riskClass: $risk,
                reversible: $reversible,
            );
        }

        return $descriptors;
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(OperationDescriptor $descriptor, OperationContext $context): array
    {
        $actor = $context->actorId;

        return match ($descriptor->name) {
            self::LIST_QUERY => $this->listRecords($context),
            self::LIST_READ => ['record' => self::record($this->workbench->readRecord(
                $this->string($context, 'scope_ref'),
                $this->string($context, 'structure_id'),
                $this->string($context, 'record_id'),
                $actor,
            ), true)],
            self::LIST_EXPLAIN => $this->explainList($context),
            self::RECORD_DELETE => ['record' => self::record($this->workbench->archiveRecord(
                $this->string($context, 'scope_ref'),
                $this->string($context, 'structure_id'),
                $this->string($context, 'record_id'),
                $this->positive($context, 'expected_revision'),
                $actor,
                $context->correlationId,
            ), false)],
            self::RECORD_RESTORE => ['record' => self::record($this->workbench->restoreRecord(
                $this->string($context, 'scope_ref'),
                $this->string($context, 'structure_id'),
                $this->string($context, 'record_id'),
                $this->positive($context, 'expected_revision'),
                $actor,
                $context->correlationId,
            ), false)],
            self::STRUCTURE_ARCHIVE => ['structure' => self::structure($this->workbench->archiveStructure(
                $this->string($context, 'scope_ref'),
                $this->string($context, 'structure_id'),
                $this->positive($context, 'expected_version'),
                $actor,
                $context->correlationId,
            ))],
            self::STRUCTURE_RESTORE => ['structure' => self::structure($this->workbench->restoreStructure(
                $this->string($context, 'scope_ref'),
                $this->string($context, 'structure_id'),
                $this->positive($context, 'expected_version'),
                $actor,
                $context->correlationId,
            ))],
            self::STRUCTURE_PURGE => $this->purge($context),
            default => throw new StorageRejected('unknown_operation'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function propose(OperationDescriptor $descriptor, OperationContext $context): array
    {
        $kind = match ($descriptor->name) {
            self::RECORD_DELETE => 'archive_record',
            self::RECORD_RESTORE => 'restore_record',
            self::STRUCTURE_ARCHIVE => 'archive_structure',
            self::STRUCTURE_RESTORE => 'restore_structure',
            self::STRUCTURE_PURGE => 'purge_structure',
            default => throw new StorageRejected('proposal_unsupported'),
        };
        $change = [
            'kind' => $kind,
            'scope_ref' => $this->string($context, 'scope_ref'),
            'structure_id' => $this->string($context, 'structure_id'),
        ];
        if ($descriptor->name === self::RECORD_DELETE || $descriptor->name === self::RECORD_RESTORE) {
            return $change + [
                'record_id' => $this->string($context, 'record_id'),
                'expected_revision' => $this->positive($context, 'expected_revision'),
            ];
        }

        return $change + ['expected_version' => $this->positive($context, 'expected_version')];
    }

    /**
     * @return array<string, mixed>
     */
    private function listRecords(OperationContext $context): array
    {
        $limit = $context->metadata['limit'] ?? 50;
        if (!is_int($limit) || $limit < 1 || $limit > self::LIST_LIMIT) {
            throw new StorageRejected('invalid_input');
        }
        $search = $context->metadata['search'] ?? null;
        $continuation = $context->metadata['continuation'] ?? null;
        $archived = $context->metadata['include_archived'] ?? false;
        if (($search !== null && !is_string($search)) || ($continuation !== null && !is_string($continuation)) || !is_bool($archived)) {
            throw new StorageRejected('invalid_input');
        }

        $page = $this->workbench->listRecords(new StorageWorkbenchRecordQuery(
            scopeRef: $this->string($context, 'scope_ref'),
            structureId: $this->string($context, 'structure_id'),
            filters: $this->filters($context),
            search: $search,
            sort: $this->list($context, 'sort'),
            limit: $limit,
            continuation: $continuation,
            includeArchived: $archived,
        ), $context->actorId);

        return [
            'records' => array_values(array_map(
                static fn (StorageWorkbenchRecord $record): array => self::record($record, true),
                array_filter($page->items, static fn (mixed $item): bool => $item instanceof StorageWorkbenchRecord),
            )),
            'continuation' => $page->continuation,
            'matched_count' => $page->matchedCount,
            'count_exact' => $page->countExact,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function explainList(OperationContext $context): array
    {
        $scopeRef = $this->string($context, 'scope_ref');
        $structure = $this->workbench->readStructure($scopeRef, $this->string($context, 'structure_id'), $context->actorId);
        $operators = $this->workbench->filterOperators();
        $fields = [];
        foreach ($structure->fields as $field) {
            if (!is_array($field) || !is_string($field['key'] ?? null)) {
                continue;
            }
            $type = is_string($field['type'] ?? null) ? $field['type'] : '';
            $fields[] = ['key' => $field['key'], 'type' => $type, 'operators' => $operators[$type] ?? []];
        }
        $ready = $structure->viewState === 'ready';

        return [
            'structure_id' => $structure->structureId,
            'scope_ref' => $structure->scopeRef,
            'schema_id' => $structure->schema->schemaId,
            'schema_version' => $structure->schema->version,
            'access' => ['operation' => 'storage.workbench.record.list', 'scope_ref' => $scopeRef],
            'source' => 'view',
            'view_state' => $structure->viewState,
            'view_backfill_pending' => $structure->viewBackfillPending,
            'view_pending_fields' => array_values(array_filter($structure->viewPendingFields, 'is_string')),
            // A ready витрина answers now; otherwise the list builds it first (in the request for a storage of at
            // most DatabaseStorageWorkbench::INLINE_VIEW_BUILD_LIMIT records, else it is refused while queued).
            'path' => $ready ? 'view' : 'view_build_first',
            'inline_build_limit' => DatabaseStorageWorkbench::INLINE_VIEW_BUILD_LIMIT,
            'archived' => $structure->archivedAt !== null,
            'fields' => $fields,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function purge(OperationContext $context): array
    {
        $receipt = $this->workbench->purgeStructure(
            $this->string($context, 'scope_ref'),
            $this->string($context, 'structure_id'),
            $this->positive($context, 'expected_version'),
            $context->actorId,
            $context->correlationId,
        );

        return ['purged' => [
            'structure_id' => $receipt->structureId,
            'scope_ref' => $receipt->scopeRef,
            'record_count' => count($receipt->recordIds),
            'version_count' => $receipt->versionCount,
            'structure_purged' => $receipt->structurePurged,
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function record(StorageWorkbenchRecord $record, bool $withValues): array
    {
        $out = [
            'structure_id' => $record->structureId,
            'scope_ref' => $record->scopeRef,
            'record_id' => $record->recordId,
            'revision' => $record->revision,
            'state' => $record->state,
        ];

        return $withValues ? $out + ['values' => $record->values] : $out;
    }

    /**
     * @return array<string, mixed>
     */
    private static function structure(StorageWorkbenchStructure $structure): array
    {
        return [
            'structure_id' => $structure->structureId,
            'scope_ref' => $structure->scopeRef,
            'version' => $structure->version,
            'schema_id' => $structure->schema->schemaId,
            'archived' => $structure->archivedAt !== null,
        ];
    }

    /**
     * Field key => filter, as the workbench reads them; none is an empty map.
     *
     * @return array<array-key, mixed>
     */
    private function filters(OperationContext $context): array
    {
        $value = $context->metadata['filters'] ?? [];
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new StorageRejected('invalid_input');
        }

        return $value;
    }

    /**
     * @return list<mixed>
     */
    private function list(OperationContext $context, string $key): array
    {
        $value = $context->metadata[$key] ?? [];
        if (!is_array($value) || !array_is_list($value)) {
            throw new StorageRejected('invalid_input');
        }

        return $value;
    }

    private function string(OperationContext $context, string $key): string
    {
        $value = $context->metadata[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new StorageRejected('invalid_input');
        }

        return $value;
    }

    private function positive(OperationContext $context, string $key): int
    {
        $value = $context->metadata[$key] ?? null;
        if (!is_int($value) || $value < 1) {
            throw new StorageRejected('invalid_input');
        }

        return $value;
    }
}
