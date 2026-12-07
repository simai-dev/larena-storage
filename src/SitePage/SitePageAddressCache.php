<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Larena\Storage\Contracts\StructureRoleChoice;
use Throwable;

/**
 * Each site's addresses per language in the configured cache, so a public request finds its page without a database
 * read and without loading the site's whole map: the map is kept in SHARDS parts both ways (address => record, record
 * => address), and a request reads the site's generation and the one part its key falls in. A site of tens of thousands
 * of pages stays at some hundreds of entries a read; the part is kept for the process too (the container keeps one
 * object per request).
 *
 * Any change that can move an address (a publication of a page, a move, a translated slug) starts a new generation
 * (forget()), now and again after the transaction around it commits; a map being built meanwhile lands under the
 * old generation, so nobody reads it. Parts of old generations expire by TTL. A map is not stored from inside a
 * transaction, which could roll back. The first request after a change rebuilds the map (one walk of the published
 * pages), and nothing else is needed: an upgraded installation just builds it on its first request.
 *
 * With the database cache store a cache read is itself a query; those are the cache's, as for the redirect and site
 * maps. A cache that fails is skipped: the map is read for the request and not stored.
 */
final class SitePageAddressCache
{
    public const SHARDS = 64;

    public const TTL_SECONDS = 2_592_000;

    /** The maps hold the nodes' states too: maps stored before them are not read. */
    private const PREFIX = 'larena-storage.site-nodes.';

    private const ADDRESSES = 'a';

    private const RECORDS = 'r';

    /** Records with addresses (SiteRecordAddresses): address => "schema\nrecord\nsection page\nparameters". */
    private const ITEMS = 'x';

    /** Records with addresses: record => address. */
    private const ITEM_ADDRESSES = 'y';

    /** The states of dynamic nodes, a shorter tail by their template: address => "node\nparameters". */
    private const STATES = 's';

    /** @var array<string, string> by site */
    private array $generations = [];

    /** @var array<string, array<string, string>> by part */
    private array $parts = [];

    /** @var array<string, array{0: array<string, string>, 1: array<string, string>, 2: array<string, string>, 3: array<string, string>, 4: array<string, string>}> whole maps read here, by site and language */
    private array $maps = [];

    public function __construct(
        private readonly SitePageTree $tree,
        private readonly SitePageAddresses $addresses,
        private readonly ?CacheRepository $cache = null,
        private readonly ?StructureRoleChoice $choice = null,
        private readonly ?SiteRecordAddresses $items = null,
    ) {
    }

    /** The page at an address in a language, or null. */
    public function resolve(string $site, string $locale, string $address): ?string
    {
        return $this->entry($site, $locale, self::ADDRESSES, $address);
    }

    /** A page's address in a language, or null when it is not reachable there. */
    public function addressOf(string $site, string $locale, string $recordId): ?string
    {
        return $this->entry($site, $locale, self::RECORDS, $recordId);
    }

    /**
     * The addresses of several pages in a language at once: record => address, a page not reachable there left out. The
     * parts they fall in are read in one read of the cache, not one a page: what a documentation's tree or a menu asks.
     *
     * @param list<string> $recordIds
     * @return array<string, string>
     */
    public function addressesOf(string $site, string $locale, array $recordIds): array
    {
        return $this->entries($site, $locale, self::RECORDS, $recordIds);
    }

    /**
     * The pages at several addresses in a language at once: address => page, an address no page has left out. One read of
     * the cache, as addressesOf() (the sections above a page).
     *
     * @param list<string> $addresses
     * @return array<string, string>
     */
    public function resolveMany(string $site, string $locale, array $addresses): array
    {
        return $this->entries($site, $locale, self::ADDRESSES, $addresses);
    }

    /**
     * The record with an address there, or null.
     *
     * @return array{schema: string, record: string, section: string, parameters: array<string, string>}|null
     */
    public function itemAt(string $site, string $locale, string $address): ?array
    {
        $entry = $this->entry($site, $locale, self::ITEMS, $address);

        return $entry === null ? null : self::item($entry);
    }

