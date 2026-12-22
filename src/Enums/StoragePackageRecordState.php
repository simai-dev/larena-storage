<?php

declare(strict_types=1);

namespace Larena\Storage\Enums;

/** What StoragePackageRecordStates tells a package of a record of its own schema, and nothing else of it. */
enum StoragePackageRecordState: string
{
    case Active = 'active';
    case Archived = 'archived';
    /** The schema holds no record under this owner ref (never written, or purged). */
    case Missing = 'missing';
}
