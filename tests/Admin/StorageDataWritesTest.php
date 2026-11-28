<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use Illuminate\Database\Capsule\Manager as Capsule;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Filesystem\Contracts\PersistentLogicalFileInspector;
use Larena\Filesystem\ValueObjects\PersistentLogicalFileInspection;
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
use Larena\Storage\Admin\Contracts\StorageSectionScope;
use Larena\Storage\Admin\StorageCsvImport;
use Larena\Storage\Admin\StorageImportJobHandler;
use Larena\Storage\Admin\StorageSectionGateway;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Contracts\StorageWorkbench;
use Larena\Storage\Contracts\StorageWorkbenchPurgeReceipt;
use Larena\Storage\Contracts\StorageWorkbenchRecord;
use Larena\Storage\Contracts\StorageWorkbenchRecordPage;
use Larena\Storage\Contracts\StorageWorkbenchRecordQuery;
use Larena\Storage\Contracts\StorageWorkbenchStructure;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Licensing\StorageDataWrites;

// The data rules of larena/licensing in Storage (matrices 20 and 26, larena-specs
// docs/architecture/larena-licensing-updates-purchase.md §16 rows 20, 26): the section's writes, a CSV import and its
// queued chunks ask the site's licence before a record is written. Over the plan's `storage.records` limit a new
// record is refused; during the grace period of a lower plan editing goes on; after it the data is read-only but can
// be archived and exported; a removed addon's storages refuse writes while Storage's own go on. Storage does not
// require larena/licensing: these tests read it from the workspace beside Storage, with throwaway keys and
// temporary files; nothing real is called.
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

final class DataWritesAuthorizer implements ActorOperationAuthorizer
{
    public function assertAllowed(string $actor, string $operation): void
    {
    }
}

final class DataWritesScope implements StorageSectionScope
{
    public function scopeForActor(string $actor): string
    {
        return 'scope:alpha';
    }

    public function fileBelongsToScope(string $logicalRef, string $scopeRef): bool
    {
        return false;
    }
}

final class DataWritesInspector implements PersistentLogicalFileInspector
{
    public function inspect(string $logicalRef): PersistentLogicalFileInspection
    {
        throw new RuntimeException('not_used');
    }
}

/** Enough Storage for the section's record writes and a CSV import: records in memory, counted across storages. */
final class DataWritesWorkbench implements StorageWorkbench
{
    /** @var array<string, StorageWorkbenchStructure> */
    public array $structures = [];
    /** @var array<string, array<string, StorageWorkbenchRecord>> */
    public array $records = [];
    private int $next = 0;

    /** @phpstan-impure */
    public function count(): int
    {
        return array_sum(array_map('count', $this->records));
    }

    public function filterOperators(): array
    {
        return [];
    }

    public function createStructure(string $scopeRef, array $descriptor, string $actor, ?string $correlationId = null): StorageWorkbenchStructure
    {
        $id = (string) $descriptor['structure_id'];

        return $this->structures[$id] = new StorageWorkbenchStructure($id, $scopeRef, 1, new StorageSchemaVersionRef($id, 1),
            (string) $descriptor['label'], $descriptor['fields'], hash('sha256', $id), '2026-11-26T00:00:00Z');
    }

    public function updateStructure(string $scopeRef, string $structureId, int $expectedVersion, array $descriptor, string $actor, ?string $correlationId = null): StorageWorkbenchStructure
    {
        return $this->readStructure($scopeRef, $structureId, $actor);
    }

    public function migrateStructure(string $scopeRef, string $structureId, int $expectedVersion, array $descriptor, string $actor, ?string $correlationId = null): StorageWorkbenchStructure
    {
        return $this->readStructure($scopeRef, $structureId, $actor);
    }

    public function cancelFieldChange(string $scopeRef, string $structureId, string $actor, ?string $correlationId = null): StorageWorkbenchStructure
    {
        return $this->readStructure($scopeRef, $structureId, $actor);
    }

    public function readStructure(string $scopeRef, string $structureId, string $actor): StorageWorkbenchStructure
    {
        return $this->structures[$structureId] ?? throw new StorageRejected('storage_structure_missing');
    }

    public function listStructures(string $scopeRef, string $actor, bool $includeArchived = false): array
    {
        return array_values($this->structures);
    }

