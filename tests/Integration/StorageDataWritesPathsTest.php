<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Larena\Licensing\Site\SiteDataAccess;
use Larena\Storage\Console\Commands\StorageDemoCommand;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Contracts\StorageSitePackRun;
use Larena\Storage\Demo\StorageDemoData;
use Larena\Storage\Licensing\StorageDataWrites;
use Larena\Storage\Runtime\StorageScopeRefs;
use Larena\Storage\SitePack\DatabaseStorageSitePack;
use Larena\Storage\SitePack\StorageSitePackExporter;
use Larena\Storage\View\SqliteStorageViewDdl;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-sitepack-import-fixture.php';
require_once __DIR__ . '/../Support/storage-data-writes-site.php';

// Matrix 26 on every write path (larena-specs docs/architecture/larena-licensing-updates-purchase.md §16): the plan's
// `storage.records` limit is asked where every record is written (VersionedStorage), so the workbench, REST, the demo
// command, a SitePack import, solutions and jobs all stop at it, not only the admin section. Bulk writes (the demo, a
// SitePack import) are refused whole before their first record. `site:main` names the scope its `scope:` alias names.

$opened = storageViewQueueOpen();
$connection = $opened['connection'];
$scratch = sys_get_temp_dir() . '/larena-storage-data-writes-paths-' . bin2hex(random_bytes(6));
$site = new DataWritesSite();
try {
    sitePackImportInstall($connection);
    $admin = 'user:admin_identity:1';
    $alpha = 'scope:tenant-alpha';
    $beta = 'scope:tenant-beta';
    /** @var SiteDataAccess|null $current the site's data rules now; null: larena/licensing not installed */
    $current = null;
    $count = static fn (): int => StorageDataWrites::countRecords($connection);
    $writes = new StorageDataWrites(static function () use (&$current): ?SiteDataAccess {
        return $current;
    }, $count);
    $runtime = sitePackImportRuntime($connection, new SqliteStorageViewDdl($connection), [$admin => []], [$admin], dataWrites: $writes);
    $workbench = $runtime['workbench'];
    $storage = $runtime['storage'];
    $sitePack = ($runtime['sitePack'])();
    StorageSitePackExporter::directory($scratch);
    $licence = static function (int $allowed, string $now) use (&$current, $site, $count): void {
        $current = $site->access([StorageDataWrites::LIMIT => $allowed], $now, $count);
    };
    $refusal = static function (Closure $write): ?string {
        try {
            $write();
        } catch (Throwable $exception) {
            return StorageDataWrites::refusal($exception) ?? ('other: ' . get_class($exception) . ' ' . $exception->getMessage());
        }

        return null;
    };
    $demo = new StorageDemoData($workbench, null, $writes);
    $scopes = new StorageScopeRefs(static fn (string $reference): ?string => $reference === 'site:main' ? $alpha : null);
    $command = static function (array $options) use ($demo, $scopes): array {
        $container = new class extends Container {
            public function runningUnitTests(): bool
            {
                return true;
            }
        };
        $container->instance(StorageDemoData::class, $demo);
        $container->instance(StorageScopeRefs::class, $scopes);
        $container->instance(ExceptionHandler::class, new class implements ExceptionHandler {
            public function report(Throwable $e): void
            {
                throw $e;
            }

            public function shouldReport(Throwable $e): bool
            {
                return true;
            }

            public function render($request, Throwable $e): never
            {
                throw $e;
            }

            public function renderForConsole($output, Throwable $e): void
            {
                throw $e;
            }
        });
        $run = new StorageDemoCommand();
        $run->setLaravel($container);
        $output = new BufferedOutput();
        $input = new ArrayInput($options + ['--actor' => 'user:admin_identity:1', '--json' => true]);
        $input->setInteractive(false);
        $status = $run->run($input, $output);

        return [$status, json_decode(trim($output->fetch()), true, 512, JSON_THROW_ON_ERROR)];
    };

    // Without larena/licensing every write goes as before. The demo takes site:main for its scope: alias.
    $workbench->createStructure($alpha, ['structure_id' => 'workbench.items', 'label' => 'Items', 'fields' => [
        storageViewField('title', 10, 'string', ['max_length' => 200], true),
    ]], $admin);
    $items = [];
    foreach (['One', 'Two', 'Three'] as $title) {
        $items[$title] = $workbench->createRecord($alpha, 'workbench.items', ['title' => $title], $admin);
    }
    $exported = $sitePack->run($sitePack->startExport($alpha, 'workbench.items', $admin, null, false)->runRef, $admin);
    storageViewExpect($exported->state === StorageSitePackRun::STATE_DONE, 'the export is off: ' . json_encode($exported->toArray()));
    $pack = $scratch . '/items.sitepack.zip';
    copy($sitePack->archive($exported->runRef, $admin)->path, $pack);
    [$status, $receipt] = $command(['--scope' => 'site:main', '--records' => 3]);
    storageViewExpect($status === 0 && $receipt['status'] === 'ready' && $receipt['scope_ref'] === $alpha && $receipt['created_records'] === 3,
        'site:main is accepted by the demo: ' . json_encode($receipt));
    [$status, $receipt] = $command(['--scope' => 'site:nowhere', '--records' => 3]);
    storageViewExpect($status !== 0 && $receipt['reason_code'] === 'storage_workbench_scope_ref_invalid', 'an unknown site stays refused: ' . json_encode($receipt));
    $total = $count();
    storageViewExpect($total === 13, 'three items, seven sections and three demo records: ' . $total);
    $schema = $workbench->readStructure($alpha, 'workbench.items', $admin)->schema;

    // 1. Exactly at the limit: one more record is refused on every path, editing goes on.
    $licence(13, '2026-11-26T12:00:00+00:00');
    storageViewExpect($refusal(static fn () => $workbench->createRecord($alpha, 'workbench.items', ['title' => 'Four'], $admin)) === 'plan_limit_reached',
        'the workbench (REST, solutions, jobs) refuses a record at the limit');
    storageViewExpect($refusal(static fn () => $storage->create('workbench.record:' . bin2hex(random_bytes(16)), $schema,
        ['title' => 'Raw', 'larena_scope_ref' => $alpha, 'larena_record_state' => 'active'], $admin)) === 'plan_limit_reached',
        'the storage itself refuses it below the workbench');
    $items['One'] = $workbench->updateRecord($alpha, 'workbench.items', $items['One']->recordId, $items['One']->revision, ['title' => 'One edited'], $admin);
    storageViewExpect($items['One']->revision === 2, 'at the limit a record is edited');
    [$status, $receipt] = $command(['--scope' => 'site:main', '--records' => 5]);
    storageViewExpect($status !== 0 && $receipt['status'] === 'refused' && $receipt['reason_code'] === 'plan_limit_reached' && $count() === 13,
        'the demo that does not fit is refused whole: ' . json_encode($receipt));
    $planned = sitePackImportPlan($sitePack, $beta, $pack, $admin);
    storageViewExpect($planned->plan !== null && $planned->plan->ok() && DatabaseStorageSitePack::plannedCreations($planned->plan->records) === 3,
        'the import plans three new records: ' . json_encode($planned->plan?->records));
    $applied = $refusal(static fn () => $sitePack->apply($planned->runRef, (string) $planned->planDigest, $admin, null, false));
    storageViewExpect($applied === 'plan_limit_reached'
        && $count() === 13 && !isset(sitePackImportStructures($connection, $beta)['workbench.items'])
        && $sitePack->run($planned->runRef, $admin)->phase === StorageSitePackRun::PHASE_PLANNED,
        'a SitePack import that does not fit is refused before its first record');
    storageViewExpect($count() === $total, 'nothing was written at the limit');

    // 2. A lower plan: one record above it. Within the grace period editing goes on.
    $licence(12, '2026-11-26T12:00:00+00:00');
    $items['Two'] = $workbench->updateRecord($alpha, 'workbench.items', $items['Two']->recordId, $items['Two']->revision, ['title' => 'Two in grace'], $admin);
    storageViewExpect($items['Two']->revision === 2, 'within the grace period a record is edited');

    // 3. After the grace period: creating and editing are refused everywhere, archiving and purging go on.
    $licence(12, '2026-12-28T12:00:00+00:00');
    storageViewExpect($refusal(static fn () => $workbench->createRecord($alpha, 'workbench.items', ['title' => 'Late'], $admin)) === 'plan_limit_exceeded',
        'after the grace period a new record is refused');
    storageViewExpect($refusal(static fn () => $workbench->updateRecord($alpha, 'workbench.items', $items['Three']->recordId, $items['Three']->revision,
        ['title' => 'Late edit'], $admin)) === 'plan_limit_exceeded', 'after the grace period editing is refused');
    [$status, $receipt] = $command(['--scope' => 'site:main', '--records' => 10]);
    storageViewExpect($status !== 0 && $receipt['status'] === 'refused' && $receipt['reason_code'] === 'plan_limit_exceeded' && $count() === 13,
        'the demo command over the limit after grace is refused, the count unchanged: ' . json_encode($receipt));
    $planned = sitePackImportPlan($sitePack, $beta, $pack, $admin);
    storageViewExpect($refusal(static fn () => $sitePack->apply($planned->runRef, (string) $planned->planDigest, $admin, null, false)) === 'plan_limit_exceeded'
        && $count() === 13, 'a SitePack import over the limit after grace is refused');
    $archived = $workbench->archiveRecord($alpha, 'workbench.items', $items['Three']->recordId, $items['Three']->revision, $admin);
    storageViewExpect($archived->state === 'archived' && $count() === 13, 'an archived record still counts');
    storageViewExpect($refusal(static fn () => $workbench->restoreRecord($alpha, 'workbench.items', $archived->recordId, $archived->revision, $admin)) === 'plan_limit_exceeded',
        'restoring is a change and is refused after the grace period');
    $workbench->purgeRecords($alpha, 'workbench.items', [$archived->recordId => $archived->revision], $admin);
    storageViewExpect($count() === 12, 'purging brings the site back within the limit');
    // Within the limit again: editing comes back, a new record is still refused at the limit.
    $items['One'] = $workbench->updateRecord($alpha, 'workbench.items', $items['One']->recordId, $items['One']->revision, ['title' => 'One back'], $admin);
    storageViewExpect($refusal(static fn () => $workbench->createRecord($alpha, 'workbench.items', ['title' => 'Again'], $admin)) === 'plan_limit_reached',
        'back at the limit one more is refused');

    // Scope references: a scope: one stays, a site one is resolved, an unknown one is left for the caller to refuse.
    storageViewExpect($scopes->dataRef('scope:main') === 'scope:main' && $scopes->dataRef(' site:main ') === $alpha
        && $scopes->dataRef('site:nowhere') === 'site:nowhere' && (new StorageScopeRefs())->dataRef('site:main') === 'site:main', 'the scope references are off');
    storageViewExpect(DatabaseStorageSitePack::plannedCreations(['total' => 5, 'skip' => 1, 'replaced' => 1]) === 3
        && DatabaseStorageSitePack::plannedCreations([]) === 0, 'the planned creations are off');
} finally {
    foreach (glob($scratch . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($scratch);
    @unlink($opened['path']);
}

echo "Storage data writes on every path (matrix 26): ok\n";
