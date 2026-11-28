<?php

declare(strict_types=1);

namespace Larena\Storage\Licensing;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Larena\Storage\Contracts\StructureRoleRegistry;
use Throwable;

/**
 * Storage's side of the data rules of larena/licensing (matrices 20 and 26, larena-specs
 * docs/architecture/larena-licensing-updates-purchase.md §16): before a record is written, the site's licence is
 * asked whether that storage's data may be written now — a removed addon's storages are read-only, a function the
 * licence does not hold is read-only, and above the plan's `storage.records` limit creation is refused (and, after
 * the grace period, editing too). Reading and export are never asked: they stay available.
 *
 * Storage does not depend on larena/licensing: SiteDataAccess is resolved by name from the container, and without
 * it every write goes as before. A structure belongs to the package that owns the role it is bound to; a storage
 * bound to no role, or to a role of Storage itself, is Storage's (`larena.capability.storage.base`).
 */
final class StorageDataWrites
{
    /** The plan limit Storage counts (the snapshot's `limits`): every record Storage keeps, archived ones too. */
    public const string LIMIT = 'storage.records';

    public const string CAPABILITY = 'larena.capability.storage.base';

    public const string PACKAGE = 'larena/storage';

    public const string ACCESS_CLASS = 'Larena\\Licensing\\Site\\SiteDataAccess';

    public const string USAGE_CLASS = 'Larena\\Licensing\\Site\\SiteUsage';

    public const string REFUSAL_CLASS = 'Larena\\Licensing\\Site\\SiteDataReadOnly';

    public const string CATALOG_CLASS = 'Larena\\Licensing\\Catalog\\CapabilityCatalog';

    public const string GUARD_CLASS = 'Larena\\Licensing\\Laravel\\LicensingWriteGuard';

    /** The route middleware of a write route of Storage's section (export routes never take it). */
    public const string MIDDLEWARE = 'larena.licensing.write:' . self::CAPABILITY . ',' . self::LIMIT;

    public const string CREATE = 'create';

    public const string EDIT = 'edit';

    public const string DELETE = 'delete';

    public const string WRITE = 'write';

    /** @var array<string, string> the capability of each owner package already looked up */
    private array $capabilities = [];

    /**
     * @param (Closure(): ?\Larena\Licensing\Site\SiteDataAccess)|null $access the site's data rules, null without licensing
     * @param (Closure(): int)|null $count how many records Storage keeps now
     * @param (Closure(string, string): ?string)|null $ownerPackage the package owning a structure's role (scope, schema id)
     * @param (Closure(string): ?string)|null $capabilityOf the licensing capability of a package
     */
    public function __construct(
        private readonly ?Closure $access = null,
        private readonly ?Closure $count = null,
        private readonly ?Closure $ownerPackage = null,
        private readonly ?Closure $capabilityOf = null,
    ) {
    }

    /** Over the container: nothing is resolved until a write asks. */
    public static function fromContainer(Container $app): self
    {
        return new self(
            static fn (): ?object => class_exists(self::ACCESS_CLASS) && $app->bound(self::ACCESS_CLASS) ? $app->make(self::ACCESS_CLASS) : null,
            static fn (): int => self::countRecords($app->make(DatabaseManager::class)->connection()),
            static function (string $scopeRef, string $schemaId) use ($app): ?string {
                if (!$app->bound(StructureRoleRegistry::class)) {
                    return null;
                }

                return self::roleOwner($app->make(StructureRoleRegistry::class), $scopeRef, $schemaId);
            },
            static function (string $package) use ($app): ?string {
                if (!class_exists(self::CATALOG_CLASS) || !$app->bound(self::CATALOG_CLASS)) {
                    return null;
                }

                return self::capabilityIn($app->make(self::CATALOG_CLASS), $package);
            },
        );
    }

    /** The counter registered under {@see LIMIT}: one indexed count of the record heads. */
    public static function countRecords(ConnectionInterface $database): int
    {
        return (int) $database->table('larena_storage_records')->count();
    }

    /** The package owning the role a structure is bound to in its scope, or null when it plays none. */
    public static function roleOwner(StructureRoleRegistry $roles, string $scopeRef, string $schemaId): ?string
    {
        foreach ($roles->listStructures($scopeRef) as $binding) {
            if ($binding->schemaId === $schemaId) {
                $owner = $roles->read($binding->roleRef)?->ownerPackage;
                if (is_string($owner) && $owner !== self::PACKAGE) {
                    return $owner;
                }
            }
        }

        return null;
    }

    /** A package's capability in the catalog: its `….base` when it has one, else its first; null when it has none. */
    public static function capabilityIn(\Larena\Licensing\Catalog\CapabilityCatalog $catalog, string $package): ?string
    {
        $first = null;
        foreach ($catalog->all() as $capability) {
            if ($capability->package !== $package) {
                continue;
            }
            if (str_ends_with($capability->id, '.base')) {
                return $capability->id;
            }
            $first ??= $capability->id;
        }

        return $first;
    }

