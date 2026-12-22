<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../Support/published-site-view-fixture.php';

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Admin\Record\AdminRecordLayoutStore;
use Larena\Filesystem\Contracts\PersistentLogicalFileInspector;
use Larena\Filesystem\ValueObjects\PersistentLogicalFileInspection;
use Larena\Setting\Persistence\DatabaseViewSettingsStore;
use Larena\Setting\Runtime\ViewSettings;
use Larena\Storage\Admin\Contracts\StorageSectionScope;
use Larena\Storage\Admin\StoragePropertyViewPort;
use Larena\Storage\Admin\StorageRecordForm;
use Larena\Storage\Admin\StorageSectionGateway;
use Larena\Storage\Contracts\StorageSecurityEvent;
use Larena\Storage\Contracts\StorageSecurityEventSink;
use Larena\Storage\Contracts\StorageWorkbenchRecord;
use Larena\Storage\View\SqliteStorageViewDdl;

// The record card over the section's own gateway and a real Storage: a page with an editor's document or
// blocks is saved when another field changes, and those fields stay as they were; a value sent as it is stored is not a
// change, whatever the form could type; a changed one is checked as before; a document or blocks sent changed past the
// form are refused, sent empty they stay; a field of any type the write does not name stays, and is emptied by name; a stale revision is a conflict and writes nothing. The card empties only what it showed for editing: a field its
// settings hide or take out of the view, or that the storage hides, keeps its value. A refused document or blocks leave
// no trace of what was sent, in the answer or in the database.

// The person's own card settings are kept for a person of the admin, by this form of the name.
$actor = 'user:admin_identity:1';
$scope = 'scope:site-main';
$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$connection = $capsule->getConnection();
publishedSiteViewInstall($connection);
$connection->getSchemaBuilder()->create('larena_setting_values', static function (Blueprint $table): void {
    $table->id();
    $table->string('setting_namespace', 120);
    $table->string('setting_key', 160);
    $table->string('scope', 32);
    $table->string('scope_id', 120);
    $table->json('value');
    $table->unsignedBigInteger('revision')->default(1);
    $table->timestamps();
    $table->unique(['setting_namespace', 'setting_key', 'scope', 'scope_id']);
});
DatabaseViewSettingsStore::createSchema($connection->getSchemaBuilder());
// Keeps the events Storage gives to the audit journal.
$events = new class implements StorageSecurityEventSink {
    /** @var list<StorageSecurityEvent> */
    public array $seen = [];

    public function emit(StorageSecurityEvent $event): void
    {
        $this->seen[] = $event;
    }
};
$workbench = publishedSiteViewRuntime($connection, new SqliteStorageViewDdl($connection), $actor, $scope, events: $events)['workbench'];
$sectionOver = static fn (Larena\Storage\Contracts\StorageWorkbench $over): StorageSectionGateway => new StorageSectionGateway(
    new class implements ActorOperationAuthorizer {
        public function assertAllowed(string $actor, string $operation): void
        {
        }
    },
    new class ($scope) implements StorageSectionScope {
        public function __construct(private string $scope)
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
    $over,
    new class implements PersistentLogicalFileInspector {
        public function inspect(string $logicalRef): PersistentLogicalFileInspection
        {
            throw new RuntimeException('not_used');
        }
    },
);
$gateway = $sectionOver($workbench);
$port = new StoragePropertyViewPort($gateway, $workbench, new AdminRecordLayoutStore(ViewSettings::on($connection)));

$structureId = 'workbench.pages';
$workbench->createStructure($scope, ['structure_id' => $structureId, 'label' => 'Pages', 'fields' => [
    publishedSiteViewField('title', 10, 'string', 'public', ['max_length' => 200], false, true),
    publishedSiteViewField('summary', 20, 'text', 'public'),
    publishedSiteViewField('tags', 30, 'choices', 'public', ['options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']]]),
    publishedSiteViewField('agreed', 35, 'boolean', 'public'),
    publishedSiteViewField('blocks', 40, 'content', 'public', [], true),
    publishedSiteViewField('document', 50, 'composition', 'public'),
]], $actor);
$document = static fn (string $text): array => ['ru' => ['schema' => 'simai.composition.document', 'schema_version' => 1, 'id' => 'page',
    'profile' => 'ui-layout', 'locale' => 'ru', 'root' => ['id' => 'root', 'type' => 'layout.page', 'slots' => ['default' => [
        ['id' => 'p1', 'type' => 'content.paragraph', 'data' => ['content' => [['type' => 'text', 'value' => $text]]]],
    ]]]]];
