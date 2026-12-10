<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Larena\Core\Contracts\ScopeRecord;
use Larena\Core\Contracts\ScopeRegistry;
use Larena\Core\Enums\ScopeKind;
use Larena\Core\Enums\ScopeStatus;
use Larena\Core\Scope\ScopeRef;
use Larena\Storage\Runtime\DatabasePublicationLifecycle;
use Larena\Storage\Runtime\DatabaseStructureRoleRegistry;
use Larena\Storage\Runtime\RelationPath;
use Larena\Storage\Runtime\StarterStructureRoles;

/**
 * Which space a site page is in (stage «Э1», owner 2026-12-01; larena-specs storage TZ, storage.structure_roles): a
 * space is a closed part of the site whose root is an ordinary page of the site tree, and the space's scope is named by
 * that page, `space:<record id>`, a child of the site (core ScopeKind::Space). A page knows its space by its nearest
 * space root in site_tree_parent, itself included, so moving a page into or out of a space changes it at once; a page
 * with no space root above it is in the site itself (null). An archived space scope makes no space for the admin (its
 * pages are worked on as the site's own again), but it stays a boundary of the published read: readPathOf() names it,
 * so nobody reads its pages on the site until the space is restored (security remark 2026-12-08: archiving hides).
 *
 * A record a dynamic node gives out (site_record@v1, SiteRecordAddresses) lies where its node lies: readPathOfRecords()
 * names the spaces of the pages that give a storage out, so the records of a node in a closed or an archived space are
 * read as the node's own page is (security remark 2026-12-08: the node answered 302/403/404 while its records were open).
 *
 * An archived space takes no write (larena-specs: an archived scope «blocks new writes bound to it»): whyNotWritable()
 * is the rule the one place every write asks (RecordWriteRules, its only caller) holds, and the four places where
 * Storage writes ask that place — a record's version (VersionedStorage), its publication
 * (DatabasePublicationLifecycle), its place in the tree (DatabaseRecordRelations) and its translations
 * (DatabaseLocalizedValues) — so the admin, REST, commands, SitePack and jobs are all refused alike, whoever the
 * person is. Restoring the space (core.scope.restore) opens the writes again: nothing is kept here.
 *
 * Nothing is written here and no field is added to the pages: whether a page is a space root is whether its scope
 * exists. A core without the space kind has no spaces, and every page is in the site.
 */
final class SitePageSpaces
{
    public const KIND = 'space';

    /** Why a write is refused: the record lies in an archived space. */
    public const ARCHIVED = 'storage_record_space_archived';

    private const STRUCTURES = 'larena_storage_workbench_structures';

    private const RECORDS = 'larena_storage_records';

    private const VERSIONS = 'larena_storage_record_versions';

    /** @var array<string, bool> record id => whether it is a live space root, for this object's life */
    private array $roots = [];

    /** @var array<string, bool> record id => whether a space scope is named by it, live or archived */
    private array $boundaries = [];

    /** @var array<string, ScopeRecord>|null root record id => its space scope, every one there is, once knowing() named them */
    private ?array $known = null;

    /** @var array<string, array<string, list<string>>> schema => record id => its read path, asked before (knowing()) */
    private array $readPaths = [];

    /** @var array<string, array<string, string>> schema => record id => tree path of every page under a space (knowing()) */
    private array $under = [];

    public function __construct(private readonly SitePageTree $tree, private readonly ScopeRegistry $scopes)
    {
    }

    /**
     * Every space scope there is, archived too, read by the caller in one list (ScopeRegistry::list(ScopeKind::Space,
     * true)): this object then asks no scope again, and reads the tree once for many pages instead of once a page. For
     * one who asks many pages in one go and lives no longer than that (the published read's filter): a tree and a menu
     * asked the scope and the tree's edge of every page they drew. What is answered is what was answered before — a
     * space scope exists exactly when the list has it, and a page's way up is read from its own edge.
     *
     * @param list<ScopeRecord> $spaces
     */
    public function knowing(array $spaces): self
    {
        $this->known = [];
        foreach ($spaces as $space) {
            $ref = $space->ref->toString();
            if (str_starts_with($ref, self::KIND . ':')) {
                $this->known[substr($ref, strlen(self::KIND) + 1)] = $space;
            }
        }

        return $this;
    }

