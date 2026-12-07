<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Contracts\OperationProposalHandler;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Core\Enums\OperationRiskClass;
use Larena\Storage\Contracts\StorageRecordVersionRef;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Contracts\VersionedStorage;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\SitePage\SpaceAreaRecordAuthorizer;
use Larena\Storage\SitePage\SpaceRecordArea;

/**
 * Record create and update as registry operations, over the versioned storage
 * contract. An update is a compare-and-swap on the revision the caller read; its optional `reason` goes to the Audit
 * event, and a schema whose changes need a reason refuses an update without one (storage_record_reason_required).
 *
 * A person limited to spaces (stage «Э1», SpaceRecordArea) writes here as in the workbench: the right narrowed as
 * SpaceAreaRecordAuthorizer narrows it, an update only of a record of their area, and the written record kept in it,
 * checked after the write inside the write's transaction, so a refused write leaves nothing.
 */
final readonly class RecordOperationHandlers implements OperationProposalHandler
{
    /** @param (Closure(): DatabaseLocalizedValues)|null $translations what a record's next revision keeps; without it, none */
    public function __construct(
        private VersionedStorage $storage,
        private ?Closure $translations = null,
        // The area of a person limited to spaces; without it nobody is limited.
        private ?SpaceRecordArea $area = null,
        // The write and its area check in one transaction; without it, the caller's (the operation runtime's).
        private ?ConnectionInterface $database = null,
    ) {
    }

    /**
     * @return array<string, OperationDescriptor>
     */
    public static function descriptors(): array
    {
        return [
            'storage.record.create' => new OperationDescriptor(
                name: 'storage.record.create',
                executionMode: OperationExecutionMode::Sync,
                accessScope: 'storage.record.create',
                auditEvent: 'storage.record.created',
                idempotencyKey: 'owner_ref',
                transactional: true,
                riskClass: OperationRiskClass::Change,
                reversible: true,
            ),
            'storage.record.update' => new OperationDescriptor(
                name: 'storage.record.update',
                executionMode: OperationExecutionMode::Sync,
                accessScope: 'storage.record.update',
                auditEvent: 'storage.record.updated',
                idempotencyKey: 'record_id',
                transactional: true,
                riskClass: OperationRiskClass::Change,
                reversible: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(OperationDescriptor $descriptor, OperationContext $context): array
    {
        $write = fn (): array => $this->write($descriptor, $context);

        return $this->database === null ? $write() : $this->database->transaction($write);
    }

    /**
     * @return array<string, mixed>
     */
    private function write(OperationDescriptor $descriptor, OperationContext $context): array
    {
        $schema = new StorageSchemaVersionRef($this->string($context, 'schema_id'), $this->positive($context, 'schema_version'));

        // The workbench's narrowed right decides whether the person is limited, as for the workbench's own writes.
        $narrowed = SpaceAreaRecordAuthorizer::NARROWED[$descriptor->accessScope] ?? null;
        $area = $narrowed !== null && $this->area?->isLimited($context->actorId, $narrowed) === true ? $this->area : null;
        if ($area !== null) {
            $descriptor->name === 'storage.record.update'
                ? $area->assertOpen($context->actorId, $schema->schemaId, $this->string($context, 'record_id'), $narrowed)
                : $area->assertStorageOpen($context->actorId, $schema->schemaId);
        }

        $written = match ($descriptor->name) {
            'storage.record.create' => $this->storage->create(
                $this->string($context, 'owner_ref'),
                $schema,
                $this->values($context),
                $context->actorId,
                $context->correlationId,
            ),
            'storage.record.update' => $this->storage->compareAndSwap(
                $this->string($context, 'owner_ref'),
                new StorageRecordVersionRef($schema->schemaId, $this->string($context, 'record_id'), $this->positive($context, 'expected_revision')),
                $schema,
                $this->values($context),
                $context->actorId,
                $context->correlationId,
                $this->reason($context),
            ),
            default => throw new StorageRejected('unknown_operation'),
        };

        if ($descriptor->name === 'storage.record.update' && $this->translations !== null) {
            ($this->translations)()->carryForward($schema->schemaId, $written->version->ref->recordId, $this->positive($context, 'expected_revision'), $written->version->ref->revision, $context->actorId, $context->correlationId);
        }

        // The written record stays in the person's area (a record does not leave it by its own values).
        if ($area !== null) {
            $area->assertOpen($context->actorId, $schema->schemaId, $written->version->ref->recordId, $narrowed);
        }

        return ['record' => [
            'schema_id' => $written->version->ref->schemaId,
            'record_id' => $written->version->ref->recordId,
            'revision' => $written->version->ref->revision,
            'owner_ref' => $this->string($context, 'owner_ref'),
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    public function propose(OperationDescriptor $descriptor, OperationContext $context): array
    {
        return [
            'kind' => $descriptor->name === 'storage.record.create' ? 'create_record' : 'update_record',
            'schema_id' => $this->string($context, 'schema_id'),
            'owner_ref' => $this->string($context, 'owner_ref'),
            'fields' => array_keys($this->values($context)),
        ];
    }

    private function string(OperationContext $context, string $key): string
    {
        $value = $context->metadata[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new StorageRejected('invalid_input');
        }

        return $value;
    }

    /** Why the change is made (`reason`, optional): Storage reads it, and a schema that needs one refuses without. */
    private function reason(OperationContext $context): ?string
    {
        $reason = $context->metadata['reason'] ?? null;
        if ($reason !== null && !is_string($reason)) {
            throw new StorageRejected('invalid_input');
        }

        return $reason === null || trim($reason) === '' ? null : $reason;
    }

    private function positive(OperationContext $context, string $key): int
    {
        $value = $context->metadata[$key] ?? null;
        if (!is_int($value) || $value < 1) {
            throw new StorageRejected('invalid_input');
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function values(OperationContext $context): array
    {
        $values = $context->metadata['values'] ?? null;
        if (!is_array($values) || $values === [] || array_is_list($values)) {
            throw new StorageRejected('invalid_input');
        }

        /** @var array<string, mixed> $values */
        return $values;
    }
}
