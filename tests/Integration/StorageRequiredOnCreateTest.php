<?php

declare(strict_types=1);

use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Filesystem\Contracts\PersistentLogicalFileInspector;
use Larena\Filesystem\ValueObjects\PersistentLogicalFileInspection;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Admin\Contracts\StorageSectionScope;
use Larena\Storage\Admin\StorageCsvImport;
use Larena\Storage\Admin\StorageSectionGateway;
use Larena\Storage\Contracts\StorageSitePackImportOptions;
use Larena\Storage\Contracts\StorageSitePackRun;
use Larena\Storage\Exceptions\LocalizedValueRejected;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\SitePack\DatabaseStorageSitePack;
use Larena\Storage\SitePack\StorageSitePackExporter;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-encryption-fixture.php';
require_once __DIR__ . '/../Support/sitepack-rewrite.php';

/*
 * The write rule `required_on_create` in the storages of the section, on SQLite:
 * 1. The structure's `rules` carry it; the form marks the field required for a new record and one that is filled; a
 *    change that names no rules keeps it, making the field `required` drops it, the field is not removed under it.
 * 2. The card's save, the return of an earlier version, the publication and a CSV import: a value is not erased, the
 *    refusal names the field; a record that is empty is saved as it was.
 * 3. A field per language: the source text and a translation are not emptied; a translation is taken away while the
 *    source text answers for it. A draft and what is out obey the same rule.
 * 4. An encrypted field.
 * 5. SitePack: the rule comes with the structure; the plan refuses a record that is now without the value and names the
 *    field, before anything is written; earlier versions are history; a field whose encrypted values the pack leaves
 *    out comes without the rule.
 */
$rule = RecordWriteRules::REQUIRED_ON_CREATE;
$admin = 'user:admin_identity:1';
$scope = 'scope:tenant-alpha';
$expect = storageViewExpect(...);
/** @return list<string> `field:rule` of the refusal */
$refused = static function (callable $call, string $message): array {
    try {
        $call();
    } catch (StorageValuesRejected $exception) {
        return array_map(static fn (array $one): string => $one['field'] . ':' . $one['rule'], $exception->violations);
    } catch (LocalizedValueRejected $exception) {
        return [$exception->reasonCode, $exception->getMessage()];
    }
    throw new RuntimeException($message . ': not refused');
};

