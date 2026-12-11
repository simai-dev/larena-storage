<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Larena\Core\SitePack\SitePackCatalogEntry;
use Larena\Core\SitePack\SitePackEnvelope;
use Larena\Core\SitePack\SitePackPaths;
use Larena\Storage\Contracts\StorageSitePackRun;
use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\SitePack\StorageSitePackExporter;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-sitepack-import-fixture.php';

// SitePack and the schema's write rules (T-039 step 1, larena-specs#199): a pack of storages with rules imports into
// a fresh installation as before the rules — a reference to an archived record (and a record of an archived owner),
// references in a ring A → B → A and a target_same pair are written as the pack has them (an import does not ask the
// references: its records are the history as it was); the records' keys are the source's. A pack whose records would
// hold one key twice is refused at the plan (rule_violated, the rule named), before anything is written. A merge
// whose pack rules differ from the target's says so (rules_differ; covered by the planner's code path, not here).

/** Rewrites one artifact of a copy of an archive and signs the copy again (catalog digests, package id, manifest). */
function rulesPackRewrite(string $archive, string $target, string $path, Closure $edit): void
{
    copy($archive, $target);
    $zip = new ZipArchive();
    $zip->open($target);
    $bytes = $edit((string) $zip->getFromName($path));
    $manifest = json_decode((string) $zip->getFromName(SitePackPaths::MANIFEST), true, 512, JSON_THROW_ON_ERROR);
    $catalog = json_decode((string) $zip->getFromName(SitePackPaths::CATALOG), true, 512, JSON_THROW_ON_ERROR);
    $entries = [];
    foreach ($catalog['artifacts'] as $row) {
        if ($row['path'] === $path) {
            $row['size'] = strlen($bytes);
            $row['digest'] = 'sha256:' . hash('sha256', $bytes);
            if (isset($row['lines'])) {
                $row['lines'] = substr_count($bytes, "\n");
            }
        }
        $entries[] = SitePackCatalogEntry::fromArray($row);
    }
    $annotations = $manifest['annotations'];
    $envelope = SitePackEnvelope::build(
        (string) preg_replace('/\Alarena-(.+)-[0-9a-f]{64}\z/D', '$1', (string) $manifest['package']['id']), (string) $manifest['createdAt'], $manifest['profiles'],
        (string) $annotations['schema'], (int) $annotations['schema_version'], $annotations, $entries);
    foreach ([$path => $bytes, SitePackPaths::MANIFEST => $envelope->manifestJson(), SitePackPaths::CATALOG => $envelope->catalogJson()] as $name => $content) {
        $zip->deleteName($name);
        $zip->addFromString($name, $content);
    }
    $zip->close();
}

