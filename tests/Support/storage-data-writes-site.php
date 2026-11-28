<?php

declare(strict_types=1);

use Larena\Licensing\Catalog\CapabilityCatalog;
use Larena\Licensing\Site\FileSnapshotStore;
use Larena\Licensing\Site\PlanDowngrades;
use Larena\Licensing\Site\RemovedAddons;
use Larena\Licensing\Site\SiteDataAccess;
use Larena\Licensing\Site\SiteLicensing;
use Larena\Licensing\Site\SiteUsage;
use Larena\Licensing\Site\SnapshotStore;
use Larena\Licensing\Site\SnapshotVerifier;
use Larena\Licensing\Site\TestAddresses;
use Larena\Licensing\Site\TrustedKeys;
use Larena\Storage\Licensing\StorageDataWrites;

// Storage does not require larena/licensing: the data-rules tests read it from the workspace beside Storage, with
// throwaway keys and temporary files; nothing real is called.
$licensing = dirname(__DIR__, 3) . '/licensing/src/';
assert(is_dir($licensing), 'larena/licensing is read from the workspace beside Storage');
spl_autoload_register(static function (string $class) use ($licensing): void {
    if (str_starts_with($class, 'Larena\\Licensing\\')) {
        $file = $licensing . str_replace('\\', '/', substr($class, strlen('Larena\\Licensing\\'))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

/** The site's licence on a given day: a throwaway signing key, a signed snapshot with the plan's limits, files in a folder. */
final class DataWritesSite
{
    private string $secret;
    private string $public;
    /** @var list<string> */
    public array $installed = ['larena/telephony'];
    public readonly string $folder;

    public function __construct()
    {
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        $this->public = base64_encode(sodium_crypto_sign_publickey($pair));
        $this->folder = sys_get_temp_dir() . '/larena-storage-data-writes-' . bin2hex(random_bytes(6));
        mkdir($this->folder, 0700);
    }

    /** @param array<string, int> $limits */
    public function access(array $limits, string $now, Closure $count): SiteDataAccess
    {
        $catalog = CapabilityCatalog::shipped();
        $store = $this->folder . '/snapshot-' . bin2hex(random_bytes(4)) . '.json';
        $licensing = new SiteLicensing(new SnapshotVerifier(TrustedKeys::from([['storage-test' => $this->public]], [[]]), 'larena'),
            new FileSnapshotStore($store), new TestAddresses(), 'cms.example.com', $catalog->freeIds(),
            static fn (): DateTimeImmutable => new DateTimeImmutable($now));
        $licensing->accept($this->envelope(['limits' => $limits]), SnapshotStore::REFRESH);
        $usage = new SiteUsage();
        $usage->register(StorageDataWrites::LIMIT, $count);

        return new SiteDataAccess($licensing, $catalog, new RemovedAddons($this->folder . '/removed-addons.json'),
            new PlanDowngrades($this->folder . '/downgrades.json'), $usage, fn (string $package): bool => in_array($package, $this->installed, true), 30);
    }

    /** @param array<string, mixed> $fields */
    private function envelope(array $fields): string
    {
        $bytes = json_encode($fields + [
            'schema' => 'larena.entitlement', 'schema_version' => 1, 'snapshot_key' => 'entitlement.e' . bin2hex(random_bytes(8)),
            'site' => 'site_00000000000000aa', 'product' => 'larena', 'status' => 'active', 'capabilities' => [],
            'issued_at' => '2026-11-25T10:00:00+00:00', 'fresh_until' => '2027-03-25T10:00:00+00:00', 'valid_until' => '2027-03-25T10:00:00+00:00',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $signature = json_encode(['key_id' => 'storage-test', 'signature' => base64_encode(sodium_crypto_sign_detached($bytes, $this->secret))], JSON_THROW_ON_ERROR);

        return json_encode(['entitlement' => $bytes, 'signature' => $signature], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public function __destruct()
    {
        foreach (glob($this->folder . '/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        @rmdir($this->folder);
    }
}