$opened = storageViewQueueOpen();
$connection = $opened['connection'];
$scratch = sys_get_temp_dir() . '/larena-storage-required-on-create-' . bin2hex(random_bytes(6));
$directories = [];
try {
    storageEncryptionInstall($connection);
    (require __DIR__ . '/../../database/migrations/platform/2026_12_11_000001_create_larena_storage_record_keys_table.php')->up();
    $ddl = new SqliteStorageViewDdl($connection);
    // A section's storage has no transfer, whatever a package names.
    $runtime = sitePackImportRuntime($connection, $ddl, [$admin => []], [$admin], carryTranslations: true, rules: new RecordWriteRules(null, static fn (): bool => true));
    $directories[] = $runtime['directory'];
    $workbench = $runtime['workbench'];
    $localized = $runtime['localized'];

    // 1. The structure.
    $fields = [storageViewField('title', 10, 'string'), storageViewField('email', 20, 'email'), storageViewField('note', 30, 'string')];
    $descriptor = static fn (array $fields, array $more = []): array => ['structure_id' => 'workbench.people', 'label' => 'People', 'fields' => $fields] + $more;
    $people = $workbench->createStructure($scope, $descriptor($fields), $admin);
    $blank = $workbench->createRecord($scope, 'workbench.people', ['title' => 'Blank'], $admin);
    $people = $workbench->updateStructure($scope, 'workbench.people', $people->version, $descriptor($fields, ['rules' => ['fields' => ['email' => [$rule => true]]]]), $admin);
    $expect($people->requiredOnCreate === ['email'], 'the rule is switched on over a record without the value');
    $expect($workbench->readRecord($scope, 'workbench.people', $blank->recordId, $admin)->revision === $blank->revision, 'and rewrites nothing');
    $marked = static fn (?array $values): bool => array_column($people->formFields($values), 'required', 'key')['email'];
    $expect($marked(null) && $marked(['email' => 'x@example.test']) && !$marked(['title' => 'Blank']) && !$marked(['email' => ' ']),
        'the form marks the field for a new record and for one that is filled');
    $expect(array_column($people->fields, 'required', 'key')['email'] === false, 'the field itself is not `required`');
    $fields[] = storageViewField('phone', 40, 'string');
    $people = $workbench->updateStructure($scope, 'workbench.people', $people->version, $descriptor($fields), $admin);
    $expect($people->requiredOnCreate === ['email'], 'a change that names no rules keeps it');
    storageEncryptionRejects(static fn () => $workbench->updateStructure($scope, 'workbench.people', $people->version, $descriptor([$fields[0], $fields[2], $fields[3]]), $admin),
        'storage_workbench_structure_field_removed', 'the field is not removed while the rule is there');

    // 2. The card, the return of a version, CSV.
    $create = static fn (array $values): object => $workbench->createRecord($scope, 'workbench.people', $values, $admin);
    $expect($refused(static fn () => $create(['title' => 'New']), 'new') === ['email:' . $rule], 'a new record needs the value');
    $gateway = new StorageSectionGateway(
        new class implements ActorOperationAuthorizer {
            public function assertAllowed(string $actor, string $operation): void
            {
            }
        },
        $sectionScope = new class ($scope) implements StorageSectionScope {
            public function __construct(private readonly string $scope)
            {
            }

            public function scopeForActor(string $actor): string
            {
                return $this->scope;
            }

            public function fileBelongsToScope(string $logicalRef, string $scopeRef): bool
            {
                return false;
            }
        },
        $workbench,
        new class implements PersistentLogicalFileInspector {
            public function inspect(string $logicalRef): PersistentLogicalFileInspection
            {
                throw new RuntimeException('not_used');
            }
        },
    );
    $send = static fn (string $action, array $payload): array => $gateway->dispatch($admin, null, $action, ['structure_id' => 'workbench.people'] + $payload);
    $named = static function (array $receipt): bool {
        return $receipt['status'] !== 'ok' && $receipt['reason_code'] === 'storage_workbench_field_value_invalid' && ($receipt['field'] ?? null) === 'email'
            && !str_contains(json_encode($receipt, JSON_THROW_ON_ERROR), 'example.test');
    };
    $expect($named($send('record.create', ['values' => ['title' => 'New', 'email' => '  ']])), 'the card names the field a new record needs');
    $first = $send('record.create', ['values' => ['title' => 'Anna', 'email' => 'anna@example.test']]);
    $expect($first['status'] === 'ok', 'a full record is created: ' . json_encode($first));
    $anna = $workbench->readRecord($scope, 'workbench.people', $first['redirect']['record_id'], $admin);
    foreach (['', '   ', null] as $value) {
        $receipt = $send('record.update', ['record_id' => $anna->recordId, 'expected_revision' => 1, 'values' => ['title' => 'Anna', 'email' => $value]]);
        $expect($named($receipt), 'the card does not clear the field: ' . json_encode($receipt));
    }
    $saved = $send('record.update', ['record_id' => $blank->recordId, 'expected_revision' => $blank->revision, 'values' => ['title' => 'Blank 2', 'email' => '']]);
    $expect($saved['status'] === 'ok', 'a record without the value is saved as it was: ' . json_encode($saved));
    $filled = $send('record.update', ['record_id' => $blank->recordId, 'expected_revision' => 2, 'values' => ['title' => 'Blank 3', 'email' => 'blank@example.test']]);
    $expect($filled['status'] === 'ok', 'and is filled');
    $reverted = $send('record.revert', ['record_id' => $blank->recordId, 'expected_revision' => 3, 'from_revision' => 1]);
    $now = $workbench->readRecord($scope, 'workbench.people', $blank->recordId, $admin);
    $expect($reverted['status'] === 'ok' && $now->revision === 4 && $now->values['title'] === 'Blank' && $now->values['email'] === 'blank@example.test',
        'an earlier version without the value comes back with the value the record has: ' . json_encode([$reverted, $now->values]));
    $kept = $workbench->updateRecord($scope, 'workbench.people', $blank->recordId, 4, ['title' => 'Blank 5'], $admin);
    $expect($kept->values['email'] === 'blank@example.test', 'a write that leaves the field out keeps it');
    $import = new StorageCsvImport($workbench, $sectionScope, $connection);
    $may = ['record.create' => true, 'record.update' => true];
    $reasons = static fn (array $plan): array => array_map(static fn (array $error): string => $error['line'] . ':' . $error['column'] . ':' . $error['reason'], $plan['errors']);
    $csv = "id,Title,Email\n,New one,\n{$anna->recordId},Anna,\n{$blank->recordId},Blank 6,blank6@example.test\n";
    $expect($reasons($import->plan($admin, 'workbench.people', $csv, $may)) === ['2:Email:value_required', '3:Email:value_not_cleared'],
        'the preview of an import names the lines and the column: ' . json_encode($import->plan($admin, 'workbench.people', $csv, $may)['errors']));
    $written = $import->applyRows($scope, 'workbench.people', [
        ['line' => 2, 'action' => 'create', 'record_id' => null, 'revision' => null, 'values' => ['title' => 'New one']],
        ['line' => 3, 'action' => 'update', 'record_id' => $anna->recordId, 'revision' => 1, 'values' => ['title' => 'Anna', 'email' => '']],
    ], $admin);
    $expect($written['create'] === 0 && $written['update'] === 0 && array_column($written['errors'], 'line') === [2, 3], 'a queued chunk is held by the write itself: ' . json_encode($written));

    // Making the field `required` drops the rule; it comes back with `rules`.
    $workbench->updateRecord($scope, 'workbench.people', $anna->recordId, 1, ['title' => 'Anna', 'email' => 'anna2@example.test'], $admin);
    $strict = $fields;
    $strict[1] = storageViewField('email', 20, 'email', [], true);
    $people = $workbench->migrateStructure($scope, 'workbench.people', $people->version, $descriptor($strict), $admin);
    $expect($people->requiredOnCreate === [] && array_column($people->fields, 'required', 'key')['email'] === true, 'a field made required drops the rule');

    // 3. A field per language.
    $pages = $workbench->createStructure($scope, ['structure_id' => 'workbench.pages', 'label' => 'Pages', 'fields' => [
        ['localized' => true] + storageViewField('headline', 10, 'string'), ['localized' => true] + storageViewField('lead', 20, 'string'), storageViewField('note', 30, 'string'),
    ]], $admin);
    $quiet = $workbench->createRecord($scope, 'workbench.pages', ['note' => 'no headline'], $admin);
    $quiet = $workbench->updateRecordLanguage($scope, 'workbench.pages', $quiet->recordId, $quiet->revision, 'ru', false, ['headline' => 'Только по-русски'], $admin);
    $workbench->updateStructure($scope, 'workbench.pages', $pages->version, ['structure_id' => 'workbench.pages', 'label' => 'Pages', 'fields' => $pages->fields,
        'rules' => ['fields' => ['headline' => [$rule => true]]]], $admin);
    $language = static fn (object $record, string $locale, bool $main, array $values): object
        => $workbench->updateRecordLanguage($scope, 'workbench.pages', $record->recordId, $record->revision, $locale, $main, $values, $admin);
    $page = $workbench->createRecord($scope, 'workbench.pages', ['headline' => 'Hello', 'lead' => 'Lead'], $admin);
    $page = $language($page, 'ru', false, ['headline' => 'Привет', 'lead' => 'Врез']);
    $expect($refused(static fn () => $language($page, 'en', true, ['headline' => ' ']), 'the source text') === ['headline:' . $rule], 'the source text is not emptied');
    foreach (['', '  '] as $value) {
        $said = $refused(static fn () => $language($page, 'ru', false, ['headline' => $value]), 'a translation');
        $expect($said[0] === 'storage_record_required_on_create' && str_contains($said[1], 'headline') && str_contains($said[1], 'ru') && !str_contains($said[1], 'Привет'),
            'a translation is not emptied, the refusal names the field and the language: ' . json_encode($said, JSON_UNESCAPED_UNICODE));
    }
    $expect($refused(static fn () => $localized->write($pages->schema->schemaId, $page->recordId, $page->revision, 'de', ['headline' => null], ['headline'], $admin), 'a null row')[0]
        === 'storage_record_required_on_create', 'nor by a row that says nothing');
    $page = $language($page, 'ru', false, ['lead' => null, 'headline' => 'Здравствуйте']);
    $rows = $localized->read($pages->schema->schemaId, $page->recordId, $page->revision, 'ru');
    $expect($rows['headline']->value === 'Здравствуйте' && !isset($rows['lead']), 'a translation is replaced; a field without the rule is emptied');
    $page = $language($page, 'ru', false, ['headline' => null]);
    $expect(!isset($localized->read($pages->schema->schemaId, $page->recordId, $page->revision, 'ru')['headline']), 'a translation is taken away: the source text answers');
    // The only text a record has is a translation: it stays.
    $expect($refused(static fn () => $language($quiet, 'ru', false, ['headline' => null]), 'the only text') === ['headline:' . $rule], 'the only text of a record is not taken away');
    $quiet = $language($quiet, 'ru', false, ['headline' => 'Другое']);
    $expect(!isset($quiet->values['headline']), 'the source text that was empty stays empty');
    // A draft over what is out, and an earlier revision out again.
    $runtime['publication']->publish($pages->schema->schemaId, $quiet->recordId, 'site:main', 'en', $quiet->revision, $admin);
    $draft = $workbench->updateRecord($scope, 'workbench.pages', $quiet->recordId, $quiet->revision, ['headline' => 'At last', 'note' => 'draft'], $admin);
    $expect($refused(static fn () => $workbench->updateRecord($scope, 'workbench.pages', $draft->recordId, $draft->revision, ['headline' => '', 'note' => 'draft'], $admin), 'a draft')
        === ['headline:' . $rule], 'a draft obeys the rule');
    $runtime['publication']->publish($pages->schema->schemaId, $draft->recordId, 'site:main', 'en', $draft->revision, $admin);
    $runtime['publication']->publish($pages->schema->schemaId, $draft->recordId, 'site:main', 'en', $quiet->revision, $admin);
    $expect($workbench->readRecord($scope, 'workbench.pages', $draft->recordId, $admin)->values['headline'] === 'At last', 'an earlier revision put out changes no value');

    // 4. An encrypted field.
    $sealed = storageEncryptionRuntime($connection, $ddl, [$admin => []], storageEncryptionWrapper());
    $sealed['workbench']->createStructure($scope, ['structure_id' => 'workbench.secrets', 'label' => 'Secrets', 'fields' => [
        storageEncryptionField('title', 10, 'string'), storageEncryptionField('code', 20, 'string', [], false, ['encrypted' => true]),
    ], 'rules' => ['fields' => ['title' => [$rule => true], 'code' => [$rule => true]]]], $admin);
    $secret = static fn (array $values): object => $sealed['workbench']->createRecord($scope, 'workbench.secrets', $values, $admin);
    $expect($refused(static fn () => $secret(['title' => 'One', 'code' => ' ']), 'encrypted') === ['code:' . $rule], 'an encrypted value is needed on create');
    $one = $secret(['title' => 'One', 'code' => 'open-sesame']);
    $rewrite = static fn (array $values): object => $sealed['workbench']->updateRecord($scope, 'workbench.secrets', $one->recordId, $one->revision, $values, $admin);
    $expect($refused(static fn () => $rewrite(['title' => 'One', 'code' => '']), 'encrypted') === ['code:' . $rule], 'and is not erased');
    $two = $rewrite(['title' => 'Two']);
    $envelope = static fn (int $revision): mixed => json_decode((string) $connection->table('larena_storage_record_versions')->where('record_id', $one->recordId)
        ->where('revision', $revision)->value('values_json'), true, 512, JSON_THROW_ON_ERROR)['code'] ?? null;
    $expect($envelope(1) !== null && $envelope($two->revision) === $envelope(1), 'a value that is not sent keeps its envelope');

    // 5. SitePack.
    StorageSitePackExporter::directory($scratch);
    $export = static function (DatabaseStorageSitePack $sitePack, string $structureId) use ($scope, $admin, $scratch): string {
        $run = $sitePack->run($sitePack->startExport($scope, $structureId, $admin, null, false)->runRef, $admin);
        storageViewExpect($run->state === StorageSitePackRun::STATE_DONE, 'the export is off: ' . json_encode($run->toArray()));
        copy($sitePack->archive($run->runRef, $admin)->path, $scratch . '/' . $structureId . '.zip');

        return $scratch . '/' . $structureId . '.zip';
    };
    $issues = static fn (array $list): array => array_values(array_unique(array_map(static fn (array $issue): string => $issue['code'] . ':' . ($issue['subject'] ?? ''), $list)));
    $sitePack = ($runtime['sitePack'])();
    $target = 'scope:tenant-beta';
    $workbench->createStructure($scope, ['structure_id' => 'workbench.cards', 'label' => 'Cards', 'fields' => [
        ['localized' => true] + storageViewField('headline', 10, 'string'), storageViewField('note', 20, 'string'),
    ], 'rules' => ['fields' => ['headline' => [$rule => true, 'create_only' => false]]]], $admin);
    $card = $workbench->createRecord($scope, 'workbench.cards', ['headline' => 'Pack text', 'note' => 'n'], $admin);
    $workbench->updateRecordLanguage($scope, 'workbench.cards', $card->recordId, $card->revision, 'ru', false, ['headline' => 'Текст пакета'], $admin);
    $pack = $export($sitePack, 'workbench.cards');
    $records = 'artifacts/storage/records/workbench.cards/part-000001.jsonl';
    $options = new StorageSitePackImportOptions(null, null, 'draft', [], true);
    $structures = static fn (): int => $connection->table('larena_storage_workbench_structures')->where('scope_ref', $target)->count();
    foreach (['the source text' => ['"Pack text"', '"  "'], 'a translation' => ['"Текст пакета"', '""']] as $what => [$from, $to]) {
        $broken = $scratch . '/broken.zip';
        $found = false;
        sitePackRewrite($pack, $broken, $records, static function (string $bytes) use ($from, $to, &$found): string {
            $found = str_contains($bytes, $from);

            return str_replace($from, $to, $bytes);
        });
        $expect($found, $what . ' is in the pack');
        $planned = sitePackImportPlan($sitePack, $target, $broken, $admin, $options);
        $expect($planned->plan !== null && in_array('required_on_create:headline', $issues($planned->plan->errors), true),
            $what . ' empty: the plan names the field: ' . json_encode($planned->plan?->errors));
        $expect($structures() === 0, 'nothing is written');
        $sitePack->cancel($planned->runRef, $admin);
        unlink($broken);
    }
    $planned = sitePackImportPlan($sitePack, $target, $pack, $admin, $options);
    $done = sitePackImportApply($sitePack, $planned, $admin);
    $expect($done->state === StorageSitePackRun::STATE_DONE, 'the import is off: ' . json_encode($done->toArray()));
    $expect($workbench->readStructure($target, 'workbench.cards', $admin)->requiredOnCreate === ['headline'], 'the rule comes with the structure');
    $expect($refused(static fn () => $workbench->createRecord($target, 'workbench.cards', ['note' => 'x'], $admin), 'imported') === ['headline:' . $rule], 'and holds there');
    // The record of the pages whose revision that is out has no headline, and its current one has: what is now counts.
    $planned = sitePackImportPlan($sitePack, $target, $export($sitePack, 'workbench.pages'), $admin, $options);
    $expect($planned->plan !== null && $planned->plan->ok() && $planned->plan->records['versions'] > $planned->plan->records['total'],
        'an earlier version without the value is history: ' . json_encode([$planned->plan?->errors, $planned->plan?->records]));
    $expect(sitePackImportApply($sitePack, $planned, $admin)->state === StorageSitePackRun::STATE_DONE, 'and is imported');
    // A pack whose field of encrypted values comes empty: imported, the field without the rule, the other with it.
    $secretPack = new DatabaseStorageSitePack(database: $connection, workbench: $sealed['workbench'], storage: $sealed['storage'], propertyTypes: PropertyTypeRegistry::builtIns(),
        authorizer: $sealed['access'], scopes: $sealed['access'], directory: $directories[] = $scratch . '-secrets', files: new SitePackImportFiles(), events: $sealed['events'],
        siteOf: static fn (string $actor): string => 'site:main', clock: (new SitePackFixtureClock(new DateTimeImmutable('2026-10-22T09:00:00Z')))->closure(), chunk: 2, fileChunk: 1,
        localized: $sealed['localized'], siteLocales: static fn (string $siteRef): array => ['en', 'ru']);
    $done = sitePackImportApply($secretPack, sitePackImportPlan($secretPack, $target, $export($secretPack, 'workbench.secrets'), $admin, $options), $admin);
    $expect($done->state === StorageSitePackRun::STATE_DONE && $sealed['workbench']->readStructure($target, 'workbench.secrets', $admin)->requiredOnCreate === ['title'],
        'a field whose encrypted values are left out comes without the rule');

    // The words of the refusals, in both languages.
    foreach (['ru', 'en'] as $locale) {
        $words = require __DIR__ . '/../../resources/lang/' . $locale . '/admin.php';
        foreach ([$words['section']['value_errors'][$rule] ?? null, $words['section']['import']['reasons']['value_not_cleared'] ?? null,
            $words['site_pages']['refusals']['storage_record_' . $rule] ?? null, $words['section']['sitepack_import']['errors'][$rule] ?? null] as $word) {
            $expect(is_string($word) && $word !== '', $locale . ' has no words for the refusal');
        }
    }

    echo "Storage required_on_create in the section ok\n";
} finally {
    foreach ($directories as $directory) {
        StorageSitePackExporter::wipe($directory);
    }
    StorageSitePackExporter::wipe($scratch);
    @unlink($opened['path']);
}