    public function setHistoryKeep(string $scopeRef, string $structureId, ?int $keep, string $actor, ?string $correlationId = null): StorageWorkbenchStructure
    {
        return $this->readStructure($scopeRef, $structureId, $actor);
    }

    public function archiveStructure(string $scopeRef, string $structureId, int $expectedVersion, string $actor, ?string $correlationId = null): StorageWorkbenchStructure
    {
        return $this->readStructure($scopeRef, $structureId, $actor);
    }

    public function restoreStructure(string $scopeRef, string $structureId, int $expectedVersion, string $actor, ?string $correlationId = null): StorageWorkbenchStructure
    {
        return $this->readStructure($scopeRef, $structureId, $actor);
    }

    public function purgeStructure(string $scopeRef, string $structureId, int $expectedVersion, string $actor, ?string $correlationId = null): StorageWorkbenchPurgeReceipt
    {
        throw new StorageRejected('not_used');
    }

    public function createRecord(string $scopeRef, string $structureId, array $values, string $actor, ?string $correlationId = null): StorageWorkbenchRecord
    {
        $id = 'record-' . str_pad(dechex(++$this->next), 32, '0', STR_PAD_LEFT);

        return $this->records[$structureId][$id] = $this->record($structureId, $scopeRef, $id, 1, 'active', $values, $actor);
    }

    public function updateRecord(string $scopeRef, string $structureId, string $recordId, int $expectedRevision, array $values, string $actor, ?string $correlationId = null): StorageWorkbenchRecord
    {
        $current = $this->readRecord($scopeRef, $structureId, $recordId, $actor);

        return $this->records[$structureId][$recordId] = $this->record($structureId, $scopeRef, $recordId, $current->revision + 1, 'active',
            $values + $current->values, $actor);
    }

    public function archiveRecord(string $scopeRef, string $structureId, string $recordId, int $expectedRevision, string $actor, ?string $correlationId = null): StorageWorkbenchRecord
    {
        $current = $this->readRecord($scopeRef, $structureId, $recordId, $actor);

        return $this->records[$structureId][$recordId] = $this->record($structureId, $scopeRef, $recordId, $current->revision + 1, 'archived',
            $current->values, $actor);
    }

    public function restoreRecord(string $scopeRef, string $structureId, string $recordId, int $expectedRevision, string $actor, ?string $correlationId = null): StorageWorkbenchRecord
    {
        throw new StorageRejected('not_used');
    }

    public function bulkArchive(string $scopeRef, string $structureId, array $expectedRevisions, string $actor, ?string $correlationId = null): array
    {
        throw new StorageRejected('not_used');
    }

    public function purgeRecords(string $scopeRef, string $structureId, array $expectedRevisions, string $actor, ?string $correlationId = null): StorageWorkbenchPurgeReceipt
    {
        throw new StorageRejected('not_used');
    }

    public function readRecord(string $scopeRef, string $structureId, string $recordId, string $actor): StorageWorkbenchRecord
    {
        return $this->records[$structureId][$recordId] ?? throw new StorageRejected('storage_record_missing');
    }

    public function listRecords(StorageWorkbenchRecordQuery $query, string $actor): StorageWorkbenchRecordPage
    {
        $items = array_values($this->records[$query->structureId] ?? []);

        return new StorageWorkbenchRecordPage($items, null, count($items), true);
    }

    public function recordHistory(string $scopeRef, string $structureId, string $recordId, string $actor, int $limit = 50): array
    {
        return [$this->readRecord($scopeRef, $structureId, $recordId, $actor)];
    }

    /** @param array<string, mixed> $values */
    private function record(string $structureId, string $scopeRef, string $id, int $revision, string $state, array $values, string $actor): StorageWorkbenchRecord
    {
        return new StorageWorkbenchRecord($structureId, $scopeRef, $id, $revision, 1, $state, $values,
            hash('sha256', json_encode($values, JSON_THROW_ON_ERROR)), 'create', '2026-11-26T00:00:00Z', $actor);
    }
}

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

final class DataWritesTranslator implements \Illuminate\Contracts\Translation\Translator
{
    /** @param array<string, string> $lines */
    public function __construct(private array $lines)
    {
    }

    public function get($key, array $replace = [], $locale = null)
    {
        $line = $this->lines[$key] ?? $key;
        foreach ($replace as $name => $value) {
            $line = str_replace(':' . $name, (string) $value, $line);
        }

        return $line;
    }

