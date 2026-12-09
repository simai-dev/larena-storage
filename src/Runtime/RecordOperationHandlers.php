<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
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
 * Record create, update and read as registry operations, over the versioned storage
 * contract. An update is a compare-and-swap on the revision the caller read; the optional `reason` of a create or an
 * update goes to the Audit event, and a schema whose changes need a reason refuses an update without one
 * (storage_record_reason_required).
 *
 * A field sent with no value — `null`, an empty or blank string, an empty list — is a field without a value, as in the
 * admin's card: it is left out of the written version, so an update clears it, and a required one is refused as
 * storage_record_required_field_missing. A field the schema has not is refused whatever its value. Values still replace
 * the record's values as a whole (a field that is not named loses its value too). A write whose every field is sent
 * empty leaves the record without values (a schema with a required field refuses it); a write that names no field at
 * all is refused as before (invalid_input).
 *
 * A read (`storage.record.read`) gives the current version of one record of any schema, a package's own included, by
 * its owner ref or by its id: the values as stored (an encrypted field stays its envelope), the revision an update
 * names, whether the record is in the archive, and when and by whom that version was written. A record that is not
 * there is storage_record_unknown. A write answers when its version was written (`updated_at`, as the read's).
 *
 * A person limited to spaces (stage «Э1», SpaceRecordArea) writes here as in the workbench: the right narrowed as
 * SpaceAreaRecordAuthorizer narrows it, an update only of a record of their area, and the written record kept in it,
 * checked after the write inside the write's transaction, so a refused write leaves nothing. They read a record of
 * their area only; another is not there for them.
 */
final readonly class RecordOperationHandlers implements OperationProposalHandler
{
    public const CREATE = 'storage.record.create';
    public const UPDATE = 'storage.record.update';
    public const READ = 'storage.record.read';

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
            self::READ => new OperationDescriptor(
                name: self::READ,
                executionMode: OperationExecutionMode::Sync,
                accessScope: 'storage.record.read',
                riskClass: OperationRiskClass::Read,
                reversible: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(OperationDescriptor $descriptor, OperationContext $context): array
    {
        if ($descriptor->name === self::READ) {
            return $this->read($context);
        }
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
                $this->withoutEmpty($schema, $this->values($context)),
                $context->actorId,
                $context->correlationId,
                $this->reason($context),
            ),
            'storage.record.update' => $this->storage->compareAndSwap(
                $this->string($context, 'owner_ref'),
                new StorageRecordVersionRef($schema->schemaId, $this->string($context, 'record_id'), $this->positive($context, 'expected_revision')),
                $schema,
                $this->withoutEmpty($schema, $this->values($context)),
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
            'updated_at' => self::time($written->version->createdAt),
        ]];
    }

    /**
     * The current version of one record, named by its owner ref or by its id (exactly one of them).
     *
     * @return array<string, mixed>
     */
    private function read(OperationContext $context): array
    {
        $schemaId = $this->string($context, 'schema_id');
        $byOwner = array_key_exists('owner_ref', $context->metadata);
        $byId = array_key_exists('record_id', $context->metadata);
        if ($byOwner === $byId) {
            throw new StorageRejected('invalid_input');
        }

        if ($byId) {
            $recordId = $this->string($context, 'record_id');
            // The head names the record's key in its schema, as the admin's card reads it (StorageSchemaRecords::read()).
            $ownerRef = $this->storage->connection()->table('larena_storage_records')
                ->where('schema_id', $schemaId)->where('record_id', $recordId)->value('owner_ref');
            if (!is_string($ownerRef)) {
                throw new StorageRejected('storage_record_unknown');
            }
        } else {
            $recordId = null;
            $ownerRef = $this->string($context, 'owner_ref');
        }

        $version = $this->storage->readAdminCurrentVersion($schemaId, $ownerRef, $context->actorId);
        if ($version === null || ($recordId !== null && $version->ref->recordId !== $recordId)) {
            throw new StorageRejected('storage_record_unknown');
        }

        $narrowed = SpaceAreaRecordAuthorizer::NARROWED[self::READ];
        if ($this->area?->isLimited($context->actorId, $narrowed) === true) {
            $this->area->assertOpen($context->actorId, $schemaId, $version->ref->recordId, $narrowed);
        }

        return ['record' => [
            'schema_id' => $version->ref->schemaId,
            'schema_version' => $version->schema->version,
            'record_id' => $version->ref->recordId,
            'revision' => $version->ref->revision,
            'owner_ref' => $version->ownerRef,
            // Archived: the current version was written by transition('delete').
            'archived' => $version->operation === 'delete',
            // When the current version was written, and the subject that wrote it (`user:…`, `service:…`).
            'updated_at' => self::time($version->createdAt),
            'updated_by' => $version->createdBy,
            'values' => $version->values,
        ]];
    }

    /** A version's stored time (UTC, `Y-m-d H:i:s`) as ISO 8601 with its offset: `2026-12-08T10:15:00+00:00`. */
    private static function time(string $stored): string
    {
        return (new DateTimeImmutable($stored, new DateTimeZone('UTC')))->format(DATE_ATOM);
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

    /** Why the write is made (`reason`, optional): Storage reads it, and a schema that needs one refuses a change without. */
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

    /**
     * The values without the schema's fields that are sent empty: `null`, an empty or blank string (what a string type
     * itself reads as no value) and an empty list. Such a field is left out of the version, as when it is not named, so
     * the schema's own check answers for a required one. A key the schema has not stays, to be refused as an unknown
     * field; a schema version that cannot be read changes nothing here, and the write refuses it in its own order.
     *
     * A write whose every field is sent empty leaves no value: the version is written without values, which Storage
     * keeps and reads back (SchemaDefinitionNormalizer::decodeValues()).
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function withoutEmpty(StorageSchemaVersionRef $schema, #[\SensitiveParameter] array $values): array
    {
        $empty = array_filter($values, self::isEmptyValue(...));
        if ($empty === []) {
            return $values;
        }
        try {
            $fields = $this->storage->schemaVersion($schema)->fields;
        } catch (StorageRejected) {
            return $values;
        }
        foreach ($fields as $field) {
            $key = $field['key'] ?? null;
            if (is_string($key) && array_key_exists($key, $empty)) {
                unset($values[$key]);
            }
        }

        return $values;
    }

    private static function isEmptyValue(mixed $value): bool
    {
        return $value === null || $value === []
            || (is_string($value) && preg_match('/\A[\s\p{Z}\x{FEFF}]*\z/u', $value) === 1);
    }
}
