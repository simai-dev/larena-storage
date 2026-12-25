<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Larena\Core\Plane\DatabasePlaneRegistry;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Starter\ScopeBaselineInstaller;
use Larena\Storage\Contracts\StorageSitePackImportOptions;
use Larena\Storage\Contracts\RelationDescriptor;
use Larena\Storage\Enums\RelationDeletePolicy;
use Larena\Storage\Enums\RelationKind;
use Larena\Storage\FirstRun\SitePagesStorage;
use Larena\Storage\FirstRun\StarterSite;
use Larena\Storage\Runtime\DatabaseRecordRelations;
use Larena\Storage\Runtime\StarterStructureRoles;
use Larena\Storage\SitePack\DatabaseStorageSitePack;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-sitepack-import-fixture.php';

// The edges of a pack come in the order of the depths it names. A pack may name them from the bottom up (written while
// the paths of a branch did not follow its top page): the branch is the same wherever its edges started.

const TREE_ORDER_PACK_ADMIN = 'user:admin_identity:1';
const TREE_ORDER_PACK_SCOPE = 'scope:main';

/**
 * One installation on its own SQLite file: the SitePack runtime, the starter site and the site pages storage.
 *
 * @return array{connection: Connection, runtime: array<string, mixed>, sitePack: DatabaseStorageSitePack, starter: StarterSite, pages: SitePagesStorage, path: string}
 */
function treeOrderPackInstallation(bool $starter = true, bool $adopt = true): array
{
    $path = tempnam(sys_get_temp_dir(), 'larena-storage-sitepack-pages-');
    if (!is_string($path)) {
        throw new RuntimeException('storage_sitepack_pages_tempfile_failed');
    }
    $container = new Container();
    $capsule = new Capsule($container);
    $capsule->addConnection(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
    $capsule->setAsGlobal();
    $connection = $capsule->getConnection();
    $connection->setTransactionManager(new DatabaseTransactionsManager());
    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $connection->getSchemaBuilder());
    Facade::clearResolvedInstances();
    Schema::swap($connection->getSchemaBuilder());
    sitePackImportInstall($connection);
    $core = __DIR__ . '/../../vendor/larena/core/database/migrations/platform';
    foreach ([
        $core . '/2026_09_24_000001_create_larena_core_scopes_table.php',
        $core . '/2026_09_24_000002_create_larena_core_planes_table.php',
        $core . '/2026_09_24_000003_create_larena_core_plane_nodes_table.php',
        $core . '/2026_10_12_000004_add_legacy_ref_to_larena_core_scopes_table.php',
        __DIR__ . '/../../database/migrations/2026_10_29_000001_add_larena_storage_workbench_structure_adoption.php',
    ] as $file) {
        (require $file)->up();
    }
    $admin = TREE_ORDER_PACK_ADMIN;
    $runtime = sitePackImportRuntime($connection, new SqliteStorageViewDdl($connection), [$admin => []], [$admin]);
    $roles = $runtime['roles'];
    $scopes = new DatabaseScopeRegistry($connection);
    $starterSite = new StarterSite($connection, $runtime['storage'], $roles, new StarterStructureRoles($roles),
        new ScopeBaselineInstaller($connection, $scopes, new DatabasePlaneRegistry($connection, $scopes)));
    $pages = new SitePagesStorage($connection, $runtime['workbench'], static fn (string $actor): string => TREE_ORDER_PACK_SCOPE);
    if ($starter) {
        $starterSite->apply($admin, 'Site', 'en');
        if ($adopt) {
            $pages->adopt($admin);
        }
    }

    return ['connection' => $connection, 'runtime' => $runtime, 'sitePack' => ($runtime['sitePack'])(), 'starter' => $starterSite, 'pages' => $pages, 'path' => $path];
}

$files = [];
$pack = (string) tempnam(sys_get_temp_dir(), 'larena-storage-tree-order-');
$admin = TREE_ORDER_PACK_ADMIN;
try {
    $places = static function (Connection $connection): array {
        $slugs = [];
        $rows = [];
        foreach ($connection->table('larena_storage_record_relations')->where('relation_key', 'site_tree_parent')->get() as $row) {
            $rows[(string) $row->from_record_id] = [(string) $row->path, (int) $row->depth];
        }
        foreach ($connection->table('larena_storage_records')->where('schema_id', StarterSite::SCHEMA_ID)->get(['record_id', 'owner_ref']) as $record) {
            $slugs[(string) $record->record_id] = substr((string) $record->owner_ref, strlen('site.pages:'));
        }
        $named = [];
        foreach ($rows as $id => [$path, $depth]) {
            $named[$slugs[$id]] = strtr($path, $slugs) . ' ' . $depth;
        }
        ksort($named);

        return $named;
    };
    $right = ['four' => 'one/two/three/four 4', 'three' => 'one/two/three 3', 'two' => 'one/two 2'];
    foreach (['from the top' => [2, 3, 4], 'from the bottom' => [4, 3, 2], 'the middle last' => [2, 4, 3]] as $order => $depths) {
        $source = treeOrderPackInstallation();
        $files[] = $source['path'];
        $workbench = $source['runtime']['workbench'];
        $ids = [];
        foreach (['one', 'two', 'three', 'four'] as $index => $slug) {
            $ids[$slug] = $workbench->createRecord(TREE_ORDER_PACK_SCOPE, SitePagesStorage::STRUCTURE_ID,
                ['slug' => $slug, 'title' => $slug, 'order_index' => $index, 'target' => '/' . $slug], $admin)->recordId;
        }
        $tree = new RelationDescriptor(relationKey: 'site_tree_parent', kind: RelationKind::TreeParent, deletePolicy: RelationDeletePolicy::Restrict, targetRoleCode: 'site_node');
        $relations = new DatabaseRecordRelations($source['connection']);
        foreach ([['two', 'one'], ['three', 'two'], ['four', 'three']] as $index => [$child, $parent]) {
            $relations->define($tree, StarterSite::SCHEMA_ID, $ids[$child], $ids[$parent], $admin);
            $source['connection']->table('larena_storage_record_relations')->where('from_record_id', $ids[$child])->update(['depth' => $depths[$index]]);
        }
        $run = $source['sitePack']->startExport(TREE_ORDER_PACK_SCOPE, SitePagesStorage::STRUCTURE_ID, $admin, null, false);
        $run = $source['sitePack']->run($run->runRef, $admin);
        storageViewExpect($run->isDone(), 'the export did not end: ' . json_encode($run->toArray()));
        copy($source['sitePack']->archive($run->runRef, $admin)->path, $pack);

        $target = treeOrderPackInstallation();
        $files[] = $target['path'];
        $done = sitePackImportApply($target['sitePack'], sitePackImportPlan($target['sitePack'], TREE_ORDER_PACK_SCOPE, $pack, $admin,
            new StorageSitePackImportOptions(null, null, StorageSitePackImportOptions::PUBLICATION_KEEP)), $admin);
        storageViewExpect($done->isDone() && ($done->counts['relations'] ?? null) === 3, $order . ': the import did not end: ' . json_encode($done->toArray()));
        storageViewExpect($places($target['connection']) === $right, $order . ': ' . json_encode($places($target['connection'])));
    }
    echo "Storage SitePack tree order passed.\n";
} finally {
    foreach ([...$files, $pack] as $file) {
        @unlink($file);
    }
}
