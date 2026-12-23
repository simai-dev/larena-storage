<?php

declare(strict_types=1);

namespace Larena\Storage\PackageSchemas;

use InvalidArgumentException;
use Larena\Storage\Contracts\StoragePackageSchemas;

/**
 * Who works with the records of a package's own schema. Storage's rights (`storage.record.*`) are asked of every schema
 * alike, and a package's schema belongs to no site, so the package that owns the data says which of its own rights its
 * records take, from its service provider:
 *
 *     $this->app->make(PackageSchemaRights::class)->declare(
 *         'larena/server-registration',
 *         'server_registration.client',
 *         read: 'server_registration.clients.read',
 *         create: 'server_registration.client.create',
 *         change: 'server_registration.client.update',
 *         archive: null, // not named: nobody but one who works in every site
 *     );
 *
 * Both are asked: Storage's right of the operation and the package's. An action whose right is not named is left to one
 * who works in every site; anybody else is refused under UNDECLARED, which says what is missing.
 *
 * - `read`: a record, the list and its search, the history, and a reference to the record from another one;
 * - `create`: a new record;
 * - `change`: an update, «Сделать основным», the translations, the tree and the publication;
 * - `archive`: the archive and the restore, and the removal for good.
 *
 * The declaration holds only for a schema the same package registered itself ({@see StoragePackageSchemas}).
 */
final class PackageSchemaRights
{
    public const READ = 'read';

    public const CREATE = 'create';

    public const CHANGE = 'change';

    public const ARCHIVE = 'archive';

    /** The refusal: the package that owns the schema has not said which right this action takes. */
    public const UNDECLARED = 'storage_package_schema_rights_undeclared';

    private const PACKAGE = '/^[a-z0-9][a-z0-9_.-]*\/[a-z0-9][a-z0-9_.-]*$/';

    private const SCHEMA_ID = '/^[a-z][a-z0-9_.:-]{1,119}$/';

    private const RIGHT = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/';

    /** @var array<string, array{package: string, read: ?string, create: ?string, change: ?string, archive: ?string}> */
    private array $declared = [];

    /** Declaring the same again changes nothing; another package's schema or other rights for it are refused. */
    public function declare(string $package, string $schemaId, ?string $read = null, ?string $create = null, ?string $change = null, ?string $archive = null): void
    {
        if (preg_match(self::PACKAGE, $package) !== 1 || preg_match(self::SCHEMA_ID, $schemaId) !== 1) {
            throw new InvalidArgumentException('storage_package_schema_rights_invalid');
        }
        foreach ([$read, $create, $change, $archive] as $right) {
            // Storage's own rights are asked already: naming one here would open the schema to whoever holds it everywhere.
            if ($right !== null && (preg_match(self::RIGHT, $right) !== 1 || str_starts_with($right, 'storage.'))) {
                throw new InvalidArgumentException('storage_package_schema_rights_invalid');
            }
        }
        if ($package === StoragePackageSchemas::PEOPLE_STORAGES_OWNER || str_starts_with($schemaId, 'workbench.')) {
            throw new InvalidArgumentException('storage_package_schema_rights_reserved');
        }
        $declaration = ['package' => $package, self::READ => $read, self::CREATE => $create, self::CHANGE => $change, self::ARCHIVE => $archive];
        if (($this->declared[$schemaId] ?? $declaration) !== $declaration) {
            throw new InvalidArgumentException('storage_package_schema_rights_mismatch');
        }
        $this->declared[$schemaId] = $declaration;
    }

    /** The right the package named for the action on its schema, or null. @param self::READ|self::CREATE|self::CHANGE|self::ARCHIVE $action */
    public function right(string $package, string $schemaId, string $action): ?string
    {
        $declaration = $this->declared[$schemaId] ?? null;

        return $declaration !== null && $declaration['package'] === $package ? $declaration[$action] : null;
    }
}
