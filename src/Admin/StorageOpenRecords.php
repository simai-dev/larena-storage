<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Closure;
use Larena\Access\ValueObjects\AdminArea;
use Larena\Storage\SitePage\SitePageSpaces;
use Larena\Storage\Sites\SchemaSites;

/**
 * The records open to a person: those they may read or put out. A right held on the whole site opens all of them, one
 * held in a space the pages of that space, and without either right there are none. One for a request: the person's
 * place is read once however many times it is asked.
 *
 * What could not be read is no answer: the failure goes up.
 */
final class StorageOpenRecords
{
    /** One of them is enough. */
    public const RIGHTS = ['storage.workbench.record.read', self::PUBLISH];

    /** The right to put a record out. */
    public const PUBLISH = 'storage.publication.publish';

    /** @var array<string, array{schemas: list<string>, roots: list<string>}|null> by the rights asked and the actor */
    private array $open = [];

    /**
     * @param Closure(string, string): AdminArea $areaOf where the actor holds an operation (access's
     *        EffectiveAccessReader::adminArea()): it is asked here, not the authorizer, which writes each refusal to the journal
     * @param Closure(): list<string> $spaces the live spaces, by scope: an archived one opens nothing by itself
     * @param Closure(): list<string> $schemas the storages that hold site pages: a space opens nothing of any other
     */
    public function __construct(private readonly Closure $areaOf, private readonly Closure $spaces, private readonly Closure $schemas)
    {
    }

    /**
     * Null: every record. Else the pages of `roots` and everything under them, in the storages of `schemas`.
     *
     * @return array{schemas: list<string>, roots: list<string>}|null
     */
    public function of(string $actor): ?array
    {
        return $this->byAnyOf(self::RIGHTS, $actor);
    }

    /**
     * Those of them the person may put out, named as of() names them.
     *
     * @return array{schemas: list<string>, roots: list<string>}|null
     */
    public function publishable(string $actor): ?array
    {
        return $this->byAnyOf([self::PUBLISH], $actor);
    }

    /**
     * @param non-empty-list<string> $rights
     * @return array{schemas: list<string>, roots: list<string>}|null
     */
    private function byAnyOf(array $rights, string $actor): ?array
    {
        if (in_array($actor, SchemaSites::INTERNAL, true)) {
            return null;
        }
        $key = implode(',', $rights) . '|' . $actor;
        if (!array_key_exists($key, $this->open)) {
            $this->open[$key] = $this->read($rights, $actor);
        }

        return $this->open[$key];
    }

    /**
     * @param non-empty-list<string> $rights
     * @return array{schemas: list<string>, roots: list<string>}|null
     */
    private function read(array $rights, string $actor): ?array
    {
        $scopes = [];
        foreach ($rights as $right) {
            $area = ($this->areaOf)($actor, $right);
            if ($area->whole) {
                return null;
            }
            $scopes = [...$scopes, ...$area->scopes()];
        }
        $prefix = SitePageSpaces::KIND.':';
        $scopes = array_filter(array_unique($scopes), static fn (string $scope): bool => str_starts_with($scope, $prefix));
        $roots = $scopes === [] ? [] : array_map(static fn (string $scope): string => substr($scope, strlen($prefix)),
            array_values(array_intersect($scopes, ($this->spaces)())));

        return ['schemas' => $roots === [] ? [] : ($this->schemas)(), 'roots' => $roots];
    }
}
