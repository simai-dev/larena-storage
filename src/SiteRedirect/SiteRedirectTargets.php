<?php

declare(strict_types=1);

namespace Larena\Storage\SiteRedirect;

use Larena\Core\Contracts\SiteLanguages;
use Larena\Core\Site\SiteLanguageFolders;
use Larena\Storage\Contracts\PublishedReadVisibility;
use Larena\Storage\SitePage\SitePageAddressCache;
use Larena\Storage\SitePage\SitePagePath;
use Larena\Storage\SitePage\SitePageTree;

/**
 * Whether a redirect's target is shown to a reader (security remark 2026-12-08): a rule that leads to a page of the
 * site told everyone the page's new address, an automatic rule after a rename above all, though the page lies in a
 * closed or an archived space and answers them 404. A target that is a page of the site, a record a dynamic node gives
 * out, or a state of such a node is shown to whom Storage's PublishedReadVisibility shows it — the check the page
 * itself makes. An address no page has is shown to whom the nearest page above it is shown; with none above it, and
 * for another site's address, to everyone.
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
        private SitePageTree $tree,
    ) {
    }

    /**
     * Whether $reader may be sent to $target, an address inside the site (a rule's target, not an absolute one). An
     * address no page has is shown to whom the nearest page above it is shown.
     */
    public function shows(string $site, string $target, string $reader): bool
    {
        $filters = [];
        $at = $this->at($site, $target);
        foreach ($at === null ? $this->above($site, $target) : [$at] as [$role, $recordId]) {
            if (!array_key_exists($role, $filters)) {
                $filters[$role] = $this->visibility->filterFor($reader, $role, $site);
            }
            if ($filters[$role] !== null && $filters[$role]($recordId) !== true) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a rule with this own target ($to) answers $reader: it is shown to them. What a prefix puts after it is
     * the visitor's own words, so an address of a closed page below an open one answers as one nobody has. A page that
     * is not out is shown to nobody, so a rule to one answers as no rule does; so does a rule Larena wrote itself
     * ($auto) once no page is out at its target.
     */
    public function follows(string $site, string $to, bool $auto, string $reader): bool
    {
        return $this->leads($site, $to, $auto) && $this->shows($site, $to, $reader);
    }

    /** Whether a rule's own target is an address to lead to: a page that is out, the site's Home, or nobody's. */
    private function leads(string $site, string $to, bool $auto): bool
    {
        if ($this->at($site, $to) !== null) {
            return true;
        }
        $path = SitePagePath::normalize(SiteRedirectPath::split($to)[0]);
        $addresses = $path === null ? [] : array_unique(array_column($this->places($site, $path), 1));
        if (in_array(SitePagePath::HOME_ADDRESS, $addresses, true)) {
            return true;
        }
        $schemaId = $auto ? null : $this->tree->schemaOf($site);
        foreach ($schemaId === null ? [] : $addresses as $address) {
            if ($this->tree->anyAt($schemaId, $address)) {
                return false;
            }
        }
        // An address of the kind before the tree names a page by its slug alone, wherever it stands: one that leads on to
        // no page, for it is not out or two have it, is not nobody's.
        $slug = $schemaId === null || $path === null ? null : $this->formerSlug($site, $path);
        if ($slug !== null && $this->tree->anyNamed((string) $schemaId, $slug)) {
            return false;
        }

        return !$auto;
    }

    /**
     * What stands at an address: a page, a record a node gives out, a state of a node (its section), or the page an
     * address of the kind before the tree leads on to.
     *
     * @return array{0: string, 1: string}|null the role or schema its reading is asked for, and the record
     */
    private function at(string $site, string $target): ?array
    {
        [$path] = SiteRedirectPath::split($target);
        $path = SitePagePath::normalize($path);
        foreach ($path === null ? [] : $this->places($site, $path) as [$locale, $address]) {
            $page = $this->addresses->resolve($site, $locale, $address);
            if ($page !== null) {
                return [SitePagePath::ROLE, $page];
            }
            $item = $this->addresses->itemAt($site, $locale, $address);
            if ($item !== null) {
                return [$item['schema'], $item['record']];
            }
            $state = $this->addresses->stateAt($site, $locale, $address);
            if ($state !== null) {
                return [SitePagePath::ROLE, $state['section']];
            }
        }
        $page = $path === null ? null : $this->former($site, $path);

        return $page === null ? null : [SitePagePath::ROLE, $page];
    }

    /**
     * The page an address of the kind before the tree (`/site/{language}/{slug}`) leads on to: the shallowest page with
     * that slug in that language; null when two stand at one depth, as the site answers it.
     */
    private function former(string $site, string $path): ?string
    {
        $slug = $this->formerSlug($site, $path);
        if ($slug === null) {
            return null;
        }
        $found = [];
        foreach ($this->addresses->all($site, explode('/', $path)[2]) as $recordId => $address) {
            if ($address === SitePagePath::top($slug) || str_ends_with($address, '/' . $slug)) {
                $found[substr_count($address, '/')][] = (string) $recordId;
            }
        }
        ksort($found);
        $nearest = reset($found);

        return $nearest === false || count($nearest) !== 1 ? null : $nearest[0];
    }

    /** The slug an address of the kind before the tree names; null for any other address. */
    private function formerSlug(string $site, string $path): ?string
    {
        $parts = explode('/', $path);

        return count($parts) === 4 && $parts[1] === 'site' && in_array($parts[2], $this->languages->languages($site), true) ? $parts[3] : null;
    }

    /**
     * The nearest page above an address in each language it may stand in, whatever the address is written with: a rest
     * no page could have (a capital, a dot) still names what stands above it.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function above(string $site, string $target): array
    {
        [$path] = SiteRedirectPath::split($target);
        $above = [];
        while (($cut = strrpos($path, '/')) !== false && $cut > 0) {
            $path = substr($path, 0, $cut);
            $normal = SitePagePath::normalize($path);
            foreach ($normal === null ? [] : $this->places($site, $normal) as [$locale, $address]) {
                $above[$locale][] = $address;
            }
        }
        $nearest = [];
        foreach ($above as $locale => $addresses) {
            $pages = $this->addresses->resolveMany($site, (string) $locale, $addresses);
            foreach ($addresses as $address) {
                if (isset($pages[$address])) {
                    $nearest[$pages[$address]] = [SitePagePath::ROLE, $pages[$address]];
                    break;
                }
            }
        }

        return array_values($nearest);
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
