<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Property\Contracts\PropertyFieldDefinition;
use Larena\Property\Contracts\PropertyReferenceLabelResolver;
use Larena\Property\Contracts\PropertyRenderContext;
use Larena\Storage\Contracts\StorageWorkbenchStructure;
use Throwable;

/**
 * The reference labels of one answer of a list, for one actor in one scope ({@see StorageReferenceLabelResolver::page()}).
 *
 * A list shows many cells that ask the same thing: every reference cell used to ask whether the actor works in the
 * scope, and every author and file cell whether the actor may read people and files. The answer to each is the same
 * for every cell of one answer, so it is asked once here and kept for this answer only (the object is made for one
 * answer and dropped with it; nothing is kept between answers or requests). What a cell shows is what
 * {@see StorageReferenceLabelResolver::resolveLabel()} shows: a refusal is raised to every cell it would have been
 * raised to, and a label that is not there stays absent.
 *
 * - the scope: Access's `assertActorScope()`, once; not for a record of a package's schema on a package's own page
 *   ({@see StorageReferenceLabelResolver::ownPage()}), which has no site;
 * - a person: those of the rows' fields are read together, the right asked once; any other, once for each;
 * - a file: the right to read files once, then each different file once;
 * - a record: the records the rows point at are read together by target structure ({@see StorageRecordReferences::labels()}):
 *   the target's scope and rights once for each target structure, its records in one query; and by target schema of a
 *   package ({@see StorageRecordReferences::schemaLabels()}): the schema's rights once, its records in one query.
 */
final class StorageReferenceLabelPage implements PropertyReferenceLabelResolver
{
    private bool $scopeAsked = false;
    private ?Throwable $scopeRefused = null;
    private bool $filesAsked = false;
    private ?Throwable $filesRefused = null;
    private ?Throwable $peopleRefused = null;
    /** @var array<string, string|Throwable|null> */
    private array $people = [];
    /** @var array<string, string|Throwable|null> */
    private array $fileLabels = [];

    public function __construct(
        private readonly StorageReferenceLabelResolver $single,
        private readonly string $actorRef,
        private readonly string $scopeRef,
        // The structure the list itself read as this actor in this scope: its records' labels need no second read of it.
        private readonly ?StorageWorkbenchStructure $listed = null,
    ) {}

    /**
     * Reads the labels of the records and the people the rows point at, together. Nothing is read for rows without references, and
     * nothing when the actor does not work in the scope.
     *
     * @param list<array<string, mixed>> $fields
     * @param iterable<array<array-key, mixed>> $rows
     */
    public function read(array $fields, iterable $rows): void
    {
        // Gone over twice.
        $rows = is_array($rows) ? $rows : iterator_to_array($rows, false);
        $this->readPeople($fields, $rows);
        $targets = [];
        foreach ($fields as $field) {
            if (($field['type'] ?? null) !== 'record' || !is_string($field['key'] ?? null) || !is_array($field['constraints'] ?? null)) {
                continue;
            }
            // A storage of the section, or a package's schema: kept apart, each read as its own lists read it.
            if (is_string($field['constraints']['target_structure_id'] ?? null)) {
                $targets[$field['key']] = "structure\n".$field['constraints']['target_structure_id'];
            } elseif (is_string($field['constraints']['target_schema_id'] ?? null)) {
                $targets[$field['key']] = "schema\n".$field['constraints']['target_schema_id'];
            }
        }
        if ($targets === []) {
            return;
        }
        $wanted = [];
        foreach ($rows as $values) {
            foreach ($targets as $key => $target) {
                $reference = $values[$key] ?? null;
                if (is_string($reference) && $reference !== '') {
                    $wanted[$target][$reference] = true;
                }
            }
        }
        if (StorageReferenceLabelResolver::ownPage($this->scopeRef)) {
            foreach ($wanted as $target => $references) {
                [$kind, $id] = explode("\n", (string) $target, 2);
                if ($kind === 'schema') {
                    $this->single->recordReferences()->schemaLabels($this->actorRef, $this->scopeRef, $id, array_map('strval', array_keys($references)));
                    unset($wanted[$target]);
                }
            }
        }
        if ($wanted === [] || !$this->worksInScope()) {
            return;
        }
        $records = $this->single->recordReferences();
        if ($this->listed !== null) {
            $records->known($this->actorRef, $this->scopeRef, $this->listed);
        }
        foreach ($wanted as $target => $references) {
            [$kind, $id] = explode("\n", (string) $target, 2);
            $ids = array_map('strval', array_keys($references));
            $kind === 'schema'
                ? $records->schemaLabels($this->actorRef, $this->scopeRef, $id, $ids)
                : $records->labels($this->actorRef, $this->scopeRef, $id, $ids);
        }
    }

