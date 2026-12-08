<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;
use Larena\Storage\Contracts\StorageSitePackImportOptions;
use Larena\Storage\Contracts\StorageSitePackRun;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\FirstRun\StarterSite;
use Larena\Storage\Runtime\DatabaseLocalizedValues;
use Larena\Storage\Runtime\DatabaseReadContracts;
use Larena\Storage\SitePack\StorageSitePackRuns;
use Larena\Storage\SitePage\ArchivedSpaceMaintenance;
use Larena\Storage\SitePage\SitePageSpaces;
use Larena\Storage\SitePage\SitePageTree;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-scenario-demo-fixture.php';

// A SitePack import puts no page under a page of an archived space (larena-specs: an archived scope takes no write).
// «Добавить к страницам сайта» keeps the person's «blog» page and adds the pack's pages under it; the importer writes
// the tree's edges itself, not through DatabaseRecordRelations, so it asks the same rule (SitePageSpaces::
// whyNotWritable()). With «blog» an archived space the import fails with the rule's reason and nothing of it is left;
// once the space is restored the same pack is imported as ever.

/** @return array<string, ?string> the site pages: record id => parent */
function archivedSpacePackPages(Connection $connection): array
{
    $pages = [];
    foreach ($connection->table('larena_storage_records')->where('schema_id', StarterSite::SCHEMA_ID)->orderBy('record_id')->pluck('record_id') as $recordId) {
        $parent = $connection->table('larena_storage_record_relations')->where('relation_key', 'site_tree_parent')->where('from_record_id', $recordId)->value('to_record_id');
        $pages[(string) $recordId] = $parent === null ? null : (string) $parent;
    }

    return $pages;
}

