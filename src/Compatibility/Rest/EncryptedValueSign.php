<?php

declare(strict_types=1);

namespace Larena\Storage\Compatibility\Rest;

/**
 * The sign a record read answers in place of an encrypted value (`{"encrypted": true, "present": …}`), as a write got
 * it back: «do not change this field». It carries nothing — the stored value is kept by Storage, never by the caller.
 */
final readonly class EncryptedValueSign
{
}
