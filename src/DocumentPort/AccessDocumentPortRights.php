<?php

declare(strict_types=1);

namespace Larena\Storage\DocumentPort;

use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\Contracts\QueryScopeProvider;
use Larena\Storage\SitePage\SpaceRecordArea;
use Larena\Storage\Sites\SchemaSites;
use Throwable;

/**
 * The reader's rights from Access, by the operations the workbench and the publication lifecycle check: reading the
 * record (storage.workbench.record.read in its scope), saving it (storage.workbench.record.update) and publishing it
 * (storage.publication.publish, only for an element with a site). Every language may be written.
 *
 * Saving and publishing are the decisions the write itself takes: a person limited to spaces in that operation (a
 * space's author who also holds the site's «Читатель», say) saves and publishes the pages of the spaces where a role of
 * theirs holds it (SpaceRecordArea, as the workbench's update checks it); on any other page the editor opens read only.
 */
final readonly class AccessDocumentPortRights implements DocumentPortRights
{
    private const RECORD_RESOURCE = 'storage.workbench.record';

    public function __construct(
        private QueryScopeProvider $scopes,
        private ActorOperationAuthorizer $authorizer,
        // A person limited to spaces publishes the pages of the spaces where a role of theirs holds it (stage «Э1»).
        private ?SpaceRecordArea $area = null,
        // The site the element is published in is one the person works in, as the publication itself asks.
        private ?SchemaSites $sites = null,
    ) {
    }

    public function rights(DocumentPortBinding $binding, string $actor): ?array
    {
        if (!$this->inScope($actor, 'storage.workbench.record.read', $binding->scopeRef)) {
            return null;
        }

        return [
            'save' => $this->inScope($actor, 'storage.workbench.record.update', $binding->scopeRef)
                && $this->inArea($actor, $binding->recordId, 'storage.workbench.record.update'),
            'publish' => $binding->siteScopeRef !== null && $this->allowed($actor, 'storage.publication.publish')
                && $this->inArea($actor, $binding->recordId, 'storage.publication.publish')
                && ($this->sites === null || $this->sites->worksInScope($actor, $binding->siteScopeRef)),
        ];
    }

    /** The workbench's own check of an operation in a scope (DatabaseStorageWorkbench::assertScope), answered. */
    private function inScope(string $actor, string $operation, string $scopeRef): bool
    {
        try {
            if (!$this->scopes->supports(self::RECORD_RESOURCE, $operation)) {
                return false;
            }
            $context = ['requested_scope_ref' => $scopeRef, 'resource_type' => self::RECORD_RESOURCE];
            $decision = $this->scopes->explain(self::RECORD_RESOURCE, $actor, $operation, $context);
            if (!$decision->isAllowed() || $decision->actor !== $actor || $decision->operation !== $operation) {
                return false;
            }
            $scoped = $this->scopes->scope(['scope_ref' => $scopeRef], $actor, $operation, $context);
            if (array_keys($scoped) !== ['scope_ref'] || $scoped['scope_ref'] !== $scopeRef) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }

        return $this->allowed($actor, $operation);
    }

    /** Whether a person limited to spaces may run $operation on this record: one of the spaces where they hold it. */
    private function inArea(string $actor, string $recordId, string $operation): bool
    {
        try {
            $this->area?->assertRecordOpen($actor, $recordId, $operation);
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    private function allowed(string $actor, string $operation): bool
    {
        try {
            $this->authorizer->assertAllowed($actor, $operation);
        } catch (Throwable) {
            return false;
        }

        return true;
    }
}