    /**
     * The dynamic node whose template answers an address with no record at it, and the parameters the address gives, or
     * null (SiteRecordAddresses::states()).
     *
     * @return array{section: string, parameters: array<string, string>}|null
     */
    public function stateAt(string $site, string $locale, string $address): ?array
    {
        $entry = $this->entry($site, $locale, self::STATES, $address);
        if ($entry === null) {
            return null;
        }
        [$section, $parameters] = array_pad(explode("\n", $entry, 2), 2, '');

        return ['section' => $section, 'parameters' => self::parameters($parameters)];
    }

    /** A record's address in a language, or null when it is not reachable there. */
    public function itemAddressOf(string $site, string $locale, string $recordId): ?string
    {
        return $this->entry($site, $locale, self::ITEM_ADDRESSES, $recordId);
    }

    /**
     * Every reachable record with an address in a language: address => what it is. For what lists them all (the sitemap).
     *
     * @return array<string, array{schema: string, record: string, section: string, parameters: array<string, string>}>
     */
    public function allItems(string $site, string $locale): array
    {
        return array_map(self::item(...), $this->every($site, $locale, self::ITEMS, 2));
    }

    /**
     * Every reachable page in a language: record => address. For what lists them all (the sitemap, an old address).
     *
     * @return array<string, string>
     */
    public function all(string $site, string $locale): array
    {
        return $this->every($site, $locale, self::RECORDS, 1);
    }

