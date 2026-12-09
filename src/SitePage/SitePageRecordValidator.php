<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Closure;
use Larena\Storage\Contracts\RelationDescriptor;
use Larena\Storage\Contracts\StorageWorkbench;
use Larena\Storage\Contracts\StorageWorkbenchRecord;
use Larena\Storage\Contracts\StructureRoleRecordValidator;
use Larena\Storage\Contracts\StructureRoleRecordWrite;
use Larena\Storage\Enums\RelationDeletePolicy;
use Larena\Storage\Enums\RelationKind;
use Larena\Storage\Exceptions\RelationRejected;
use Larena\Storage\Exceptions\StorageRejected;

/**
 * Every write of a site page through the workbench: its slug is checked (SitePageRules) and its `target` field, kept for
 * what reads it from before addresses followed the tree, is filled with where the page stands by the current slugs.
 * That field is a note of the moment of the write: a move of a page above does not rewrite it; the address itself is
 * always read from the tree (SitePageAddresses). Nobody types `target` or `order_index`: a write that leaves the order
 * out keeps the page's, and a new page goes after its siblings.
 */
final readonly class SitePageRecordValidator implements StructureRoleRecordValidator
{
    public function __construct(
        private SitePageRules $rules,
        private SitePageTree $tree,
        private SitePageAddresses $addresses,
        private SitePagePlacement $placement,
        private ?SiteRecordAddresses $records = null,
        // The tree's edges (Closure(): RecordRelations): a page made with its parent asked to place it gets its edge
        // in the write's own transaction. Without it, the caller places the page as before.
        private ?Closure $relations = null,
    ) {
    }

    public function roleRef(): string
    {
        return SitePagePath::ROLE;
    }

    public function validate(StructureRoleRecordWrite $write): array
    {
        $seo = SitePageSeo::whyNot($write->values);
        if ($seo !== null) {
            throw new StorageRejected($seo);
        }
        // «Выдаёт записи»: a storage the site can give out, and no other page's.
        $storage = $write->values[SiteRecordAddresses::SECTION_FIELD] ?? null;
        if (is_string($storage) && $this->records !== null) {
            foreach ($this->tree->sitesOf($write->schemaId) as $site) {
                $why = $this->records->whyNotSection($write->schemaId, $write->recordId, $site, $storage);
                if ($why !== null) {
                    throw new StorageRejected($why);
                }
            }
        }
        // A node's kind, its storage and the template of its address's tail agree (SiteNodeTemplate); a language's own
        // values hold none of them.
        if ($write->locale === null) {
            $why = SiteNodeTemplate::whyNot($write->values);
            foreach ($why === null && $this->records !== null ? $this->tree->sitesOf($write->schemaId) : [] as $site) {
                $why ??= $this->records?->whyNotNode($write->values, $site);
            }
            if ($why !== null) {
                throw new StorageRejected($why);
            }
            // The template is stored with each parameter bound to its field's key, so the addresses are read by the key.
            foreach ($this->records !== null && is_string($write->values[SiteNodeTemplate::TEMPLATE_FIELD] ?? null) ? $this->tree->sitesOf($write->schemaId) : [] as $site) {
                $bound = $this->records->boundTemplate($write->values, $site);
                if (is_string($bound) && $bound !== '') {
                    $write = $write->withValues([SiteNodeTemplate::TEMPLATE_FIELD => $bound] + $write->values);
                }
                break;
            }
        }
        $slug = $write->values[SitePagePath::SLUG_FIELD] ?? null;
        // A value of the wrong kind is the field types' to refuse, with their own reason.
        if (!is_string($slug)) {
            return $write->values;
        }
        $parent = $write->recordId === null ? $this->placement->parent() : $this->tree->parentOf($write->schemaId, $write->recordId);
        $why = $this->rules->whyNotWrite($write->schemaId, $write->recordId, $parent, $slug, $write->locale);
        if ($why !== null) {
            throw new StorageRejected($why);
        }
        // A language's own slug leaves the shared `target` alone: that is the shared values' note.
        if ($write->locale !== null) {
            return $write->values;
        }
        $values = $write->values;
        if (!is_int($values[SitePagePath::ORDER_FIELD] ?? null)) {
            $values[SitePagePath::ORDER_FIELD] = $write->recordId === null
                ? $this->tree->nextOrder($write->schemaId, $parent)
                : ($this->tree->currentOrder($write->schemaId, $write->recordId) ?? $this->tree->nextOrder($write->schemaId, $parent));
        }
        $target = $this->addresses->currentAddress($write->schemaId, $parent, $slug);

        return $target === null ? $values : ['target' => $target] + $values;
    }

    /**
     * A new page made with its parent asked to place it (SitePagePlacement::within(..., place: true)): its edge to the
     * parent, written by the same person in the write's transaction (audited as any edge), so the page is made where it
     * stands. Any other write places nothing.
     */
    public function written(StructureRoleRecordWrite $write, StorageWorkbenchRecord $record, StorageWorkbench $workbench): void
    {
        $parent = $this->placement->parent();
        if ($write->recordId !== null || $write->locale !== null || $parent === null || !$this->placement->places() || $this->relations === null) {
            return;
        }
        try {
            ($this->relations)()->define(
                new RelationDescriptor(SitePagePath::RELATION, RelationKind::TreeParent, RelationDeletePolicy::Restrict),
                $write->schemaId,
                $record->recordId,
                $parent,
                $write->actor,
                null,
                $write->correlationId,
            );
        } catch (RelationRejected $refused) {
            // The tree's own refusal of a place in an archived space is the write's: the page is not made, and the
            // admin tells why as it tells any refused write.
            throw $refused->reasonCode === SitePageSpaces::ARCHIVED ? new StorageRejected(SitePageSpaces::ARCHIVED, $refused) : $refused;
        }
    }
}
