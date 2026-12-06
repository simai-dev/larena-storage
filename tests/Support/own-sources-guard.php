<?php

declare(strict_types=1);

/*
 * The first step of the package's tests: the tests load `vendor/autoload.php`, so that tree must give this checkout's
 * `Larena\Storage`. When it gives another copy (a vendor link to a workspace or an application whose larena/storage is
 * elsewhere), every test would pass on that copy — the run stops here with the reason instead.
 */

require_once __DIR__.'/own-sources.php';

$autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "The storage tests load vendor/autoload.php, and this package has none: run composer install or link vendor to an application whose larena/storage is this checkout.\n");
    exit(1);
}
require_once $autoload;
larena_storage_assert_own_sources(\Larena\Storage\Runtime\VersionedStorage::class);

echo "Storage tests use this checkout: ok\n";