    public function choice($key, $number, array $replace = [], $locale = null)
    {
        return $this->get($key, $replace, $locale);
    }

    public function getLocale()
    {
        return 'ru';
    }

    public function setLocale($locale)
    {
    }
}

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$capsule->setAsGlobal();

$admin = 'user:admin_identity:1';
$site = new DataWritesSite();
$workbench = new DataWritesWorkbench();
$catalog = CapabilityCatalog::shipped();
$telephony = StorageDataWrites::capabilityIn($catalog, 'larena/telephony');
assert($telephony === 'larena.capability.telephony.base', 'an addon\'s storages are written under its base capability');
assert(StorageDataWrites::capabilityIn($catalog, 'larena/nothing-like-it') === null);
/** The section over a site with these limits on this day; «workbench.calls» plays a role of larena/telephony. */
$section = static function (array $limits, string $now) use ($site, $workbench, $catalog): array {
    $access = $site->access($limits, $now, static fn (): int => $workbench->count());
    $writes = new StorageDataWrites(static fn (): SiteDataAccess => $access, static fn (): int => $workbench->count(),
        static fn (string $scope, string $schema): ?string => $schema === 'workbench.calls' ? 'larena/telephony' : null,
        static fn (string $package): ?string => StorageDataWrites::capabilityIn($catalog, $package));
    $gateway = new StorageSectionGateway(new DataWritesAuthorizer(), new DataWritesScope(), $workbench, new DataWritesInspector(), null, $writes);

    return [$gateway, $writes, $access];
};
$create = static fn (StorageSectionGateway $gateway, string $structure, string $title): array
    => $gateway->dispatch($admin, null, 'record.create', ['structure_id' => $structure, 'values' => ['title' => $title]]);
$update = static function (StorageSectionGateway $gateway, string $structure, string $title) use ($workbench, $admin): array {
    $record = array_values($workbench->records[$structure])[0];

    return $gateway->dispatch($admin, null, 'record.update', ['structure_id' => $structure, 'record_id' => $record->recordId,
        'expected_revision' => $record->revision, 'values' => ['title' => $title]]);
};

// Without larena/licensing composed nothing is asked: the section writes as before.
$plain = new StorageSectionGateway(new DataWritesAuthorizer(), new DataWritesScope(), $workbench, new DataWritesInspector(), null, new StorageDataWrites());
assert($plain->dispatch($admin, null, 'structure.create', ['structure_id' => 'workbench.items', 'label' => 'Items',
    'fields' => [['key' => 'title', 'label' => 'Title', 'position' => 0, 'type' => 'string']]])['status'] === 'ok');
assert($plain->dispatch($admin, null, 'structure.create', ['structure_id' => 'workbench.calls', 'label' => 'Calls',
    'fields' => [['key' => 'title', 'label' => 'Title', 'position' => 0, 'type' => 'string']]])['status'] === 'ok');
assert(!(new StorageDataWrites())->active() && (new StorageDataWrites())->capability('scope:alpha', 'workbench.calls') === StorageDataWrites::CAPABILITY);

// 1. Over the plan's limit a new record is refused, in the section and before anything is written.
[$gateway, $writes] = $section(['storage.records' => 3], '2026-11-26T12:00:00+00:00');
assert($writes->active() && $writes->capability('scope:alpha', 'workbench.items') === StorageDataWrites::CAPABILITY
    && $writes->capability('scope:alpha', 'workbench.calls') === $telephony);
foreach (['One', 'Two', 'Three'] as $title) {
    assert($create($gateway, 'workbench.items', $title)['status'] === 'ok', 'within the limit: ' . $title);
}
$refused = $create($gateway, 'workbench.items', 'Four');
assert($refused['status'] === 'rejected' && $refused['reason_code'] === 'plan_limit_reached' && $workbench->count() === 3, 'at the limit one more is refused');
assert($refused['data_refusal'] === ['reason_code' => 'plan_limit_reached', 'used' => 3, 'allowed' => 3, 'grace_until' => null]);
// The page says it in licensing's words, with the plan's numbers; Storage's own when licensing has none.
$words = new DataWritesTranslator(['larena-licensing::licensing.data.plan_limit_reached' => 'Достигнут лимит тарифа (:allowed).']);
assert(StorageDataWrites::words($words, $refused['data_refusal']) === 'Достигнут лимит тарифа (3).');
$own = new DataWritesTranslator(['larena-storage::admin.section.notice_data_read_only' => 'Только чтение.']);
assert(StorageDataWrites::words($own, $refused['data_refusal']) === 'Только чтение.');
// At the limit editing is not refused.
assert($update($gateway, 'workbench.items', 'One again')['status'] === 'ok', 'at the limit a record can be edited');

