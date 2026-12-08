<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Larena\Storage\SitePage\SitePageAddressCache;
use Larena\Storage\SitePage\SitePageAddresses;
use Larena\Storage\SitePage\SitePageTree;

require_once __DIR__ . '/../../vendor/autoload.php';

// Several pages' addresses in one read of the cache (a documentation page asked one read a page: 154–171 queries on the
// stand's /docs/cms with the database cache store). addressesOf() and resolveMany() read the parts they need together,
// answer as addressOf() and resolve() do one by one, and read nothing again for parts already read.

$store = new class extends ArrayStore {
    public int $reads = 0;

    private bool $inside = false;

    /** Counts from zero again (a call, so the analyser does not take the counter for a constant). */
    public function countAgain(): void
    {
        $this->reads = 0;
    }

    public function get($key): mixed
    {
        $this->reads += $this->inside ? 0 : 1;

        return parent::get($key);
    }

    public function many(array $keys): array
    {
        $this->reads++;
        $this->inside = true;
        try {
            return parent::many($keys);
        } finally {
            $this->inside = false;
        }
    }
};
$cache = new Repository($store);

// A built map of 90 pages, laid out in parts as the cache keeps it.
$scope = 'larena-storage.site-nodes.0.site:main.en';
$parts = [];
$addresses = [];
for ($i = 0; $i < 90; $i++) {
    $record = 'record-' . $i;
    $address = '/docs/page-' . $i;
    $addresses[$record] = $address;
    $parts[$scope . '.r' . (crc32($record) % SitePageAddressCache::SHARDS)][$record] = $address;
    $parts[$scope . '.a' . (crc32($address) % SitePageAddressCache::SHARDS)][$address] = $record;
}
foreach ($parts as $key => $part) {
    $cache->put($key, $part, 60);
}
$cache->put($scope . '.built', ['pages' => 90], 60);

// Nothing here reads the tree: the map is built.
$make = static fn (): SitePageAddressCache => new SitePageAddressCache(
    (new ReflectionClass(SitePageTree::class))->newInstanceWithoutConstructor(),
    (new ReflectionClass(SitePageAddresses::class))->newInstanceWithoutConstructor(),
    $cache,
);

$records = [...array_keys($addresses), 'record-none'];
$batch = $make();
$store->countAgain();
$found = $batch->addressesOf('site:main', 'en', $records);
assert($store->reads === 2, 'the generation and one read of the parts, not one a page: ' . $store->reads);
assert($found === $addresses, 'every reachable page, the unknown one left out');
$store->countAgain();
assert($batch->addressesOf('site:main', 'en', ['record-5', 'record-80']) === ['record-5' => '/docs/page-5', 'record-80' => '/docs/page-80']);
assert($batch->addressOf('site:main', 'en', 'record-7') === '/docs/page-7');
assert($store->reads === 0, 'parts read once are not read again');

// The same answers one by one.
$single = $make();
foreach ($records as $record) {
    assert($single->addressOf('site:main', 'en', $record) === ($addresses[$record] ?? null));
}

// Addresses to pages, at once.
$store->countAgain();
$pages = $make()->resolveMany('site:main', 'en', ['/docs/page-1', '/docs/page-2', '/docs/page-60', '/nowhere']);
assert($pages === ['/docs/page-1' => 'record-1', '/docs/page-2' => 'record-2', '/docs/page-60' => 'record-60']);
assert($store->reads === 2, 'one read of the parts: ' . $store->reads);
assert($make()->addressesOf('site:main', 'en', []) === []);

echo "SitePageAddressCacheBatchTest passed\n";