$blocks = static fn (string $text): array => [['type' => 'larena.text', 'version' => 1, 'params' => ['body' => '<p>' . $text . '</p>']]];
// A text as an import or a package leaves it: with markup, which the form itself would not take.
$imported = 'Кратко: <b>важно</b>';

$create = static fn (array $values): string => $workbench->createRecord($scope, $structureId, $values, $actor)->recordId;
$current = static fn (string $id): StorageWorkbenchRecord => $workbench->readRecord($scope, $structureId, $id, $actor);
$save = static fn (string $id, array $values, ?int $revision = null): array => $port->raise($actor, $scope, 'group.save', ['collection' => $structureId, 'record_id' => $id,
    'revision' => $revision ?? $current($id)->revision, 'section' => 'main', 'group' => 'main', 'values' => $values]);
$update = static fn (string $id, array $values, ?int $revision = null): array => $gateway->dispatch($actor, $scope, 'record.update', ['structure_id' => $structureId,
    'record_id' => $id, 'expected_revision' => $revision ?? $current($id)->revision, 'values' => $values]);

// 1. The title alone is changed on a page with a document, with blocks, with both and with neither.
foreach ([['document' => $document('Документ')], ['blocks' => $blocks('Блок')], ['document' => $document('Документ'), 'blocks' => $blocks('Блок')], []] as $content) {
    $id = $create(['title' => 'Страница', 'summary' => $imported, 'tags' => ['b', 'a']] + $content);
    $before = $current($id)->values;
    $saved = $save($id, ['title' => 'Новое имя']);
    storageViewExpect(($saved['answer'] ?? null) === 'applied', 'the title is saved with ' . implode(' and ', array_keys($content)) . ': ' . json_encode($saved, JSON_UNESCAPED_UNICODE));
    storageViewExpect($current($id)->revision === 2 && $current($id)->values == ['title' => 'Новое имя'] + $before, 'and nothing else changes: ' . json_encode($current($id)->values, JSON_UNESCAPED_UNICODE));
    storageViewExpect($current($id)->values['summary'] === $imported, 'an unchanged text is kept to the letter');
}

// 2. The card shows both fields to read.
$id = $create(['title' => 'Страница', 'document' => $document('Документ'), 'blocks' => $blocks('Блок')]);
$loaded = $port->raise($actor, $scope, 'record.load', ['collection' => $structureId, 'record_id' => $id]);
$readonly = [];
foreach ($loaded['record']['sections'] ?? [] as $section) {
    foreach ($section['groups'] as $group) {
        foreach ($group['fields'] as $field) {
            $readonly[$field['key']] = $field['readonly'] ?? false;
        }
    }
}
storageViewExpect(($readonly['document'] ?? null) === true && ($readonly['blocks'] ?? null) === true && ($readonly['title'] ?? null) === false, 'read-only on the card: ' . json_encode($readonly));

// 3. Changed past the form: refused under the field, nothing written, by the card's port and by the gateway alike.
foreach (['document' => $document('Подмена'), 'blocks' => $blocks('Подмена')] as $key => $forged) {
    $refused = $save($id, ['title' => 'Другое', $key => $forged]);
    storageViewExpect(($refused['answer'] ?? null) === 'refused' && isset($refused['errors'][$key]), 'a changed ' . $key . ' is refused: ' . json_encode($refused, JSON_UNESCAPED_UNICODE));
    $receipt = $update($id, ['title' => 'Другое', $key => $forged]);
    storageViewExpect($receipt['status'] === 'rejected' && $receipt['reason_code'] === StorageSectionGateway::FIELD_VALUE_INVALID && $receipt['field'] === $key
        && StorageSectionGateway::valueErrorKey($receipt['field_reason']) === 'editor_only', 'by the gateway too: ' . json_encode($receipt));
    storageViewExpect($update($id, ['title' => 'Другое', $key => 'text'])['status'] === 'rejected', 'a plain value in its place');
}
storageViewExpect($current($id)->revision === 1, 'nothing is written');
// A new record has no stored value to be the same as.
storageViewExpect($gateway->dispatch($actor, $scope, 'record.create', ['structure_id' => $structureId, 'values' => ['title' => 'x', 'document' => $document('Новый')]])['status'] === 'rejected',
    'a new record with a document is refused as before');