    /** The space scope a page is the root of, from the list knowing() was given; null when it is none or not listed. */
    public function knownSpace(string $spaceRef): ?ScopeRecord
    {
        return str_starts_with($spaceRef, self::KIND . ':') ? ($this->known[substr($spaceRef, strlen(self::KIND) + 1)] ?? null) : null;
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
        if ($this->known !== null) {
            return $this->readPaths[$schemaId][$recordId] ??= $this->knownReadPathOf($schemaId, $recordId);
        }
        $path = [];
        foreach ([$recordId, ...array_reverse($this->tree->ancestors($schemaId, $recordId))] as $candidate) {
            if ($this->isReadBoundary($candidate)) {
                $path[] = self::scopeRefOf($candidate);
            }
        }

        return $path;
    }

    /**
     * readPathOf() with the spaces known: the first page asked reads its own edge, as before (a page's own read asks
     * one); a second page brings the edges of every page under a space in one read, and no page after it asks again. A
     * page that read does not hold has no space above it, so it is in its own space when it is a root and in none
     * otherwise — what its edge would have said.
     *
     * @return list<string>
     */
    private function knownReadPathOf(string $schemaId, string $recordId): array
    {
        if ($this->known === [] || $this->known === null) {
            return [];
        }
        if (!isset($this->under[$schemaId])) {
            if (($this->readPaths[$schemaId] ?? []) === []) {
                $ancestors = $this->tree->ancestors($schemaId, $recordId);
            } else {
                $this->under[$schemaId] = $this->tree->pathsUnder($schemaId, array_map('strval', array_keys($this->known)));
            }
        }
        if (!isset($ancestors)) {
            $own = $this->under[$schemaId][$recordId] ?? null;
            $ancestors = $own === null ? [] : array_values(array_diff(RelationPath::parse($own)->ancestorIds(), [$recordId]));
        }
        $path = [];
        foreach ([$recordId, ...array_reverse($ancestors)] as $candidate) {
            if (isset($this->known[$candidate])) {
                $path[] = self::scopeRefOf($candidate);
            }
        }

        return $path;
    }

    /**
     * Every space that decides who reads the records of a storage a dynamic node gives out, whatever the record: the
     * read paths (readPathOf()) of the pages that give the storage out, together. Empty for a storage no page gives out
     * and for one whose pages lie in the site itself, so such a storage is read as before.
     *
     * A page gives a storage out when the revision it has out on the site names it (`records_storage`), in any language,
     * and also when its current revision does, unless the page is archived: a node taken off the site, or not yet put
     * out, still says where its records belong, so they do not show in a list or a search while their node is closed.
     * One storage is given out by one page (SitePageRecordValidator); should two give it out for a while (one by the
     * revision it has out, another by its current one), every space of both is asked: a record is not handed out by an
     * open address while a closed node holds it too. The filter knows a record, not the address it is asked at.
     *
     * Asked once for a filter, not for a record: two reads for the storage, two for its pages, and the way up of each.
     *
     * @return list<string>
     */
    public function readPathOfRecords(string $recordsRoleRefOrSchemaId, string $scopeRef): array
    {
        $path = [];
        foreach ($this->nodesOf($recordsRoleRefOrSchemaId, $scopeRef) as [$pagesSchema, $node]) {
            foreach ($this->readPathOf($pagesSchema, $node) as $space) {
                $path[$space] = true;
            }
        }

        return array_keys($path);
    }

