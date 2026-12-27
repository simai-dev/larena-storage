<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/** An observer that hears several publications of one storage and scope together, each as publicationChanged() tells it. */
interface PublicationObserverTogether extends PublicationObserver
{
    /** @param list<array{0: PublicationState, 1: int}> $changes of one storage and scope: the state and its projection version */
    public function publicationsChanged(array $changes): void;
}