// 3a. The refusal names the field and why, never the value: neither the answer and the receipt, nor the words they are made
// into, nor the events given to the audit journal, nor anything kept in the database holds what was sent.
$secret = 'NOT-FOR-THE-JOURNAL-7f3a';
$holds = static fn (string $text): bool => str_contains($text, $secret);
$database = static function () use ($connection): string {
    $all = '';
    foreach ($connection->select("select name from sqlite_master where type = 'table'") as $table) {
        foreach ($connection->select('select * from "' . $table->name . '"') as $row) {
            $all .= $table->name . ' ' . json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
        }
    }

    return $all;
};
$log = tempnam(sys_get_temp_dir(), 'larena-card-log-');
$logBefore = ini_set('error_log', (string) $log);
$kept = $database();
foreach (['document' => $document($secret), 'blocks' => $blocks($secret)] as $key => $forged) {
    $said = [$save($id, ['title' => 'Другое', $key => $forged]), $update($id, ['title' => 'Другое', $key => $forged]), $update($id, ['title' => 'Другое', $key => $secret])];
    foreach ($said as $answer) {
        storageViewExpect(($answer['answer'] ?? $answer['status']) !== 'applied' && ($answer['status'] ?? null) !== 'ok', 'refused: ' . $key);
        storageViewExpect(!$holds((string) json_encode($answer)), 'the refusal of ' . $key . ' does not repeat the value');
    }
    // The refusal as the workbench's caller sees it, its causes too: the text any handler would log.
    try {
        $workbench->changeRecord($scope, $structureId, $id, 1, static fn (array $stored): array => (new ReflectionMethod($gateway, 'recordValues'))
            ->invoke($gateway, [$key => $forged], $workbench->readStructure($scope, $structureId, $actor), $scope, $stored), $actor);
        storageViewExpect(false, 'the write must be refused');
    } catch (InvalidArgumentException $refusal) {
        for ($cause = $refusal; $cause !== null; $cause = $cause->getPrevious()) {
            storageViewExpect(!$holds($cause->getMessage()), 'the exception does not repeat the value: ' . $key);
        }
    }
}
$told = array_map(static fn (StorageSecurityEvent $event): string => $event->type, $events->seen);
storageViewExpect(in_array('storage.record.created', $told, true), 'the events are heard: ' . json_encode(array_count_values($told)));
foreach ($events->seen as $event) {
    storageViewExpect(!$holds(json_encode(get_object_vars($event), JSON_THROW_ON_ERROR)), 'the event ' . $event->type . ' does not hold the value');
}
storageViewExpect($database() === $kept && !$holds($kept), 'the database is as it was and holds nothing of it');
storageViewExpect((string) file_get_contents((string) $log) === '', 'and nothing is written to the error log');
ini_set('error_log', (string) $logBefore);
unlink((string) $log);