    /**
     * Why nothing is written to these records now: ARCHIVED when one of them lies in an archived space, null when they
     * are written as before. A page lies in an archived space when the space's root is the page itself or any page above
     * it — a live space nested in an archived one is closed with it, as it is closed for reading (readPathOf()): the
     * archived space is the boundary of everything under it. A record of a storage a dynamic node gives out lies where
     * its node lies (readPathOfRecords()), so a storage is asked even with no record named (a new record of it).
     *
     * A new page has no place yet: its place is refused when it is put under a page (the tree's write asks with the
     * parent among the records), and a page made at the top of the site is in no space.
     *
     * The price: one read of the site's spaces. Only a site that has an archived space pays for the way up of the
     * records (one read each, the tree's edges once for many) and for the nodes of the storage.
     *
     * The maintenance paths do not ask: the schema migration, the fields' re-encryption and the rollback of an import —
     * the closed list is tests/Unit/RecordTablesWritersTest.php.
     */
    public function whyNotWritable(string $schemaId, string ...$recordIds): ?string
    {
        $archived = [];
        foreach ($this->scopes->list(ScopeKind::Space, true) as $space) {
            if (!$space->status->acceptsWrite()) {
                $archived[$space->ref->identifier] = true;
            }
        }
        if ($archived === []) {
            return null;
        }
        $recordIds = array_values(array_unique($recordIds));
        $parents = count($recordIds) > 4 ? $this->tree->parents($schemaId) : null;
        foreach ($recordIds as $recordId) {
            if (self::under($archived, $recordId, $parents ?? $this->tree->ancestors($schemaId, $recordId), $parents !== null)) {
                return self::ARCHIVED;
            }
        }
        foreach ($this->nodesOf($schemaId, '') as [$pagesSchema, $node]) {
            if (self::under($archived, $node, $this->tree->ancestors($pagesSchema, $node), false)) {
                return self::ARCHIVED;
            }
        }

        return null;
    }

    /**
     * The archived spaces that hold records of a storage: of the records named, or of every record of the schema. What
     * the maintenance paths that write past whyNotWritable() say in the audit (ArchivedSpaceMaintenance): a schema
     * migration, a fields' re-encryption and an import's rollback change the records of an archived space with
     * everybody else's, and the event names the spaces. A storage of records a node gives out is counted by its node,
     * as in whyNotWritable(). Nested archived spaces are all named.
     *
     * @param list<string>|null $recordIds null: every record of the schema
     * @return list<string> space scopes, sorted
     */
    public function archivedSpacesOf(string $schemaId, ?array $recordIds = null): array
    {
        $archived = [];
        foreach ($this->scopes->list(ScopeKind::Space, true) as $space) {
            if (!$space->status->acceptsWrite()) {
                $archived[$space->ref->identifier] = true;
            }
        }
        if ($archived === []) {
            return [];
        }
        $parents = $this->tree->parents($schemaId);
        // Whether there is a record a node could give out: one of those named, or any record of the storage.
        $any = $recordIds === null
            ? $this->tree->connection()->table(self::RECORDS)->where('schema_id', $schemaId)->exists()
            : $recordIds !== [];
        if ($recordIds === null) {
            // Every page with a parent, and the archived roots that are records of this storage themselves.
            $own = $this->tree->connection()->table(self::RECORDS)->where('schema_id', $schemaId)
                ->whereIn('record_id', array_map('strval', array_keys($archived)))->pluck('record_id')->all();
            $recordIds = array_merge(array_map('strval', array_keys($parents)), array_map('strval', $own));
        }
        $found = [];
        foreach (array_unique($recordIds) as $recordId) {
            $seen = [];
            for ($current = $recordId; $current !== null && !isset($seen[$current]); $current = $parents[$current] ?? null) {
                if (isset($archived[$current])) {
                    $found[$current] = true;
                }
                $seen[$current] = true;
            }
        }
        if ($any) {
            foreach ($this->nodesOf($schemaId, '') as [$pagesSchema, $node]) {
                foreach ([$node, ...$this->tree->ancestors($pagesSchema, $node)] as $above) {
                    if (isset($archived[$above])) {
                        $found[$above] = true;
                    }
                }
            }
        }
        $spaces = array_map(static fn (int|string $root): string => self::scopeRefOf((string) $root), array_keys($found));
        sort($spaces);

        return $spaces;
    }

    /**
     * Whether a page or a page above it is one of the roots.
     *
     * @param array<string, true> $roots
     * @param array<array-key, string> $above the page's ancestors, or every child => parent edge of the tree
     */
    private static function under(array $roots, string $recordId, array $above, bool $edges): bool
    {
        if (isset($roots[$recordId])) {
            return true;
        }
        if (!$edges) {
            return array_intersect_key($roots, array_flip($above)) !== [];
        }
        $seen = [$recordId => true];
        for ($current = $above[$recordId] ?? null; $current !== null && !isset($seen[$current]); $current = $above[$current] ?? null) {
            if (isset($roots[$current])) {
                return true;
            }
            $seen[$current] = true;
        }

        return false;
    }