// A CSV import that would go above the limit is refused whole; nothing is written.
$import = new StorageCsvImport($workbench, new DataWritesScope(), Capsule::connection(), null, null, $writes);
$csv = "Title\nFive\nSix\n";
$plan = $import->plan($admin, 'workbench.items', $csv, ['record.create' => true, 'record.update' => true]);
assert($plan['errors'] === [] && $plan['counts']['create'] === 2, json_encode($plan['errors'], JSON_THROW_ON_ERROR));
$applied = $import->apply($admin, 'workbench.items', $csv, $plan['digest'], ['record.create' => true, 'record.update' => true]);
assert($applied['status'] === 'rejected' && $applied['reason'] === StorageCsvImport::DATA_READ_ONLY
    && ($applied['data_refusal']['reason_code'] ?? null) === 'plan_limit_reached' && $workbench->count() === 3, 'an import above the limit writes nothing');
// A queued chunk reports each row the limit does not take by its line; the job stops before the next chunk.
[$gateway, $writes] = $section(['storage.records' => 4], '2026-11-26T12:00:00+00:00');
$import = new StorageCsvImport($workbench, new DataWritesScope(), Capsule::connection(), null, null, $writes);
$rows = [['line' => 2, 'action' => 'create', 'record_id' => null, 'revision' => null, 'values' => ['title' => 'Four']],
    ['line' => 3, 'action' => 'create', 'record_id' => null, 'revision' => null, 'values' => ['title' => 'Five']]];
$written = $import->applyRows('scope:alpha', 'workbench.items', $rows, $admin);
assert($written['create'] === 1 && $written['errors'] === [['line' => 3, 'column' => '', 'reason' => StorageCsvImport::DATA_READ_ONLY]]
    && $workbench->count() === 4, 'the row above the limit is refused by its line, the one within it is kept');
$stopped = null;
try {
    $import->assertDataWrite('scope:alpha', 'workbench.items', $admin, StorageDataWrites::CREATE);
} catch (RuntimeException $exception) {
    $stopped = StorageDataWrites::refusal($exception);
}
assert($stopped === 'plan_limit_reached', 'the queued import asks before each chunk');
$handler = (string) file_get_contents(__DIR__ . '/../../src/Admin/StorageImportJobHandler.php');
assert(str_contains($handler, '$this->import->assertDataWrite($scope, $structureId, $actor, $creates ? StorageDataWrites::CREATE : StorageDataWrites::EDIT)')
    && str_contains($handler, 'return $this->fail($actor, $ref, self::DATA_READ_ONLY, false);'));

// 2. A lower plan: the site has more than it allows. Within the grace period editing (and creating) goes on.
[$gateway] = $section(['storage.records' => 2], '2026-11-26T12:00:00+00:00');
assert($update($gateway, 'workbench.items', 'Within grace')['status'] === 'ok', 'within the grace period a record can be edited');
assert($create($gateway, 'workbench.items', 'Grace')['status'] === 'ok', 'within the grace period everything works');
// After it the data is read-only: editing and creating are refused, archiving goes on, so the site can come back.
[$gateway, , $access] = $section(['storage.records' => 2], '2026-12-28T12:00:00+00:00');
$late = $update($gateway, 'workbench.items', 'After grace');
assert($late['status'] === 'rejected' && $late['reason_code'] === 'plan_limit_exceeded', 'after the grace period editing is refused');
assert($create($gateway, 'workbench.items', 'After grace')['reason_code'] === 'plan_limit_exceeded');
$first = array_values($workbench->records['workbench.items'])[0];
assert($gateway->dispatch($admin, null, 'record.archive', ['structure_id' => 'workbench.items', 'record_id' => $first->recordId,
    'expected_revision' => $first->revision, 'confirmed' => true])['status'] === 'ok', 'after the grace period a record can still be archived');