// 4. Left out (the plain form does not hold them) or sent empty, they stay; the text the form emptied goes.
storageViewExpect($update($id, ['title' => 'Из формы'])['status'] === 'ok', 'the plain form saves');
storageViewExpect($update($id, ['title' => 'Из формы', 'document' => '', 'blocks' => null])['status'] === 'ok', 'sent empty');
storageViewExpect($current($id)->values['document'] == $document('Документ') && $current($id)->values['blocks'] == $blocks('Блок'), 'the content stays');
$id = $create(['title' => 'Страница', 'summary' => 'Кратко']);
storageViewExpect($update($id, ['title' => 'Другая'])['status'] === 'ok' && $current($id)->values['summary'] === 'Кратко', 'a text left out stays too');
foreach (['', null] as $empty) {
    storageViewExpect($update($id, ['title' => 'Другая', 'summary' => $empty])['status'] === 'ok' && !isset($current($id)->values['summary']), 'an emptied text is emptied');
    storageViewExpect($update($id, ['summary' => 'Кратко'])['status'] === 'ok' && $current($id)->values['title'] === 'Другая', 'one field is changed alone');
}
$refused = $update($id, ['title' => '']);
storageViewExpect($refused['status'] === 'rejected' && $refused['field'] === 'title', 'a required field is not emptied: ' . json_encode($refused));
// The card empties a field as before: it says so by name.
storageViewExpect(($save($id, ['summary' => ''])['answer'] ?? null) === 'applied' && !isset($current($id)->values['summary']) && $current($id)->values['title'] === 'Другая', 'emptied on the card');

// 4a. The plain form as a browser sends it: the fields it showed are in its own list, an unticked box and an empty multiple
// choice send nothing. They are emptied; the page's document is not in the form and stays to the byte, and so do its blocks.
$form = static fn (array $shown, array $sent): ?array => StorageRecordForm::changes(static function (string $name) use ($shown, $sent): mixed {
    if ($name === 'field_keys_json') {
        return json_encode(array_map(static fn (string $key): array => ['key' => $key, 'required' => $key === 'title'] + ($key === 'blocks' ? ['json' => true] : []), $shown));
    }
    $key = $shown[(int) substr($name, strlen('field_'))] ?? null;

    return $key === null ? null : ($sent[$key] ?? null);
});
$bytes = static fn (string $id): array => array_map(static fn (string $key): string => (string) json_encode(
    json_decode((string) $connection->table('larena_storage_record_versions')->where('record_id', $id)->orderByDesc('revision')->value('values_json'))->{$key} ?? null,
    JSON_UNESCAPED_UNICODE), ['document' => 'document', 'blocks' => 'blocks']);
$shown = ['title', 'summary', 'tags', 'agreed', 'blocks'];
$id = $create(['title' => 'Страница', 'summary' => 'Кратко', 'tags' => ['a', 'b'], 'agreed' => true, 'document' => $document('Документ'), 'blocks' => $blocks('Блок')]);
$before = $bytes($id);
$sent = $form($shown, ['title' => 'Из формы', 'summary' => 'Кратко', 'tags' => ['a', 'b'], 'agreed' => 'true', 'blocks' => json_encode($blocks('Блок'))]);
storageViewExpect($sent !== null && $update($id, $sent)['status'] === 'ok', 'the title is saved by the form: ' . json_encode($sent, JSON_UNESCAPED_UNICODE));
storageViewExpect($bytes($id) === $before && $before['document'] !== 'null' && $before['blocks'] !== 'null', 'the document and the blocks are the same to the byte: ' . json_encode($bytes($id)));
storageViewExpect($current($id)->values['title'] === 'Из формы' && $current($id)->values['tags'] === ['a', 'b'] && $current($id)->values['agreed'] === true, 'the rest is as sent');
$sent = $form($shown, ['title' => 'Из формы', 'summary' => '', 'blocks' => json_encode($blocks('Блок'))]);
storageViewExpect($sent !== null && array_key_exists('tags', $sent) && !array_key_exists('document', $sent) && $update($id, $sent)['status'] === 'ok', 'nothing ticked, nothing chosen: ' . json_encode($sent, JSON_UNESCAPED_UNICODE));
$now = $current($id)->values;
storageViewExpect(!isset($now['summary']) && !isset($now['tags']) && !isset($now['agreed']), 'the box, the choice and the text are emptied: ' . json_encode($now, JSON_UNESCAPED_UNICODE));
storageViewExpect($bytes($id) === $before, 'the content is still the same to the byte');
storageViewExpect($form($shown, ['title' => 'x', 'tags' => ['a']])['tags'] === ['a'] && StorageRecordForm::changes(static fn (): mixed => null) === null, 'another request is not the form');

