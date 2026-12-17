<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Larena\Admin\Record\AdminRecordLayoutStore;
use Larena\Core\Contracts\OperationContext;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Setting\Persistence\DatabaseSettingValueRepository;
use Larena\Setting\Persistence\DatabaseViewSettingsStore;
use Larena\Setting\Runtime\PersistentSettingRuntime;
use Larena\Setting\ViewConfig\ViewConfigStore;
use Larena\Storage\Admin\DataviewListPreferences;
use Larena\Storage\Admin\Http\Controllers\StoragePropertyViewPortController;
use Larena\Storage\Admin\Http\Controllers\StorageWorkbenchDataviewPortController;
use Larena\Storage\Admin\StorageFieldPropertyViewPort;
use Larena\Storage\Admin\StoragePropertyViewPort;
use Larena\Storage\Admin\StorageReferenceLabelResolver;
use Larena\Storage\Admin\StorageSchemaDataviewPort;
use Larena\Storage\Admin\StorageSchemaPropertyViewPort;
use Larena\Storage\Admin\StorageSchemaRecords;
use Larena\Storage\Admin\StorageSchemaScreens;
use Larena\Storage\Admin\StorageStructurePropertyViewPort;
use Larena\Storage\Admin\StorageWorkbenchDataviewPort;
use Larena\Storage\Compatibility\Rest\RecordApiHandlers;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\ShortTokenSchemas;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

/*
 * T-040 (Servers' catalog on the update server, larena-server-update#68): what a package's declared screen adds for a
 * catalog that only reads, on SQLite.
 * - `readonly`: the list offers its rows only to open and refuses an edit, an archive or «Сделать основным»
 *   (`schema_readonly`); the card is neither editable nor deletable and refuses a save, an archive, a create and «Сделать
 *   основным» (`storage_schema_readonly`); the registry operations behind the record API refuse every write of such a
 *   schema (`storage_schema_readonly`, 403 over REST), whatever the caller's rights. A screen without it changes nothing.
 * - `related[].sort`: a card's related list keeps the declared order while the person sorts nothing; ties by the record
 *   id; a field the related schema does not have is refused.
 * - `layout`: the card's sections, groups and field places, in the admin's record layout format.
 * - With the Storage section off the list and card ports still answer the declared schemas, and only them.
 */
