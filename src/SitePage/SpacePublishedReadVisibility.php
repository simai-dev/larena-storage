<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Closure;
use Larena\Access\Runtime\SpaceReadDecision;
use Larena\Core\Contracts\ScopeRecord;
use Larena\Core\Contracts\ScopeRegistry;
use Larena\Core\Enums\ScopeKind;
use Larena\Core\Scope\ScopeRef;
use Larena\Storage\Contracts\PublishedReadVisibility;

/**
 * Closed spaces on every published read (stage «Э1», access TZ access.query_scope, decision 5): a site page in a space
 * is read only by whom access's SpaceReadDecision allows, whatever the page itself says, on every surface that asks
 * Storage's PublishedReadVisibility (the site page, lists on pages, the site map, the read operations and REST). It
 * wraps the visibility the composition bound before, so a record must pass both. A storage that holds no site pages,
 * or a site with no space at all, is answered by the wrapped visibility alone, with no extra read.
 *
 * Nested spaces (stage «Э1+», owner 2026-12-02, В-2): a page inside a space inside another space is read only when
 * every space on its way up is read (SitePageSpaces::readPathOf()).
 *
 * An archived space stays on that way (security remark 2026-12-08): its pages, and the pages of the spaces inside it,
 * are read by nobody until it is restored.
 */
final readonly class SpacePublishedReadVisibility implements PublishedReadVisibility
{
    public function __construct(
        private PublishedReadVisibility $inner,
        private SitePageTree $tree,
        private ScopeRegistry $scopes,
        private SpaceReadDecision $decision,
    ) {
    }

    public function filterFor(string $actor, string $roleRefOrSchemaId, string $scopeRef): ?Closure
    {
        $inner = $this->inner->filterFor($actor, $roleRefOrSchemaId, $scopeRef);
        // Archived spaces are counted: a site whose only space is archived still has pages nobody reads.
        if ($this->scopes->list(ScopeKind::Space, true) === []) {
            return $inner;
        }
        $schemaId = $roleRefOrSchemaId === SitePagePath::ROLE ? $this->tree->schemaOf($scopeRef) : $roleRefOrSchemaId;
        if ($schemaId === null || $this->tree->sitesOf($schemaId) === []) {
            return $inner;
        }
        // A new memory of the space roots for every filter: this object lives as long as the process (a queue worker,
        // Octane), and a page that becomes a space root later must be closed at once, not on the next start.
        $spaces = new SitePageSpaces($this->tree, $this->scopes);
        $scopes = $this->scopes;

        return self::narrow(
            $inner,
            static fn (string $recordId): array => $spaces->readPathOf($schemaId, $recordId),
            static function (string $space) use ($scopes): ?ScopeRecord {
                $ref = ScopeRef::tryParse($space);

                return $ref === null ? null : $scopes->read($ref);
            },
            $this->decision,
            $actor,
        );
    }

    /**
     * The record filter: the wrapped filter first, then every space of the record, each space asked once.
     *
     * @param (Closure(string): bool)|null $inner
     * @param Closure(string): (list<string>|string|null) $spaceOf record id => its spaces on the way up (a single space
     *        or null is read as a path of one or none)
     * @param Closure(string): ?ScopeRecord $space space scope => its record
     * @return Closure(string): bool
     */
    public static function narrow(?Closure $inner, Closure $spaceOf, Closure $space, SpaceReadDecision $decision, string $actor): Closure
    {
        /** @var array<string, bool> $answers space scope => whether the actor reads it */
        $answers = [];

        return static function (string $recordId) use ($inner, $spaceOf, $space, $decision, $actor, &$answers): bool {
            if ($inner !== null && !$inner($recordId)) {
                return false;
            }
            $path = $spaceOf($recordId);
            foreach (is_array($path) ? $path : ($path === null ? [] : [$path]) as $ref) {
                if (!array_key_exists($ref, $answers)) {
                    $record = $space($ref);
                    $answers[$ref] = $record instanceof ScopeRecord && $decision->allows($actor, $record);
                }
                if (!$answers[$ref]) {
                    return false;
                }
            }

            return true;
        };
    }
}
