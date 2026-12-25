<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

use Larena\Storage\Enums\SitePageFilesAccess;

/**
 * An observer that takes one change of place as a whole: every page of the branch in every language it is out in, in one
 * call, and says what came of the access to the files of those pages.
 */
interface SitePagePlacesObserver extends SitePageAddressObserver
{
    /** @param array<string, list<string>> $pages the records by locale, all of them, however many */
    public function placesChanged(string $site, array $pages): SitePageFilesAccess;
}
