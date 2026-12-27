<?php

declare(strict_types=1);

namespace Larena\Storage\SiteRedirect;

use Closure;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\Contracts\QueryScopeProvider;
use Larena\Access\ValueObjects\AccessDecision;
use Larena\Storage\Sites\WorkingSites;

/**
 * The rights of one person during one change of a site's redirects ({@see SiteRedirectPack}): Access is asked each
 * question once, and its answer is given again while the change lasts. The questions are the same and are put to the
 * same code. A right that is not held is asked again each time: assertAllowed(), explain() and worksIn() are kept only
 * when they allow. The scope of a query and whether the person works in every site are no refusals: they are kept as
 * they are. An exception is never kept. The object is made for the change and goes with it: nothing outlives a request,
 * a job or another person's turn.
 */
final class RightsAskedOnce
{
    /** @var array<string, mixed> */
    private array $answers = [];

    public function __construct(private readonly string $actor)
    {
    }

    /**
     * @template T
     * @param Closure(): T $ask
     * @param (Closure(T): bool)|null $keep whether the answer is given again; every one that is no exception by default
     * @return T
     */
    public function once(string $actor, string $question, Closure $ask, ?Closure $keep = null): mixed
    {
        if ($actor !== $this->actor) {
            return $ask();
        }
        if (array_key_exists($question, $this->answers)) {
            return $this->answers[$question];
        }
        $answer = $ask();
        if ($keep === null || $keep($answer)) {
            $this->answers[$question] = $answer;
        }

        return $answer;
    }

    /** $name tells one authorizer from another: each has its own answers. */
    public function authorizer(string $name, ActorOperationAuthorizer $asked): ActorOperationAuthorizer
    {
        return new class($this, $name, $asked) implements ActorOperationAuthorizer {
            public function __construct(private RightsAskedOnce $rights, private string $name, private ActorOperationAuthorizer $asked)
            {
            }

            public function assertAllowed(string $actor, string $operation): void
            {
                $this->rights->once($actor, 'allowed|' . $this->name . '|' . $operation, function () use ($actor, $operation): true {
                    $this->asked->assertAllowed($actor, $operation);

                    return true;
                });
            }
        };
    }

    public function scopes(QueryScopeProvider $asked): QueryScopeProvider
    {
        return new class($this, $asked) implements QueryScopeProvider {
            public function __construct(private RightsAskedOnce $rights, private QueryScopeProvider $asked)
            {
            }

            public function supports(string $resourceType, string $operation): bool
            {
                return $this->asked->supports($resourceType, $operation);
            }

            public function scope(array $query, string $actor, string $operation, array $context = []): array
            {
                return $this->rights->once($actor, 'scope|' . $operation . '|' . json_encode([$query, $context], JSON_THROW_ON_ERROR),
                    fn (): array => $this->asked->scope($query, $actor, $operation, $context));
            }

            public function explain(string $resourceType, string $actor, string $operation, array $context = []): AccessDecision
            {
                return $this->rights->once($actor, 'explain|' . $resourceType . '|' . $operation . '|' . json_encode($context, JSON_THROW_ON_ERROR),
                    fn (): AccessDecision => $this->asked->explain($resourceType, $actor, $operation, $context),
                    static fn (AccessDecision $decision): bool => $decision->isAllowed());
            }
        };
    }

    public function sites(WorkingSites $asked): WorkingSites
    {
        return new class($this, $asked) implements WorkingSites {
            public function __construct(private RightsAskedOnce $rights, private WorkingSites $asked)
            {
            }

            public function worksIn(string $subjectRef, string $siteRef): bool
            {
                return $this->rights->once($subjectRef, 'site|' . $siteRef, fn (): bool => $this->asked->worksIn($subjectRef, $siteRef),
                    static fn (bool $works): bool => $works);
            }

            public function worksInEverySite(string $subjectRef): bool
            {
                return $this->rights->once($subjectRef, 'every site', fn (): bool => $this->asked->worksInEverySite($subjectRef));
            }
        };
    }
}