$path = tempnam(sys_get_temp_dir(), 'larena-storage-schema-screens-readonly-');
if (!is_string($path)) {
    throw new RuntimeException('storage_schema_screens_readonly_tempfile_failed');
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

/** The application's configuration, as much of it as the ports and their routes read. */
final class SchemaScreensReadonlyConfig implements ConfigRepository
{
    /** @param array<string, mixed> $items */
    public function __construct(public array $items)
    {
    }

    public function has($key)
    {
        return $this->get($key, $this) !== $this;
    }

    public function get($key, $default = null)
    {
        $value = $this->items;
        foreach (explode('.', (string) $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }

        return $value;
    }

    public function all()
    {
        return $this->items;
    }

    public function set($key, $value = null)
    {
        $this->items[(string) $key] = $value;
    }

    public function prepend($key, $value)
    {
    }

    public function push($key, $value)
    {
    }
}

try {
    $actor = 'actor:admin:alpha';
    $scope = 'scope:site';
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
    $runtime = storageViewRuntime($connection, new SqliteStorageViewDdl($connection), $actor, $scope);
    $storage = $runtime['storage'];
    $access = new StorageViewFixtureAccess($actor, $scope);
    $search = new DatabaseStorageRecordSearch($connection, PropertyTypeRegistry::builtIns(), $access, $storage, $runtime['views']);

    $field = static fn (string $key, string $type = 'string', bool $required = false): array => ['key' => $key, 'type' => $type, 'type_version' => 1, 'required' => $required, 'visibility' => 'admin', 'constraints' => []];
    $definition = static fn (string $schemaId, array $fields): array => ['schema_id' => $schemaId, 'owner_package' => 'larena/server-update', 'fields' => $fields];
    $bundles = $storage->registerSchemaVersion($definition('catalog.bundle', [$field('title', 'string', true), $field('code'), $field('note', 'text')]), null, $actor)->ref;
    $items = $storage->registerSchemaVersion($definition('catalog.bundle_item', [$field('bundle', 'string', true), $field('module', 'string', true), $field('position', 'integer'), $field('main', 'boolean')]), null, $actor)->ref;
    $editables = $storage->registerSchemaVersion($definition('catalog.editable', [$field('title', 'string', true), $field('code')]), null, $actor)->ref;
    $storage->registerSchemaVersion($definition('catalog.odd', [$field('bundle', 'string', true), $field('title')]), null, $actor);

    // 1. The declaration: `readonly` a boolean, `related[].sort` a field and a direction, `layout` the admin's format.
    $itemsKey = StorageSchemaPropertyViewPort::relatedGroupKey('catalog.bundle_item', 'bundle');
    $layout = ['schema_version' => 1,
        'sections' => ['overview' => ['label' => 'Обзор', 'order' => 10], 'related_0' => ['label' => 'Состав', 'order' => 20]],
        'groups' => ['main' => ['label' => 'Комплект', 'section' => 'overview', 'order' => 10, 'columns' => 2],
            $itemsKey => ['label' => 'Позиции', 'section' => 'related_0', 'order' => 10, 'columns' => 1]],
        'fields' => ['code' => ['group' => 'main', 'order' => 10, 'width' => 'half'], 'title' => ['group' => 'main', 'order' => 20, 'width' => 'full']]];
    $screens = new StorageSchemaScreens();
    $screens->register(['schema_id' => 'catalog.bundle', 'label' => 'Комплекты', 'fields' => ['title' => 'Название', 'code' => 'Код'],
        'owner_prefix' => 'bundle:', 'readonly' => true, 'layout' => $layout,
        'related' => [['schema_id' => 'catalog.bundle_item', 'field' => 'bundle', 'sort' => 'position:asc']], 'page' => 'admin/releases/catalog/bundles']);
    $screens->register(['schema_id' => 'catalog.bundle_item', 'label' => 'Состав', 'fields' => ['module' => 'Модуль', 'position' => 'Порядок', 'bundle' => 'Комплект'],
        'readonly' => true, 'primary' => ['field' => 'main', 'group' => 'bundle']]);
    $screens->register(['schema_id' => 'catalog.editable', 'label' => 'Правится', 'fields' => ['title' => 'Название', 'code' => 'Код'], 'owner_prefix' => 'editable:',
        'related' => [['schema_id' => 'catalog.bundle_item', 'field' => 'module']]]);
    // A related order whose field the related schema does not have: the declaration's syntax holds, its use is refused.
    $screens->register(['schema_id' => 'catalog.odd', 'label' => 'Иное', 'related' => [['schema_id' => 'catalog.odd', 'field' => 'bundle', 'sort' => 'missing:desc']]]);
    storageViewExpect($screens->readonly('catalog.bundle') && !$screens->readonly('catalog.editable') && !$screens->readonly('catalog.unknown'), 'readonly reads back');
    storageViewExpect($screens->screen('catalog.editable')['readonly'] === false && $screens->screen('catalog.editable')['layout'] === null, 'without the keys: writable, no layout');
    storageViewExpect($screens->screen('catalog.bundle')['related'][0]['sort'] === 'position:asc', 'the related order is kept as declared');
    $bad = [
        ['readonly' => 'yes'], ['readonly' => 1],
        ['related' => [['schema_id' => 'catalog.bundle_item', 'field' => 'bundle', 'sort' => 'position']]],
        ['related' => [['schema_id' => 'catalog.bundle_item', 'field' => 'bundle', 'sort' => 'position:up']]],
        ['related' => [['schema_id' => 'catalog.bundle_item', 'field' => 'bundle', 'sort' => ['position' => 'asc']]]],
        ['layout' => []], ['layout' => [['sections' => []]]], ['layout' => ['head' => ['subtitle' => ['code']]]], ['layout' => ['schema_version' => 2]],
        ['layout' => ['fields' => ['title' => ['width' => 'wide']]]], ['layout' => ['groups' => ['main' => ['columns' => 3]]]],
        ['layout' => ['fields' => ['title' => ['colour' => 'red']]]], ['layout' => ['sections' => [['label' => 'x']]]],
    ];
    foreach ($bad as $more) {
        try {
            (new StorageSchemaScreens())->register(['schema_id' => 'catalog.bundle', 'label' => 'x'] + $more);
            throw new RuntimeException('a bad declaration was taken: ' . json_encode($more));
        } catch (InvalidArgumentException) {
        }
    }

    // The records: a bundle with four items whose positions are not their creation order (two share a position), an
    // editable record, an odd one.
    $bundle = $storage->create('bundle:base', $bundles, ['title' => 'Базовый', 'code' => 'base', 'note' => 'внутреннее'], $actor)->ref()->recordId;
    $itemIds = [];
    foreach ([['Хранилище', 3], ['Ядро', 1], ['Доступ', 2], ['Аудит', 2]] as $n => [$module, $position]) {
        $itemIds[$module] = $storage->create('item:' . $n, $items, ['bundle' => $bundle, 'module' => $module, 'position' => $position, 'main' => $n === 0], $actor)->ref()->recordId;
    }
    $storage->create('item:other', $items, ['bundle' => 'record-' . str_repeat('f', 32), 'module' => 'Чужой', 'position' => 0, 'main' => false], $actor);
    $editable = $storage->create('editable:1', $editables, ['title' => 'Правится', 'code' => 'e1'], $actor)->ref()->recordId;

    $translator = new class implements Translator {
        public function get($key, array $replace = [], $locale = null)
        {
            return $key;
        }

        public function choice($key, $number, array $replace = [], $locale = null)
        {
            return $key;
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
        public function report(Throwable $e)
        {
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
    $card = new StorageSchemaPropertyViewPort($records, new AdminRecordLayoutStore(\Larena\Setting\Runtime\ViewSettings::on($connection)));
    $raise = static fn (string $schema, string $intent, array $payload): array => $port->raise($actor, $scope, $schema, $intent, $payload);
    $query = static fn (string $schema, array $asked = []): array => $raise($schema, 'query.change', ['sequence' => 1, 'query' => $asked + ['page' => 1, 'per_page' => 20]]);
    $modules = static fn (array $answer): array => array_map(static fn (array $row): string => (string) $row['display_values']['module'], $answer['data']['records'] ?? []);
    $revision = static fn (string $schema, string $id): int => $records->read($schema, $id, $actor)->ref->revision;
    $versions = static fn (): int => $connection->table('larena_storage_record_versions')->count();

    // 2. The list of a `readonly` screen: the rows only open, every write refused, whatever the person's rights.
    $listed = $query('catalog.bundle');
    storageViewExpect($listed['answer'] === 'applied' && $listed['data']['total'] === 1, 'the readonly list reads: ' . json_encode($listed));
    storageViewExpect(array_unique(array_merge(...array_column($listed['data']['records'], 'actions'))) === ['record.view']
        && array_column($listed['data']['row_actions'], 'id') === ['record.view'], 'the readonly list offers only opening: ' . json_encode($listed['data']['row_actions']));
    $itemRows = $query('catalog.bundle_item');
    storageViewExpect(!in_array('record.make_primary', array_merge(...array_column($itemRows['data']['records'], 'actions')), true), '«Сделать основным» is not offered');
    $before = $versions();
    foreach ([['edit', 'record.mutate'], ['archive', 'record.mutate'], ['delete', 'record.mutate']] as [$action, $intent]) {
        $answer = $raise('catalog.bundle', $intent, ['record_ids' => [$bundle], 'action_id' => $action, 'revisions' => [$bundle => $revision('catalog.bundle', $bundle)]]);
        storageViewExpect($answer === ['answer' => 'refused', 'reason' => 'schema_readonly'], $action . ' is refused: ' . json_encode($answer));
    }
    $made = $raise('catalog.bundle_item', 'record.mutate', ['record_ids' => [$itemIds['Ядро']], 'action_id' => 'make_primary', 'revisions' => [$itemIds['Ядро'] => 1]]);
    storageViewExpect($made === ['answer' => 'refused', 'reason' => 'schema_readonly'], '«Сделать основным» is refused: ' . json_encode($made));
    $bulk = $raise('catalog.bundle', 'bulk.apply_selected', ['action_id' => 'archive', 'record_ids' => [$bundle], 'revisions' => [$bundle => 1], 'confirm' => 'x']);
    storageViewExpect($bulk === ['answer' => 'refused', 'reason' => 'schema_readonly'], 'the bulk archive is refused: ' . json_encode($bulk));
    storageViewExpect($raise('catalog.bundle', 'view.create_record', [])['answer'] === 'unavailable', 'nothing is created from the list, an owner prefix notwithstanding');
    storageViewExpect($raise('catalog.bundle', 'record.open', ['record_ids' => [$bundle]])['answer'] === 'applied', 'a row still opens');
    storageViewExpect($versions() === $before, 'the refused writes wrote nothing');

    // A screen without `readonly`: edits and archive are offered as before.
    $plain = $query('catalog.editable');
    storageViewExpect(array_column($plain['data']['row_actions'], 'id') === ['record.view', 'record.edit'], 'a writable screen offers editing: ' . json_encode($plain['data']['row_actions']));
    $opened = $raise('catalog.editable', 'record.mutate', ['record_ids' => [$editable], 'action_id' => 'edit', 'revisions' => [$editable => $revision('catalog.editable', $editable)]]);
    storageViewExpect($opened['answer'] === 'applied', 'a writable record opens for editing: ' . json_encode($opened));

    // 3. A card's related list in the declared order (position, ties by the record id), the person's own sort first.
    $under = static fn (array $more = []): array => $query('catalog.bundle_item', ['filters' => ['bundle' => ['operator' => 'in', 'values' => [$bundle]]]] + $more);
    $ordered = $under();
    $tie = [$itemIds['Доступ'], $itemIds['Аудит']];
    sort($tie);
    $byId = array_flip($itemIds);
    storageViewExpect($modules($ordered) === ['Ядро', $byId[$tie[0]], $byId[$tie[1]], 'Хранилище'], 'the related list by position: ' . implode(', ', $modules($ordered)));
    $mine = $under(['sort' => [['key' => 'module', 'direction' => 'asc']]]);
    storageViewExpect($modules($mine) === ['Аудит', 'Доступ', 'Хранилище', 'Ядро'], 'the person\'s own sort wins: ' . implode(', ', $modules($mine)));
    $whole = $query('catalog.bundle_item');
    storageViewExpect($whole['data']['total'] === 5 && ($whole['data']['echo']['sort'] ?? null) === [] && $records->relatedOrder('catalog.bundle_item', []) === null,
        'the whole list (not under the bundle) keeps the newest first');
    storageViewExpect(array_column($ordered['data']['columns'], 'sortable', 'key')['position'] === true, 'the column keeps its own sortable flag');
    // Filtered by a field no declared related list sorts by: the newest first.
    storageViewExpect($modules($query('catalog.bundle_item', ['filters' => ['module' => ['operator' => 'in', 'values' => ['Ядро']]]])) === ['Ядро'], 'another filter');
    $odd = $query('catalog.odd', ['filters' => ['bundle' => ['operator' => 'in', 'values' => [$bundle]]]]);
    storageViewExpect(($odd['reason'] ?? null) === 'storage_schema_screen_related_sort_invalid', 'a related order by a field the schema lacks is refused: ' . json_encode($odd));
    storageViewRejects(static fn () => $records->relatedOrder('catalog.odd', ['bundle']), 'storage_schema_screen_related_sort_invalid');
    storageViewExpect($records->relatedOrder('catalog.bundle_item', ['bundle']) === ['field' => 'position', 'direction' => 'asc'] && $records->relatedOrder('catalog.bundle_item', ['module']) === null,
        'the related order is the declared one, only under its field');

    // 4. The card of a `readonly` screen: read, nothing offered, every write refused; its declared layout.
    $loaded = $card->raise($actor, $scope, 'record.load', ['collection' => 'catalog.bundle', 'record_id' => $bundle]);
    storageViewExpect($loaded['answer'] === 'applied' && $loaded['record']['actions'] === [], 'the readonly card only reads: ' . json_encode($loaded['record']['actions'] ?? $loaded));
    $before = $versions();
    $saved = $card->raise($actor, $scope, 'record.save', ['collection' => 'catalog.bundle', 'record_id' => $bundle, 'revision' => $loaded['record']['revision'],
        'values' => ['title' => 'Другой', 'code' => 'base']]);
    storageViewExpect($saved['answer'] === 'refused', 'the readonly card does not save: ' . json_encode($saved));
    $deleted = $card->raise($actor, $scope, 'record.delete', ['collection' => 'catalog.bundle', 'record_id' => $bundle, 'revision' => $loaded['record']['revision']]);
    storageViewExpect($deleted['answer'] === 'refused', 'the readonly card does not archive: ' . json_encode($deleted));
    $created = $card->raise($actor, $scope, 'record.create', ['collection' => 'catalog.bundle', 'values' => ['title' => 'Новый', 'code' => 'new']]);
    storageViewExpect($created['answer'] !== 'applied', 'the readonly card creates nothing: ' . json_encode($created));
    $primary = $card->raise($actor, $scope, 'record.make_primary', ['collection' => 'catalog.bundle_item', 'record_id' => $itemIds['Ядро'], 'revision' => 1]);
    storageViewExpect($primary === ['answer' => 'refused', 'reason' => 'storage_schema_readonly'], 'the readonly card does not make main: ' . json_encode($primary));
    storageViewExpect($versions() === $before && $records->read('catalog.bundle', $bundle, $actor)->values['title'] === 'Базовый', 'the refused card writes wrote nothing');
    // The port's own writers refuse too, whatever called them.
    foreach (['writeObject' => [$actor, $scope, 'catalog.bundle', $bundle, 1, ['title' => 'x']], 'deleteObject' => [$actor, $scope, 'catalog.bundle', $bundle, 1],
        'createObject' => [$actor, $scope, 'catalog.bundle', ['title' => 'x']]] as $method => $arguments) {
        $receipt = (new ReflectionMethod(StorageSchemaPropertyViewPort::class, $method))->invoke($card, ...$arguments);
        storageViewExpect($receipt === ['status' => 'rejected', 'reason_code' => 'storage_schema_readonly'], $method . ' refuses: ' . json_encode($receipt));
    }
    storageViewRejects(static fn () => $records->update($records->read('catalog.bundle', $bundle, $actor), ['title' => 'x'], $actor), 'storage_schema_readonly');
    storageViewRejects(static fn () => $records->archive($records->read('catalog.bundle', $bundle, $actor), $actor), 'storage_schema_readonly');
    storageViewExpect(!$records->may($actor, 'storage.record.update', 'catalog.bundle') && $records->may($actor, 'storage.record.read', 'catalog.bundle')
        && $records->may($actor, 'storage.record.update', 'catalog.editable'), 'a readonly schema takes away only the writes');

    // The layout: the declared sections and groups, the fields in their places, the related list in its own section.
    $placed = [];
    foreach ($loaded['record']['sections'] as $section) {
        foreach ($section['groups'] as $group) {
            $placed[$section['key'] . '/' . $section['label']][$group['key']] = array_column($group['fields'] ?? [], 'key');
        }
    }
    // The related list stands as its own group under its declared key. A section that holds nothing but related lists
    // is not drawn by larena/admin yet (PropertyViewPort::record() drops a section without field groups before it
    // places the related ones), so the list stands in the first section until the admin draws such a section.
    storageViewExpect(array_key_first($placed) === 'overview/Обзор' && ($placed['overview/Обзор']['main'] ?? null) === ['code', 'title']
        && array_key_exists($itemsKey, array_merge(...array_values($placed))), 'the declared layout: ' . json_encode($placed, JSON_UNESCAPED_UNICODE));
    $groups = array_merge(...array_map(static fn (array $section): array => $section['groups'], $loaded['record']['sections']));
    storageViewExpect(array_column($groups, 'label', 'key')['main'] === 'Комплект' && array_column($groups, 'label', 'key')[$itemsKey] === 'Позиции', 'the declared group labels');
    // A card without a layout keeps the admin's default.
    $plainCard = $card->raise($actor, $scope, 'record.load', ['collection' => 'catalog.editable', 'record_id' => $editable]);
    storageViewExpect(array_column($plainCard['record']['sections'], 'key') === ['main'] && $plainCard['record']['actions'] === ['record.edit', 'record.delete'],
        'a writable card without a layout: the default arrangement, edit and archive: ' . json_encode([array_column($plainCard['record']['sections'], 'key'), $plainCard['record']['actions']]));

    // 5. The record API's registry operations: every write of a readonly schema refused, reads and other schemas as before.
    $handlers = new RecordOperationHandlers($storage, null, null, $connection, null, new ShortTokenSchemas(),
        static fn (string $schemaId): bool => $screens->readonly($schemaId));
    $operation = static fn (string $name, array $metadata): array => $handlers->handle(RecordOperationHandlers::descriptors()[$name], new OperationContext($actor, bin2hex(random_bytes(16)), metadata: $metadata));
    $before = $versions();
    foreach ([
        'storage.record.create' => ['schema_id' => 'catalog.bundle', 'schema_version' => $bundles->version, 'owner_ref' => 'bundle:rest', 'values' => ['title' => 'REST']],
        'storage.record.update' => ['schema_id' => 'catalog.bundle', 'schema_version' => $bundles->version, 'owner_ref' => 'bundle:base', 'record_id' => $bundle, 'expected_revision' => 1, 'values' => ['title' => 'REST']],
        RecordOperationHandlers::ARCHIVE => ['schema_id' => 'catalog.bundle', 'record_id' => $bundle, 'expected_revision' => 1, 'reason' => 'проверка'],
        RecordOperationHandlers::UNARCHIVE => ['schema_id' => 'catalog.bundle', 'record_id' => $bundle, 'expected_revision' => 1, 'reason' => 'проверка'],
    ] as $name => $metadata) {
        storageViewRejects(static fn () => $operation($name, $metadata), 'storage_schema_readonly');
    }
    storageViewExpect($versions() === $before, 'the refused operations wrote nothing');
    storageViewExpect(($operation(RecordOperationHandlers::READ, ['schema_id' => 'catalog.bundle', 'record_id' => $bundle])['record']['record_id'] ?? null) === $bundle, 'a readonly record still reads');
    $updated = $operation('storage.record.update', ['schema_id' => 'catalog.editable', 'schema_version' => $editables->version, 'owner_ref' => 'editable:1', 'record_id' => $editable,
        'expected_revision' => $revision('catalog.editable', $editable), 'values' => ['title' => 'Изменено', 'code' => 'e1']]);
    storageViewExpect(($updated['record']['record_id'] ?? null) === $editable, 'a writable schema is written as before: ' . json_encode($updated));
    // Over REST the refusal is its own code, 403.
    $refusals = (new ReflectionClassConstant(RecordApiHandlers::class, 'REFUSALS'))->getValue();
    storageViewExpect(($refusals['storage_schema_readonly'] ?? null) === [403, null], 'REST answers storage_schema_readonly with 403');
    $refusal = (new ReflectionMethod(RecordApiHandlers::class, 'refusal'))->invoke(null, new StorageRejected('storage_schema_readonly'));
    storageViewExpect($refusal->errorCode === 'storage_schema_readonly' && $refusal->httpStatus === 403, 'the REST refusal: ' . $refusal->errorCode . ' ' . $refusal->httpStatus);

    // 6. The Storage section off: the list and card ports answer the declared schemas, and only them.
    $config = new SchemaScreensReadonlyConfig(['larena-admin' => ['storage_section' => ['enabled' => false, 'uri' => 'admin/storage',
        'middleware' => ['web', 'access:admin.frontend.read'], 'name_prefix' => 'larena.admin.storage.']]]);
    $container->instance('config', $config);
    $container->instance(StorageSchemaScreens::class, $screens);
    $container->instance(StorageSchemaDataviewPort::class, $port);
    $container->instance(StorageSchemaPropertyViewPort::class, $card);
    $unbuilt = static fn (string $class): object => (new ReflectionClass($class))->newInstanceWithoutConstructor();
    $listController = new StorageWorkbenchDataviewPortController($unbuilt(StorageWorkbenchDataviewPort::class), $config, $container);
    $cardController = new StoragePropertyViewPortController($unbuilt(StoragePropertyViewPort::class), $config,
        $unbuilt(StorageStructurePropertyViewPort::class), $unbuilt(StorageFieldPropertyViewPort::class), $container);
    $request = static function (array $body) use ($actor): Request {
        $request = Request::create('/admin/storage/port', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], (string) json_encode($body));
        $request->attributes->set('larena_access_actor', $actor);

        return $request;
    };
    $list = static fn (string $structure): array => [($response = $listController($request(['scope_ref' => $scope, 'structure_id' => $structure, 'intent' => 'query.change',
        'payload' => ['sequence' => 1, 'query' => ['page' => 1, 'per_page' => 20]]])))->getStatusCode(), $response->getData(true)];
    [$status, $answer] = $list('catalog.bundle');
    storageViewExpect($status === 200 && $answer['answer'] === 'applied' && $answer['data']['total'] === 1, 'a declared schema lists with the section off: ' . json_encode([$status, $answer]));
    foreach (['workbench.orders', 'catalog.unknown'] as $structure) {
        [$status, $answer] = $list($structure);
        storageViewExpect($status === 503 && $answer === ['answer' => 'unavailable', 'reason' => 'storage_section_disabled'], $structure . ' is not listed with the section off: ' . json_encode([$status, $answer]));
    }
    $open = static fn (string $collection, array $more = []): array => [($response = $cardController($request(['scope_ref' => $scope, 'intent' => 'record.load',
        'payload' => ['collection' => $collection] + $more])))->getStatusCode(), $response->getData(true)];
    [$status, $answer] = $open('catalog.bundle', ['record_id' => $bundle]);
    storageViewExpect($status === 200 && $answer['answer'] === 'applied' && $answer['record']['record_id'] === $bundle, 'a declared record opens with the section off: ' . json_encode([$status, $answer['reason'] ?? null]));
    foreach (['workbench.orders', 'catalog.unknown', StorageStructurePropertyViewPort::COLLECTION, StorageFieldPropertyViewPort::COLLECTION_PREFIX . 'orders'] as $collection) {
        [$status, $answer] = $open($collection, ['record_id' => 'record-' . str_repeat('a', 32)]);
        storageViewExpect($status === 503 && $answer === ['answer' => 'unavailable', 'reason' => 'storage_section_disabled'], $collection . ' does not open with the section off: ' . json_encode([$status, $answer]));
    }
    // The section on: the section's own structures go to the section's ports as before (never the refusal of an off section).
    $config->items['larena-admin']['storage_section']['enabled'] = true;
    [, $answer] = $list('workbench.orders');
    storageViewExpect(($answer['reason'] ?? null) !== 'storage_section_disabled', 'with the section on a workbench storage reaches its port');
    [$status] = $list('catalog.bundle');
    storageViewExpect($status === 200, 'with the section on a declared schema lists');
    $config->items['larena-admin']['storage_section']['enabled'] = false;

    // The routes with the section off: only the two ports, under the section's middleware; none of its pages.
    $router = new Router(new Dispatcher($container), $container);
    $container->instance('router', $router);
    Facade::clearResolvedInstances();
    Route::swap($router);
    if (!function_exists('config')) {
        // The application's helper, as the routes file reads it (larena/storage needs no laravel/framework).
        function config(string $key, mixed $default = null): mixed
        {
            return Container::getInstance()->make('config')->get($key, $default);
        }
    }
    require __DIR__ . '/../../routes/admin/storage-section.php';
    $routes = $router->getRoutes();
    $routes->refreshNameLookups();
    $named = array_values(array_filter(array_map(static fn ($route): ?string => $route->getName(), $routes->getRoutes())));
    sort($named);
    storageViewExpect($named === ['larena.storage-section.port', 'larena.storage-section.property-port'], 'with the section off only the two ports: ' . json_encode($named));
    foreach (['larena.storage-section.port' => 'admin/storage/port', 'larena.storage-section.property-port' => 'admin/storage/property-port'] as $name => $uri) {
        $route = $routes->getByName($name);
        storageViewExpect($route->uri() === $uri && $route->methods() === ['POST'] && $route->gatherMiddleware() === ['web', 'access:admin.frontend.read'],
            $name . ' under the section\'s middleware: ' . json_encode([$route->uri(), $route->methods(), $route->gatherMiddleware()]));
    }
    // A site's config without the section's middleware key: both ports fall back to the same full set (auth and CSRF of
    // the web group, the admin read right), never to none.
    unset($config->items['larena-admin']['storage_section']['middleware']);
    $router = new Router(new Dispatcher($container), $container);
    $container->instance('router', $router);
    Facade::clearResolvedInstances();
    Route::swap($router);
    require __DIR__ . '/../../routes/admin/storage-section.php';
    $routes = $router->getRoutes();
    $routes->refreshNameLookups();
    $portMiddleware = $routes->getByName('larena.storage-section.port')->gatherMiddleware();
    storageViewExpect($portMiddleware === ['web', 'access:admin.frontend.read']
        && $portMiddleware === $routes->getByName('larena.storage-section.property-port')->gatherMiddleware(),
        'without the middleware key the list port keeps the card port\'s full set: ' . json_encode($portMiddleware));

    echo "StorageSchemaScreensReadonlyTest passed.\n";
} finally {
    @unlink($path);
}