// 3. Export stays available when the data is read-only: licensing allows it, and no export route takes the middleware.
assert($access->export(StorageDataWrites::CAPABILITY)->allowed && !$access->write(StorageDataWrites::CAPABILITY, SiteDataAccess::EDIT, StorageDataWrites::LIMIT)->allowed);
$routes = (string) file_get_contents(__DIR__ . '/../../routes/admin/storage-section.php');
assert(str_contains($routes, '$write = class_exists(StorageDataWrites::GUARD_CLASS) ? [StorageDataWrites::MIDDLEWARE] : [];'));
foreach (['dispatch', 'structure.dispatch', 'field-change.cancel', 'encryption.rotate', 'encryption.retry', 'import.preview', 'import.apply',
    'jobs.apply', 'sitepack.import.upload', 'sitepack.import.plan', 'sitepack.import.apply', 'sitepack.import.cancel', 'sitepack.import.retry'] as $name) {
    assert(str_contains($routes, "->name('" . $name . "')->middleware(\$write);"), 'a write route takes the data rules: ' . $name);
}
foreach (['jobs.export', 'sitepack.export', 'reveal', 'jobs.download', 'sitepack.download', 'records', 'index'] as $name) {
    assert(str_contains($routes, "->name('" . $name . "');"), 'an export or reading route does not: ' . $name);
}
assert(substr_count($routes, '->middleware($write)') === 13);

// 4. A removed addon: its storages refuse every write and keep their data; Storage's own storages go on.
[$gateway, , $access] = $section([], '2026-11-26T12:00:00+00:00');
assert($create($gateway, 'workbench.calls', 'Call one')['status'] === 'ok', 'while the addon is installed its storage takes records');
$site->installed = [];
$access->addonRemoved('larena/telephony', '1.4.0');
$kept = $workbench->count();
$removed = $create($gateway, 'workbench.calls', 'Call two');
assert($removed['status'] === 'rejected' && $removed['reason_code'] === 'addon_removed' && $workbench->count() === $kept, 'a removed addon\'s storage takes no new record');
assert($update($gateway, 'workbench.calls', 'Changed')['reason_code'] === 'addon_removed', 'nor a change of its records');
assert($gateway->dispatch($admin, null, 'structure.configure', ['structure_id' => 'workbench.calls', 'label' => 'Calls',
    'expected_version' => 1, 'fields' => []])['reason_code'] === 'addon_removed', 'nor a change of the storage itself');
assert($gateway->dispatch($admin, null, 'structure.unbind_role', ['structure_id' => 'workbench.calls'])['reason_code'] === 'addon_removed',
    'nor unbinding its role, which would make it Storage\'s');
assert(array_values($workbench->records['workbench.calls'])[0]->values['title'] === 'Call one', 'its data is kept');
assert($create($gateway, 'workbench.items', 'Mine')['status'] === 'ok', 'Storage\'s own storages are not touched');
$import = new StorageCsvImport($workbench, new DataWritesScope(), Capsule::connection(), null, null, $section([], '2026-11-26T12:00:00+00:00')[1]);
$written = $import->applyRows('scope:alpha', 'workbench.calls', [['line' => 2, 'action' => 'create', 'record_id' => null, 'revision' => null,
    'values' => ['title' => 'Imported']]], $admin);
assert($written['create'] === 0 && $written['errors'][0]['reason'] === StorageCsvImport::DATA_READ_ONLY, 'nor an import into it');
// Installed again (same or newer version): editing comes back on the same data.
$site->installed = ['larena/telephony'];
assert($access->addonInstalled('larena/telephony'));
assert($update($gateway, 'workbench.calls', 'Back')['status'] === 'ok', 'installed again, its storage is editable');

// The job handler stops with its own reason, said on the jobs page in both languages.
foreach (['ru', 'en'] as $locale) {
    $lang = require __DIR__ . '/../../resources/lang/' . $locale . '/admin.php';
    assert(is_string($lang['section']['notice_data_read_only'] ?? null) && is_string($lang['section']['import']['data_read_only'] ?? null)
        && is_string($lang['section']['import']['reasons']['data_read_only'] ?? null), $locale);
    $found = false;
    array_walk_recursive($lang, static function (mixed $value, string|int $key) use (&$found): void {
        $found = $found || $key === StorageImportJobHandler::DATA_READ_ONLY;
    });
    assert($found, $locale . ': ' . StorageImportJobHandler::DATA_READ_ONLY);
}

echo "Storage data writes (licensing matrices 20, 26): ok\n";