// 4b. The card empties what it showed for editing and nothing else. The person's settings hide «summary» and take «tags»
// out of every group; the storage hides «note» from its lists, the card shows it among the rare ones.
$cardId = 'workbench.cards';
$workbench->createStructure($scope, ['structure_id' => $cardId, 'label' => 'Cards', 'fields' => [
    publishedSiteViewField('title', 10, 'string', 'public', ['max_length' => 200], false, true),
    publishedSiteViewField('summary', 20, 'text', 'public'),
    publishedSiteViewField('tags', 30, 'choices', 'public', ['options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']]]),
    publishedSiteViewField('agreed', 40, 'boolean', 'public'),
    publishedSiteViewField('note', 50, 'text', 'public') + ['hidden' => true],
    publishedSiteViewField('city', 60, 'string', 'public'),
    publishedSiteViewField('document', 70, 'composition', 'public'),
]], $actor);
$id = $workbench->createRecord($scope, $cardId, ['title' => 'Карточка', 'summary' => 'Кратко', 'tags' => ['a'], 'agreed' => true, 'note' => 'Заметка', 'city' => 'Париж',
    'document' => $document('Документ')], $actor)->recordId;
$before = $workbench->readRecord($scope, $cardId, $id, $actor)->values;
$onCard = ['collection' => $cardId, 'record_id' => $id];
$arranged = $port->raise($actor, $scope, 'view.save', ['collection' => $cardId, 'record_id' => $id, 'target' => ['kind' => 'personal', 'revision' => null], 'view' => [
    'schema_version' => 1, 'sections' => [], 'groups' => [], 'fields' => ['summary' => ['hidden' => true], 'tags' => ['group' => null]]]]);
storageViewExpect(($arranged['answer'] ?? null) === 'applied', 'the card is arranged: ' . json_encode($arranged));
$drawn = $port->raise($actor, $scope, 'record.load', $onCard);
$editable = [];
foreach ($drawn['record']['sections'] ?? [] as $section) {
    foreach ($section['groups'] as $group) {
        foreach ($group['fields'] as $field) {
            if (($section['hidden'] ?? false) !== true && ($group['hidden'] ?? false) !== true && ($field['hidden'] ?? false) !== true && ($field['readonly'] ?? false) !== true) {
                $editable[] = $field['key'];
            }
        }
    }
}
sort($editable);
storageViewExpect($editable === ['agreed', 'city', 'note', 'title'], 'the card shows for editing: ' . json_encode($editable));
$onCardSave = static fn (array $values, string $intent = 'record.save'): array => $port->raise($actor, $scope, $intent, $onCard + ['section' => 'main', 'group' => 'main', 'values' => $values,
    'revision' => $workbench->readRecord($scope, $cardId, $id, $actor)->revision]);
$onCardValues = static fn (): array => $workbench->readRecord($scope, $cardId, $id, $actor)->values;
storageViewExpect(($onCardSave(['title' => 'Другая'])['answer'] ?? null) === 'applied' && $onCardValues() == ['title' => 'Другая'] + $before, 'one field is saved, nothing is emptied: ' . json_encode($onCardValues(), JSON_UNESCAPED_UNICODE));
storageViewExpect(($onCardSave(['city' => ''], 'group.save')['answer'] ?? null) === 'applied' && $onCardValues() == array_diff_key(['title' => 'Другая'] + $before, ['city' => true]),
    'the one emptied goes, alone');
storageViewExpect(($onCardSave(['title' => 'Третья', 'agreed' => null, 'note' => ''])['answer'] ?? null) === 'applied'
    && $onCardValues() == ['title' => 'Третья', 'summary' => 'Кратко', 'tags' => ['a'], 'document' => $before['document']],
    'everything shown is emptied, the hidden, the one out of the view and the read-only stay: ' . json_encode($onCardValues(), JSON_UNESCAPED_UNICODE));
