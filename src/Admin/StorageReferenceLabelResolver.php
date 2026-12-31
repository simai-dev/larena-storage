<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Larena\Access\Runtime\ScopeMembershipQueryScopeProvider;
use Larena\Access\Administration\AdministratorLabelReader;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Filesystem\Contracts\PersistentLogicalFileInspector;
use Larena\Property\Contracts\PropertyFieldDefinition;
use Larena\Property\Contracts\PropertyReferenceLabelResolver;
use Larena\Property\Contracts\PropertyRenderContext;
use Larena\Storage\Contracts\StorageWorkbenchStructure;

/** Resolve Storage workbench labels only through the current actor and scope. */
final readonly class StorageReferenceLabelResolver implements PropertyReferenceLabelResolver
{
    public function __construct(
        private ScopeMembershipQueryScopeProvider $scopes,
        private ActorOperationAuthorizer $authorizer,
        private AdministratorLabelReader $administrators,
        private PersistentLogicalFileInspector $files,
        private StorageRecordReferences $records,
    ) {}

    public function resolveLabel(PropertyFieldDefinition $field, int $version, string $reference, PropertyRenderContext $context): ?string
    {
        if ($context->actorRef === null || $context->scopeRef === null) {
            return null;
        }
        if ($field->typeKey === 'record' && self::ownPage($context->scopeRef) && is_string($field->constraints['target_schema_id'] ?? null)) {
            return $this->records->schemaLabel($context->actorRef, $context->scopeRef, $field->constraints['target_schema_id'], $reference);
        }
        $this->scopes->assertActorScope($context->actorRef, $context->scopeRef);

        return match ($field->typeKey) {
            'user' => $this->administrators->label($reference, $context->actorRef),
            'file' => $this->fileLabel($reference, $context),
            'record' => match (true) {
                is_string($field->constraints['target_structure_id'] ?? null)
                    => $this->records->label($context->actorRef, $context->scopeRef, $field->constraints['target_structure_id'], $reference),
                // A reference to a package's schema: labelled as that schema's own list reads its records.
                is_string($field->constraints['target_schema_id'] ?? null)
                    => $this->records->schemaLabel($context->actorRef, $context->scopeRef, $field->constraints['target_schema_id'], $reference),
                default => null,
            },
            // relation@1 is a legacy Content reference. With Content absent from
            // this composition, its raw identifier must never become a label.
            default => null,
        };
    }

    /**
     * The labels of one answer (a page of a list, the lanes of a board), for the actor and the scope of $context: the
     * same labels {@see self::resolveLabel()} gives, each check asked once for the answer instead of once for every
     * cell ({@see StorageReferenceLabelPage}). The records the answer's rows point at are read here, together.
     *
     * @param list<array<string, mixed>> $fields the fields the answer shows (key, type, constraints)
     * @param iterable<array<array-key, mixed>> $rows the values of the answer's records, by field key
     * @param StorageWorkbenchStructure|null $listed the structure the caller read through the workbench as this actor
     *                                               in this scope, when its own records may be pointed at
     */
    public function page(array $fields, iterable $rows, PropertyRenderContext $context, ?StorageWorkbenchStructure $listed = null): PropertyReferenceLabelResolver
    {
        if ($context->actorRef === null || $context->scopeRef === null) {
            return $this;
        }
        $page = new StorageReferenceLabelPage($this, $context->actorRef, $context->scopeRef, $listed);
        $page->read($fields, $rows);

        return $page;
    }

    /**
     * Whether the scope is the packages' own page name, which is no site's ({@see StorageSchemaScreens::PAGE_SCOPE}): there
     * is no site to ask about, and a reference to a package's schema is labelled by that schema's own rights
     * ({@see StorageRecordReferences::schemaLabels()}), as its list reads it. Every other reference still asks the scope.
     */
    public static function ownPage(string $scopeRef): bool
    {
        return $scopeRef === StorageSchemaScreens::PAGE_SCOPE;
    }

    /** @internal for {@see StorageReferenceLabelPage}: whether the actor works in the scope; throws when not. */
    public function assertScope(string $actorRef, string $scopeRef): void
    {
        $this->scopes->assertActorScope($actorRef, $scopeRef);
    }

    /**
     * @internal for {@see StorageReferenceLabelPage}: the labels of many people, read together
     *
     * @param list<string> $references
     * @return array<string, string|null>
     */
    public function peopleLabels(array $references, string $actorRef): array
    {
        return $this->administrators->labels($references, $actorRef);
    }

    /** @internal for {@see StorageReferenceLabelPage}: a person's label; Access asks the actor's right with it. */
    public function personLabel(string $reference, string $actorRef): ?string
    {
        return $this->administrators->label($reference, $actorRef);
    }

    /** @internal for {@see StorageReferenceLabelPage}: the actor's right to read files; throws when not held. */
    public function assertFilesReadable(string $actorRef): void
    {
        $this->authorizer->assertAllowed($actorRef, 'filesystem.file.read');
    }

    /** @internal for {@see StorageReferenceLabelPage}: a file's label once the actor's right is known. */
    public function fileLabelIn(string $reference, string $scopeRef): ?string
    {
        if (!$this->scopes->fileBelongsToScope($reference, $scopeRef)) {
            return null;
        }
        $inspection = $this->files->inspect($reference);
        $label = $inspection->safeMetadata['display_name'] ?? null;

        return $inspection->isContentAttachable() && is_string($label) ? $label : null;
    }

    /** @internal for {@see StorageReferenceLabelPage}: the labels of records. */
    public function recordReferences(): StorageRecordReferences
    {
        return $this->records;
    }

    private function fileLabel(string $reference, PropertyRenderContext $context): ?string
    {
        $this->assertFilesReadable((string) $context->actorRef);

        return $this->fileLabelIn($reference, (string) $context->scopeRef);
    }
}
