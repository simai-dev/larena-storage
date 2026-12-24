<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Closure;
use Illuminate\Contracts\Container\Container;
use Larena\Core\Contracts\ScopeRefResolver;
use Throwable;

/**
 * A scope reference as a person names it, turned into the one Storage's data carries (owner decision 2026-10-12):
 * `site:main` is the main reference and `scope:<id>` its alias, which records, structures and files still use. A
 * `scope:` reference stays as it is; any other one (`site:main`) is resolved by core's scope registry to its data
 * reference (ScopeRecord::dataRef()). A reference core does not know is left as it was, for the caller to refuse.
 */
final readonly class StorageScopeRefs
{
    /** @param (Closure(string): ?string)|null $dataRefOf the data reference of a scope reference, null when unknown */
    public function __construct(private ?Closure $dataRefOf = null)
    {
    }

    public static function fromContainer(Container $app): self
    {
        return new self(static function (string $reference) use ($app): ?string {
            if (!interface_exists(ScopeRefResolver::class) || !$app->bound(ScopeRefResolver::class)) {
                return null;
            }

            return $app->make(ScopeRefResolver::class)->resolve($reference)?->dataRef();
        });
    }

    public function dataRef(string $reference): string
    {
        $reference = trim($reference);
        if ($reference === '' || str_starts_with($reference, 'scope:') || $this->dataRefOf === null) {
            return $reference;
        }
        try {
            $data = ($this->dataRefOf)($reference);
        } catch (Throwable) {
            return $reference;
        }

        return is_string($data) && $data !== '' ? $data : $reference;
    }

    /**
     * Both names of a scope core knows, its own and the one its data carries; none for one it does not know.
     *
     * @return list<string>
     */
    public static function namesOf(Container $app, string $reference): array
    {
        if (!interface_exists(ScopeRefResolver::class) || !$app->bound(ScopeRefResolver::class)) {
            return [];
        }
        $scope = $app->make(ScopeRefResolver::class)->resolve($reference);

        return $scope === null ? [] : array_values(array_unique([$scope->dataRef(), $scope->ref->toString()]));
    }
}
