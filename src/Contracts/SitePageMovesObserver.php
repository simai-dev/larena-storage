<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

use Larena\Storage\Enums\SitePageFilesAccess;

/** An observer that is also asked before a branch leaves a space, or a page of a space becomes the root of its own. */
interface SitePageMovesObserver extends SitePagePlacesObserver
{
    /**
     * What the pages have in the space they are about to leave; null when nothing of it may follow them. Asked before
     * the new place is written, in the same transaction.
     *
     * @param array<string, list<string>> $pages the records by locale
     */
    public function pagesLeaving(string $site, array $pages, string $space): ?SitePagesMoved;

    /** placesChanged() of a branch that left the space $moved names. @param array<string, list<string>> $pages the records by locale */
    public function pagesMoved(string $site, array $pages, SitePagesMoved $moved): SitePageFilesAccess;
}
