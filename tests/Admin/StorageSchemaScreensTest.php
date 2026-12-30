<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Admin\Record\AdminRecordLayoutStore;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Setting\Persistence\DatabaseSettingValueRepository;
use Larena\Setting\Persistence\DatabaseViewSettingsStore;
use Larena\Setting\Runtime\PersistentSettingRuntime;
use Larena\Setting\ViewConfig\ViewConfigStore;
use Larena\Storage\Admin\DataviewListPreferences;
use Larena\Storage\Admin\StorageReferenceLabelResolver;
use Larena\Storage\Admin\StorageSchemaDataviewPort;
use Larena\Storage\Admin\StorageSchemaPropertyViewPort;
use Larena\Storage\Admin\StorageSchemaRecords;
use Larena\Storage\Admin\StorageSchemaScreens;
use Larena\Storage\PackageSchemas\PackageSchemaRights;
use Larena\Storage\PackageSchemas\ShortTokenSchemas;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Sites\SchemaSites;
use Larena\Storage\Sites\WorkingSites;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

/*
 * D-1 of larena-server-registration#22: a package declares its schema (StorageSchemaScreens) and the admin's list and
 * record card answer it with no port of the package's own, on SQLite:
 * - the list: a numbered page of StorageRecordSearch with the declared labels, search fields and sortable fields;
 *   the workbench list's own saved views, column settings and view state, under the schema id;
 * - the selected records to the archive after the person confirmed exactly that batch;
 * - «Сделать основным» as a row action of a related list and as an intent of the card (switchPrimary);
 * - the card: the declared fields, the related lists by the related schema's port, save at the revision (a field the
 *   screen does not show keeps its value), create under the declared owner prefix, archive; a stale save conflicts;
 * - rights: a person without storage.record.update reads only.
 */