    /** Whether the site's data rules are composed (larena/licensing installed and bound). */
    public function active(): bool
    {
        return $this->dataAccess() !== null;
    }

    /** The capability a structure's data is written under: its addon's, or Storage's own. */
    public function capability(string $scopeRef, string $schemaId): string
    {
        if ($this->ownerPackage === null) {
            return self::CAPABILITY;
        }
        $key = $scopeRef . '|' . $schemaId;
        if (!isset($this->capabilities[$key])) {
            $owner = null;
            try {
                $owner = ($this->ownerPackage)($scopeRef, $schemaId);
            } catch (Throwable) {
            }
            $capability = null;
            if (is_string($owner) && $owner !== self::PACKAGE && $this->capabilityOf !== null) {
                try {
                    $capability = ($this->capabilityOf)($owner);
                } catch (Throwable) {
                }
            }
            $this->capabilities[$key] = is_string($capability) ? $capability : self::CAPABILITY;
        }

        return $this->capabilities[$key];
    }

    /**
     * Refuses a write to a structure's data before it starts (SiteDataReadOnly, its message the reason code).
     * Creation and editing are counted against {@see LIMIT}; a change of the structure itself is not.
     */
    public function assert(string $scopeRef, string $schemaId, string $operation, bool $counted = true): void
    {
        $access = $this->dataAccess();
        if ($access === null) {
            return;
        }
        $access->assertWrite($this->capability($scopeRef, $schemaId), $operation, $counted ? self::LIMIT : null, $counted ? $this->used() : null);
    }

    /**
     * The check of records created one after another in one write (an import): Storage is counted once, and each
     * call refuses the next record when it would go above the limit.
     *
     * @return Closure(): void
     */
    public function creations(string $scopeRef, string $schemaId): Closure
    {
        $access = $this->dataAccess();
        if ($access === null) {
            return static function (): void {
            };
        }
        $capability = $this->capability($scopeRef, $schemaId);
        $base = $this->used();
        $created = 0;

        return static function () use ($access, $capability, $base, &$created): void {
            $access->assertWrite($capability, self::CREATE, self::LIMIT, $base === null ? null : $base + $created);
            $created++;
        };
    }

    /** The reason code of a refusal by the data rules, null for any other failure. */
    public static function refusal(Throwable $exception): ?string
    {
        return is_a($exception, self::REFUSAL_CLASS) ? $exception->getMessage() : null;
    }

    /**
     * A refusal as the section's receipt carries it: the reason and the plan's numbers, never the licence itself.
     *
     * @return array{reason_code: string, used: ?int, allowed: ?int, grace_until: ?string}|null
     */
    public static function refusalOf(Throwable $exception): ?array
    {
        if (!$exception instanceof \Larena\Licensing\Site\SiteDataReadOnly) {
            return null;
        }
        $decision = $exception->decision->toArray();

        return ['reason_code' => $decision['reason_code'], 'used' => $decision['used'], 'allowed' => $decision['allowed'],
            'grace_until' => $decision['grace_until']];
    }

    /**
     * What the page says for a refusal: licensing's words for its reason (larena-licensing::licensing.data.*, with
     * the plan's numbers), its general «read-only» when it has none, else Storage's own.
     *
     * @param array{reason_code?: mixed, used?: mixed, allowed?: mixed, grace_until?: mixed} $refusal
     */
    public static function words(Translator $translator, array $refusal): string
    {
        $reason = is_string($refusal['reason_code'] ?? null) ? $refusal['reason_code'] : '';
        $until = is_string($refusal['grace_until'] ?? null) ? strtotime($refusal['grace_until']) : false;
        $replace = [
            'used' => is_int($refusal['used'] ?? null) ? (string) $refusal['used'] : '',
            'allowed' => is_int($refusal['allowed'] ?? null) ? (string) $refusal['allowed'] : '',
            'date' => $until === false ? '' : gmdate('d.m.Y', $until),
        ];
        foreach (['larena-licensing::licensing.data.' . $reason, 'larena-licensing::licensing.data.read_only'] as $key) {
            if ($reason === '' && str_ends_with($key, '.')) {
                continue;
            }
            $text = (string) $translator->get($key, $replace);
            if ($text !== $key) {
                return $text;
            }
        }

        return (string) $translator->get('larena-storage::admin.section.notice_data_read_only');
    }

    private function used(): ?int
    {
        if ($this->count === null) {
            return null;
        }
        try {
            return ($this->count)();
        } catch (Throwable) {
            // Nothing is refused on a count that could not be made.
            return null;
        }
    }

    private function dataAccess(): ?\Larena\Licensing\Site\SiteDataAccess
    {
        if ($this->access === null || !class_exists(self::ACCESS_CLASS)) {
            return null;
        }
        $access = ($this->access)();

        return $access instanceof \Larena\Licensing\Site\SiteDataAccess ? $access : null;
    }
}