    public function resolveLabel(PropertyFieldDefinition $field, int $version, string $reference, PropertyRenderContext $context): ?string
    {
        if ($context->actorRef !== $this->actorRef || $context->scopeRef !== $this->scopeRef) {
            // Not this answer's actor and scope: asked as a single cell.
            return $this->single->resolveLabel($field, $version, $reference, $context);
        }
        if ($field->typeKey === 'record' && StorageReferenceLabelResolver::ownPage($this->scopeRef) && is_string($field->constraints['target_schema_id'] ?? null)) {
            return $this->single->recordReferences()->schemaLabel($this->actorRef, $this->scopeRef, $field->constraints['target_schema_id'], $reference);
        }
        if (!$this->worksInScope()) {
            throw $this->scopeRefused ?? new \RuntimeException('storage_page_scope_denied');
        }

        return match ($field->typeKey) {
            'user' => $this->person($reference),
            'file' => $this->file($reference),
            'record' => match (true) {
                is_string($field->constraints['target_structure_id'] ?? null)
                    => $this->single->recordReferences()->label($this->actorRef, $this->scopeRef, $field->constraints['target_structure_id'], $reference),
                is_string($field->constraints['target_schema_id'] ?? null)
                    => $this->single->recordReferences()->schemaLabel($this->actorRef, $this->scopeRef, $field->constraints['target_schema_id'], $reference),
                default => null,
            },
            // relation@1 is a legacy Content reference: its raw identifier never becomes a label.
            default => null,
        };
    }

    private function worksInScope(): bool
    {
        if (!$this->scopeAsked) {
            $this->scopeAsked = true;
            try {
                $this->single->assertScope($this->actorRef, $this->scopeRef);
            } catch (Throwable $refused) {
                $this->scopeRefused = $refused;
            }
        }

        return $this->scopeRefused === null;
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param iterable<array<array-key, mixed>> $rows
     */
    private function readPeople(array $fields, iterable $rows): void
    {
        $keys = array_column(array_filter($fields, static fn (array $field): bool => ($field['type'] ?? null) === 'user' && is_string($field['key'] ?? null)), 'key');
        $wanted = [];
        foreach ($keys === [] ? [] : $rows as $values) {
            foreach ($keys as $key) {
                foreach ((array) ($values[$key] ?? []) as $reference) {
                    if (is_string($reference) && $reference !== '') {
                        $wanted[$reference] = true;
                    }
                }
            }
        }
        if ($wanted === [] || !$this->worksInScope()) {
            return;
        }
        try {
            $this->people += $this->single->peopleLabels(array_map('strval', array_keys($wanted)), $this->actorRef);
        } catch (AccessMutationRejected $refused) {
            $this->peopleRefused = $refused;
        } catch (Throwable) {
            // Each is asked by itself then, and a failure is that cell's.
        }
    }

    private function person(string $reference): ?string
    {
        if ($this->peopleRefused !== null) {
            throw $this->peopleRefused;
        }
        if (!array_key_exists($reference, $this->people)) {
            try {
                $this->people[$reference] = $this->single->personLabel($reference, $this->actorRef);
            } catch (AccessMutationRejected $refused) {
                // The actor may not read people: the same for every person of this answer.
                throw $this->peopleRefused = $refused;
            } catch (Throwable $failed) {
                $this->people[$reference] = $failed;
            }
        }
        $label = $this->people[$reference];
        if ($label instanceof Throwable) {
            throw $label;
        }

        return $label;
    }

    private function file(string $reference): ?string
    {
        if (!$this->filesAsked) {
            $this->filesAsked = true;
            try {
                $this->single->assertFilesReadable($this->actorRef);
            } catch (Throwable $refused) {
                $this->filesRefused = $refused;
            }
        }
        if ($this->filesRefused !== null) {
            throw $this->filesRefused;
        }
        if (!array_key_exists($reference, $this->fileLabels)) {
            try {
                $label = $this->single->fileLabelIn($reference, $this->scopeRef);
                $this->fileLabels[$reference] = $label;
            } catch (Throwable $failed) {
                $this->fileLabels[$reference] = $failed;
            }
        }
        $label = $this->fileLabels[$reference];
        if ($label instanceof Throwable) {
            throw $label;
        }

        return $label;
    }
}
