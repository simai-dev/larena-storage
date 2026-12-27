<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Closure;
use Larena\Core\Contracts\SiteLanguages;
use Larena\Storage\Runtime\DatabaseReadContracts;

/**
 * What a site page's address may be (owner decision 35, sites plan stage 3), said as a reason code a person can be told;
 * the record validator, the publication guard and the tree listener refuse with it, and the admin asks first, because
 * the operations' runtime does not pass a handler's reason on:
 *
 * - `site_page_address_taken`: a sibling in the section already has the slug (current values on a write, published
 *   ones in the language on a publication; a move checks both); the same slug under another parent is fine;
 * - `site_page_slug_reserved`: at the top level, a first segment the application already answers, or a language of the
 *   site (its folder);
 * - `site_page_slug_invalid`: not a latin slug, when a slug is set or changed;
 * - `site_page_home_fixed`: the page published at `/` keeps its slug and its place; a prefix redirect from `/` would
 *   take the whole site with it. Home is `home` in every language, and no other page takes it in one;
 * - `site_page_slug_published`: a translated slug written onto a revision that is out would move the address with none of
 *   the checks of a publication; it comes with a new revision and its publication.
 *
 * Every check is made in a language when a slug is translated, against what its siblings show there (sites plan, step
 * 4.3); a shared slug is checked against the shared slugs and where it would show.
 *
 * A write that leaves the slug as it is passes: a title is never refused for an address made before these rules.
 */
