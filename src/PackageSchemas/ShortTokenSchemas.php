<?php

declare(strict_types=1);

namespace Larena\Storage\PackageSchemas;

use Closure;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Access\Integration\Auth\MachineIssuedTokenCeiling;
use Larena\Storage\Contracts\StoragePackageSchemas;
use Larena\Storage\Sites\SchemaSites;
use Throwable;

/**
 * Which schemas a person reaches through a short token another server's machine was issued (T-039, the condition of the
 * short tokens' door). Storage asks its record rights (`storage.record.*`) by the name of the operation alone, so a
 * person who holds them holds them on every schema; «Сотрудник кабинета» (larena/access EXTERNAL_STAFF) holds read,
 * list, history, create and update, and a server that may issue short tokens could write through such a person into
 * any storage — the site's pages, its «Переадресации». Through such a token a person now reaches only the records of
 * the schemas their packages opened; in a session, or through a token of their own, everything as before.
 *
 * Which schemas are open is the data of the package that owns them, not of Storage: the package declares it from its
 * service provider, for its own schemas only:
 *
 *     $app->make(ShortTokenSchemas::class)->open('larena/server-registration', 'server_registration.client');
 *
 * The declaration holds only while every stored version of the schema names that package as its `owner_package`: a
 * package cannot open another package's schema, and a storage people make in the admin (`larena/storage`, `workbench.*`)
 * is never opened — the site's pages and «Переадресации» stay closed to such tokens whatever is declared.
 *
 * Who acts through such a token is Access's mark (MachineIssuedTokenCeiling::issuerFor(): the entry object Auth puts on
 * the request, carried into the jobs queued under it), the same the machine subjects' ceiling is asked by. Only a person
 * without a password is ever issued such a token (Auth's issueShort), so an administrator, who signs in with one, is
 * never limited here. The person's rights are asked as before; this only adds «and the schema is open».
 *
 * The same question carries the schema's site ({@see SchemaSites}): a person who works in one site reaches the storages
 * of that site. The token's answer comes first.
 */
final class ShortTokenSchemas
{
    /** The refusal (an access refusal: 403 on the API) of a closed schema to such a token. */
    public const REFUSAL = 'storage_schema_closed_to_short_token';

    private const PACKAGE = '/^[a-z0-9][a-z0-9_.-]*\/[a-z0-9][a-z0-9_.-]*$/';

    private const SCHEMA_ID = '/^[a-z][a-z0-9_.:-]{1,119}$/';

    /** @var array<string, string> schema id → the package that opened it */
    private array $opened = [];

    /** @var array<string, true> schema ids whose stored owner was found to be the opening package */
    private array $confirmed = [];

    /** @var Closure(string): ?string */
    private readonly Closure $issuerOf;

    /** @var Closure(): bool */
    private readonly Closure $anyInForce;

    /**
     * @param ConnectionInterface|null $database where the schemas' owners are read; without it no schema is open
     * @param (Closure(string): ?string)|null $issuerOf the machine a person's short token was issued to, or null; Access's
     *        mark (MachineIssuedTokenCeiling::issuerFor()) by default
     * @param (Closure(): bool)|null $anyInForce whether any such mark is in force in the request or the job, whoever's;
     *        Access's (MachineIssuedTokenCeiling::capture()) by default
     * @param SchemaSites $sites whose storage a schema is; without it nobody is asked about sites
     */
    public function __construct(private readonly ?ConnectionInterface $database = null, ?Closure $issuerOf = null, ?Closure $anyInForce = null, private readonly SchemaSites $sites = new SchemaSites())
    {
        $this->issuerOf = $issuerOf ?? static fn (string $actor): ?string => class_exists(MachineIssuedTokenCeiling::class)
            ? MachineIssuedTokenCeiling::issuerFor($actor)
            : null;
        $this->anyInForce = $anyInForce ?? static fn (): bool => class_exists(MachineIssuedTokenCeiling::class)
            && MachineIssuedTokenCeiling::capture() !== null;
    }

    /**
     * Opens the package's own schema to people acting through another server's short token. Declaring it again
     * changes nothing; another package opening the same schema, a workbench storage or a schema of larena/storage is
     * refused.
     */
    public function open(string $package, string $schemaId): void
    {
        if (preg_match(self::PACKAGE, $package) !== 1 || preg_match(self::SCHEMA_ID, $schemaId) !== 1) {
            throw new InvalidArgumentException('storage_short_token_schema_invalid');
        }
        if ($package === StoragePackageSchemas::PEOPLE_STORAGES_OWNER || str_starts_with($schemaId, PackageSchemaOwnership::PEOPLE_SCHEMA_PREFIX)) {
            throw new InvalidArgumentException('storage_short_token_schema_reserved');
        }
        if (($this->opened[$schemaId] ?? $package) !== $package) {
            throw new InvalidArgumentException('storage_short_token_schema_owner_mismatch');
        }
        $this->opened[$schemaId] = $package;
    }

