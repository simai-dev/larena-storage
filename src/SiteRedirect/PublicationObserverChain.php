<?php

declare(strict_types=1);

namespace Larena\Storage\SiteRedirect;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Larena\Storage\Contracts\PublicationObserver;
use Larena\Storage\Contracts\PublicationObserverTogether;
use Larena\Storage\Contracts\PublicationState;
use Larena\Storage\Runtime\StorageTransaction;
use Throwable;

/**
 * The publication lifecycle tells one observer; Storage hears the changes itself (the site redirect maps) next to the
 * application's (Search, the sitemap). Each hears every change, and one that fails does not silence the next.
 */
final readonly class PublicationObserverChain implements PublicationObserverTogether
{
    /**
     * @param list<PublicationObserver> $observers
     * @param ConnectionInterface|null $connection the publication's: within a larger transaction a failure that ended it is thrown on
     */
    public function __construct(private array $observers, private ?ConnectionInterface $connection = null)
    {
    }

    public function publicationChanged(PublicationState $state, int $projectionVersion): void
    {
        foreach ($this->observers as $observer) {
            $this->tell(static fn () => $observer->publicationChanged($state, $projectionVersion));
        }
    }

    /** Each observer hears the changes in their order; the observers, in theirs. */
    public function publicationsChanged(array $changes): void
    {
        foreach ($this->observers as $observer) {
            if ($observer instanceof PublicationObserverTogether) {
                $this->tell(static fn () => $observer->publicationsChanged($changes));
                continue;
            }
            foreach ($changes as [$state, $projectionVersion]) {
                $this->tell(static fn () => $observer->publicationChanged($state, $projectionVersion));
            }
        }
    }

    /** @param Closure(): void $told */
    private function tell(Closure $told): void
    {
        try {
            $told();
        } catch (Throwable $failure) {
            if ($this->connection !== null) {
                StorageTransaction::assertStands($this->connection, $failure);
            }
            // An observer decides nothing; what it keeps heals on its own rebuild.
        }
    }
}
