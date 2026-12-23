<?php

declare(strict_types=1);

namespace Larena\Storage\Sites;

use Closure;
use Larena\Storage\Exceptions\StorageRejected;

/**
 * Access's WorkingSite, taken from the container at each question (it is scoped to the request or the job). An Access
 * without that contract is older than this Storage: every question about a person is refused, under a code of its own,
 * rather than answered by a rule of Storage's.
 */
final readonly class AccessWorkingSites implements WorkingSites
{
    /** The name of the contract, read by name: larena/access provides it. */
    public const CONTRACT = 'Larena\Access\Contracts\WorkingSite';

    public const UNAVAILABLE = 'storage_working_site_unavailable';

    /** @param Closure(string): ?object $resolve the bound contract, or null */
    public function __construct(private Closure $resolve)
    {
    }

    public function worksIn(string $subjectRef, string $siteRef): bool
    {
        return $this->ask('worksIn', $subjectRef, $siteRef);
    }

    public function worksInEverySite(string $subjectRef): bool
    {
        return $this->ask('worksInEverySite', $subjectRef);
    }

    private function ask(string $question, string ...$about): bool
    {
        $access = ($this->resolve)(self::CONTRACT);
        if ($access === null || !method_exists($access, $question)) {
            throw new StorageRejected(self::UNAVAILABLE);
        }

        return $access->{$question}(...$about) === true;
    }
}
