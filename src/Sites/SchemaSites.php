<?php

declare(strict_types=1);

namespace Larena\Storage\Sites;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Storage\Contracts\StoragePackageSchemas;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\PackageSchemaRights;
use Larena\Storage\SiteRedirect\RightsAskedOnce;

/**
 * A person who works in one site works with the records of that site: whose storage a schema is, and whether the actor
 * reaches it. Asked by the versioned storage, the record search, the schemas' screens and the operations.
 *
 * Whose a schema is, the first answer counts:
 *
 * 1. registered by a package itself, with no person: the package's, of no site. Its records take the rights the package
 *    names ({@see PackageSchemaRights}), however many sites there are;
 * 2. the site of the storage made over it (its own or an adopted one);
 * 3. the one site its roles are bound in;
 * 4. in an installation of one site (archived ones count), that site;
 * 5. else none: for one who works in every site.
 *
 * Where a person works is Access's answer ({@see WorkingSites}), the one-site installation included.
 *
 * To a person who does not work in every site a schema or a record that is not there is refused exactly as another
 * site's. Nothing is kept between two questions: a storage may be adopted and a role bound at any time.
 */
final readonly class SchemaSites
{
    public const SCHEMA_REFUSAL = 'storage_schema_unknown';

    public const RECORD_REFUSAL = 'storage_record_unknown';

    /**
     * Larena's own actors that work with every site's records: the scheduled publication (`storage:publication:sweep`),
     * which publishes what is due on any site with no person behind it. No token is ever issued to a `system:` subject,
     * and Access gives none a right.
     *
     * Any other `system:` actor is refused, but a package's own on that package's schemas. The rest of Larena's never
     * ask: the console (`system:console`) has no right to a record in Access and names a person (`--actor`), the schema
     * analysis and the admin's look at the pages' storages read structures alone, the benchmark has a storage of its
     * own. A new writer of records joins the list in a reviewed change, with its reason.
     *
     * @var list<string>
     */
    public const INTERNAL = ['system:scheduler'];

    /** How many schemas or records one query names. */
    private const TOGETHER = 500;

    /**
     * @param WorkingSites|null $works where a person works; without it nobody is asked about sites or a package's rights
     * @param (Closure(string): ?string)|null $siteOf the data reference of the site a scope reference names, or null
     * @param (Closure(): list<string>)|null $sites the data references of the installation's sites, archived ones too
     * @param (Closure(string, string): bool)|null $holds whether the actor holds a right
     * @param list<string> $asked the schemas whose service asks the site itself, by the record (the page documents)
     */
    public function __construct(
        private ?ConnectionInterface $database = null,
        private ?WorkingSites $works = null,
        private ?Closure $siteOf = null,
        private ?Closure $sites = null,
        private PackageSchemaRights $rights = new PackageSchemaRights(),
        private ?Closure $holds = null,
        private array $asked = [],
    ) {
    }

    /** The same questions, each asked of Access once for the person of $rights. */
    public function askedOnce(RightsAskedOnce $rights): self
    {
        $holds = $this->holds;

        return new self($this->database, $this->works === null ? null : $rights->sites($this->works), $this->siteOf, $this->sites, $this->rights,
            $holds === null ? null : static fn (string $actor, string $right): bool => $rights->once($actor, 'holds|' . $right,
                static fn (): bool => $holds($actor, $right), static fn (bool $held): bool => $held), $this->asked);
    }

    /** The same question for the one service that asks these schemas' sites itself, by the record. */
    public function except(string ...$schemaIds): self
    {
        return new self($this->database, $this->works, $this->siteOf, $this->sites, $this->rights, $this->holds, array_values($schemaIds));
    }

    /** @param PackageSchemaRights::READ|PackageSchemaRights::CREATE|PackageSchemaRights::CHANGE|PackageSchemaRights::ARCHIVE $action */
    public function reaches(string $actor, string $schemaId, string $action = PackageSchemaRights::READ): bool
    {
        try {
            $this->assertSchema($actor, $schemaId, $action);
        } catch (StorageRejected|AccessMutationRejected) {
            return false;
        }

        return true;
    }

    /**
     * @param PackageSchemaRights::READ|PackageSchemaRights::CREATE|PackageSchemaRights::CHANGE|PackageSchemaRights::ARCHIVE $action
     * @throws StorageRejected storage_schema_unknown; storage_package_schema_rights_undeclared
     * @throws AccessMutationRejected access_denied: the right the package named is not held
     */
    public function assertSchema(string $actor, string $schemaId, string $action = PackageSchemaRights::READ): void
    {
        if ($this->everywhere($actor) || in_array($schemaId, $this->asked, true)) {
            return;
        }
        $package = $this->packagesOf([$schemaId])[$schemaId] ?? null;
        if ($package !== null) {
            $this->assertPackageRight($actor, $package, $schemaId, $action);

            return;
        }
        $site = $this->sitesOf([$schemaId])[$schemaId] ?? null;
        if ($site === null || !$this->worksIn($actor, $site)) {
            throw new StorageRejected(self::SCHEMA_REFUSAL);
        }
    }

    /**
     * reaches() of a list: the ones the actor reaches, in their order. The queries do not grow with the list.
     *
     * @param list<string> $schemaIds
     * @param PackageSchemaRights::READ|PackageSchemaRights::CREATE|PackageSchemaRights::CHANGE|PackageSchemaRights::ARCHIVE $action
     * @return list<string>
     */
    public function reached(string $actor, array $schemaIds, string $action = PackageSchemaRights::READ): array
    {
        try {
            if ($schemaIds === [] || $this->everywhere($actor)) {
                return $schemaIds;
            }
        } catch (StorageRejected) {
            // Access does not answer: nothing is reached, as in reaches().
            return [];
        }
        $asked = array_values(array_unique(array_diff($schemaIds, $this->asked)));
        $packages = $this->packagesOf($asked);
        $sites = $this->sitesOf(array_values(array_filter($asked, static fn (string $schemaId): bool => !isset($packages[$schemaId]))));
        $open = [];
        $works = [];

        return array_values(array_filter($schemaIds, function (string $schemaId) use ($actor, $action, $packages, $sites, &$open, &$works): bool {
            if (in_array($schemaId, $this->asked, true)) {
                return true;
            }
            $package = $packages[$schemaId] ?? null;
            if ($package !== null) {
                // The answer is the same for every schema of the package that takes the same right.
                return $open[$package . '|' . $this->rights->right($package, $schemaId, $action)] ??= $this->opens($actor, $package, $schemaId, $action);
            }
            $site = $sites[$schemaId] ?? null;

            return $site !== null && ($works[$site] ??= $this->worksIn($actor, $site));
        }));
    }

    /**
     * A record's number says nothing of the record but to whoever reaches it: every refusal is that there is none.
     *
     * @param PackageSchemaRights::READ|PackageSchemaRights::CREATE|PackageSchemaRights::CHANGE|PackageSchemaRights::ARCHIVE $action
     * @param string|null $schemaId the schema named beside the record, which the caller has asked assertSchema() about for
     *        the same action: the record is one of it, or there is none. Without it the record's own schema is asked about
     * @throws StorageRejected storage_record_unknown
     */
    public function assertRecord(string $actor, string $recordId, string $action = PackageSchemaRights::READ, ?string $schemaId = null): void
    {
        if ($this->everywhere($actor)) {
            return;
        }
        $of = $this->schemasOf([$recordId])[$recordId] ?? null;
        if ($of === null || ($schemaId === null ? !$this->reaches($actor, $of, $action) : $of !== $schemaId)) {
            throw new StorageRejected(self::RECORD_REFUSAL);
        }
    }

    /** @throws StorageRejected storage_schema_unknown the scope is not there, or is no site the actor works in */
    public function assertScope(string $actor, string $scopeRef): void
    {
        if ($this->everywhere($actor) || $this->worksInTheOnlySite($actor)) {
            return;
        }
        $site = $this->siteOf === null ? null : ($this->siteOf)($scopeRef);
        if ($site === null || !$this->worksIn($actor, $site)) {
            throw new StorageRejected(self::SCHEMA_REFUSAL);
        }
    }

    public function worksInScope(string $actor, string $scopeRef): bool
    {
        try {
            $this->assertScope($actor, $scopeRef);
        } catch (StorageRejected) {
            return false;
        }

        return true;
    }

    /** @throws StorageRejected storage_schema_unknown the call is of the whole installation, and the actor's sites are not all of it */
    public function assertEverywhere(string $actor): void
    {
        if (!$this->everywhere($actor) && !$this->worksInTheOnlySite($actor)) {
            throw new StorageRejected(self::SCHEMA_REFUSAL);
        }
    }

    /**
     * Whether a record is one of those the actor reads, by its id; null when every record is. Whoever knows the records
     * beforehand names them, and whoever knows a record's schema names it: neither is read one by one then.
     *
     * @param list<string> $recordIds
     * @return (Closure(string, ?string=): bool)|null
     */
    public function recordFilter(string $actor, array $recordIds = []): ?Closure
    {
        if ($this->everywhere($actor) || $this->worksInTheOnlySite($actor)) {
            return null;
        }
        // For this one answer: a page of records is of few schemas.
        $schemas = $this->schemasOf($recordIds) + array_fill_keys($recordIds, null);
        $theirs = array_fill_keys(array_values(array_unique(array_filter($schemas))), false);
        foreach ($this->reached($actor, array_keys($theirs)) as $schemaId) {
            $theirs[$schemaId] = true;
        }

        return function (string $recordId, ?string $schemaId = null) use ($actor, &$schemas, &$theirs): bool {
            if ($schemaId === null) {
                if (!array_key_exists($recordId, $schemas)) {
                    $schemas[$recordId] = $this->schemasOf([$recordId])[$recordId] ?? null;
                }
                $schemaId = $schemas[$recordId];
            }

            return $schemaId !== null && ($theirs[$schemaId] ??= $this->reaches($actor, $schemaId));
        };
    }

    private function everywhere(string $actor): bool
    {
        return $this->database === null || $this->works === null || in_array($actor, self::INTERNAL, true)
            || (!str_starts_with($actor, 'system:') && $this->works->worksInEverySite($actor));
    }

    private function worksIn(string $actor, string $site): bool
    {
        return !str_starts_with($actor, 'system:') && $this->works !== null && $this->works->worksIn($actor, $site);
    }

    private function worksInTheOnlySite(string $actor): bool
    {
        $site = $this->onlySite();

        return $site !== null && $this->worksIn($actor, $site);
    }

    private function onlySite(): ?string
    {
        $sites = $this->sites === null ? [] : ($this->sites)();

        return count($sites) === 1 ? $sites[0] : null;
    }

    private function opens(string $actor, string $package, string $schemaId, string $action): bool
    {
        try {
            $this->assertPackageRight($actor, $package, $schemaId, $action);
        } catch (StorageRejected|AccessMutationRejected) {
            return false;
        }

        return true;
    }

    private function assertPackageRight(string $actor, string $package, string $schemaId, string $action): void
    {
        if ($actor === StoragePackageSchemas::ACTOR_PREFIX . $package) {
            return;
        }
        if (str_starts_with($actor, 'system:')) {
            throw new StorageRejected(self::SCHEMA_REFUSAL);
        }
        $right = $this->rights->right($package, $schemaId, $action)
            ?? throw new StorageRejected(PackageSchemaRights::UNDECLARED);
        if ($this->holds === null || !($this->holds)($actor, $right)) {
            throw new AccessMutationRejected('access_denied');
        }
    }

    /**
     * The package that registered each schema itself; the owner a person wrote on a schema proves nothing.
     *
     * @param list<string> $schemaIds
     * @return array<string, string> by schema id; a schema of no package is left out
     */
    private function packagesOf(array $schemaIds): array
    {
        $packages = [];
        foreach ($this->database === null ? [] : array_chunk($schemaIds, self::TOGETHER) as $some) {
            $first = $this->database->table('larena_storage_schema_versions')->whereIn('schema_id', $some)
                ->groupBy('schema_id')->selectRaw('schema_id, min(version) as version');
            foreach ($this->database->table('larena_storage_schema_versions as versions')
                ->joinSub($first, 'first', static fn ($join) => $join->on('first.schema_id', '=', 'versions.schema_id')->on('first.version', '=', 'versions.version'))
                ->get(['versions.schema_id', 'versions.owner_package', 'versions.created_by']) as $row) {
                if ($row->owner_package !== StoragePackageSchemas::PEOPLE_STORAGES_OWNER
                    && $row->created_by === StoragePackageSchemas::ACTOR_PREFIX . $row->owner_package) {
                    $packages[(string) $row->schema_id] = (string) $row->owner_package;
                }
            }
        }

        return $packages;
    }

    /**
     * @param list<string> $recordIds
     * @return array<string, string> the schema of each record, by its id; a record that is not there is left out
     */
    private function schemasOf(array $recordIds): array
    {
        $schemas = [];
        foreach ($this->database === null ? [] : array_chunk(array_values(array_unique($recordIds)), self::TOGETHER) as $some) {
            foreach ($this->database->table('larena_storage_records')->whereIn('record_id', $some)->get(['record_id', 'schema_id']) as $row) {
                $schemas[(string) $row->record_id] = (string) $row->schema_id;
            }
        }

        return $schemas;
    }

    /**
     * The data reference of each schema's one site: in an installation of one site everything is of that site.
     *
     * @param list<string> $schemaIds
     * @return array<string, string> by schema id; a schema of no site, or of several, is left out
     */
    private function sitesOf(array $schemaIds): array
    {
        if ($schemaIds === [] || $this->database === null) {
            return [];
        }
        $only = $this->onlySite();
        if ($only !== null) {
            return array_fill_keys($schemaIds, $only);
        }
        $scopes = [];
        foreach (array_chunk($schemaIds, self::TOGETHER) as $some) {
            foreach ($this->database->table('larena_storage_workbench_structures')
                ->where(static fn ($query) => $query->whereIn('storage_schema_id', $some)->orWhereIn('adopted_schema_id', $some))
                ->distinct()->get(['storage_schema_id', 'adopted_schema_id', 'scope_ref']) as $row) {
                foreach ([$row->storage_schema_id, $row->adopted_schema_id] as $schemaId) {
                    if (is_string($schemaId)) {
                        $scopes[$schemaId][(string) $row->scope_ref] = true;
                    }
                }
            }
            $bound = array_values(array_filter($some, static fn (string $schemaId): bool => !isset($scopes[$schemaId])));
            foreach ($bound === [] ? [] : $this->database->table('larena_storage_structure_role_bindings')
                ->whereIn('schema_id', $bound)->where('status', 'active')->distinct()->get(['schema_id', 'scope_ref']) as $row) {
                $scopes[(string) $row->schema_id][(string) $row->scope_ref] = true;
            }
        }
        // A storage names its site by the data reference, a role's binding by the scope's own: one site, two names.
        $names = [];
        $sites = [];
        foreach ($schemaIds as $schemaId) {
            $theirs = [];
            foreach (array_keys($scopes[$schemaId] ?? []) as $scope) {
                $theirs[$names[$scope] ??= $this->siteOf === null ? '' : (string) ($this->siteOf)((string) $scope)] = true;
            }
            if (count($theirs) === 1 && !isset($theirs[''])) {
                $sites[$schemaId] = (string) array_key_first($theirs);
            }
        }

        return $sites;
    }
}