    /** The same schemas opened, with the sites asked by $sites. */
    public function withSites(SchemaSites $sites): self
    {
        $same = new self($this->database, $this->issuerOf, $this->anyInForce, $sites);
        $same->opened = $this->opened;
        $same->confirmed = $this->confirmed;

        return $same;
    }

    /** Whether the schema is opened by the package that owns it (read from the schema's stored versions). */
    public function isOpen(string $schemaId): bool
    {
        $package = $this->opened[$schemaId] ?? null;
        if ($package === null || $this->database === null) {
            return false;
        }
        if (isset($this->confirmed[$schemaId])) {
            return true;
        }
        try {
            $owners = $this->database->table('larena_storage_schema_versions')
                ->where('schema_id', $schemaId)->distinct()->pluck('owner_package')->all();
        } catch (Throwable) {
            return false;
        }
        if ($owners !== [$package]) {
            // Not registered yet (asked again later), or not the package's: closed.
            return false;
        }
        // A schema's owner never changes: its id and its versions are the package's for good.
        $this->confirmed[$schemaId] = true;

        return true;
    }

    /** Whether the person acts through a short token another server's machine was issued. */
    public function limited(string $actor): bool
    {
        try {
            return ($this->issuerOf)($actor) !== null;
        } catch (Throwable) {
            // The mark cannot be read: taken as present, so nothing closed is reached by it.
            return true;
        }
    }

    /**
     * Whether the person reaches the schema's records: the schema is open to them, and is of a site they work in or takes a right they hold.
     *
     * @param PackageSchemaRights::READ|PackageSchemaRights::CREATE|PackageSchemaRights::CHANGE|PackageSchemaRights::ARCHIVE $action what is done with the records
     */
    public function reaches(string $actor, string $schemaId, string $action = PackageSchemaRights::READ): bool
    {
        return $this->openTo($actor, $schemaId) && $this->sites->reaches($actor, $schemaId, $action);
    }

    /**
     * reaches() of a list, with the person asked about once.
     *
     * @param list<string> $schemaIds
     * @param PackageSchemaRights::READ|PackageSchemaRights::CREATE|PackageSchemaRights::CHANGE|PackageSchemaRights::ARCHIVE $action
     * @return list<string>
     */
    public function reached(string $actor, array $schemaIds, string $action = PackageSchemaRights::READ): array
    {
        return $this->sites->reached($actor, $this->limited($actor) ? array_values(array_filter($schemaIds, $this->isOpen(...))) : $schemaIds, $action);
    }

    /** The same question asked of other sites ({@see SchemaSites::except()}); what is open stays this registry's. */
    public function askingSites(SchemaSites $sites): self
    {
        $asking = new self($this->database, $this->issuerOf, $this->anyInForce, $sites);
        $asking->opened = &$this->opened;

        return $asking;
    }

    /** Always, unless the person is limited and the schema is not open. */
    private function openTo(string $actor, string $schemaId): bool
    {
        return !$this->limited($actor) || $this->isOpen($schemaId);
    }

    /**
     * assertReachable() for the person named; with nobody named (a read made for a person but not in their name, the
     * ids of a page's ancestors for a setting, say), the schema is refused while any short token's mark is in force.
     *
     * @throws AccessMutationRejected storage_schema_closed_to_short_token
     */
    public function assertReachableBy(?string $actor, string $schemaId): void
    {
        if ($actor !== null) {
            $this->assertReachable($actor, $schemaId);

            return;
        }
        try {
            $marked = ($this->anyInForce)();
        } catch (Throwable) {
            $marked = true;
        }
        if ($marked && !$this->isOpen($schemaId)) {
            throw new AccessMutationRejected(self::REFUSAL);
        }
    }

    /**
     * @param PackageSchemaRights::READ|PackageSchemaRights::CREATE|PackageSchemaRights::CHANGE|PackageSchemaRights::ARCHIVE $action what is done with the records
     * @throws AccessMutationRejected storage_schema_closed_to_short_token; access_denied without the right its package named
     * @throws \Larena\Storage\Exceptions\StorageRejected storage_schema_unknown: the schema is not there, or is another
     *         site's; storage_package_schema_rights_undeclared
     */
    public function assertReachable(string $actor, string $schemaId, string $action = PackageSchemaRights::READ): void
    {
        if (!$this->openTo($actor, $schemaId)) {
            throw new AccessMutationRejected(self::REFUSAL);
        }
        $this->sites->assertSchema($actor, $schemaId, $action);
    }
}
