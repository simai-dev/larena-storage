<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Larena\Core\Contracts\ScopeRegistry;
use Larena\Core\Enums\ScopeStatus;
use Larena\Core\Scope\ScopeRef;

/**
 * Which space a site page is in (stage «Э1», owner 2026-12-01; larena-specs storage TZ, storage.structure_roles): a
 * space is a closed part of the site whose root is an ordinary page of the site tree, and the space's scope is named by
 * that page, `space:<record id>`, a child of the site (core ScopeKind::Space). A page knows its space by its nearest
 * space root in site_tree_parent, itself included, so moving a page into or out of a space changes it at once; a page
 * with no space root above it is in the site itself (null). An archived space scope makes no space for the admin (its
 * pages are worked on as the site's own again), but it stays a boundary of the published read: readPathOf() names it,
 * so nobody reads its pages on the site until the space is restored (security remark 2026-12-08: archiving hides).
 *
 * Nothing is written here and no field is added to the pages: whether a page is a space root is whether its scope
 * exists. A core without the space kind has no spaces, and every page is in the site.
 */
final class SitePageSpaces
{
    public const KIND = 'space';

    /** @var array<string, bool> record id => whether it is a live space root, for this object's life */
    private array $roots = [];

    /** @var array<string, bool> record id => whether a space scope is named by it, live or archived */
    private array $boundaries = [];

    public function __construct(private readonly SitePageTree $tree, private readonly ScopeRegistry $scopes)
    {
    }

    /** The scope of the space rooted at a page, whether or not it exists yet. */
    public static function scopeRefOf(string $rootRecordId): string
    {
        return self::KIND . ':' . $rootRecordId;
    }

    /** The scope of the space a page is in, or null when it is in the site itself. */
    public function spaceOf(string $schemaId, string $recordId): ?string
    {
        $chain = [$recordId, ...array_reverse($this->tree->ancestors($schemaId, $recordId))];
        foreach ($chain as $candidate) {
            if ($this->isSpaceRoot($candidate)) {
                return self::scopeRefOf($candidate);
            }
        }

        return null;
    }

    /**
     * Every space a page lies in, the innermost first, up to the site (stage «Э1+», nested spaces: a page is read only
     * when each of them is read). Empty when the page is in the site itself. What a search indexes with the page.
     *
     * @return list<string>
     */
    public function pathOf(string $schemaId, string $recordId): array
    {
        $path = [];
        foreach ([$recordId, ...array_reverse($this->tree->ancestors($schemaId, $recordId))] as $candidate) {
            if ($this->isSpaceRoot($candidate)) {
                $path[] = self::scopeRefOf($candidate);
            }
        }

        return $path;
    }

    /**
     * Every space that decides who reads a page on the site, the innermost first: pathOf() and the archived spaces on
     * the way up as well. What the published read asks (SpacePublishedReadVisibility): access's SpaceReadDecision
     * closes an archived space to everyone, so archiving a space hides its pages instead of handing them to the site
     * or to the space around it.
     *
     * @return list<string>
     */
    public function readPathOf(string $schemaId, string $recordId): array
    {
        $path = [];
        foreach ([$recordId, ...array_reverse($this->tree->ancestors($schemaId, $recordId))] as $candidate) {
            if ($this->isReadBoundary($candidate)) {
                $path[] = self::scopeRefOf($candidate);
            }
        }

        return $path;
    }

    /**
     * The space of each of several pages at once, by one read of the tree's edges: what a tree or a list asks.
     *
     * @param list<string> $recordIds
     * @return array<string, string|null> record id => space scope or null
     */
    public function spacesOf(string $schemaId, array $recordIds): array
    {
        return self::resolve($this->tree->parents($schemaId), $recordIds, fn (string $id): bool => $this->isSpaceRoot($id));
    }

    /**
     * The nearest space root of each page along child => parent edges, the page itself first.
     *
     * @param array<string, string> $parents
     * @param list<string> $recordIds
     * @param callable(string): bool $isRoot
     * @return array<string, string|null>
     */
    public static function resolve(array $parents, array $recordIds, callable $isRoot): array
    {
        $memo = [];
        $answer = [];
        foreach ($recordIds as $recordId) {
            $walked = [];
            $current = $recordId;
            $found = null;
            while ($current !== null && !array_key_exists($current, $walked)) {
                if (array_key_exists($current, $memo)) {
                    $found = $memo[$current];
                    break;
                }
                $walked[$current] = true;
                if ($isRoot($current)) {
                    $found = self::scopeRefOf($current);
                    break;
                }
                $current = $parents[$current] ?? null;
            }
            foreach (array_keys($walked) as $seen) {
                $memo[$seen] = $found;
            }
            $answer[$recordId] = $found;
        }

        return $answer;
    }

    /** Whether a page is the root of a live space: whether its space scope exists and is active. */
    public function isSpaceRoot(string $recordId): bool
    {
        if (!array_key_exists($recordId, $this->roots)) {
            $ref = ScopeRef::tryParse(self::scopeRefOf($recordId));
            $record = $ref === null ? null : $this->scopes->read($ref);
            $this->roots[$recordId] = $record !== null && $record->status === ScopeStatus::Active;
        }

        return $this->roots[$recordId];
    }

    /** Whether a page is the root of a space the published read asks: its space scope exists, live or archived. */
    public function isReadBoundary(string $recordId): bool
    {
        if (!array_key_exists($recordId, $this->boundaries)) {
            $ref = ScopeRef::tryParse(self::scopeRefOf($recordId));
            $this->boundaries[$recordId] = $ref !== null && $this->scopes->read($ref) !== null;
        }

        return $this->boundaries[$recordId];
    }
}
