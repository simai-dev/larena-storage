<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

use Larena\Storage\SchemaEvolution\SchemaDefinitionNormalizer;

final readonly class StorageWorkbenchStructure
{
    /**
     * @param list<array<string, mixed>> $fields
     * @param list<string> $viewPendingFields
     * @param list<string> $requiredOnCreate
     */
    public function __construct(
        public string $structureId,
        public string $scopeRef,
        public int $version,
        public StorageSchemaVersionRef $schema,
        public string $label,
        public array $fields,
        public string $descriptorHash,
        public string $updatedAt,
        public string $operation = 'create',
        public string $actor = '',
        public ?string $correlationId = null,
        public ?string $archivedAt = null,
        public ?string $archivedBy = null,
        /** How many saved versions of each record are kept; null keeps them all. */
        public ?int $historyKeep = null,
        // The state of the structure's витрина (its typed list table): ready, building, pending or
        // failed; null without one (lists then read the versions).
        public ?string $viewState = null,
        // True while a ready витрина still fills rows written before a change (a new column, the
        // search text): lists answer meanwhile, from the old column where there is one.
        public bool $viewBackfillPending = false,
        // The fields whose витрина column is still being filled, by a backfill or a field change.
        public array $viewPendingFields = [],
        // The field change running in the background, or the last one that failed or was cancelled
        // after the structure's current version; null when there is none.
        public ?StorageWorkbenchFieldChange $fieldChange = null,
        // The encryption run that is queued, running or failed (larena-specs
        // docs/architecture/2026-10-22-storage-field-encryption.md); null when there is none.
        public ?StorageWorkbenchEncryptionRun $encryptionRun = null,
        // A structure that adopted an existing storage schema in place (DatabaseStorageWorkbench::adoptSchema): the
        // prefix its records' owner refs start with (null: a workbench structure, `workbench.record:`), and the field
        // whose value a new record's owner ref ends with (null: a random one).
        public ?string $recordOwnerPrefix = null,
        public ?string $recordOwnerField = null,
        // The keys of the fields its schema says `required_on_create` of (RecordWriteRules): the write rules are the
        // schema's, not the fields'.
        public array $requiredOnCreate = [],
    ) {
    }

    /**
     * The fields as a form over a record shows them: `required` also for a `required_on_create` field of a new record
     * ($values null), and of a record that has a value there, which may be replaced but not cleared. An encrypted value
     * there is is left as it was: a form keeps it when nothing is typed.
     *
     * @param array<string, mixed>|null $values the record's values; null for a new record
     * @return list<array<string, mixed>>
     */
    public function formFields(?array $values): array
    {
        return array_map(fn (array $field): array => in_array($field['key'] ?? null, $this->requiredOnCreate, true)
            && ($values === null || (($field['encrypted'] ?? false) !== true && !SchemaDefinitionNormalizer::isEmptyValue($values[(string) $field['key']] ?? null)))
            ? ['required' => true] + $field : $field, $this->fields);
    }

    /**
     * The same structure with the state of its витрина, of its field change and of its encryption run.
     *
     * @param list<string> $viewPendingFields
     */
    public function withState(
        ?string $viewState,
        bool $viewBackfillPending,
        array $viewPendingFields,
        ?StorageWorkbenchFieldChange $fieldChange,
        ?StorageWorkbenchEncryptionRun $encryptionRun = null,
    ): self {
        return new self(
            $this->structureId,
            $this->scopeRef,
            $this->version,
            $this->schema,
            $this->label,
            $this->fields,
            $this->descriptorHash,
            $this->updatedAt,
            $this->operation,
            $this->actor,
            $this->correlationId,
            $this->archivedAt,
            $this->archivedBy,
            $this->historyKeep,
            $viewState,
            $viewBackfillPending,
            $viewPendingFields,
            $fieldChange,
            $encryptionRun,
            $this->recordOwnerPrefix,
            $this->recordOwnerField,
            $this->requiredOnCreate,
        );
    }

    /** True for a structure that adopted an existing storage schema: its schema id is not derived from its id. */
    public function adopted(): bool
    {
        return $this->recordOwnerPrefix !== null;
    }

    /**
     * True while a field change runs in the background, or an encryption run is queued, running or failed: the
     * structure accepts no other change.
     */
    public function changing(): bool
    {
        return ($this->fieldChange !== null && $this->fieldChange->running()) || $this->encrypting();
    }

    /** True while an encryption run is queued, running or failed (a failed one waits for its retry). */
    public function encrypting(): bool
    {
        return $this->encryptionRun !== null && $this->encryptionRun->open();
    }

    public function isArchived(): bool
    {
        return $this->archivedAt !== null;
    }

    public function receipt(): StorageMutationReceipt
    {
        return new StorageMutationReceipt(
            $this->actor,
            $this->updatedAt,
            $this->operation,
            'storage.structure:' . $this->structureId,
            $this->version,
            'succeeded',
            $this->correlationId,
        );
    }
}
