<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Closure;

/**
 * Where a page stands among the others by address: at the site's top level, beside Home's own pages (`under` is Home,
 * null while there is none), or right under a page. Made for one question about one page (SitePageTree::standing()):
 * the pages that may stand at a slug are read once for it.
 */
final class SitePageSection
{
    /** @var array<string, list<string>> by slug */
    private array $known = [];

    /** @param Closure(string): list<string> $withSlug */
    public function __construct(public readonly bool $top, public readonly ?string $under, private readonly Closure $withSlug)
    {
    }

    /** @return list<string> the section's pages that may stand at the slug, in any language */
    public function withSlug(string $slug): array
    {
        return $this->known[$slug] ??= ($this->withSlug)($slug);
    }
}
