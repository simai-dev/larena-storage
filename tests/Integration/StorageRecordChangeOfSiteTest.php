<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Facade;
use Larena\Storage\Contracts\StorageWorkbenchRecord;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\ShortTokenSchemas;
use Larena\Storage\Sites\SchemaSites;
use Larena\Storage\Sites\WorkingSites;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

// StorageWorkbenchRecordChange over the records of two sites. The scope provider here lets the person name either scope,
// so the answer is the storage's own (SchemaSites): a record of the site they do not work in is refused before it is looked
// up, whatever its revision and values are, and the closure that is given the stored values is not called.

const CHANGE_OF_SITE_ADMIN = 'user:admin_identity:1';
const CHANGE_OF_SITE_PERSON = 'user:admin_identity:2';

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$connection = $capsule->getConnection();
Facade::clearResolvedInstances();
storageViewInstall($connection);
foreach (['/2026_10_29_000001_add_larena_storage_workbench_structure_adoption.php', '/platform/2026_09_26_000001_create_larena_storage_structure_role_tables.php'] as $file) {
    (require __DIR__ . '/../../database/migrations' . $file)->up();
}

$works = new class implements WorkingSites {
    public function worksIn(string $subjectRef, string $siteRef): bool
    {
        return $subjectRef === CHANGE_OF_SITE_ADMIN || ($subjectRef === CHANGE_OF_SITE_PERSON && $siteRef === 'scope:main');
    }

    public function worksInEverySite(string $subjectRef): bool
    {
        return $subjectRef === CHANGE_OF_SITE_ADMIN;
    }
};
$schemas = new ShortTokenSchemas($connection, static fn (string $actor): ?string => null, static fn (): bool => false, new SchemaSites(
    $connection,
    $works,
    static fn (string $scopeRef): ?string => in_array($scopeRef, ['scope:main', 'scope:shop'], true) ? $scopeRef : null,
    static fn (): array => ['scope:main', 'scope:shop'],
));

$structureId = 'workbench.notes';
$made = [];
foreach (['scope:main', 'scope:shop'] as $scope) {
    $workbench = storageViewRuntime($connection, new SqliteStorageViewDdl($connection), CHANGE_OF_SITE_ADMIN, $scope, readers: [CHANGE_OF_SITE_PERSON], schemas: $schemas)['workbench'];
    $workbench->createStructure($scope, ['structure_id' => $structureId, 'label' => 'Notes', 'fields' => [storageViewField('title', 10, 'string', ['max_length' => 200], true)]], CHANGE_OF_SITE_ADMIN);
    $made[$scope] = [$workbench, $workbench->createRecord($scope, $structureId, ['title' => 'Note'], CHANGE_OF_SITE_ADMIN)->recordId];
}

$asked = 0;
$change = static function (string $scope, string $recordId, int $revision, string $title, string $who = CHANGE_OF_SITE_PERSON) use ($made, $structureId, &$asked): StorageWorkbenchRecord|string {
    try {
        return $made[$scope][0]->changeRecord($scope, $structureId, $recordId, $revision, static function (array $stored) use ($title, &$asked): array {
            ++$asked;

            return $stored['title'] === $title ? $stored : ['title' => $title] + $stored;
        }, $who);
    } catch (StorageRejected|StorageConflict $refused) {
        return $refused->reasonCode . '|' . $refused->getMessage();
    }
};
$stored = static fn (): string => (string) json_encode([$connection->table('larena_storage_records')->orderBy('record_id')->get()->all(), $connection->table('larena_storage_record_versions')->orderBy('id')->get()->all()]);

// ===== Another site's record. =====
[$shop, $theirs] = $made['scope:shop'];
$before = $stored();
$answers = [];
foreach (['the value it has' => [$theirs, 1, 'Note'], 'another value' => [$theirs, 1, 'Changed'], 'a stale revision' => [$theirs, 7, 'Note'], 'a record that is not there' => ['record-' . str_repeat('0', 32), 1, 'Note']] as $case => [$recordId, $revision, $title]) {
    $answers[$case] = $change('scope:shop', $recordId, $revision, $title);
}
storageViewExpect(array_values(array_unique($answers)) === ['storage_schema_unknown|storage_schema_unknown'], 'one answer to all of them: ' . json_encode($answers));
storageViewExpect($asked === 0, 'the stored values were given to nobody');
storageViewRejects(static fn () => $shop->updateRecord('scope:shop', $structureId, $theirs, 1, ['title' => 'Changed'], CHANGE_OF_SITE_PERSON), 'storage_schema_unknown');
storageViewExpect($stored() === $before, 'nothing is written');
storageViewExpect($shop->readRecord('scope:shop', $structureId, $theirs, CHANGE_OF_SITE_ADMIN)->revision === 1, 'the revision is the same');

// ===== Their own record, and the administrator in either site. =====
$own = $change('scope:main', $made['scope:main'][1], 1, 'Changed');
storageViewExpect($own instanceof StorageWorkbenchRecord && $own->revision === 2 && $own->values['title'] === 'Changed' && $asked === 1, 'their own record is saved: ' . json_encode($own));
$byAdmin = $change('scope:shop', $theirs, 1, 'Changed', CHANGE_OF_SITE_ADMIN);
storageViewExpect($byAdmin instanceof StorageWorkbenchRecord && $byAdmin->revision === 2 && $asked === 2, 'one who works in every site saves it');

echo "StorageRecordChangeOfSiteTest passed\n";