$opened = storageViewQueueOpen();
$freshPath = tempnam(sys_get_temp_dir(), 'larena-storage-sitepack-rules-fresh-');
$scratch = sys_get_temp_dir() . '/larena-storage-sitepack-rules-' . bin2hex(random_bytes(6));
try {
    $keysMigration = __DIR__ . '/../../database/migrations/platform/2026_12_11_000001_create_larena_storage_record_keys_table.php';
    $admin = 'user:admin_identity:1';
    $scope = 'scope:tenant-alpha';
    $denied = [$admin => []];
    $field = static fn (string $key, int $position, string $type, array $constraints = []): array => storageViewField($key, $position, $type, $constraints);
    $keys = static fn (Connection $connection, string $schemaId): array => $connection->table(RecordWriteRules::KEYS)->where('schema_id', $schemaId)
        ->orderBy('rule_key')->orderBy('key_hash')->get(['rule_key', 'key_hash', 'record_id'])->map(static fn (object $row): array => (array) $row)->all();

    $currentValues = static fn (Connection $connection, string $schemaId): array => array_map(static fn (array $record): array => $record['values'],
        sitePackImportRecords($connection, $schemaId));

    // ===== The source: clients, their legal entities and contacts with rules. =====
    $source = $opened['connection'];
    sitePackImportInstall($source);
    (require $keysMigration)->up();
    $runtime = sitePackImportRuntime($source, new SqliteStorageViewDdl($source), $denied, [$admin]);
    $workbench = $runtime['workbench'];
    StorageSitePackExporter::directory($scratch);
    $workbench->createStructure($scope, ['structure_id' => 'workbench.clients', 'label' => 'Clients', 'fields' => [$field('name', 10, 'string')]], $admin);
    $workbench->createStructure($scope, ['structure_id' => 'workbench.entities', 'label' => 'Entities', 'fields' => [
        $field('title', 10, 'string'), $field('client', 20, 'record', ['target_structure_id' => 'workbench.clients'])]], $admin);
    $contacts = $workbench->createStructure($scope, ['structure_id' => 'workbench.contacts', 'label' => 'Contacts', 'fields' => [
        $field('email', 10, 'email'),
        $field('client', 20, 'record', ['target_structure_id' => 'workbench.clients']),
        $field('entity', 30, 'record', ['target_structure_id' => 'workbench.entities']),
        $field('main', 40, 'boolean'),
        $field('peer', 50, 'record', ['target_structure_id' => 'workbench.contacts']),
    ], 'rules' => ['fields' => ['email' => ['unique' => true, 'create_only' => true], 'entity' => ['target_same' => ['client']]],
        'primary' => ['field' => 'main', 'group' => ['client']]]], $admin);
    $alpha = $workbench->createRecord($scope, 'workbench.clients', ['name' => 'Alpha'], $admin);
    $beta = $workbench->createRecord($scope, 'workbench.clients', ['name' => 'Beta'], $admin);
    $alphaEntity = $workbench->createRecord($scope, 'workbench.entities', ['title' => 'Alpha Ltd', 'client' => $alpha->recordId], $admin);
    $betaEntity = $workbench->createRecord($scope, 'workbench.entities', ['title' => 'Beta Ltd', 'client' => $beta->recordId], $admin);
    // A ring: A → B → A (B names A at its creation, A names B by a change).
    $a = $workbench->createRecord($scope, 'workbench.contacts', ['email' => 'a@x.test', 'client' => $alpha->recordId, 'entity' => $alphaEntity->recordId, 'main' => true], $admin);
    $b = $workbench->createRecord($scope, 'workbench.contacts', ['email' => 'b@x.test', 'client' => $alpha->recordId, 'peer' => $a->recordId], $admin);
    $a = $workbench->updateRecord($scope, 'workbench.contacts', $a->recordId, $a->revision,
        ['email' => 'a@x.test', 'client' => $alpha->recordId, 'entity' => $alphaEntity->recordId, 'main' => true, 'peer' => $b->recordId], $admin);
    // The beta contact and its legal entity name the beta client, archived afterwards; an archived contact names it too.
    $c = $workbench->createRecord($scope, 'workbench.contacts', ['email' => 'c@x.test', 'client' => $beta->recordId, 'entity' => $betaEntity->recordId, 'main' => true], $admin);
    $d = $workbench->createRecord($scope, 'workbench.contacts', ['email' => 'd@x.test', 'client' => $beta->recordId, 'peer' => $c->recordId], $admin);
    $workbench->archiveRecord($scope, 'workbench.contacts', $d->recordId, $d->revision, $admin);
    $workbench->archiveRecord($scope, 'workbench.clients', $beta->recordId, $beta->revision, $admin);
    $schemas = sitePackImportStructures($source, $scope);
    $expected = [];
    foreach (['workbench.clients', 'workbench.entities', 'workbench.contacts'] as $structureId) {
        $expected[$structureId] = $currentValues($source, $schemas[$structureId]);
    }
    $expectedKeys = $keys($source, $schemas['workbench.contacts']);
    storageViewExpect(count($expectedKeys) === 6, 'the source holds four emails and two main contacts: ' . json_encode($expectedKeys));

    $sitePack = ($runtime['sitePack'])();
    $packs = [];
    foreach (array_keys($expected) as $structureId) {
        $run = $sitePack->run($sitePack->startExport($scope, $structureId, $admin, null, false)->runRef, $admin);
        storageViewExpect($run->state === StorageSitePackRun::STATE_DONE, 'the export of ' . $structureId . ' is off: ' . json_encode($run->toArray()));
        $packs[$structureId] = $scratch . '/' . $structureId . '.zip';
        copy($sitePack->archive($run->runRef, $admin)->path, $packs[$structureId]);
    }
    // A copy of the contacts whose second record holds the first one's email: its plan is refused.
    $duplicate = $scratch . '/duplicate.zip';
    rulesPackRewrite($packs['workbench.contacts'], $duplicate, 'artifacts/storage/records/workbench.contacts/part-000001.jsonl',
        static fn (string $bytes): string => str_replace('"b@x.test"', '"a@x.test"', $bytes));

    // ===== A fresh installation: everything as the pack has it, the keys the source's. =====
    $capsule = new Capsule(new Container());
    $capsule->addConnection(['driver' => 'sqlite', 'database' => $freshPath, 'prefix' => '', 'foreign_key_constraints' => true], 'fresh');
    $fresh = $capsule->getConnection('fresh');
    Illuminate\Support\Facades\Schema::swap($fresh->getSchemaBuilder());
    sitePackImportInstall($fresh);
    (require $keysMigration)->up();
    $target = sitePackImportRuntime($fresh, new SqliteStorageViewDdl($fresh), $denied, [$admin]);
    $targetPack = ($target['sitePack'])();
    try {
        $refused = sitePackImportPlan($targetPack, $scope, $duplicate, $admin);
        $codes = array_map(static fn (array $issue): string => $issue['code'] . ':' . ($issue['subject'] ?? ''), $refused->plan->errors ?? []);
        storageViewExpect(in_array('rule_violated:email', $codes, true), 'a pack holding an email twice is refused at its plan: ' . json_encode($refused->plan?->errors));
        $targetPack->cancel($refused->runRef, $admin);
        foreach ($packs as $structureId => $pack) {
            $planned = sitePackImportPlan($targetPack, $scope, $pack, $admin);
            storageViewExpect($planned->plan !== null && $planned->plan->ok(), $structureId . ': the plan has errors: ' . json_encode($planned->plan?->errors));
            $done = sitePackImportApply($targetPack, $planned, $admin);
            storageViewExpect($done->state === StorageSitePackRun::STATE_DONE, $structureId . ': the import is off: ' . json_encode($done->toArray()));
            $schemaId = sitePackImportStructures($fresh, $scope)[$structureId];
            storageViewExpect($schemaId === $schemas[$structureId], $structureId . ': the same scope and id give the same schema');
            // The values as the pack has them (an import keeps the live versions only, so the revisions are renumbered).
            storageViewExpect($currentValues($fresh, $schemaId) === $expected[$structureId],
                $structureId . ': the records are not the source\'s: ' . json_encode([$currentValues($fresh, $schemaId), $expected[$structureId]]));
        }
        storageViewExpect($keys($fresh, $schemas['workbench.contacts']) === $expectedKeys, 'the keys are not the source\'s');
        $contactsSchema = $target['storage']->schemaVersion($target['workbench']->readStructure($scope, 'workbench.contacts', $admin)->schema);
        storageViewExpect(($contactsSchema->rules['primary'] ?? null) === ['field' => 'main', 'group' => ['client']], 'the rules did not come with the structure');
        // The rules hold in the new installation: the email is taken, a legal entity of another client is foreign.
        try {
            $target['workbench']->createRecord($scope, 'workbench.contacts', ['email' => 'a@x.test'], $admin);
            throw new RuntimeException('a taken email was written');
        } catch (Larena\Storage\Exceptions\StorageValuesRejected $exception) {
            storageViewExpect($exception->violations[0]['rule'] === RecordWriteRules::UNIQUE_TAKEN, 'the email is not taken: ' . json_encode($exception->violations));
        }
    } finally {
        StorageSitePackExporter::wipe($target['directory']);
        $fresh->disconnect();
    }
    StorageSitePackExporter::wipe($runtime['directory']);
} finally {
    @unlink($opened['path']);
    @unlink($freshPath);
    if (is_dir($scratch)) {
        foreach (glob($scratch . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($scratch);
    }
}

echo "Storage SitePack write rules passed.\n";
