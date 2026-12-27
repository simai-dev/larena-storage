<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Larena\Storage\Contracts\PublicationGuard;
use Larena\Storage\Contracts\PublicationGuardTogether;

/** Every guard a revision must pass, in order: the first that refuses decides. */
final readonly class PublicationGuardChain implements PublicationGuardTogether
{
    /** @param list<PublicationGuard> $guards */
    public function __construct(private array $guards)
    {
    }

    public function guards(string $schemaId, string $scopeRef): bool
    {
        foreach ($this->guards as $guard) {
            if (!$guard instanceof PublicationGuardTogether || $guard->guards($schemaId, $scopeRef)) {
                return true;
            }
        }

        return false;
    }

    public function assertMayPublish(string $schemaId, string $recordId, string $scopeRef, string $locale, int $revision): void
    {
        foreach ($this->guards as $guard) {
            $guard->assertMayPublish($schemaId, $recordId, $scopeRef, $locale, $revision);
        }
    }
}