$path = tempnam(sys_get_temp_dir(), 'larena-storage-schema-screens-');
if (!is_string($path)) {
    throw new RuntimeException('storage_schema_screens_tempfile_failed');
}
$container = new Container();
Container::setInstance($container);
$capsule = new Capsule($container);
$capsule->addConnection(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
$capsule->setAsGlobal();
$connection = $capsule->getConnection();
$container->instance('db', $capsule->getDatabaseManager());
$container->instance('db.schema', $connection->getSchemaBuilder());
$container->instance('router', new Router(new Dispatcher($container), $container));
Facade::clearResolvedInstances();
Schema::swap($connection->getSchemaBuilder());
DB::swap($capsule->getDatabaseManager());
Route::swap($container->make('router'));

try {
    $actor = 'actor:admin:alpha';
    $scope = 'scope:site';
    $viewer = 'actor:viewer:beta';
    storageViewInstall($connection);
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
    $runtime = storageViewRuntime($connection, new SqliteStorageViewDdl($connection), $actor, $scope, readers: [$viewer]);
    $storage = $runtime['storage'];
    $access = new StorageViewFixtureAccess($actor, $scope, [$viewer]);
    $search = new DatabaseStorageRecordSearch($connection, PropertyTypeRegistry::builtIns(), $access, $storage, $runtime['views']);

    // The package's schemas, registered as any package registers them, and declared for the admin.
    $field = static fn (string $key, string $type = 'string', bool $required = false): array => ['key' => $key, 'type' => $type, 'type_version' => 1, 'required' => $required, 'visibility' => 'admin', 'constraints' => []];
    $clients = $storage->registerSchemaVersion(['schema_id' => 'registration.client', 'owner_package' => 'larena/registration',
        'fields' => [$field('name', 'string', true), $field('email'), $field('sites', 'integer'), $field('note', 'text')]], null, $actor)->ref;
    $entities = $storage->registerSchemaVersion(['schema_id' => 'registration.legal_entity', 'owner_package' => 'larena/registration',
        'fields' => [$field('client', 'string', true), $field('name', 'string', true), $field('inn'), $field('is_main', 'boolean')]], null, $actor)->ref;
    $screens = new StorageSchemaScreens();
    $screens->register(['schema_id' => 'registration.client', 'label' => 'Клиенты',
        'fields' => ['name' => 'Название', 'email' => 'Почта', 'sites' => 'Сайтов'],
        'search' => ['name', 'email'], 'sort' => ['name', 'sites', '_created_at'], 'owner_prefix' => 'client:',
        'related' => [['schema_id' => 'registration.legal_entity', 'field' => 'client']], 'page' => 'admin/registration/clients']);
    $screens->register(['schema_id' => 'registration.legal_entity', 'label' => 'Юрлица',
        'fields' => ['name' => 'Название', 'inn' => 'ИНН', 'is_main' => 'Основное', 'client' => 'Клиент'],
        'primary' => ['field' => 'is_main', 'group' => 'client']]);
    foreach ([['schema_id' => 'workbench.orders', 'label' => 'x'], ['schema_id' => 'registration.client'], ['schema_id' => 'registration.client', 'label' => 'x', 'colour' => 'red'],
        ['schema_id' => 'registration.client', 'label' => 'x', 'primary' => ['field' => 'Is-Main']]] as $bad) {
        try {
            $screens->register($bad);
            throw new RuntimeException('a bad declaration was taken: ' . json_encode($bad));
        } catch (InvalidArgumentException) {
        }
    }

    $ids = [];
    foreach (['ООО Ромашка', 'ИП Ромашкин', 'АО Василёк', 'ООО Лютик', 'ООО Одуванчик'] as $n => $name) {
        $ids[$name] = $storage->create('client:' . $n, $clients, ['name' => $name, 'email' => 'c' . $n . '@example.test', 'sites' => $n, 'note' => 'внутренняя заметка ' . $n], $actor)->ref()->recordId;
    }
    $client = $ids['ООО Ромашка'];
    $entity = static fn (string $owner, string $name, bool $main): string => $storage->create($owner, $entities, ['client' => $client, 'name' => $name, 'inn' => '77010000' . strlen($name), 'is_main' => $main], $actor)->ref()->recordId;
    $alpha = $entity('le:a', 'ООО «Альфа»', true);
    $beta = $entity('le:b', 'ООО «Бета»', false);

    $translator = new class implements Translator {
        /** @var array<string, string> */
        public array $words = ['larena-storage::admin.schema_screens.make_primary' => 'Сделать основным', 'larena-admin::admin.row_actions.view' => 'Открыть',
            'larena-admin::admin.row_actions.edit' => 'Изменить', 'larena-storage::admin.section.confirm_bulk' => 'В архив: :count'];

        public function get($key, array $replace = [], $locale = null)
        {
            $words = $this->words[$key] ?? $key;
            foreach ($replace as $name => $value) {
                $words = str_replace(':' . $name, (string) $value, $words);
            }

            return $words;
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
    };
    $exceptions = new class implements ExceptionHandler {
        /** @var list<Throwable> */
        public array $reported = [];

        public function report(Throwable $e)
        {
            $this->reported[] = $e;
        }

        public function shouldReport(Throwable $e)
        {
            return true;
        }

        public function render($request, Throwable $e)
        {
            throw $e;
        }

        public function renderForConsole($output, Throwable $e)
        {
        }
    };
    $records = new StorageSchemaRecords($screens, $storage, $search, $access, $translator);
    $values = new DatabaseSettingValueRepository($connection);
    $lists = new DataviewListPreferences($access, $runtime['workbench'], new PersistentSettingRuntime($values, $connection), $values, ViewConfigStore::on($connection), $records);
    $labels = (new ReflectionClass(StorageReferenceLabelResolver::class))->newInstanceWithoutConstructor();
    $port = new StorageSchemaDataviewPort($records, $lists, $labels, $translator, $exceptions);
    $raise = static fn (string $schema, string $intent, array $payload, ?string $who = null): array => $port->raise($who ?? $actor, $scope, $schema, $intent, $payload);
    $query = static fn (array $asked = [], string $schema = 'registration.client'): array => $raise($schema, 'query.change', ['sequence' => 7, 'query' => $asked + ['page' => 1, 'per_page' => 20]]);
    $names = static fn (array $answer): array => array_map(static fn (array $row): string => (string) $row['display_values']['name'], $answer['data']['records']);

    // 1. The list: the declared columns and labels, the declared sortable fields.
    $first = $query();
    storageViewExpect($first['answer'] === 'applied' && $first['sequence'] === 7 && $first['data']['total'] === 5 && $first['data']['total_exact'] === true,
        'the first page: ' . json_encode($first) . json_encode(array_map(static fn (Throwable $e): string => $e->getMessage(), $exceptions->reported)));
    storageViewExpect(array_column($first['data']['columns'], 'label', 'key') === ['name' => 'Название', 'email' => 'Почта', 'sites' => 'Сайтов'],
        'the declared columns: ' . json_encode(array_column($first['data']['columns'], 'label', 'key')));
    storageViewExpect(array_column($first['data']['columns'], 'sortable', 'key') === ['name' => true, 'email' => false, 'sites' => true], 'the declared sortable fields');
    // The row on a phone is titled by the record's name, never by whatever column has no place of its own.
    storageViewExpect(array_column($first['data']['columns'], 'list', 'key') === ['name' => 'title', 'email' => 'supporting', 'sites' => 'supporting']
        && array_column($first['data']['columns'], 'role', 'key') === ['name' => 'title'], 'the title of a row: ' . json_encode($first['data']['columns']));
    storageViewExpect(!isset($first['data']['records'][0]['display_values']['note']), 'a field the screen does not declare is not shown');
    storageViewExpect($first['data']['capabilities']['saved-views'] === true && $first['data']['capabilities']['bulk-under-filter'] === false, 'capabilities');
    storageViewExpect(array_column($first['data']['row_actions'], 'label', 'id') === ['record.view' => 'Открыть', 'record.edit' => 'Изменить'], 'row actions');

    // Search in the declared fields, a sort, a filter, a sort the screen does not allow.
    $found = $query(['search' => 'РОМАШ', 'sort' => [['key' => 'name', 'direction' => 'asc']]]);
    storageViewExpect($names($found) === ['ИП Ромашкин', 'ООО Ромашка'] && $found['data']['total'] === 2, 'search and sort: ' . implode(', ', $names($found)));
    storageViewExpect($query(['search' => 'заметка'])['data']['total'] === 0, 'an undeclared field is not searched');
    $filtered = $query(['filters' => ['sites' => ['operator' => 'gte', 'value' => '3']], 'sort' => [['key' => 'sites', 'direction' => 'desc']]]);
    storageViewExpect($names($filtered) === ['ООО Одуванчик', 'ООО Лютик'], 'a filter: ' . implode(', ', $names($filtered)) . json_encode($filtered['data']['echo'] ?? null));
    storageViewExpect($query(['sort' => [['key' => 'email', 'direction' => 'asc']]])['reason'] === 'sort_invalid', 'a sort the screen does not allow');
    storageViewExpect($raise('registration.unknown', 'query.change', ['sequence' => 1, 'query' => []])['reason'] === 'collection_unavailable', 'an undeclared schema');
    $paged = $query(['per_page' => 2, 'page' => 3]);
    storageViewExpect(count($paged['data']['records']) === 1 && $paged['data']['total'] === 5, 'the last page');

    // 2. Saved views and column settings: the workbench list's own, kept under the schema id.
    $saved = $raise('registration.client', 'view.save', ['key' => 'romashki', 'label' => 'Ромашки', 'query' => ['filters' => ['sites' => ['operator' => 'lte', 'value' => '1']], 'per_page' => 20]]);
    storageViewExpect($saved['answer'] === 'applied' && is_string($saved['key']), 'a personal view: ' . json_encode($saved));
    $opened = $raise('registration.client', 'view.open', ['key' => $saved['key']]);
    storageViewExpect($opened['answer'] === 'applied' && $opened['data']['total'] === 2, 'the view opens with its query: ' . json_encode($opened['data']['total'] ?? $opened));
    storageViewExpect(array_column($query()['data']['saved_views'], 'label') === ['Ромашки'], 'the view is listed');
    // «Все записи», the filter window's entry of the page itself, is the list without a view.
    $plain = $raise('registration.client', 'view.open', ['key' => 'default']);
    storageViewExpect($plain['answer'] === 'applied' && $plain['data']['total'] === $query()['data']['total']
        && $plain['data']['column_settings']['target']['kind'] !== 'saved_view', 'all records open: ' . json_encode($plain['reason'] ?? null));
    storageViewExpect($raise('registration.client', 'view.open', ['key' => 'default', 'query' => []])['reason'] === 'view_unknown', 'nothing but the key');
    $translator->words['larena-admin::admin.record_list.all_records'] = 'Все записи';
    foreach ([['label' => 'Все записи'], ['label' => ' все записи '], []] as $named) {
        $unnamed = $raise('registration.client', 'view.save', ['key' => 'default', 'query' => ['per_page' => 50]] + $named);
        storageViewExpect($unnamed['answer'] === 'refused' && $unnamed['reason'] === 'view_name_required' && $unnamed['message'] !== '', 'no view of the page\'s entry: ' . json_encode($unnamed));
    }
    storageViewExpect(count($query()['data']['saved_views']) === 1, 'nothing was made');
    storageViewExpect($raise('registration.client', 'view.delete', ['key' => 'default'])['reason'] === 'view_unknown', 'nothing to delete');
    $own = $raise('registration.client', 'view.save', ['key' => 'default', 'label' => 'Свой', 'query' => ['per_page' => 50]]);
    storageViewExpect($own['answer'] === 'applied' && $own['key'] !== 'default', 'a name of its own makes a view');
    storageViewExpect($raise('registration.client', 'view.delete', ['key' => $own['key']])['answer'] === 'applied', 'and it goes');
    storageViewExpect($raise('registration.client', 'view.open', ['key' => 'unknown'])['reason'] === 'view_unknown', 'another unknown view is refused');
    $revision = $query()['data']['column_settings']['layers']['personal']['revision'];
    $columns = $raise('registration.client', 'settings.save_personal', ['columnSettings' => ['email' => ['visible' => false]], 'base_revision' => $revision]);
    storageViewExpect($columns['answer'] === 'applied', 'column settings: ' . json_encode($columns));
    storageViewExpect(array_column($query()['data']['columns'], 'visible', 'key')['email'] === false, 'the hidden column reads back');
    $prefs = $raise('registration.client', 'preferences.save', ['preferences' => ['page_size' => 50], 'base_revision' => 0]);
    storageViewExpect($prefs['answer'] === 'applied' && $query()['data']['preferences']['page_size'] === 50, 'the view state');
    storageViewExpect($raise('registration.client', 'settings.save_shared', ['columnSettings' => [], 'base_revision' => 0, 'target' => 'shared'], $viewer)['answer'] === 'unavailable',
        'settings for everyone need the right to configure lists');

    // 3. The selected records to the archive: confirmed for exactly that batch.
    $rows = array_column($query(['search' => 'лютик'])['data']['records'], 'revision', 'id');
    $asked = $raise('registration.client', 'bulk.apply_selected', ['action_id' => 'archive', 'record_ids' => array_keys($rows), 'revisions' => $rows]);
    storageViewExpect($asked['reason'] === 'confirm_required' && $asked['data']['confirm']['summary'] === 'В архив: 1', 'asked to confirm: ' . json_encode($asked));
    storageViewExpect($raise('registration.client', 'bulk.apply_selected', ['action_id' => 'archive', 'record_ids' => array_keys($rows), 'revisions' => $rows, 'confirm' => 'nope'])['reason'] === 'confirm_mismatch', 'another digest');
    $stale = $raise('registration.client', 'bulk.apply_selected', ['action_id' => 'archive', 'record_ids' => array_keys($rows), 'revisions' => array_map(static fn (int $r): int => $r + 1, $rows)]);
    storageViewExpect($stale['answer'] === 'conflict', 'a stale row is a conflict');
    storageViewExpect($raise('registration.client', 'bulk.apply_selected', ['action_id' => 'archive', 'record_ids' => array_keys($rows), 'revisions' => $rows, 'confirm' => $asked['data']['confirm']['digest']])
        === ['answer' => 'applied', 'count' => 1], 'archived');
    storageViewExpect($query()['data']['total'] === 4 && $query(['include_archived' => true])['data']['total'] === 5, 'the archived record leaves the list');

    // A record that is not there is said in words, not by the reason's code alone.
    $gone = $raise('registration.client', 'record.open', ['record_ids' => ['record-' . str_repeat('0', 32)]]);
    storageViewExpect([$gone['reason'], $gone['message'] ?? null] === ['record_unknown', $translator->get('larena-storage::admin.section.record_unknown')], json_encode($gone));

    // 4. «Сделать основным» as a row action of the legal entities listed under the client.
    $under = $query(['filters' => ['client' => ['operator' => 'in', 'values' => [$client]]]], 'registration.legal_entity');
    $byId = array_column($under['data']['records'], null, 'id');
    storageViewExpect($under['data']['total'] === 2 && in_array('record.make_primary', $byId[$beta]['actions'], true) && !in_array('record.make_primary', $byId[$alpha]['actions'], true),
        'the main entity is not offered, the other is: ' . json_encode($under['data']['records'] ?? $under));
    storageViewExpect(array_column($under['data']['row_actions'], 'label', 'id')['record.make_primary'] === 'Сделать основным', 'the action is named');
    $switched = $raise('registration.legal_entity', 'record.mutate', ['record_ids' => [$beta], 'action_id' => 'make_primary', 'revisions' => [$beta => $byId[$beta]['revision']]]);
    storageViewExpect($switched['answer'] === 'applied', 'made main: ' . json_encode($switched));
    $main = static fn (string $id): bool => $records->read('registration.legal_entity', $id, $actor)?->values['is_main'] === true;
    storageViewExpect($main($beta) && !$main($alpha), 'the main entity moved in one go');
    storageViewExpect($raise('registration.legal_entity', 'record.mutate', ['record_ids' => [$alpha], 'action_id' => 'make_primary', 'revisions' => [$alpha => 1]])['answer'] === 'conflict',
        'a stale row is a conflict');

    // 5. The card: the declared fields, the related list, a save, a stale save, create, archive.
    $card = new StorageSchemaPropertyViewPort($records, new AdminRecordLayoutStore(\Larena\Setting\Runtime\ViewSettings::on($connection)));
    $loaded = $card->raise($actor, $scope, 'record.load', ['collection' => 'registration.client', 'record_id' => $client]);
    storageViewExpect($loaded['answer'] === 'applied', 'the card loads: ' . json_encode($loaded));
    $shown = [];
    foreach ($loaded['record']['sections'] as $section) {
        foreach ($section['groups'] as $group) {
            foreach ($group['fields'] ?? [] as $cardField) {
                $shown[$cardField['key']] = $cardField['label'] ?? null;
            }
        }
    }
    storageViewExpect(array_keys($shown) === ['name', 'email', 'sites'] && $shown['name'] === 'Название', 'the card shows the declared fields: ' . json_encode($shown));
    $related = array_values($loaded['record']['larena_related'] ?? []);
    storageViewExpect(count($related) === 1 && $related[0]['structure_id'] === 'registration.legal_entity' && $related[0]['field'] === 'client' && $related[0]['port'] === '/admin/storage/port',
        'the related list: ' . json_encode($related));
    storageViewExpect(($loaded['record']['address'] ?? null) === '/admin/registration/clients?record_id=' . $client . '&record_mode=view#admin-record-view', 'the record opens on the declared page');
    storageViewExpect($loaded['record']['actions'] === ['record.edit', 'record.delete'], 'the person edits and archives');
    $grouped = $card->raise($actor, $scope, 'group.load', ['collection' => 'registration.client', 'record_id' => $client, 'group' => null]);
    storageViewExpect($grouped['answer'] === 'applied', 'group.load: ' . json_encode($grouped['reason'] ?? null));
    $revision = $loaded['record']['revision'];
    $save = $card->raise($actor, $scope, 'record.save', ['collection' => 'registration.client', 'record_id' => $client, 'revision' => $revision,
        'values' => ['name' => 'ООО Ромашка-2', 'email' => 'new@example.test', 'sites' => 7]]);
    storageViewExpect($save['answer'] === 'applied', 'saved: ' . json_encode($save));
    $now = $records->read('registration.client', $client, $actor);
    storageViewExpect($now?->values['name'] === 'ООО Ромашка-2' && $now->values['note'] === 'внутренняя заметка 0', 'the save keeps the undeclared field: ' . json_encode($now?->values));
    $stale = $card->raise($actor, $scope, 'record.save', ['collection' => 'registration.client', 'record_id' => $client, 'revision' => $revision,
        'values' => ['name' => 'Другое', 'email' => '', 'sites' => 1]]);
    storageViewExpect($stale['answer'] === 'conflict', 'a stale save: ' . json_encode($stale));
    $created = $card->raise($actor, $scope, 'record.create', ['collection' => 'registration.client', 'values' => ['name' => 'ООО Новый', 'email' => 'n@example.test', 'sites' => 0]]);
    storageViewExpect($created['answer'] === 'applied' && is_string($created['record_id']), 'created: ' . json_encode($created));
    $owner = $connection->table('larena_storage_records')->where('record_id', $created['record_id'])->value('owner_ref');
    storageViewExpect(is_string($owner) && preg_match('/^client:[0-9a-f]{32}$/', $owner) === 1, 'created under the declared owner prefix');
    storageViewExpect($card->raise($actor, $scope, 'record.create', ['collection' => 'registration.legal_entity', 'values' => ['name' => 'x', 'client' => $client]])['answer'] !== 'applied',
        'no create without an owner prefix');
    $fresh = $card->raise($actor, $scope, 'record.load', ['collection' => 'registration.client', 'record_id' => $created['record_id']]);
    $deleted = $card->raise($actor, $scope, 'record.delete', ['collection' => 'registration.client', 'record_id' => $created['record_id'], 'revision' => $fresh['record']['revision']]);
    storageViewExpect($deleted['answer'] === 'applied' && StorageSchemaRecords::archived($records->read('registration.client', $created['record_id'], $actor)), 'archived from the card');

    // «Сделать основным» from the entity's own card, and the history stays the admin's (D-3).
    $alphaRevision = $records->read('registration.legal_entity', $alpha, $actor)->ref->revision;
    $made = $card->raise($actor, $scope, 'record.make_primary', ['collection' => 'registration.legal_entity', 'record_id' => $alpha, 'revision' => $alphaRevision]);
    storageViewExpect($made['answer'] === 'applied' && $main($alpha) && !$main($beta), 'made main from the card: ' . json_encode($made));
    storageViewExpect($card->raise($actor, $scope, 'record.make_primary', ['collection' => 'registration.legal_entity', 'record_id' => $alpha, 'revision' => $made['revision'] ?? 0])['answer'] === 'refused',
        'the main one is not made main again');
    storageViewExpect($card->raise($actor, $scope, 'record.history', ['collection' => 'registration.client', 'record_id' => $client])['reason'] === 'not-offered', 'the history is not answered here');

    // The write rule `required_on_create`: the form of a new record marks the field, the card of a record marks it once it
    // is filled, and the refusal of a value cleared is said under that field.
    $storage->registerSchemaVersion(['schema_id' => 'registration.contact', 'owner_package' => 'larena/registration',
        'fields' => [$field('name'), ['required_on_create' => true] + $field('email')]], null, $actor);
    $screens->register(['schema_id' => 'registration.contact', 'label' => 'Контакты', 'fields' => ['name' => 'Название', 'email' => 'Почта'], 'owner_prefix' => 'contact:']);
    $held = $records->structure($scope, 'registration.contact', $actor);
    $marked = static fn (?array $values): bool => array_column($held->formFields($values), 'required', 'key')['email'];
    storageViewExpect($held->requiredOnCreate === ['email'] && $marked(null) && $marked(['email' => 'a@example.test']) && !$marked([]), 'the form marks the field');
    $contact = static fn (array $values): array => $card->raise($actor, $scope, 'record.create', ['collection' => 'registration.contact', 'values' => $values]);
    $said = $contact(['name' => 'Анна', 'email' => '']);
    storageViewExpect($said['answer'] === 'refused' && isset($said['errors']['email']) && !isset($said['errors']['name']), 'a new record without the value is refused under it: ' . json_encode($said));
    $made = $contact(['name' => 'Анна', 'email' => 'anna@example.test']);
    storageViewExpect($made['answer'] === 'applied', 'a full record is created: ' . json_encode($made));
    $said = $card->raise($actor, $scope, 'record.save', ['collection' => 'registration.contact', 'record_id' => $made['record_id'], 'revision' => 1, 'values' => ['name' => 'Анна Б', 'email' => ' ']]);
    storageViewExpect($said['answer'] === 'refused' && isset($said['errors']['email']) && !isset($said['errors']['name']), 'the value is not cleared: ' . json_encode($said));

    // 6. Rights: a person without storage.record.update and .delete reads only.
    $readOnly = new class($access) implements ActorOperationAuthorizer {
        public function __construct(private ActorOperationAuthorizer $inner)
        {
        }

        public function assertAllowed(string $actor, string $operation): void
        {
            if (in_array($operation, ['storage.record.update', 'storage.record.delete', 'storage.record.create'], true)) {
                throw new RuntimeException('denied');
            }
            $this->inner->assertAllowed($actor, $operation);
        }
    };
    $viewerRecords = new StorageSchemaRecords($screens, $storage, $search, $readOnly, $translator);
    $viewerPort = new StorageSchemaDataviewPort($viewerRecords, $lists, $labels, $translator, $exceptions);
    $viewed = $viewerPort->raise($viewer, $scope, 'registration.client', 'query.change', ['sequence' => 1, 'query' => []]);
    storageViewExpect($viewed['answer'] === 'applied' && array_unique(array_merge(...array_column($viewed['data']['records'], 'actions'))) === ['record.view'], 'the viewer only opens');
    $viewerCard = new StorageSchemaPropertyViewPort($viewerRecords, new AdminRecordLayoutStore(\Larena\Setting\Runtime\ViewSettings::on($connection)));
    $read = $viewerCard->raise($viewer, $scope, 'record.load', ['collection' => 'registration.client', 'record_id' => $client]);
    storageViewExpect($read['answer'] === 'applied' && $read['record']['actions'] === [], 'the viewer reads the card');
    storageViewExpect($viewerCard->raise($viewer, $scope, 'record.save', ['collection' => 'registration.client', 'record_id' => $client, 'revision' => $read['record']['revision'],
        'values' => ['name' => 'x', 'email' => '', 'sites' => 1]])['answer'] === 'refused', 'the viewer does not save');
    storageViewExpect($viewerPort->raise($viewer, $scope, 'registration.client', 'bulk.apply_selected', ['action_id' => 'archive', 'record_ids' => [$client], 'revisions' => [$client => 1]])['reason'] === 'bulk_archive_denied',
        'the viewer does not archive');

    // 7. `reason_required` (G6): a schema whose definition says so; the card and the list refuse a change without a
    // reason and say why; with one it goes. The screen declares nothing about it.
    $strictClients = $storage->registerSchemaVersion(['schema_id' => 'registration.strict_client', 'owner_package' => 'larena/registration', 'reason_required' => true,
        'fields' => [$field('name', 'string', true), $field('email'), $field('sites', 'integer')]], null, $actor)->ref;
    $strictEntities = $storage->registerSchemaVersion(['schema_id' => 'registration.strict_entity', 'owner_package' => 'larena/registration', 'reason_required' => true,
        'fields' => [$field('client', 'string', true), $field('name', 'string', true), $field('is_main', 'boolean')]], null, $actor)->ref;
    $screens->register(['schema_id' => 'registration.strict_client', 'label' => 'Клиенты', 'fields' => ['name' => 'Название', 'email' => 'Почта', 'sites' => 'Сайтов'], 'owner_prefix' => 'client:']);
    $screens->register(['schema_id' => 'registration.strict_entity', 'label' => 'Юрлица', 'primary' => ['field' => 'is_main', 'group' => 'client']]);
    $client = $storage->create('strict:1', $strictClients, ['name' => 'ООО Ромашка-2', 'email' => 'a@example.test', 'sites' => 1], $actor)->ref()->recordId;
    $alpha = $storage->create('strict-le:a', $strictEntities, ['client' => $client, 'name' => 'Альфа', 'is_main' => true], $actor)->ref()->recordId;
    $beta = $storage->create('strict-le:b', $strictEntities, ['client' => $client, 'name' => 'Бета', 'is_main' => false], $actor)->ref()->recordId;
    $main = static fn (string $id): bool => $records->read('registration.strict_entity', $id, $actor)?->values['is_main'] === true;
    $translator->words['larena-storage::admin.schema_screens.reason_required'] = 'Укажите причину изменения';
    $translator->words['larena-storage::admin.schema_screens.required_missing'] = 'Заполните обязательные поля';
    $strictRecords = $records;
    $strictCard = $card;
    $strictList = $port;
    $revisionNow = static fn (string $schema, string $id): int => $records->read($schema, $id, $actor)->ref->revision;
    $savePayload = static fn (array $extra = []): array => ['collection' => 'registration.strict_client', 'record_id' => $client, 'revision' => $revisionNow('registration.strict_client', $client),
        'values' => ['name' => 'ООО Ромашка-3', 'email' => 'new@example.test', 'sites' => 7]] + $extra;
    $noReason = $strictCard->raise($actor, $scope, 'record.save', $savePayload());
    storageViewExpect($noReason['answer'] === 'refused' && $noReason['reason'] === 'reason_required', 'the card refuses a save without a reason: ' . json_encode($noReason, JSON_UNESCAPED_UNICODE));
    storageViewExpect($records->read('registration.strict_client', $client, $actor)->values['name'] === 'ООО Ромашка-2', 'the refused save wrote nothing');
    $withReason = $strictCard->raise($actor, $scope, 'record.save', $savePayload(['reason' => 'Письмо клиента']));
    storageViewExpect($withReason['answer'] === 'applied' && $records->read('registration.strict_client', $client, $actor)->values['name'] === 'ООО Ромашка-3', 'saved with a reason: ' . json_encode($withReason));
    $blank = $strictCard->raise($actor, $scope, 'record.save', ['values' => ['name' => '', 'email' => 'new@example.test', 'sites' => 7]] + $savePayload(['reason' => 'Пустое название']));
    storageViewExpect($blank['answer'] === 'refused' && isset($blank['errors']['name']), 'an empty required field is refused under it: ' . json_encode($blank, JSON_UNESCAPED_UNICODE));
    // Past the form's own check (a value Property empties, larena-property#4), Storage's refusal is said in the section's words.
    $method = new ReflectionMethod(StorageSchemaPropertyViewPort::class, 'reasonMessage');
    storageViewExpect($method->invoke($strictCard, 'storage_record_required_field_missing') === 'Заполните обязательные поля' && $method->invoke($strictCard, 'other') === null,
        'Storage\'s «required» refusal has the section\'s words');
    $strictDelete = $strictCard->raise($actor, $scope, 'record.delete', ['collection' => 'registration.strict_client', 'record_id' => $client, 'revision' => $revisionNow('registration.strict_client', $client)]);
    storageViewExpect($strictDelete['answer'] === 'refused' && $strictDelete['reason'] === 'reason_required', 'the card refuses an archive without a reason: ' . json_encode($strictDelete));
    $strictCreated = $strictCard->raise($actor, $scope, 'record.create', ['collection' => 'registration.strict_client', 'values' => ['name' => 'ООО Без причины', 'email' => 'r@example.test', 'sites' => 0]]);
    storageViewExpect($strictCreated['answer'] === 'applied', 'creating needs no reason: ' . json_encode($strictCreated));
    $strictMain = $strictCard->raise($actor, $scope, 'record.make_primary', ['collection' => 'registration.strict_entity', 'record_id' => $beta, 'revision' => $revisionNow('registration.strict_entity', $beta)]);
    storageViewExpect($strictMain['answer'] === 'refused' && $strictMain['reason'] === 'reason_required', '«make main» without a reason: ' . json_encode($strictMain));
    $listMain = $strictList->raise($actor, $scope, 'registration.strict_entity', 'record.mutate', ['record_ids' => [$beta], 'action_id' => 'make_primary', 'revisions' => [$beta => $revisionNow('registration.strict_entity', $beta)]]);
    storageViewExpect($listMain['answer'] === 'refused' && $listMain['reason'] === 'reason_required' && $listMain['message'] === 'Укажите причину изменения',
        'the list refuses «make main» without a reason and says why: ' . json_encode($listMain, JSON_UNESCAPED_UNICODE));
    storageViewExpect(!$main($beta), 'the refused «make main» wrote nothing');
    $listMainWith = $strictList->raise($actor, $scope, 'registration.strict_entity', 'record.mutate', ['record_ids' => [$beta], 'action_id' => 'make_primary',
        'revisions' => [$beta => $revisionNow('registration.strict_entity', $beta)], 'reason' => 'Основное сменилось']);
    storageViewExpect($listMainWith['answer'] === 'applied' && $main($beta), 'with a reason the list makes it main: ' . json_encode($listMainWith));

    // 8. The rights the package names for its schema: until it names one, the list and the card refuse in words.
    $translator->words['larena-storage::admin.schema_screens.rights_undeclared'] = 'Пакет ещё не назвал право';
    $registered = $storage->registerSchemaVersion(['schema_id' => 'registration.packaged', 'owner_package' => 'larena/registration', 'fields' => [$field('name', 'string', true)]], null, $actor)->ref;
    $connection->table('larena_storage_schema_versions')->where('schema_id', 'registration.packaged')->update(['created_by' => 'system:package:larena/registration']);
    $screens->register(['schema_id' => 'registration.packaged', 'label' => 'Записи пакета', 'fields' => ['name' => 'Название'], 'owner_prefix' => 'packaged:']);
    $packaged = $storage->create('packaged:1', $registered, ['name' => 'Запись'], $actor)->ref()->recordId;
    $portsWith = static function (PackageSchemaRights $rights) use ($connection, $screens, $storage, $search, $access, $translator, $lists, $labels, $exceptions): array {
        $nowhere = new class implements WorkingSites {
            public function worksIn(string $subjectRef, string $siteRef): bool
            {
                return false;
            }

            public function worksInEverySite(string $subjectRef): bool
            {
                return false;
            }
        };
        $asked = new ShortTokenSchemas($connection, null, null, new SchemaSites($connection, $nowhere, static fn (string $scope): ?string => null, static fn (): array => [], $rights, static fn (string $who, string $right): bool => true));
        $own = new StorageSchemaRecords($screens, $storage, $search, $access, $translator, $asked);

        return [new StorageSchemaDataviewPort($own, $lists, $labels, $translator, $exceptions), new StorageSchemaPropertyViewPort($own, new AdminRecordLayoutStore(\Larena\Setting\Runtime\ViewSettings::on($connection)))];
    };
    $refused = ['answer' => 'refused', 'reason' => PackageSchemaRights::UNDECLARED, 'message' => 'Пакет ещё не назвал право'];
    $same = static fn (array $answer): bool => array_intersect_key($answer, $refused) === $refused;
    $at = ['collection' => 'registration.packaged', 'record_id' => $packaged];
    $batch = ['action_id' => 'archive', 'record_ids' => [$packaged], 'revisions' => [$packaged => 1]];
    [$unnamedList, $unnamedCard] = $portsWith(new PackageSchemaRights());
    foreach (['query.change' => ['sequence' => 1, 'query' => []], 'view.create_record' => [], 'bulk.apply_selected' => $batch] as $intent => $payload) {
        $said = $unnamedList->raise($actor, $scope, 'registration.packaged', $intent, $payload);
        storageViewExpect($same($said), $intent . ' says why: ' . json_encode($said, JSON_UNESCAPED_UNICODE));
    }
    $said = $unnamedCard->raise($actor, $scope, 'record.load', $at);
    storageViewExpect($same($said), 'the card says why: ' . json_encode($said, JSON_UNESCAPED_UNICODE));
    // Read is named and the archive is not: the record is read, and its archive is refused in words.
    $named = new PackageSchemaRights();
    $named->declare('larena/registration', 'registration.packaged', read: 'registration.packaged.read', change: 'registration.packaged.update');
    [$namedList, $namedCard] = $portsWith($named);
    $said = $namedList->raise($actor, $scope, 'registration.packaged', 'query.change', ['sequence' => 1, 'query' => []]);
    storageViewExpect($said['answer'] === 'applied' && $said['data']['total'] === 1 && !in_array('record.delete', $said['data']['records'][0]['actions'], true), 'the named read: ' . json_encode($said));
    storageViewExpect($namedCard->raise($actor, $scope, 'record.load', $at)['record']['actions'] === ['record.edit'], 'the card offers the edit alone');
    foreach (['view.create_record' => [], 'bulk.apply_selected' => $batch, 'record.mutate' => $batch] as $intent => $payload) {
        $said = $namedList->raise($actor, $scope, 'registration.packaged', $intent, $payload);
        storageViewExpect($same($said), $intent . ' says why: ' . json_encode($said, JSON_UNESCAPED_UNICODE));
    }

    // Saved filters over a package schema's list: the same helper, the schema's own fields; none in the card of a record.
    storageViewExpect($port->capabilities($actor)['saved-filters'] === false && !array_key_exists('saved_filters', $query()['data']), 'no helper, no saved filters');
    $keeping = new StorageSchemaDataviewPort($records, $lists, $labels, $translator, $exceptions,
        filters: new \Larena\Admin\Dataview\AdminDataviewColumnSettings(\Larena\Setting\Runtime\ViewSettings::on($connection)));
    $on = static fn (string $intent, array $payload): array => $keeping->raise($actor, $scope, 'registration.client', $intent, $payload);
    $start = static fn (array $more = []): array => $on('query.change', ['sequence' => 2, 'reason' => 'host-connected', 'query' => $more + ['filters' => [], 'page' => 1, 'per_page' => 20]]);
    $all = $start();
    $big = ['fields' => ['sites'], 'filters' => ['sites' => ['operator' => 'gte', 'value' => '3']]];
    $made = $on('filter.save', ['filter' => ['name' => 'Крупные', 'default' => true] + $big]);
    storageViewExpect($all['data']['saved_filters'] === [] && $made['answer'] === 'applied', 'filter.save: ' . json_encode($made, JSON_UNESCAPED_UNICODE));
    $set = $made['data']['saved_filters'][0]['id'];
    $opened = $start();
    storageViewExpect($opened['data']['total'] < $all['data']['total'] && $opened['data']['total'] > 0 && $opened['data']['echo']['saved_filter'] === $set
        && $opened['data']['echo']['filters_chosen'] === ['sites'], 'the default set opens the list: ' . json_encode($opened['data']['echo']));
    storageViewExpect($on('filter.save', ['filter' => ['name' => 'x', 'fields' => ['note'], 'filters' => []]])['reason'] === 'filter_denied', 'a field the screen does not declare is no filter');
    storageViewExpect($on('filter.default', ['id' => $set, 'default' => false])['data']['saved_filters'][0]['default'] === false
        && $start()['data']['total'] === $all['data']['total'], 'filter.default false: the list opens whole');
    $over = $on('view.open', ['key' => 'default', 'query' => ['saved_filter' => $set, 'filters_chosen' => ['sites'], 'filters' => $big['filters']]]);
    storageViewExpect($over['data']['echo']['saved_filter'] === $set && $over['data']['total'] === $opened['data']['total'], 'a view opens over the filter');

    // A view whose filter was kept with «ё» finds both writings of the name, and is kept as it was typed.
    $storage->create('client:yo', $clients, ['name' => 'ООО Василек', 'email' => 'yo@example.test', 'sites' => 1, 'note' => ''], $actor);
    $kept = $raise('registration.client', 'view.save', ['key' => 'yo', 'label' => 'Васильки', 'query' => ['filters' => ['name' => ['operator' => 'contains', 'value' => 'Василёк']], 'per_page' => 20]]);
    $stored = (string) json_encode($connection->table('larena_view_settings')->pluck('document')->map(static fn (string $document): mixed => json_decode($document, true))->all(), JSON_UNESCAPED_UNICODE);
    storageViewExpect(str_contains($stored, '"Василёк"'), 'the kept filter is as typed');
    $found = $names($raise('registration.client', 'view.open', ['key' => $kept['key']]));
    sort($found);
    storageViewExpect($found === ['АО Василёк', 'ООО Василек'], 'a kept filter with «ё»: ' . implode(', ', $found));

    echo "StorageSchemaScreensTest passed.\n";
} finally {
    @unlink($path);
}
