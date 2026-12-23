<?php

declare(strict_types=1);

namespace Larena\Storage\Exceptions;

use RuntimeException;
use Throwable;

/** A refusal of Storage by its reason code. A failure of the database behind it is kept without the query and its values. */
class StorageRejected extends RuntimeException
{
    public function __construct(public readonly string $reasonCode, ?Throwable $previous = null)
    {
        parent::__construct($reasonCode, 0, $previous === null ? null : DatabaseFailure::withoutQuery($previous));
    }
}