    /**
     * A dynamic node's records that the site does not open in a language because something else answers at their
     * address (block 2, step 2; site architect, 2026-12-05 and 2026-12-06): a page at that very address (rule 7, a static
     * page inside a dynamic node), or a record of a node with a longer address (П-10: the longer address wins). By the
     * address of what takes them: how many records it closes and whether it is a page (`page`) or a node (`node`). A
     * record that shares its address with another of the node's own is not counted: nothing else took it.
     *
     * @return array<string, array{count: int, by: 'page'|'node'}>
     */
    public function closedOf(string $site, string $locale, string $nodeId): array
    {
        $schemaId = $this->tree->schemaOf($site);
        if ($schemaId === null || $this->items === null) {
            return [];
        }
        $pages = $this->all($site, $locale);
        $placed = $this->items->placedOf($schemaId, $site, $locale, $pages, $nodeId);
        if ($placed === []) {
            return [];
        }
        $byAddress = array_flip($pages);
        $items = $this->every($site, $locale, self::ITEMS, 2);
        $closed = [];
        foreach ($placed as $at) {
            if (isset($byAddress[$at])) {
                [$by, $kind] = [$byAddress[$at], 'page'];
            } elseif (isset($items[$at])) {
                [$by, $kind] = [self::item($items[$at])['section'], 'node'];
            } else {
                continue;
            }
            if ($by === $nodeId) {
                continue;
            }
            $address = $pages[$by] ?? $by;
            $closed[$address] = ['count' => ($closed[$address]['count'] ?? 0) + 1, 'by' => $kind];
        }
        uasort($closed, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return $closed;
    }

    /** @return array{schema: string, record: string, section: string, parameters: array<string, string>} */
    private static function item(string $entry): array
    {
        [$schema, $record, $section, $parameters] = array_pad(explode("\n", $entry, 4), 4, '');

        return ['schema' => $schema, 'record' => $record, 'section' => $section, 'parameters' => self::parameters($parameters)];
    }

    /** @return array<string, string> */
    private static function parameters(string $json): array
    {
        $decoded = $json === '' ? null : json_decode($json, true);

        return is_array($decoded) ? array_map('strval', array_filter($decoded, 'is_scalar')) : [];
    }

    /** @return array<string, string> one kind of the map, whole */
    private function every(string $site, string $locale, string $kind, int $position): array
    {
        $scope = $this->generation($site) . '.' . $site . '.' . $locale;
        if ($this->cache !== null && !isset($this->maps[$site . "\n" . $locale])) {
            try {
                $keys = array_map(fn (int $shard): string => self::PREFIX . $scope . '.' . $kind . $shard, range(0, self::SHARDS - 1));
                $found = $this->fetched([...$keys, self::PREFIX . $scope . '.built']);
                if (is_array($found[self::PREFIX . $scope . '.built'] ?? null)) {
                    $all = [];
                    foreach ($keys as $key) {
                        $all += is_array($found[$key] ?? null) ? $found[$key] : [];
                    }

                    return $all;
                }
            } catch (Throwable) {
            }
        }

        return $this->map($site, $locale)[$position];
    }

    /** What changes whenever a site's addresses may have: what derived lists (the sitemap) key on. */
    public function generation(string $site): string
    {
        if (isset($this->generations[$site])) {
            return $this->generations[$site];
        }
        $generation = '0';
        if ($this->cache !== null) {
            try {
                $stored = $this->cache->get(self::PREFIX . 'generation.' . $site);
                $generation = is_string($stored) && $stored !== '' ? $stored : '0';
            } catch (Throwable) {
            }
        }
        // The site's «Дерево страниц» is read from the settings' cached entry, and only with several trees bound: it
        // has no event, so another choice simply finds another map.
        try {
            $chosen = $this->choice?->chosenSchema(SitePagePath::ROLE, $site);
        } catch (Throwable) {
            $chosen = null;
        }
        $generation .= $chosen === null ? '' : '-' . substr(hash('sha256', $chosen), 0, 12);

        return $this->generations[$site] = $generation;
    }

    /** A site's addresses may have changed: the next read builds them again. */
    public function forget(string $site): void
    {
        unset($this->generations[$site]);
        foreach (array_keys($this->parts) as $part) {
            if (str_contains($part, "\n" . $site . "\n")) {
                unset($this->parts[$part]);
            }
        }
        foreach (array_keys($this->maps) as $map) {
            if (str_starts_with($map, $site . "\n")) {
                unset($this->maps[$map]);
            }
        }
        if ($this->cache !== null) {
            try {
                $this->cache->forever(self::PREFIX . 'generation.' . $site, bin2hex(random_bytes(8)));
            } catch (Throwable) {
            }
        }
    }

    private function entry(string $site, string $locale, string $kind, string $key): ?string
    {
        return $this->entries($site, $locale, $kind, [$key])[$key] ?? null;
    }

    /**
     * Several keys of one kind: the parts not read yet are read together, in one read of the cache; a map not built is
     * built, as for one key.
     *
     * @param list<string> $keys
     * @return array<string, string> key => entry, the keys the map has
     */
    private function entries(string $site, string $locale, string $kind, array $keys): array
    {
        $shards = [];
        foreach ($keys as $key) {
            $shard = crc32((string) $key) % self::SHARDS;
            if (!isset($this->parts[$kind . "\n" . $site . "\n" . $locale . "\n" . $shard])) {
                $shards[$shard] = true;
            }
        }
        $whole = null;
        if ($shards !== []) {
            $stored = $this->storedMany($site, $locale, $kind, array_keys($shards));
            if ($stored === null) {
                $whole = $this->map($site, $locale)[match ($kind) {
                    self::ADDRESSES => 0, self::RECORDS => 1, self::ITEMS => 2, self::STATES => 4, default => 3,
                }];
            } else {
                foreach ($stored as $shard => $part) {
                    $this->parts[$kind . "\n" . $site . "\n" . $locale . "\n" . $shard] = $part;
                }
            }
        }
        $found = [];
        foreach ($keys as $key) {
            $key = (string) $key;
            $entry = $whole !== null
                ? ($whole[$key] ?? null)
                : ($this->parts[$kind . "\n" . $site . "\n" . $locale . "\n" . (crc32($key) % self::SHARDS)][$key] ?? null);
            if ($entry !== null) {
                $found[$key] = $entry;
            }
        }

        return $found;
    }

    /**
     * Several parts of one kind in one read.
     *
     * @param list<int> $shards
     * @return array<int, array<string, string>>|null by shard; empty where the map holds nothing, null when it is not built
     */
    private function storedMany(string $site, string $locale, string $kind, array $shards): ?array
    {
        if ($this->cache === null) {
            return null;
        }
        $scope = self::PREFIX . $this->generation($site) . '.' . $site . '.' . $locale;
        try {
            $found = $this->fetched([...array_map(static fn (int $shard): string => $scope . '.' . $kind . $shard, $shards), $scope . '.built']);
        } catch (Throwable) {
            return null;
        }
        if (!is_array($found[$scope . '.built'] ?? null)) {
            return null;
        }
        $parts = [];
        foreach ($shards as $shard) {
            $part = $found[$scope . '.' . $kind . $shard] ?? null;
            $parts[$shard] = is_array($part) ? $part : [];
        }

        return $parts;
    }

    /**
     * One read of the cache, for a store that can do it at once (the database and Redis stores).
     *
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    private function fetched(array $keys): array
    {
        $found = [];
        foreach ($this->cache?->getMultiple($keys) ?? [] as $key => $value) {
            $found[(string) $key] = $value;
        }

        return $found;
    }

    /** @return array{0: array<string, string>, 1: array<string, string>, 2: array<string, string>, 3: array<string, string>, 4: array<string, string>} address => page, page => address, address => record, record => address, address => node's state */
    private function map(string $site, string $locale): array
    {
        $key = $site . "\n" . $locale;
        if (isset($this->maps[$key])) {
            return $this->maps[$key];
        }
        // The generation first: a change during the walk leaves this map under the generation it replaced.
        $generation = $this->generation($site);
        $schemaId = $this->tree->schemaOf($site);
        $addresses = $schemaId === null ? [] : $this->addresses->build($schemaId, $site, $locale);
        $records = array_flip($addresses);
        // A page at the address of a record wins: a collision is refused when published, and an old one must not hide a page.
        // So does a page at the address of a node's state (an exact address is stronger than a template), and a record.
        $built = $schemaId === null || $this->items === null ? ['items' => [], 'states' => []] : $this->items->states($schemaId, $site, $locale, $records);
        $items = array_diff_key($built['items'], $addresses);
        $states = array_diff_key($built['states'], $addresses, $items);
        $itemAddresses = [];
        foreach ($items as $address => $entry) {
            $itemAddresses[self::item($entry)['record']] = (string) $address;
        }
        if ($this->cache !== null && $this->tree->connection()->transactionLevel() === 0) {
            $this->store(self::PREFIX . $generation . '.' . $site . '.' . $locale, $addresses, $records, $items, $itemAddresses, $states);
        }

        return $this->maps[$key] = [$addresses, $records, $items, $itemAddresses, $states];
    }

    /**
     * @param array<string, string> $addresses
     * @param array<string, string> $records
     * @param array<string, string> $items
     * @param array<string, string> $itemAddresses
     * @param array<string, string> $states
     */
    private function store(string $scope, array $addresses, array $records, array $items, array $itemAddresses, array $states): void
    {
        $entries = [];
        foreach ([self::ADDRESSES => $addresses, self::RECORDS => $records, self::ITEMS => $items, self::ITEM_ADDRESSES => $itemAddresses, self::STATES => $states] as $kind => $map) {
            foreach ($map as $key => $value) {
                $entries[$scope . '.' . $kind . (crc32((string) $key) % self::SHARDS)][(string) $key] = $value;
            }
        }
        try {
            if ($entries !== []) {
                $this->cache?->setMultiple($entries, self::TTL_SECONDS);
            }
            // Last: the map answers only once all of it is there.
            $this->cache?->put($scope . '.built', ['pages' => count($addresses)], self::TTL_SECONDS);
        } catch (Throwable) {
        }
    }
}
