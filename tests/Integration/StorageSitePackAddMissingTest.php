<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Larena\Storage\Admin\Http\Controllers\StorageSitePackImportController;
use Larena\Storage\Admin\StorageSitePackImports;
use Larena\Storage\Console\Commands\StorageSitePackImportCommand;
use Larena\Storage\Contracts\StorageSitePack;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\FirstRun\SitePagesStorage;
use Larena\Storage\FirstRun\StarterSite;
use Larena\Storage\Runtime\StorageScopeRefs;
use Larena\Storage\SitePack\StorageSitePackPlanner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-scenario-demo-fixture.php';

// «Добавить к страницам сайта»: a person's import of a pack of the site pages into a site that has pages
// (StorageSitePackImportOptions `addMissing`), from the command (`--add-missing`) and the admin page (`add_missing`):
// - without it the person's import is the strict restore: a used site is refused (storage_sitepack_site_pages_not_empty);
// - with it the plan has no errors, the person's pages stay exactly as they are (values, address, parent, revision,
//   publication), the pages the site does not have are added as drafts;
// - `--add-missing` does not go with `--copy`; it needs the same import right as any import;
// - the admin form's `add_missing` reaches Storage (and wins over a copy) and plans without errors on a used site.

$admin = SCENARIO_DEMO_ADMIN;
$installations = [];

/** @return array<string, array{slug: mixed, title: mixed, parent: ?string, revision: int, values: mixed}> the site pages by record id */
function addMissingPages(Connection $connection): array
{
    $pages = [];
    foreach ($connection->table('larena_storage_records')->where('schema_id', StarterSite::SCHEMA_ID)->orderBy('record_id')->get() as $head) {
        $values = json_decode((string) $connection->table('larena_storage_record_versions')->where('schema_id', StarterSite::SCHEMA_ID)
            ->where('record_id', $head->record_id)->where('revision', $head->current_revision)->value('values_json'), true);
        $pages[(string) $head->record_id] = [
            'slug' => $values['slug'] ?? null,
            'title' => $values['title'] ?? null,
            'parent' => ($parent = $connection->table('larena_storage_record_relations')->where('relation_key', 'site_tree_parent')
                ->where('from_record_id', $head->record_id)->value('to_record_id')) === null ? null : (string) $parent,
            'revision' => (int) $head->current_revision,
            'values' => $values,
        ];
    }

    return $pages;
}

/** @return array{0: int, 1: string} the command's exit status and what it printed */
function addMissingCommand(StorageSitePack $sitePack, array $input): array
{
    $container = new class extends Container {
        public function runningUnitTests(): bool
        {
            return true;
        }
    };
    $container->instance(StorageSitePack::class, $sitePack);
    $container->instance(StorageScopeRefs::class, new StorageScopeRefs());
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
    $command = new StorageSitePackImportCommand();
    $command->setLaravel($container);
    $output = new BufferedOutput();
    $arguments = new ArrayInput($input);
    $arguments->setInteractive(false);
    $status = $command->run($arguments, $output);

    return [$status, $output->fetch()];
}

/** A site in use: the person changed Home, made their own «blog» page and a published «about». @return array<string, mixed> */
function addMissingUsedSite(array &$installations): array
{
    $site = $installations[] = scenarioDemoInstallation();
    $homeId = (string) $site['connection']->table('larena_storage_records')->where('schema_id', StarterSite::SCHEMA_ID)->value('record_id');
    scenarioDemoUpdatePage($site, $site['runtime']['workbench']->readRecord(SCENARIO_DEMO_SCOPE, SitePagesStorage::STRUCTURE_ID, $homeId, SCENARIO_DEMO_ADMIN), ['title' => 'Мой сайт']);
    $mine = scenarioDemoCreatePage($site, ['slug' => 'blog', 'title' => 'Мой блог', 'order_index' => 1, 'target' => '/blog']);
    $about = scenarioDemoCreatePage($site, ['slug' => 'about', 'title' => 'О нас', 'order_index' => 2, 'target' => '/about']);
    $site['runtime']['publication']->publish(StarterSite::SCHEMA_ID, $about->recordId, SCENARIO_DEMO_SITE, 'ru', $about->revision, SCENARIO_DEMO_ADMIN);

    return $site + ['home' => $homeId, 'blog' => $mine->recordId, 'about' => $about->recordId];
}

