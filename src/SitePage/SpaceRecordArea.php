<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Closure;
use Larena\Access\ValueObjects\AdminArea;
use Larena\Core\Contracts\ScopeRegistry;
use Larena\Storage\Exceptions\StorageRejected;

/**
 * The records a person works on in the admin's storages (admin by scope, stage «Э1», owner 2026-12-01 «Да, суженная
 * админка»; access EffectiveAccessReader::adminArea()). A person with a role on the whole site, and anyone access
 * gives no area at all (an unknown or machine subject, someone with no grant), is not limited here: the operation's
 * own check decides, as before. A person whose roles come only from a space works on the pages of the spaces of the
 * area: a page is open when its nearest space root (SitePageSpaces) is one of the area's scopes, and every other page
 * is not there at all. Any other storage holds records that belong to no space yet, so it is closed to such a person.
 *
 * The workbench asks it once per list (the open ids narrow the SQL of the list, its count and its search) and once
 * per record it reads or writes. The area is kept per subject for a second, as access keeps its answers.
 */
final class SpaceRecordArea
{
    public const DENIED = 'storage_workbench_scope_denied';

    public const OUTSIDE = 'storage_workbench_record_unknown';

    private const KEEP_NS = 1_000_000_000;

    /** @var array<string, AdminArea> */
    private array $areas = [];

    private int $areasAt = 0;

    /** @param Closure(string): AdminArea $areaOf access's EffectiveAccessReader::adminArea() */
    public function __construct(
        private readonly Closure $areaOf,
        private readonly SitePageTree $tree,
        private readonly ScopeRegistry $scopes,
    ) {
    }

    /**
     * The records of a storage the person works on: null when the person is not limited, else the open record ids
     * (none when the area opens no page of it). A storage that holds no site pages is refused (DENIED).
     *
     * @return list<string>|null
     */
    public function openRecords(string $actor, string $schemaId): ?array
    {
        $area = $this->limited($actor);
        if ($area === null) {
            return null;
        }
        $this->assertSitePages($schemaId);
        $parents = $this->tree->parents($schemaId);
        $candidates = array_keys($parents);
        foreach ($area->scopes() as $scope) {
            if (str_starts_with($scope, SitePageSpaces::KIND . ':')) {
                $candidates[] = substr($scope, strlen(SitePageSpaces::KIND) + 1);
            }
        }
        $spaces = new SitePageSpaces($this->tree, $this->scopes);
        $open = [];
        foreach (SitePageSpaces::resolve($parents, array_values(array_unique(array_map('strval', $candidates))), $spaces->isSpaceRoot(...)) as $recordId => $space) {
            if ($space !== null && $area->containsScope($space)) {
                $open[] = (string) $recordId;
            }
        }
        sort($open, SORT_STRING);

        return $open;
    }

    /**
     * Refuses a record outside the person's area as if it were not there (OUTSIDE), and a storage that holds no site
     * pages (DENIED); a person who is not limited passes.
     */
    public function assertOpen(string $actor, string $schemaId, string $recordId): void
    {
        $area = $this->limited($actor);
        if ($area === null) {
            return;
        }
        $this->assertSitePages($schemaId);
        $space = (new SitePageSpaces($this->tree, $this->scopes))->spaceOf($schemaId, $recordId);
        if ($space === null || !$area->containsScope($space)) {
            throw new StorageRejected(self::OUTSIDE);
        }
    }

    /** Refuses a storage that holds no site pages to a person limited to spaces (DENIED); anyone else passes. */
    public function assertStorageOpen(string $actor, string $schemaId): void
    {
        if ($this->limited($actor) !== null) {
            $this->assertSitePages($schemaId);
        }
    }

    /** Whether a storage is open to the person: always when not limited, else only a storage of site pages. */
    public function opensStorage(string $actor, string $schemaId): bool
    {
        return $this->limited($actor) === null || $this->tree->sitesOf($schemaId) !== [];
    }

    /** Whether the person is limited to an area: true for someone whose roles come only from a space. */
    public function isLimited(string $actor): bool
    {
        return $this->limited($actor) !== null;
    }

    private function limited(string $actor): ?AdminArea
    {
        if (hrtime(true) - $this->areasAt > self::KEEP_NS) {
            $this->areas = [];
            $this->areasAt = hrtime(true);
        }
        $area = $this->areas[$actor] ??= ($this->areaOf)($actor);

        return $area->whole || $area->isEmpty() ? null : $area;
    }

    private function assertSitePages(string $schemaId): void
    {
        if ($this->tree->sitesOf($schemaId) === []) {
            throw new StorageRejected(self::DENIED);
        }
    }
}
