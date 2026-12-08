<?php

declare(strict_types=1);

namespace Larena\Storage\SiteRedirect;

use Larena\Core\Contracts\SiteLanguages;
use Larena\Core\Site\SiteLanguageFolders;
use Larena\Storage\Contracts\PublishedReadVisibility;
use Larena\Storage\SitePage\SitePageAddressCache;
use Larena\Storage\SitePage\SitePagePath;

/**
 * Whether a redirect's target is shown to a reader (security remark 2026-12-08): a rule that leads to a page of the
 * site told everyone the page's new address, an automatic rule after a rename above all, though the page lies in a
 * closed or an archived space and answers them 404. A target that is a page of the site, a record a dynamic node gives
 * out, or a state of such a node is shown to whom Storage's PublishedReadVisibility shows it — the check the page
 * itself makes. Any other target (an address no page has, another site's) is shown to everyone, as before.
 *
 * The target is found in the site's address map (SitePageAddressCache, the cache a site page is found in), in the
 * language whose folder it stands in, and in the site's main language, whose text stands in for another's.
 */
final readonly class SiteRedirectTargets
{
    public function __construct(
        private SitePageAddressCache $addresses,
        private PublishedReadVisibility $visibility,
        private SiteLanguages $languages,
    ) {
    }

    /** Whether $reader may be sent to $target, an address inside the site (a rule's target, not an absolute one). */
    public function shows(string $site, string $target, string $reader): bool
    {
        [$path] = SiteRedirectPath::split($target);
        $path = SitePagePath::normalize($path);
        if ($path === null) {
            return true;
        }
        foreach ($this->places($site, $path) as [$locale, $address]) {
            $page = $this->addresses->resolve($site, $locale, $address);
            if ($page !== null) {
                return $this->reads($reader, SitePagePath::ROLE, $site, $page);
            }
            $item = $this->addresses->itemAt($site, $locale, $address);
            if ($item !== null) {
                return $this->reads($reader, $item['schema'], $site, $item['record']);
            }
            $state = $this->addresses->stateAt($site, $locale, $address);
            if ($state !== null) {
                return $this->reads($reader, SitePagePath::ROLE, $site, $state['section']);
            }
        }

        return true;
    }

    private function reads(string $reader, string $target, string $site, string $recordId): bool
    {
        $filter = $this->visibility->filterFor($reader, $target, $site);

        return $filter === null || $filter($recordId) === true;
    }

    /**
     * Where a path of the site may stand: the language and the address in it, the language whose folder it is in first.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function places(string $site, string $path): array
    {
        $main = $this->languages->main($site);
        $folders = new SiteLanguageFolders($this->languages);
        $places = [];
        foreach (array_unique([...$this->languages->languages($site), $main]) as $locale) {
            $prefix = $folders->prefix($site, $locale);
            if ($prefix !== '' && $path !== $prefix && !str_starts_with($path, $prefix . '/')) {
                continue;
            }
            $address = $prefix === '' ? $path : (substr($path, strlen($prefix)) ?: '/');
            // A language in a folder is tried before the one at the root, which would read the folder as a page's slug.
            $prefix === '' ? $places[] = [$locale, $address] : array_unshift($places, [$locale, $address]);
            if ($locale !== $main && !$this->languages->ownStructure($site)) {
                $places[] = [$main, $address];
            }
        }

        return $places;
    }
}
