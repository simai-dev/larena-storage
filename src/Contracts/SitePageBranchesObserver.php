<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

use Larena\Storage\Enums\SitePageFilesAccess;

/**
 * An observer that hears of a whole branch that stands in another place or changed who reads it: every page of it,
 * whatever its state, a draft and a page taken off the site too. placesChanged() names the pages that are out alone.
 */
interface SitePageBranchesObserver extends SitePagePlacesObserver
{
    /** @param list<string> $recordIds every page of the branch, once, however many */
    public function branchChanged(string $site, array $recordIds): SitePageFilesAccess;
}
