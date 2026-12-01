<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Closure;

/**
 * The parent a page is being made under. The check of its write is told where it is going: its siblings there, not at
 * the top level. A caller either places the page itself after the write (the tree's edge names its record), or asks
 * the write to place it (`$place`): then the page and its edge to the parent are written in one transaction
 * (SitePageRecordValidator::written()), so the page is never at the top of the site, not even for a moment, and the
 * check of a person limited to spaces (SpaceRecordArea) sees it in the parent's space (stage «Э1»).
 */
final class SitePagePlacement
{
    private ?string $parent = null;

    private bool $place = false;

    /**
     * @template T
     * @param Closure(): T $write
     * @param bool $place whether the write places the page under $parent itself, in its own transaction
     * @return T
     */
    public function within(?string $parent, Closure $write, bool $place = false): mixed
    {
        [$before, $placedBefore] = [$this->parent, $this->place];
        $this->parent = $parent;
        $this->place = $place && $parent !== null;
        try {
            return $write();
        } finally {
            [$this->parent, $this->place] = [$before, $placedBefore];
        }
    }

    /** Whether the page being made is placed under its parent by its own write. */
    public function places(): bool
    {
        return $this->place;
    }

    public function parent(): ?string
    {
        return $this->parent;
    }
}