final readonly class SitePageRules
{
    public const ADDRESS_TAKEN = 'site_page_address_taken';

    public const SLUG_RESERVED = 'site_page_slug_reserved';

    public const SLUG_INVALID = 'site_page_slug_invalid';

    public const HOME_FIXED = 'site_page_home_fixed';

    /**
     * A page whose document (SitePagesStorage::DOCUMENT_FIELD) the site would not show in the language: a block the
     * server cannot draw. One rule on every path a page is published by (the card, the editor's port, a schedule, an
     * operation): the coordinator's decision 2026-12-09, option a.
     */
    public const DOCUMENT_NOT_SHOWN = 'site_page_document_not_shown';

    public const SLUG_PUBLISHED = 'site_page_slug_published';

    /**
     * A page whose language shows its «Блоки страницы» would show the page editor's document there instead
     * (SitePageBlocksGuard): refused on every path a page is published by, until the blocks are moved into the editor.
     */
    public const DOCUMENT_REPLACES_BLOCKS = SitePageBlocksGuard::REPLACES_BLOCKS;

    /** The same for a page whose language shows its «Текст». */
    public const DOCUMENT_REPLACES_TEXT = SitePageBlocksGuard::REPLACES_TEXT;

    /** An emptied document over the page's old blocks: they would come back to the site (SitePageBlocksGuard). */
    public const DOCUMENT_EMPTY_OVER_BLOCKS = SitePageBlocksGuard::EMPTY_OVER_BLOCKS;

    /** @param Closure(): list<string> $reserved the first segments the application answers */
    public function __construct(
        private SitePageTree $tree,
        private SitePageAddresses $addresses,
        private DatabaseReadContracts $read,
        private Closure $reserved,
        private ?SiteLanguages $languages = null,
        private ?SiteRecordAddresses $records = null,
        private ?Closure $documentRefused = null,
        private ?SitePageBlocksGuard $blocks = null,
    ) {
    }

    /**
     * Why a page may not be written with this slug; $parent is where a new page is going. With a locale the slug is that
     * language's translation; without one, the shared slug.
     */
    public function whyNotWrite(string $schemaId, ?string $recordId, ?string $parent, string $slug, ?string $locale = null): ?string
    {
        if ($recordId !== null) {
            if ($this->tree->currentSlug($schemaId, $recordId, $locale) === $slug) {
                return null;
            }
            $parent = $this->tree->parentOf($schemaId, $recordId);
            if ($this->isPublishedHome($schemaId, $recordId)) {
                return self::HOME_FIXED;
            }
        }
        if ($locale !== null && $this->breaksHome($schemaId, $recordId, $slug)) {
            return self::HOME_FIXED;
        }
        if (!SitePagePath::isSlug($slug)) {
            return self::SLUG_INVALID;
        }

        return $this->whyNotInSection($schemaId, $recordId, $this->tree->standing($schemaId, $parent, $recordId), $slug, $locale);
    }

    /**
     * Why a translation of the slug may not be written onto this revision, whatever writes it: one that is out would
     * move the address unchecked.
     */
    public function whyNotTranslate(string $schemaId, string $recordId, int $revision, string $locale, mixed $slug): ?string
    {
        if ($this->tree->sitesOf($schemaId) === []) {
            return null;
        }
        if (!SitePagePath::isSlug($slug)) {
            return self::SLUG_INVALID;
        }
        foreach ($this->tree->placesOfRevision($schemaId, $recordId, $revision) as $place) {
            if (in_array($locale, $this->read->localeChain($place['locale'])->locales, true)) {
                return self::SLUG_PUBLISHED;
            }
        }

        return null;
    }

    /** Why a page may not go under $newParent. */
    public function whyNotMove(string $schemaId, string $recordId, ?string $newParent): ?string
    {
        $places = $this->tree->publishedPlaces($schemaId, $recordId);
        if ($this->isPublishedHome($schemaId, $recordId, $places)) {
            return self::HOME_FIXED;
        }
        $section = $this->tree->standing($schemaId, $newParent, $recordId);
        $slug = $this->tree->currentSlug($schemaId, $recordId);
        if ($slug !== null && SitePagePath::isSlug($slug)) {
            $why = $this->whyNotInSection($schemaId, $recordId, $section, $slug);
            if ($why !== null) {
                return $why;
            }
        }
        foreach ($this->tree->translatedSlugs($schemaId, $recordId) as $locale => $translated) {
            $why = SitePagePath::isSlug($translated) ? $this->whyNotInSection($schemaId, $recordId, $section, $translated, (string) $locale) : null;
            if ($why !== null) {
                return $why;
            }
        }
        // Each language it is out in: a sibling there may show an older slug than its current one.
        foreach ($places as $place) {
            $revision = $this->read->publishedRevisions($schemaId, $place['site'], $place['locale'], [$recordId])[$recordId] ?? null;
            $published = $revision === null ? null : ($this->read->keyValuesAt($schemaId, [['record_id' => $recordId, 'revision' => $revision]], $place['locale'], SitePagePath::SLUG_FIELD)[$recordId] ?? null);
            if ($published !== null && $this->publishedSiblingHolds($schemaId, $place['site'], $place['locale'], $recordId, $section, $published)) {
                return self::ADDRESS_TAKEN;
            }
        }

        return null;
    }

    /** Why this revision of a page may not become its published head in a language. */
    public function whyNotPublish(string $schemaId, string $recordId, string $site, string $locale, int $revision): ?string
    {
        if (!$this->tree->isPageOf($schemaId, $site)) {
            return $this->records?->whyNotPublish($schemaId, $recordId, $site, $locale, $revision);
        }
        // The record's revision carries the page's document: what the site would draw is asked of the host's check
        // (the same as the editor's port asks), whoever publishes. $documentRefused(record id, language, document).
        if ($this->documentRefused !== null) {
            $document = SitePageDocument::of($this->read->publicValuesAt($schemaId, $recordId, $revision, $locale), $locale);
            if ($document !== null && ($this->documentRefused)($recordId, $locale, $document) === true) {
                return self::DOCUMENT_NOT_SHOWN;
            }
        }
        // A document does not take the place of the page's «Блоки страницы» or «Текст» until they are moved into the editor.
        $why = $this->blocks?->whyNotPublish($schemaId, $recordId, $site, $locale, $revision);
        if ($why !== null) {
            return $why;
        }
        $slug = $this->read->keyValuesAt($schemaId, [['record_id' => $recordId, 'revision' => $revision]], $locale, SitePagePath::SLUG_FIELD)[$recordId] ?? '';
        if ($slug === '') {
            return null;
        }
        if ($slug !== SitePagePath::HOME_SLUG && $this->addresses->addressOf($schemaId, $site, $locale, $recordId) === SitePagePath::HOME_ADDRESS) {
            return self::HOME_FIXED;
        }
        $parent = $this->tree->parentOf($schemaId, $recordId);
        $section = $this->tree->standing($schemaId, $parent, $recordId);
        if ($this->isReserved($schemaId, $section, $slug)) {
            return self::SLUG_RESERVED;
        }
        // A section's records stand beside its pages.
        if ($this->records?->holdsUnder($schemaId, $site, $locale, $parent, $slug) === true) {
            return self::ADDRESS_TAKEN;
        }

        return $this->publishedSiblingHolds($schemaId, $site, $locale, $recordId, $section, $slug) ? self::ADDRESS_TAKEN : null;
    }

    private function whyNotInSection(string $schemaId, ?string $recordId, SitePageSection $section, string $slug, ?string $locale = null): ?string
    {
        if ($this->isReserved($schemaId, $section, $slug)) {
            return self::SLUG_RESERVED;
        }

        return $this->tree->slugTaken($schemaId, $section->withSlug($slug), $slug, $locale, $recordId) ? self::ADDRESS_TAKEN : null;
    }

    /** Whether a first segment of an address is the application's or a language's folder, not a page of the site. */
    public function keepsSegment(string $site, string $segment): bool
    {
        // A page's slug has no dot: `sitemap-pages-1.xml` and `favicon.ico` are files.
        if (str_contains($segment, '.')) {
            return true;
        }
        $reserved = ($this->reserved)();

        return in_array(strtolower($segment), $this->languages === null ? $reserved : SitePageReservedSlugs::withLanguages($reserved, $this->languages->languages($site)), true);
    }

    private function isReserved(string $schemaId, SitePageSection $section, string $slug): bool
    {
        if ($slug === SitePagePath::HOME_SLUG || !$section->top) {
            return false;
        }
        $reserved = ($this->reserved)();
        foreach ($this->languages === null ? [] : $this->tree->sitesOf($schemaId) as $site) {
            $reserved = SitePageReservedSlugs::withLanguages($reserved, $this->languages->languages($site));
        }

        return in_array($slug, $reserved, true);
    }

    /** Whether a translated slug leaves Home without `home`, or makes `home` of another page. */
    private function breaksHome(string $schemaId, ?string $recordId, string $slug): bool
    {
        $isHome = $recordId !== null && $this->tree->homeId($schemaId) === $recordId;

        return $isHome ? $slug !== SitePagePath::HOME_SLUG : $slug === SitePagePath::HOME_SLUG;
    }

    private function publishedSiblingHolds(string $schemaId, string $site, string $locale, string $recordId, SitePageSection $section, string $slug): bool
    {
        $revisions = $this->read->publishedRevisions($schemaId, $site, $locale, $section->withSlug($slug));
        if ($revisions === []) {
            return false;
        }
        $heads = [];
        foreach ($revisions as $id => $revision) {
            $heads[] = ['record_id' => (string) $id, 'revision' => $revision];
        }

        return in_array($slug, $this->read->keyValuesAt($schemaId, $heads, $locale, SitePagePath::SLUG_FIELD), true);
    }

    /** @param list<array{site: string, locale: string}>|null $places where it is out, when read already */
    private function isPublishedHome(string $schemaId, string $recordId, ?array $places = null): bool
    {
        foreach ($places ?? $this->tree->publishedPlaces($schemaId, $recordId) as $place) {
            if ($this->addresses->addressOf($schemaId, $place['site'], $place['locale'], $recordId) === SitePagePath::HOME_ADDRESS) {
                return true;
            }
        }

        return false;
    }
}