/** @return list<array<string, mixed>> */
function addMissingPublication(Connection $connection): array
{
    return $connection->table('larena_storage_publication_states')->orderBy('record_id')->get()->map(static fn ($row): array => (array) $row)->all();
}

try {
    $pack = scenarioDemoPackPath('blog');

    // ===== The command: without --add-missing a used site is refused, nothing written. =====
    $site = addMissingUsedSite($installations);
    $connection = $site['connection'];
    $before = addMissingPages($connection);
    $publishedBefore = addMissingPublication($connection);
    [$status, $printed] = addMissingCommand($site['sitePack'], ['archive' => $pack, '--scope' => SCENARIO_DEMO_SCOPE, '--actor' => $admin, '--sync' => true]);
    storageViewExpect($status === Command::FAILURE && str_contains($printed, StorageSitePackPlanner::SITE_PAGES_NOT_EMPTY) && addMissingPages($connection) === $before,
        'the strict restore went into a used site: ' . $printed);

    // --add-missing with --copy is refused before anything is read.
    [$status, $printed] = addMissingCommand($site['sitePack'], ['archive' => $pack, '--scope' => SCENARIO_DEMO_SCOPE, '--actor' => $admin, '--add-missing' => true, '--copy' => true]);
    storageViewExpect($status === Command::INVALID && str_contains($printed, '--add-missing') && str_contains($printed, '--copy'), '--add-missing went with --copy: ' . $printed);

    // The same import right as any import: a person without it is refused.
    [$status, $printed] = addMissingCommand($site['sitePack'], ['archive' => $pack, '--scope' => SCENARIO_DEMO_SCOPE, '--actor' => 'user:stranger:9', '--add-missing' => true, '--sync' => true]);
    storageViewExpect($status === Command::FAILURE && str_contains($printed, 'storage_sitepack_import_denied') && addMissingPages($connection) === $before,
        '--add-missing skipped the import right: ' . $printed);

    // --plan-only: the plan has no errors and keeps the person's Home and blog.
    [$status, $printed] = addMissingCommand($site['sitePack'], ['archive' => $pack, '--scope' => SCENARIO_DEMO_SCOPE, '--actor' => $admin, '--add-missing' => true, '--plan-only' => true]);
    $summary = json_decode(trim($printed), true);
    storageViewExpect($status === Command::SUCCESS && is_array($summary) && ($summary['plan']['errors'] ?? null) === [] && ($summary['plan']['records']['skip'] ?? null) === 2
        && ($summary['plan']['options']['add_missing'] ?? null) === true && addMissingPages($connection) === $before, 'the --add-missing plan is off: ' . $printed);

    // --sync: the missing pages are added, the person's pages are as they were.
    [$status, $printed] = addMissingCommand($site['sitePack'], ['archive' => $pack, '--scope' => SCENARIO_DEMO_SCOPE, '--actor' => $admin, '--add-missing' => true, '--sync' => true]);
    $receipt = json_decode(trim($printed), true);
    storageViewExpect($status === Command::SUCCESS && is_array($receipt) && ($receipt['state'] ?? null) === 'done' && ($receipt['counts']['records'] ?? null) === 2
        && ($receipt['counts']['records_skipped'] ?? null) === 2, 'the --add-missing import did not end: ' . $printed);
    $after = addMissingPages($connection);
    foreach ($before as $id => $page) {
        storageViewExpect(($after[$id] ?? null) === $page, 'the person\'s page ' . $page['slug'] . ' changed: ' . json_encode([$page, $after[$id] ?? null]));
    }
    $added = array_diff_key($after, $before);
    $addedSlugs = array_column($added, 'slug');
    sort($addedSlugs);
    storageViewExpect($addedSlugs === ['first-post', 'how-we-work'] && array_values(array_unique(array_column($added, 'parent'))) === [$site['blog']],
        'the missing pages are not added under the person\'s blog: ' . json_encode($added));
    storageViewExpect(addMissingPublication($connection) === $publishedBefore, 'the import published or changed a publication');
    $audit = $site['runtime']['events']->of('storage.sitepack.imported');
    storageViewExpect(count($audit) === 1 && ($audit[0]->payload['add_missing'] ?? null) === true && ($audit[0]->payload['records_skipped'] ?? null) === 2,
        'the import is not audited as adding: ' . json_encode($audit[0]->payload ?? null));

    // Again: nothing more is added.
    [$status, $printed] = addMissingCommand($site['sitePack'], ['archive' => $pack, '--scope' => SCENARIO_DEMO_SCOPE, '--actor' => $admin, '--add-missing' => true, '--sync' => true]);
    storageViewExpect($status === Command::SUCCESS && addMissingPages($connection) === $after, 'importing again added or changed pages: ' . $printed);

    // ===== The admin form: «Добавить к страницам сайта» reaches Storage and plans a used site without errors. =====
    $choices = StorageSitePackImportController::choices(Request::create('/admin/storage/sitepack/import/x/plan', 'POST', ['add_missing' => '1', 'copy' => '1']));
    storageViewExpect($choices['add_missing'] === true && $choices['copy'] === false, 'the form\'s add_missing is lost or goes with a copy: ' . json_encode($choices));
    storageViewExpect(StorageSitePackImportController::choices(Request::create('/x', 'POST', []))['add_missing'] === false, 'add_missing is on without the tick');

    $used = addMissingUsedSite($installations);
    $usedBefore = addMissingPages($used['connection']);
    $imports = new StorageSitePackImports($used['sitePack']);
    $run = $used['sitePack']->receive(SCENARIO_DEMO_SCOPE, $pack, $admin);
    $strict = $imports->plan($admin, $run->runRef, StorageSitePackImportController::choices(Request::create('/x', 'POST', ['publication' => 'draft'])));
    $strictCodes = array_column($strict['run']['plan']['errors'] ?? [], 'code');
    storageViewExpect($strictCodes === [StorageSitePackPlanner::SITE_PAGES_NOT_EMPTY], 'the form without the tick did not refuse a used site: ' . json_encode($strict));
    $adding = $imports->plan($admin, $run->runRef, StorageSitePackImportController::choices(Request::create('/x', 'POST', ['publication' => 'draft', 'add_missing' => '1'])));
    $plan = $adding['run']['plan'] ?? null;
    storageViewExpect(is_array($plan) && ($plan['errors'] ?? null) === [] && ($plan['options']['add_missing'] ?? null) === true && ($plan['records']['skip'] ?? null) === 2
        && ($plan['structure']['merge'] ?? null) === true, 'the form with the tick did not plan the used site: ' . json_encode($adding));
    $planned = $used['sitePack']->run($run->runRef, $admin);
    $done = sitePackImportApply($used['sitePack'], $planned, $admin);
    $usedAfter = addMissingPages($used['connection']);
    storageViewExpect($done->isDone() && count($usedAfter) === count($usedBefore) + 2 && array_intersect_key($usedAfter, $usedBefore) === $usedBefore,
        'the form\'s import changed the person\'s pages or added the wrong ones: ' . json_encode($usedAfter));
} catch (StorageRejected $exception) {
    throw new RuntimeException('refused: ' . $exception->reasonCode, 0, $exception);
} finally {
    foreach ($installations as $installation) {
        scenarioDemoDrop($installation);
    }
}

echo "Storage SitePack add missing passed.\n";