// What one save emptied is not carried into the next one.
storageViewExpect(($onCardSave(['city' => 'Рим', 'agreed' => true])['answer'] ?? null) === 'applied' && ($onCardSave(['title' => 'Четвёртая'])['answer'] ?? null) === 'applied'
    && $onCardValues()['city'] === 'Рим' && $onCardValues()['agreed'] === true, 'the next save empties nothing');

// 5. A changed value is checked as before.
$id = $create(['title' => 'Страница', 'summary' => $imported, 'tags' => ['a']]);
$refused = $save($id, ['summary' => 'Кратко: <b>другое</b>']);
storageViewExpect(($refused['answer'] ?? null) === 'refused' && isset($refused['errors']['summary']), 'markup typed into the text is refused: ' . json_encode($refused, JSON_UNESCAPED_UNICODE));
$refused = $save($id, ['tags' => ['nope']]);
storageViewExpect(($refused['answer'] ?? null) === 'refused' && $current($id)->revision === 1, 'an unknown option is refused: ' . json_encode($refused));

// 6. Another person's save (or the editor's) in between: a conflict, never a refused field, and nothing is written.
$id = $create(['title' => 'Страница', 'document' => $document('Первый')]);
$workbench->updateRecord($scope, $structureId, $id, 1, ['title' => 'Страница', 'document' => $document('Второй')], $actor);
storageViewExpect(($save($id, ['title' => 'Поздно'], 1)['answer'] ?? null) === 'conflict', 'the card says the record moved');
$stale = $update($id, ['title' => 'Поздно', 'document' => $document('Первый')], 1);
storageViewExpect($stale['status'] === 'rejected' && $stale['reason_code'] === 'storage_workbench_revision_conflict', 'the gateway too: ' . json_encode($stale));
storageViewExpect($current($id)->revision === 2 && $current($id)->values['document'] == $document('Второй'), 'the later document stays');

// 7. A role may change records without the section's right to read them (its rights are chosen one by one): its write goes
// on as it did, the editor's fields it cannot send stay, and it is refused no more than before.
$writer = StorageViewFixtureAccess::WITHOUT_RECORD_READ;
$writers = storageViewRuntime($connection, new SqliteStorageViewDdl($connection), $actor, $scope, readers: [$writer])['workbench'];
$asWriter = static fn (string $id, array $values, int $revision): array => $sectionOver($writers)->dispatch($writer, $scope, 'record.update', ['structure_id' => $structureId,
    'record_id' => $id, 'expected_revision' => $revision, 'values' => $values]);
$id = $create(['title' => 'Страница', 'document' => $document('Документ'), 'blocks' => $blocks('Блок')]);
$denied = null;
try {
    $writers->readRecord($scope, $structureId, $id, $writer);
} catch (Larena\Storage\Exceptions\StorageRejected $rejected) {
    $denied = $rejected->reasonCode;
}
storageViewExpect($denied === 'storage_workbench_scope_denied', 'the person may not read the record in the section: ' . json_encode($denied));
$written = $asWriter($id, ['title' => 'Без чтения'], 1);
storageViewExpect($written['status'] === 'ok', 'and changes it: ' . json_encode($written));
storageViewExpect($current($id)->values['title'] === 'Без чтения' && $current($id)->values['document'] == $document('Документ') && $current($id)->values['blocks'] == $blocks('Блок'),
    'the editor\'s fields stay');
storageViewExpect(($asWriter($id, ['title' => 'x', 'document' => $document('Подмена')], 2)['reason_code'] ?? null) === StorageSectionGateway::FIELD_VALUE_INVALID, 'a document past the editor is refused');
storageViewExpect(($asWriter($id, ['title' => 'x'], 1)['reason_code'] ?? null) === 'storage_workbench_revision_conflict' && $current($id)->revision === 2, 'a stale revision is a conflict');

// 8. The card's «⋯» menu leads to the page editor.
$controller = (string) file_get_contents(__DIR__ . '/../../src/Admin/Http/Controllers/StorageSectionController.php');
storageViewExpect(str_contains($controller, "['menu_links' => array_map(") && str_contains($controller, "'/document/'.\$field['key']"), 'the editor\'s address stands in the card\'s menu');

echo "StorageRecordCardEditorFieldsTest passed.\n";
