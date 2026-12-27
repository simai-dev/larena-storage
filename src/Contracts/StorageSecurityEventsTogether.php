<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/** A sink that takes the events of one write of several records together: the same events, in the same order. */
interface StorageSecurityEventsTogether extends StorageSecurityEventSink
{
    /** @param list<StorageSecurityEvent> $events */
    public function emitAll(array $events): void;
}