    /**
     * The pages that give out a storage of records, each with the schema of its site's pages: of the scope asked when
     * the storage is one of its site's, else of every site the storage is bound in.
     *
     * @return list<array{0: string, 1: string}> pages schema, page
     */
    private function nodesOf(string $recordsRoleRefOrSchemaId, string $scopeRef): array
    {
        $database = $this->tree->connection();
        $role = $recordsRoleRefOrSchemaId === StarterStructureRoles::SITE_RECORD_REF;
        // Asked by the role, the read takes one of the site's storages of records: every one of them is counted.
        $bound = $database->table(DatabaseStructureRoleRegistry::BINDINGS_TABLE)
            ->where('role_ref', StarterStructureRoles::SITE_RECORD_REF)->where('status', 'active')
            ->where($role ? 'scope_ref' : 'schema_id', $role ? $scopeRef : $recordsRoleRefOrSchemaId)
            ->orderBy('scope_ref')->get(['schema_id', 'scope_ref']);
        $sites = array_values(array_unique(array_map('strval', $bound->pluck('scope_ref')->all())));
        if ($sites === []) {
            return [];
        }
        // An archived storage is counted as well: what it has out is still read.
        $storages = array_values(array_unique(array_map('strval', $database->table(self::STRUCTURES)
            ->whereIn('storage_schema_id', array_values(array_unique(array_map('strval', $bound->pluck('schema_id')->all()))))
            ->pluck('structure_id')->all())));
        if ($storages === []) {
            return [];
        }
        $nodes = [];
        foreach (in_array($scopeRef, $sites, true) ? [$scopeRef] : $sites as $site) {
            $pagesSchema = $this->tree->schemaOf($site);
            foreach ($pagesSchema === null ? [] : $this->givingOut($pagesSchema, $site, $storages) as $node) {
                $nodes[] = [$pagesSchema, $node];
            }
        }

        return $nodes;
    }

    /**
     * The pages of a site that give out one of the storages: by the revision out on the site in any language, or by the
     * current revision of a page that is not archived.
     *
     * @param list<string> $storages storage ids
     * @return list<string>
     */
    private function givingOut(string $pagesSchema, string $site, array $storages): array
    {
        $database = $this->tree->connection();
        $field = 'v.values_json->' . SiteRecordAddresses::SECTION_FIELD;
        $nodes = [];
        foreach ($database->table(DatabasePublicationLifecycle::STATES_TABLE . ' as s')
            ->join(self::VERSIONS . ' as v', static function ($join): void {
                $join->on('v.schema_id', '=', 's.schema_id')->on('v.record_id', '=', 's.record_id')->on('v.revision', '=', 's.published_revision');
            })
            ->where('s.schema_id', $pagesSchema)->where('s.scope_ref', $site)->whereIn($field, $storages)
            ->distinct()->pluck('s.record_id')->all() as $recordId) {
            $nodes[(string) $recordId] = true;
        }
        foreach ($database->table(self::RECORDS . ' as r')
            ->join(self::VERSIONS . ' as v', static function ($join): void {
                $join->on('v.schema_id', '=', 'r.schema_id')->on('v.record_id', '=', 'r.record_id')->on('v.revision', '=', 'r.current_revision');
            })
            ->where('r.schema_id', $pagesSchema)->whereIn($field, $storages)->get(['r.record_id', 'v.values_json']) as $row) {
            $values = json_decode((string) $row->values_json, true);
            if (!is_array($values) || ($values['larena_record_state'] ?? null) !== 'archived') {
                $nodes[(string) $row->record_id] = true;
            }
        }

        return array_map('strval', array_keys($nodes));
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
        if ($this->known !== null) {
            return isset($this->known[$recordId]) && $this->known[$recordId]->status === ScopeStatus::Active;
        }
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
        if ($this->known !== null) {
            return isset($this->known[$recordId]);
        }
        if (!array_key_exists($recordId, $this->boundaries)) {
            $ref = ScopeRef::tryParse(self::scopeRefOf($recordId));
            $this->boundaries[$recordId] = $ref !== null && $this->scopes->read($ref) !== null;
        }

        return $this->boundaries[$recordId];
    }
}
