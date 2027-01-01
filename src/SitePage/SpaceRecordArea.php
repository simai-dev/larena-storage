<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Closure;
use Larena\Access\ValueObjects\AdminArea;
use Larena\Core\Contracts\ScopeRegistry;
use Larena\Core\Enums\ScopeKind;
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
 *
 * Every question names its operation, a read as well as a write: the area is the spaces where a role granted to the
 * person holds that operation, and the whole site when a role on the whole site holds it
 * (EffectiveAccessReader::adminArea($subject, $operation)), so an author of space A who only reads space B changes,
 * moves and publishes the pages of A only (stage «Э1», block 2e).
 */
final class SpaceRecordArea
{
    public const DENIED = 'storage_workbench_scope_denied';

    public const OUTSIDE = 'storage_workbench_record_unknown';

    private const KEEP_NS = 1_000_000_000;

    /** @var array<string, AdminArea> */
    private array $areas = [];

    /** @var array<string, bool> */
    private array $granted = [];

    private int $areasAt = 0;

    /**
     * @param Closure(string, string): AdminArea $areaOf access's EffectiveAccessReader::adminArea(subject, operation)
     * @param (Closure(string, string): bool)|null $throughGrants whether a node grant of the person holds the
     *        operation — then an empty area is not «not limited» but limited
     *        with nothing open: a grant whose plane cannot be read leaves no root, yet its right still passes (security
     *        review of T-041, B-2)
     */
    public function __construct(
        private readonly Closure $areaOf,
        private readonly SitePageTree $tree,
        private readonly ScopeRegistry $scopes,
        private readonly ?Closure $throughGrants = null,
    ) {
    }

    /**
     * The records of a storage the person works on: null when the person is not limited, else the open record ids
     * (none when the area opens no page of it). A storage that holds no site pages is refused (DENIED). With an
     * operation: the spaces where a role of the person holds it (EffectiveAccessReader::adminArea($subject, $operation)).
     *
     * @return list<string>|null
     */
    public function openRecords(string $actor, string $schemaId, string $operation): ?array
    {
        $area = $this->limited($actor, $operation);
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
        // Every page of the storage is asked about, so the spaces are read in one list.
        $spaces = (new SitePageSpaces($this->tree, $this->scopes))->knowing($this->scopes->list(ScopeKind::Space, true));
        $open = [];
        foreach (array_values(array_unique(array_map('strval', $candidates))) as $recordId) {
            if (self::withinArea($parents, $recordId, $spaces->isSpaceRoot(...), $area->containsScope(...))) {
                $open[] = $recordId;
            }
        }
        sort($open, SORT_STRING);

        return $open;
    }

    /**
     * Every record the person works on under an operation, over the storages of the spaces of their area (the
     * storage of each space's root page): null when the person is not limited, else the open record ids, none when the
     * area opens no page. What the history of a person limited to spaces is narrowed to (T-041, the journal by area):
     * the pages of their spaces and of the spaces nested in them, wherever the person holds the operation.
     *
     * @return list<string>|null
     */
    public function openRecordsOfArea(string $actor, string $operation): ?array
    {
        $area = $this->limited($actor, $operation);
        if ($area === null) {
            return null;
        }
        $schemas = [];
        foreach ($area->scopes() as $scope) {
            if (!str_starts_with($scope, SitePageSpaces::KIND . ':')) {
                continue;
            }
            $schemaId = $this->tree->schemaOfRecord(substr($scope, strlen(SitePageSpaces::KIND) + 1));
            if ($schemaId !== null && $this->tree->sitesOf($schemaId) !== []) {
                $schemas[$schemaId] = true;
            }
        }
        $open = [];
        foreach (array_keys($schemas) as $schemaId) {
            foreach ($this->openRecords($actor, (string) $schemaId, $operation) ?? [] as $recordId) {
                $open[$recordId] = true;
            }
        }
        $open = array_map('strval', array_keys($open));
        sort($open, SORT_STRING);

        return $open;
    }

    /**
     * Refuses a record outside the person's area as if it were not there (OUTSIDE), and a storage that holds no site
     * pages (DENIED); a person who is not limited passes.
     */
    public function assertOpen(string $actor, string $schemaId, string $recordId, string $operation): void
    {
        $area = $this->limited($actor, $operation);
        if ($area === null) {
            return;
        }
        $this->assertSitePages($schemaId);
        // Any space the page lies in, not only the innermost: a space's author changes the pages of a space nested in
        // theirs (Stands, test 1.7.57: /docs/open is a space inside /docs).
        $inside = false;
        foreach ((new SitePageSpaces($this->tree, $this->scopes))->pathOf($schemaId, $recordId) as $space) {
            $inside = $inside || $area->containsScope($space);
        }
        if (!$inside) {
            throw new StorageRejected(self::OUTSIDE);
        }
    }