$installation = scenarioDemoInstallation();
try {
    $connection = $installation['connection'];
    (require __DIR__ . '/../../vendor/larena/core/database/migrations/platform/2026_12_01_000001_add_space_reading_to_larena_core_scopes_table.php')->up();
    $admin = SCENARIO_DEMO_ADMIN;
    $blog = scenarioDemoCreatePage($installation, ['slug' => 'blog', 'title' => 'Мой блог', 'order_index' => 1, 'target' => '/blog'])->recordId;
    $scopes = new DatabaseScopeRegistry($connection);
    $tree = new SitePageTree($connection, new DatabaseReadContracts($connection, new DatabaseLocalizedValues($connection)));
    // The rule as the application composes it, given to the import as the provider gives it.
    // The rule, and the audit of the rollback that writes past it, as the application composes them.
    $events = $installation['runtime']['events'];
    $maintenance = new ArchivedSpaceMaintenance(
        static fn (string $schemaId, ?array $recordIds): array => (new SitePageSpaces($tree, $scopes))->archivedSpacesOf($schemaId, $recordIds), $events);
    $rule = static fn (string $schemaId, string ...$recordIds): ?string => (new SitePageSpaces($tree, $scopes))->whyNotWritable($schemaId, ...$recordIds);
    $sitePack = ($installation['runtime']['sitePack'])([
        'siteLocales' => static fn (string $siteRef): array => ['ru', 'en'],
        'whyNotWritable' => $rule,
        'archivedSpaces' => $maintenance,
    ]);
    $space = ScopeRef::parse(SitePageSpaces::scopeRefOf($blog));
    $scopes->create($space, 'Blog', 'actor:installer', ScopeRef::parse(SCENARIO_DEMO_SITE));
    $pack = scenarioDemoPackPath('blog');
    $adding = new StorageSitePackImportOptions(addMissing: true);

    // ===== «blog» is an archived space: the import is refused by the rule's reason, and nothing is left. =====
    $scopes->archive($space, $admin);
    $before = archivedSpacePackPages($connection);
    $planned = sitePackImportPlan($sitePack, SCENARIO_DEMO_SCOPE, $pack, $admin, $adding);
    $refused = null;
    try {
        sitePackImportApply($sitePack, $planned, $admin);
    } catch (StorageRejected $rejected) {
        $refused = $rejected->reasonCode;
    }
    storageViewExpect($refused === SitePageSpaces::ARCHIVED, 'the import put pages under a page of an archived space: ' . json_encode($refused));
    $failed = $connection->table(StorageSitePackRuns::TABLE)->where('run_ref', $planned->runRef)->first(['state', 'reason']);
    storageViewExpect($failed !== null && $failed->state === StorageSitePackRun::STATE_FAILED && $failed->reason === SitePageSpaces::ARCHIVED,
        'the refused import does not say why: ' . json_encode($failed));
    storageViewExpect(archivedSpacePackPages($connection) === $before, 'the refused import left pages or edges: ' . json_encode(archivedSpacePackPages($connection)));

    // The records taken back never lay in the archived space (their edges were refused): the audit names no space.
    storageViewExpect($events->of(ArchivedSpaceMaintenance::EVENT) === [], 'a rollback that removed nothing of an archived space says it did');

    // ===== The space is archived while the import runs: its first page is already under «blog» when the second is
    // refused. The rollback removes a record of an archived space — past the rule — and says so in the audit. =====
    $scopes->restore($space, $admin);
    $archivedOnTheWay = false;
    $midway = ($installation['runtime']['sitePack'])([
        'siteLocales' => static fn (string $siteRef): array => ['ru', 'en'],
        'whyNotWritable' => $rule,
        'archivedSpaces' => $maintenance,
        // One edge a step: the first page is kept under «blog» before the second is asked.
        'importChunk' => 1,
    ]);
    $planned = sitePackImportPlan($midway, SCENARIO_DEMO_SCOPE, $pack, $admin, $adding);
    $midway->apply($planned->runRef, (string) $planned->planDigest, $admin, null, false);
    $refused = null;
    try {
        // Between the steps of the run, as the job's heartbeat: the site's administrator archives the space.
        $midway->process($planned->runRef, static function () use ($connection, $scopes, $space, $admin, $blog, $before, &$archivedOnTheWay): void {
            if (!$archivedOnTheWay && $connection->table('larena_storage_record_relations')->where('relation_key', 'site_tree_parent')->where('to_record_id', $blog)
                ->whereNotIn('from_record_id', array_keys($before))->exists()) {
                $scopes->archive($space, $admin);
                $archivedOnTheWay = true;
            }
        });
    } catch (StorageRejected $rejected) {
        $refused = $rejected->reasonCode;
    }
    storageViewExpect($archivedOnTheWay && $refused === SitePageSpaces::ARCHIVED, 'the import went on into a space archived on the way: ' . json_encode($refused));
    storageViewExpect(archivedSpacePackPages($connection) === $before, 'the rollback left pages or edges: ' . json_encode(archivedSpacePackPages($connection)));
    $said = $events->of(ArchivedSpaceMaintenance::EVENT);
    storageViewExpect(count($said) === 1 && $said[0]->actor === $admin && $said[0]->subject === 'storage-schema:' . StarterSite::SCHEMA_ID
        && $said[0]->payload['operation'] === ArchivedSpaceMaintenance::IMPORT_ROLLBACK && $said[0]->payload['archived_spaces'] === [$space->toString()]
        && $said[0]->payload['run_ref'] === $planned->runRef, 'the rollback in an archived space is not in the audit: ' . json_encode(array_map(static fn ($event): array => $event->payload, $said)));

    // ===== The space is restored: the same pack is imported as ever, under the person's «blog». =====
    $scopes->restore($space, $admin);
    $done = sitePackImportApply($sitePack, sitePackImportPlan($sitePack, SCENARIO_DEMO_SCOPE, $pack, $admin, $adding), $admin);
    $after = archivedSpacePackPages($connection);
    $added = array_diff_key($after, $before);
    storageViewExpect($done->isDone() && count($added) === 2 && array_values(array_unique($added)) === [$blog] && array_intersect_key($after, $before) === $before,
        'the import into a restored space did not add the pages under «blog»: ' . json_encode($after));
} finally {
    scenarioDemoDrop($installation);
}

echo "Storage SitePack archived space passed.\n";