    /**
     * assertOpen() for a record named by its id alone (a tree move, a publication's port): its schema is read from the
     * record; a record that is not there is outside.
     */
    public function assertRecordOpen(string $actor, string $recordId, string $operation): void
    {
        if ($this->limited($actor, $operation) === null) {
            return;
        }
        $schemaId = $this->tree->schemaOfRecord($recordId);
        if ($schemaId === null) {
            throw new StorageRejected(self::OUTSIDE);
        }
        $this->assertOpen($actor, $schemaId, $recordId, $operation);
    }

    /**
     * A move of a person limited to spaces: the page and its new parent are both open and in the same space (a page
     * does not leave its space, Specs e1-reconciliation: the author works inside the space); OUTSIDE otherwise. A
     * person who is not limited passes.
     */
    public function assertSameSpace(string $actor, string $recordId, string $otherId, string $operation): void
    {
        if ($this->limited($actor, $operation) === null) {
            return;
        }
        $this->assertRecordOpen($actor, $recordId, $operation);
        $this->assertRecordOpen($actor, $otherId, $operation);
        $spaces = new SitePageSpaces($this->tree, $this->scopes);
        $schemaId = (string) $this->tree->schemaOfRecord($recordId);
        if ($schemaId !== $this->tree->schemaOfRecord($otherId)
            || $spaces->spaceOf($schemaId, $recordId) !== $spaces->spaceOf($schemaId, $otherId)) {
            throw new StorageRejected(self::OUTSIDE);
        }
    }

    /** Refuses a storage that holds no site pages to a person limited to spaces (DENIED); anyone else passes. */
    public function assertStorageOpen(string $actor, string $schemaId, string $operation): void
    {
        if ($this->limited($actor, $operation) !== null) {
            $this->assertSitePages($schemaId);
        }
    }

    /** Whether a storage is open to the person: always when not limited, else only a storage of site pages. */
    public function opensStorage(string $actor, string $schemaId, string $operation): bool
    {
        return $this->limited($actor, $operation) === null || $this->tree->sitesOf($schemaId) !== [];
    }

    /** Whether a role of the person on the whole site holds the operation. */
    public function isWhole(string $actor, string $operation): bool
    {
        return $this->areaUnder($actor, $operation)->whole;
    }

    /**
     * The scopes the person is limited to under the operation, sorted; null when they are not limited, none when nothing is
     * open to them.
     *
     * @return list<string>|null
     */
    public function spacesOf(string $actor, string $operation): ?array
    {
        return $this->limited($actor, $operation)?->scopes();
    }

    /** Whether the person is limited to an area under the operation: they hold it in some spaces only. */
    public function isLimited(string $actor, string $operation): bool
    {
        return $this->limited($actor, $operation) !== null;
    }

    /**
     * Whether a page lies in the person's area: some space on its way up to the top of the site, itself or one above it,
     * is in the area. A grant is on a node and its subtree, so a space nested in the person's space is theirs too.
     *
     * @param array<string, string> $parents record id => parent record id
     * @param callable(string): bool $isRoot
     * @param callable(string): bool $contains
     */
    public static function withinArea(array $parents, string $recordId, callable $isRoot, callable $contains): bool
    {
        $seen = [];
        for ($current = $recordId; $current !== null && !isset($seen[$current]); $current = $parents[$current] ?? null) {
            $seen[$current] = true;
            if ($isRoot($current) && $contains(SitePageSpaces::scopeRefOf($current))) {
                return true;
            }
        }

        return false;
    }

    /** The person's area under the operation, read once a second. */
    private function areaUnder(string $actor, string $operation): AdminArea
    {
        if (hrtime(true) - $this->areasAt > self::KEEP_NS) {
            $this->areas = [];
            $this->granted = [];
            $this->areasAt = hrtime(true);
        }

        return $this->areas[$actor.'|'.$operation] ??= ($this->areaOf)($actor, $operation);
    }

    private function limited(string $actor, string $operation): ?AdminArea
    {
        $area = $this->areaUnder($actor, $operation);
        if ($area->whole) {
            return null;
        }
        if ($area->isEmpty()) {
            // Fails closed: an empty area of someone whose right comes through a node grant opens nothing.
            $this->granted[$actor.'|'.$operation] ??= $this->throughGrants !== null && ($this->throughGrants)($actor, $operation) === true;

            return $this->granted[$actor.'|'.$operation] ? $area : null;
        }

        return $area;
    }

    private function assertSitePages(string $schemaId): void
    {
        if ($this->tree->sitesOf($schemaId) === []) {
            throw new StorageRejected(self::DENIED);
        }
    }
}
