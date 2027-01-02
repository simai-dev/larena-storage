<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Larena\Setting\Persistence\DatabaseSettingValueRepository;
use Larena\Setting\Persistence\DatabaseViewSettingsStore;
use Larena\Setting\Runtime\PersistentSettingRuntime;
use Larena\Setting\ViewConfig\ViewConfigDocument;
use Larena\Setting\ViewConfig\ViewConfigLevel;
use Larena\Setting\ViewConfig\ViewConfigStore;
use Larena\Storage\Admin\Contracts\StorageWorkbenchGateway;
use Larena\Storage\Admin\DataviewListPreferences;
use Larena\Storage\Admin\StorageReferenceLabelResolver;
use Larena\Storage\Admin\StorageViewConfigCodec;
use Larena\Storage\Admin\StorageWorkbenchDataviewPort;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

// The Storage list's data view port on the views store (simai.view-config/1, port 1.16.0), on SQLite:
// - saved views are view-config documents in larena_view_settings, named by their level;
// - a system view (shipped with a package) is never written through the port: saving or deleting it is refused;
// - limits: the 21st view of a level is refused with reason `limit` and the limit's name, in the pack's words;
// - the person's view state comes with the first answer (data.preferences) and round trips through preferences.save,
//   with a conflict on a stale revision; describe()'s limits come with every answer;
// - a query with a window answers a board: every lane's first records and totals, then one lane from its cursor.
$path = tempnam(sys_get_temp_dir(), 'larena-storage-view-config-port-');
if (!is_string($path)) {
    throw new RuntimeException('storage_view_config_port_tempfile_failed');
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
    $scope = 'scope:tenant-alpha';
    // Another person of the scope: reads the storage and keeps views of their own, never the views everyone has.
    $reader = 'actor:editor:gamma';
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
    $runtime = storageViewRuntime($connection, new SqliteStorageViewDdl($connection), $actor, $scope, readers: [$reader]);
    $workbench = $runtime['workbench'];
    $access = new StorageViewFixtureAccess($actor, $scope, [$reader]);
    $options = array_map(static fn (string $value): array => ['value' => $value, 'label' => ucfirst($value)], ['new', 'paid']);
    $id = $workbench->createStructure($scope, ['structure_id' => 'workbench.orders', 'label' => 'Orders', 'fields' => [
        storageViewField('title', 10, 'string', [], true),
        storageViewField('status', 20, 'choice', ['options' => $options]),
        storageViewField('amount', 30, 'number'),
    ]], $actor)->structureId;
    for ($n = 1; $n <= 3; $n++) {
        $workbench->createRecord($scope, $id, ['title' => 'New ' . $n, 'status' => 'new', 'amount' => (string) $n], $actor);
    }
    $workbench->createRecord($scope, $id, ['title' => 'Paid', 'status' => 'paid', 'amount' => '10'], $actor);

    $values = new DatabaseSettingValueRepository($connection);
    $store = ViewConfigStore::on($connection);
    $lists = new DataviewListPreferences($access, $workbench, new PersistentSettingRuntime($values, $connection), $values, $store);
    $gateway = new class($scope, $id) implements StorageWorkbenchGateway {
        public function __construct(private string $scope, private string $structure)
        {
        }

        public function snapshot(string $actor, ?string $requestedScope, array $query = []): array
        {
            return ['status' => 'ok', 'scope_ref' => $this->scope, 'selected_structure' => ['structure_id' => $this->structure, 'fields' => []],
                'permissions' => ['record.create' => true], 'records' => ['items' => [], 'matched_count' => 0, 'matched_count_exact' => true]];
        }

        public function dispatch(string $actor, ?string $requestedScope, string $action, array $payload): array
        {
            return ['status' => 'rejected'];
        }
    };
    $translator = new class implements Translator {
        /** @var array<string, string> */
        public array $words = [];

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
    $pack = require dirname(__DIR__, 2) . '/vendor/larena/setting/resources/lang/ru/view-config.php';
    foreach ($pack['refused'] as $key => $words) {
        $translator->words['larena-setting::view-config.refused.' . $key] = $words;
    }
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
    $labels = (new ReflectionClass(StorageReferenceLabelResolver::class))->newInstanceWithoutConstructor();
    $port = new StorageWorkbenchDataviewPort($gateway, $workbench, $labels, $lists, $translator,
        new UrlGenerator(new RouteCollection(), Request::create('http://localhost/')), $exceptions);
    $raise = static fn (string $intent, array $payload): array => $port->raise($actor, $scope, $id, $intent, $payload);
    $query = static fn (array $asked = []): array => $raise('query.change', ['sequence' => 1, 'query' => ['page' => 1, 'per_page' => 20] + $asked]);

    // The first answer carries the person's view state and the limits; nothing is set yet.
    $first = $query();
    storageViewExpect($first['answer'] === 'applied' && $first['data']['preferences'] === ['revision' => 0], 'preferences in the first answer: '
        . json_encode($first['data']['preferences'] ?? null) . json_encode($exceptions->reported ? $exceptions->reported[0]->getMessage() : null));
    storageViewExpect($first['data']['limits']['views_per_level'] === 20 && $first['data']['limits']['view_bytes'] === 8192
        && $first['data']['limits']['views_per_list'] === 20 && $first['data']['limits']['settings_bytes'] === 8192, 'the limits');
    storageViewExpect($first['data']['capabilities']['personal-preferences'] === StorageWorkbenchDataviewPort::preferencesOffered(),
        'announced exactly when the pinned Framework carries port 1.16.0');
    storageViewExpect($first['data']['saved_views'] === [], 'no saved views yet');

    // preferences.save: only the changed fields, against the revision; a stale one is a conflict; null removes a field.
    $saved = $raise('preferences.save', ['preferences' => ['page_size' => 50, 'view_zone' => 'open'], 'base_revision' => 0]);
    storageViewExpect($saved === ['answer' => 'applied', 'data' => ['preferences' => ['revision' => 1, 'page_size' => 50, 'view_zone' => 'open']]],
        'preferences.save: ' . json_encode($saved));
    storageViewExpect($raise('preferences.save', ['preferences' => ['page_size' => 100], 'base_revision' => 0])
        === ['answer' => 'conflict', 'current_revision' => 1], 'a stale save of the view state');
    // The port's revisions may be strings: one the layer never issued (the kit's "p3") is a conflict naming the current one.
    storageViewExpect($raise('preferences.save', ['preferences' => ['page_size' => 100], 'base_revision' => 'p3'])
        === ['answer' => 'conflict', 'current_revision' => 1], 'a save against a revision the layer never issued');
    storageViewExpect($raise('preferences.save', ['preferences' => ['colour' => 'red'], 'base_revision' => 'p3'])['answer'] === 'refused'
        && $raise('preferences.save', ['preferences' => [], 'base_revision' => 'p3'])['answer'] === 'refused', 'a foreign revision does not excuse a bad payload');
    // A save that names one field merges it: the page size it did not name stays.
    $merged = $raise('preferences.save', ['preferences' => ['view_zone' => 'closed'], 'base_revision' => 1]);
    storageViewExpect($merged === ['answer' => 'applied', 'data' => ['preferences' => ['revision' => 2, 'page_size' => 50, 'view_zone' => 'closed']]],
        'a save merges only the changed field: ' . json_encode($merged));
    $raise('preferences.save', ['preferences' => ['view_zone' => null, 'view' => 'unpaid'], 'base_revision' => '2']);
    storageViewExpect($query()['data']['preferences'] === ['revision' => 3, 'page_size' => 50, 'view' => 'unpaid'], 'the view state reads back');
    $bad = $raise('preferences.save', ['preferences' => ['page_size' => 25], 'base_revision' => 3]);
    storageViewExpect($bad['answer'] === 'refused' && $bad['reason'] === 'preferences_invalid' && $bad['code'] === 'view_config_preferences_invalid'
        && str_contains($bad['message'], 'Настройки списка не сохранены'), 'a page size off the menu: ' . json_encode($bad, JSON_UNESCAPED_UNICODE));
    storageViewExpect($raise('preferences.save', ['preferences' => ['page_size' => 20], 'base_revision' => 3, 'person' => 'actor:admin:beta'])['answer'] === 'refused',
        'the person is never named in the payload');

    // A saved view is a view-config document of the person's level.
    $mine = $raise('view.save', ['key' => 'filter_template_1', 'label' => 'Мои новые', 'query' => ['filters' => ['status' => ['operator' => 'eq', 'value' => 'new']],
        'search' => 'не сохраняется', 'sort' => [['key' => 'title', 'direction' => 'desc']], 'per_page' => 50],
        'layout' => ['columns' => [['key' => 'title', 'visible' => true, 'width' => '200px']]], 'settings' => ['filter_fields' => ['status']]]);
    storageViewExpect($mine['answer'] === 'applied' && preg_match(DataviewListPreferences::NEW_SAVED_VIEW_ID, $mine['key']) === 1, 'view.save: ' . json_encode($mine));
    $list = DataviewListPreferences::listOf($scope, $id);
    $stored = $store->view($list, ViewConfigLevel::Personal, $mine['key'], $actor);
    storageViewExpect($stored !== null && ViewConfigDocument::problems($stored['document']) === [] && $stored['document']['source'] === $id
        && $stored['document']['query'] === ['filter' => ['status' => ['operator' => 'eq', 'value' => 'new']], 'sort' => [['field' => 'title', 'dir' => 'desc']],
            'per_page' => 50] && $stored['document']['head'] === ['filter_fields' => ['status']], 'the stored document: ' . json_encode($stored, JSON_UNESCAPED_UNICODE));
    $views = $query()['data']['saved_views'];
    storageViewExpect(count($views) === 1 && $views[0]['level'] === 'personal' && $views[0]['revision'] === 1 && $views[0]['query']['search'] === ''
        && $views[0]['settings'] === ['filter_fields' => ['status']], 'the saved view as the list reads it: ' . json_encode($views, JSON_UNESCAPED_UNICODE));
    $renamed = $raise('view.save', ['key' => $mine['key'], 'label' => 'Новые', 'revision' => 1, 'query' => []]);
    storageViewExpect($renamed === ['answer' => 'applied', 'key' => $mine['key'], 'revision' => 2], 'a rename keeps the key');
    storageViewExpect($raise('view.save', ['key' => $mine['key'], 'label' => 'Новые', 'revision' => 1, 'query' => []])
        === ['answer' => 'conflict', 'current_revision' => 2, 'message' => 'larena-storage::admin.section.view_moved'], 'a stale view save');

    // A system view ships with its package: listed first with its level, never written or removed through the port.
    $system = StorageViewConfigCodec::document(['saved_view_id' => 'all', 'structure_id' => $id, 'name' => 'Все заказы', 'revision' => 1, 'roles' => [],
        'layout' => ['columns' => []], 'settings' => [], 'query' => ['per_page' => 20]]);
    storageViewExpect($store->ship($list, $system + ['required' => true], 'larena/storage'), 'the package ships its view');
    $views = $query()['data']['saved_views'];
    // From port 1.16.0 the system level goes out as `system`; below it as `package`, the name those editions know (LVC-2).
    $top = StorageWorkbenchDataviewPort::preferencesOffered() ? 'system' : 'package';
    storageViewExpect(array_column($views, 'level') === [$top, 'personal'] && $views[0]['key'] === 'all', 'levels: ' . json_encode(array_column($views, 'level')));
    storageViewExpect(StorageWorkbenchDataviewPort::wireLevel('system') === $top && StorageWorkbenchDataviewPort::wireLevel('shared') === 'shared',
        'the level on the wire');
    $opened = $raise('view.open', ['key' => 'all']);
    storageViewExpect($opened['answer'] === 'applied' && $opened['data']['column_settings']['target']['key'] === 'all', 'a system view opens');
    foreach (['view.save' => ['key' => 'all', 'label' => 'Все заказы', 'revision' => 1, 'query' => ['filters' => ['status' => ['operator' => 'eq', 'value' => 'new']]]],
        'view.delete' => ['key' => 'all']] as $intent => $payload) {
        $answer = $raise($intent, $payload);
        // One cause, one reason (LVC-7): the same as a column change of the view.
        storageViewExpect($answer['answer'] === 'refused' && $answer['reason'] === 'system_readonly' && $answer['code'] === 'view_config_system_readonly'
            && str_contains($answer['message'], 'Системное представление'), $intent . ' of a system view: ' . json_encode($answer, JSON_UNESCAPED_UNICODE));
    }
    $layout = $raise('settings.save_personal', ['columnSettings' => ['title' => ['width' => '300px']], 'base_revision' => 1, 'saved_view_id' => 'all']);
    storageViewExpect($layout['answer'] === 'refused' && $layout['reason'] === 'system_readonly' && str_contains($layout['message'], 'Системное представление'),
        'a column change of a system view: ' . json_encode($layout, JSON_UNESCAPED_UNICODE));
    storageViewExpect($store->view($list, ViewConfigLevel::System, 'all')['revision'] === 1, 'the system view keeps its revision');
    // «Сохранить как моё»: the change is a new view of the person's.
    $own = $raise('view.save', ['key' => 'filter_template_2', 'label' => 'Все мои', 'query' => ['filters' => ['status' => ['operator' => 'eq', 'value' => 'new']]]]);
    storageViewExpect($own['answer'] === 'applied' && $own['key'] !== 'all', 'saved as a new view');

    // Limits: 20 views of a level; the 21st is refused with reason limit and the limit's name, in the pack's words.
    for ($n = 3; $n <= 20; $n++) {
        storageViewExpect($raise('view.save', ['key' => 'filter_template_' . $n, 'label' => 'Вид ' . $n, 'query' => []])['answer'] === 'applied', 'view ' . $n);
    }
    $over = $raise('view.save', ['key' => 'filter_template_21', 'label' => 'Лишний', 'query' => []]);
    storageViewExpect($over['answer'] === 'refused' && $over['reason'] === 'limit' && $over['limit'] === 'views_per_level' && $over['code'] === 'view_config_limit'
        && str_contains($over['message'], '20 представлений'), 'the 21st view: ' . json_encode($over, JSON_UNESCAPED_UNICODE));
    $big = $raise('view.save', ['key' => $mine['key'], 'label' => 'Новые', 'revision' => 2, 'query' => [], 'settings' => ['notes' => str_repeat('x', 8100)],
        'layout' => ['columns' => [['key' => 'title', 'width' => '200px']]]]);
    storageViewExpect($big['answer'] === 'refused' && $big['reason'] === 'limit' && $big['limit'] === 'view_bytes', 'a view over 8 KB: ' . json_encode($big));
    // The person's view state is no view: it does not count toward the limit.
    storageViewExpect($query()['data']['preferences']['revision'] === 3, 'the view state is kept');

    // A board: every lane's first records and totals in one answer; one lane further from its cursor.
    $board = $query(['sort' => [['key' => 'title', 'direction' => 'desc']], 'window' => ['lanes' => 'status', 'per_lane' => 2, 'totals' => ['count', 'amount']]]);
    $lanes = $board['data']['lanes'] ?? [];
    storageViewExpect(json_encode($board['data']['echo']['filters']) === '{}', 'a board without conditions says so as an object');
    storageViewExpect($board['answer'] === 'applied' && array_column($lanes, 'value') === ['new', 'paid'] && array_column($lanes, 'total') === [3, 1]
        && $board['data']['total'] === 4 && $lanes[0]['sums'] === ['amount' => 6] && count($lanes[0]['records']) === 2 && isset($lanes[0]['cursor']),
        'the board: ' . json_encode($board));
    storageViewExpect($lanes[0]['records'][0]['display_values']['title'] === 'New 3' && $board['data']['records'] === [], 'the board follows the list\'s sort');
    $lane = $query(['sort' => [['key' => 'title', 'direction' => 'desc']], 'window' => ['lanes' => 'status', 'per_lane' => 2, 'lane' => 'new', 'cursor' => $lanes[0]['cursor']]]);
    storageViewExpect(count($lane['data']['lanes']) === 1 && count($lane['data']['lanes'][0]['records']) === 1 && !isset($lane['data']['lanes'][0]['cursor']),
        'one lane further: ' . json_encode($lane));
    $paged = $query(['window' => ['cursor' => null, 'limit' => 50]]);
    storageViewExpect($paged['answer'] === 'applied' && !isset($paged['data']['lanes']), 'a page window is no board: ' . json_encode($paged['reason'] ?? null));
    $tooWide = $query(['window' => ['lanes' => 'status', 'per_lane' => 101]]);
    storageViewExpect($tooWide['answer'] === 'refused' && $tooWide['reason'] === 'limit' && $tooWide['limit'] === 'per_lane_max', 'per_lane over 100');
    storageViewExpect(!isset($lanes[0]['over_limit']), 'no open board view, no limits');
    // An open board view's soft limits reach the page as `over_limit` (LVC-3); its options survive a save of the view.
    $boardView = StorageViewConfigCodec::document(['saved_view_id' => 'orders-board', 'structure_id' => $id, 'name' => 'Доска', 'revision' => 1, 'roles' => [],
        'layout' => ['columns' => []], 'settings' => [], 'query' => ['dataview_id' => $id . '.kanban', 'per_page' => 20],
        'board' => ['lane_field' => 'status', 'limits' => ['new' => 2, 'paid' => 5]]]);
    storageViewExpect($boardView['layout'] === 'board' && $boardView['layouts']['board']['limits'] === ['new' => 2, 'paid' => 5]
        && ViewConfigDocument::problems($boardView) === [], 'the board options sit in layouts.board: ' . json_encode($boardView));
    storageViewExpect($store->ship($list, $boardView, 'larena/storage'), 'the package ships its board');
    $limited = $query(['saved_view_id' => 'orders-board', 'window' => ['lanes' => 'status', 'per_lane' => 2]]);
    storageViewExpect(array_column($limited['data']['lanes'] ?? [], 'over_limit', 'value') === ['new' => true, 'paid' => false],
        'over_limit by the board view: ' . json_encode($limited));

    // views.reset (LVC-5): the person's own copy of a view everyone has goes; the view for everyone opens again.
    // An id may start with a digit (LVC-1).
    storageViewExpect($raise('view.delete', ['key' => $own['key']])['answer'] === 'applied', 'room for one more view');
    $quarter = StorageViewConfigCodec::document(['saved_view_id' => '2026-q4', 'structure_id' => $id, 'name' => 'IV квартал', 'revision' => 1, 'roles' => [],
        'layout' => ['columns' => []], 'settings' => [], 'query' => ['per_page' => 20]]);
    $store->save($list, ViewConfigLevel::Shared, $quarter, 0);
    $store->save($list, ViewConfigLevel::Personal, ['name' => 'IV квартал, мой'] + $quarter, 0, $actor);
    $keys = array_count_values(array_column($query()['data']['saved_views'], 'key'));
    storageViewExpect(($keys['2026-q4'] ?? 0) === 2, 'a digit-led view on two levels: ' . json_encode($keys));
    $opened = $raise('view.open', ['key' => '2026-q4']);
    storageViewExpect($opened['answer'] === 'applied', 'a digit-led view opens: ' . json_encode($opened['reason'] ?? null));
    storageViewExpect($raise('view.reset', ['key' => '2026-q4', 'level' => 'personal', 'revision' => 5]) === ['answer' => 'conflict', 'current_revision' => 1],
        'a reset of a copy changed since it was read');
    $reset = $raise('view.reset', ['key' => '2026-q4', 'level' => 'personal', 'revision' => 1]);
    storageViewExpect($reset['answer'] === 'applied' && $reset['view']['level'] === 'shared' && $reset['view']['label'] === 'IV квартал',
        'views.reset: ' . json_encode($reset, JSON_UNESCAPED_UNICODE));
    storageViewExpect($store->view($list, ViewConfigLevel::Personal, '2026-q4', $actor) === null
        && $store->view($list, ViewConfigLevel::Shared, '2026-q4')['revision'] === 1, 'only the person\'s copy went');
    // «Все записи», the page's own entry: the list without a view, under the person's own page size.
    $before = $query()['data'];
    $plain = $raise('view.open', ['key' => 'default']);
    storageViewExpect($plain['answer'] === 'applied' && $plain['data']['total'] === $before['total'] && $plain['data']['echo']['sort'] === []
        && $plain['data']['echo']['per_page'] === ($before['preferences']['page_size'] ?? 20)
        && $plain['data']['column_settings']['target']['kind'] === 'personal', 'all records: ' . json_encode($plain['data']['echo'] ?? $plain));
    // A stored view of that id is a view as any other.
    $named = StorageViewConfigCodec::document(['saved_view_id' => 'default', 'structure_id' => $id, 'name' => 'Основной', 'revision' => 1, 'roles' => [],
        'layout' => ['columns' => []], 'settings' => [], 'query' => ['per_page' => 100]]);
    $store->save($list, ViewConfigLevel::Shared, $named, 0);
    $opened = $raise('view.open', ['key' => 'default']);
    storageViewExpect($opened['answer'] === 'applied' && $opened['data']['echo']['per_page'] === 100
        && $opened['data']['column_settings']['target']['key'] === 'default', 'the stored view opens: ' . json_encode($opened['data']['column_settings']['target'] ?? $opened));
    $store->remove($list, ViewConfigLevel::Shared, 'default');
    $nothing = $raise('views.reset', ['key' => $mine['key'], 'level' => 'personal']);
    storageViewExpect($nothing['answer'] === 'refused' && $nothing['reason'] === 'nothing_above' && $nothing['message'] !== '',
        'a view kept on one level only: ' . json_encode($nothing, JSON_UNESCAPED_UNICODE));
    $systemReset = $raise('view.reset', ['key' => 'all', 'level' => $top]);
    storageViewExpect($systemReset['answer'] === 'refused' && $systemReset['reason'] === 'system_readonly', 'a system view is reset by nobody');
    storageViewExpect($raise('view.reset', ['key' => '2026-q4'])['reason'] === 'view_fields_invalid', 'a reset names its level');

    // A name is 1–120 characters (LVC-6): 120 Cyrillic letters are kept whole, 121 are refused, never cut.
    $long = str_repeat('я', 120);
    $named = $raise('view.save', ['key' => 'filter_template_long', 'label' => $long, 'query' => []]);
    storageViewExpect($named['answer'] === 'applied', 'a name of 120 characters: ' . json_encode($named));
    storageViewExpect($store->view($list, ViewConfigLevel::Personal, $named['key'], $actor)['document']['name'] === $long, 'the name is kept whole');
    $tooLong = $raise('view.save', ['key' => 'filter_template_longer', 'label' => $long . 'я', 'query' => []]);
    storageViewExpect($tooLong === ['answer' => 'refused', 'reason' => 'view_name_too_long', 'limit' => 120], 'a name of 121 characters: ' . json_encode($tooLong));

    // Lane limits from the list page (view.save_board): written into layouts.board against the level's own revision.
    storageViewExpect($raise('view.delete', ['key' => $named['key']])['answer'] === 'applied'
        && $raise('view.delete', ['key' => $mine['key']])['answer'] === 'applied', 'room for the person\'s board copies');
    $team = StorageViewConfigCodec::document(['saved_view_id' => 'team-board', 'structure_id' => $id, 'name' => 'Доска команды', 'revision' => 1,
        'roles' => [], 'layout' => ['columns' => []], 'settings' => [], 'query' => ['dataview_id' => $id . '.kanban', 'per_page' => 20]]);
    $store->save($list, ViewConfigLevel::Shared, $team, 0);
    $lanesOf = static function (string $view) use ($query): array {
        $lanes = [];
        foreach ($query(['saved_view_id' => $view, 'window' => ['lanes' => 'status', 'per_lane' => 2]])['data']['lanes'] ?? [] as $lane) {
            $lanes[$lane['value']] = array_intersect_key($lane, ['total' => true, 'limit' => true, 'over_limit' => true]);
        }

        return $lanes;
    };
    storageViewExpect($lanesOf('team-board') === ['new' => ['total' => 3], 'paid' => ['total' => 1]], 'a board view without limits');
    // Everyone's level, with the right to change shared views: a form's digits are numbers, an empty lane has none.
    $teamSaved = $raise('view.save_board', ['key' => 'team-board', 'level' => 'shared', 'revision' => 1, 'lane_field' => 'status',
        'limits' => ['new' => '2', 'paid' => '']]);
    storageViewExpect($teamSaved['answer'] === 'applied' && $teamSaved['revision'] === 2 && $teamSaved['level'] === 'shared'
        && (array) $teamSaved['limits'] === ['new' => 2], 'view.save_board for everyone: ' . json_encode($teamSaved));
    storageViewExpect($store->view($list, ViewConfigLevel::Shared, 'team-board')['document']['layouts']['board']
        === ['columns' => [], 'roles' => [], 'settings' => [], 'lane_field' => 'status', 'limits' => ['new' => 2]],
        'the limits sit in layouts.board: ' . json_encode($store->view($list, ViewConfigLevel::Shared, 'team-board')));
    // The page answer carries the limits after the save: «N из M» and the over-limit mark.
    storageViewExpect($lanesOf('team-board') === ['new' => ['total' => 3, 'limit' => 2, 'over_limit' => true], 'paid' => ['total' => 1]],
        'the board after the save: ' . json_encode($lanesOf('team-board')));
    // A save against the revision read before is a conflict and changes nothing.
    storageViewExpect($raise('view.save_board', ['key' => 'team-board', 'level' => 'shared', 'revision' => 1, 'limits' => ['new' => 9]])
        === ['answer' => 'conflict', 'current_revision' => 2], 'a stale board save');
    storageViewExpect($lanesOf('team-board')['new']['limit'] === 2, 'the conflict changed nothing');
    // The person's own limits: a copy of their own over the view everyone has, the view for everyone untouched.
    $own = $raise('view.save_board', ['key' => 'team-board', 'revision' => 0, 'limits' => ['new' => 5, 'paid' => 1]]);
    storageViewExpect($own['answer'] === 'applied' && $own['level'] === 'personal' && $own['revision'] === 1, 'the person\'s own limits: ' . json_encode($own));
    storageViewExpect($lanesOf('team-board') === ['new' => ['total' => 3, 'limit' => 5, 'over_limit' => false], 'paid' => ['total' => 1, 'limit' => 1, 'over_limit' => false]],
        'the person\'s limits are the ones the board reads: ' . json_encode($lanesOf('team-board')));
    storageViewExpect($store->view($list, ViewConfigLevel::Shared, 'team-board')['revision'] === 2, 'the view for everyone is untouched');
    $again = $raise('view.save_board', ['key' => 'team-board', 'revision' => 1, 'limits' => ['new' => 5, 'paid' => 1]]);
    storageViewExpect($again['answer'] === 'applied' && $again['level'] === 'personal' && $again['revision'] === 2, 'the person\'s copy again: ' . json_encode($again));
    // A save of the view itself keeps its board options.
    storageViewExpect($raise('view.save', ['key' => 'team-board', 'label' => 'Доска команды', 'revision' => 2, 'query' => ['filters' => (object) []]])['answer'] === 'applied',
        'the view is saved again');
    storageViewExpect($lanesOf('team-board')['new']['limit'] === 5, 'the limits survive a save of the view');
    // views.reset to the level above drops the person's limits: the board reads everyone's again.
    $back = $raise('views.reset', ['key' => 'team-board', 'level' => 'personal']);
    storageViewExpect($back['answer'] === 'applied' && $back['view']['level'] === 'shared', 'the reset: ' . json_encode($back));
    storageViewExpect($lanesOf('team-board') === ['new' => ['total' => 3, 'limit' => 2, 'over_limit' => true], 'paid' => ['total' => 1]],
        'after the reset: ' . json_encode($lanesOf('team-board')));
    // A system view is read-only on every level.
    foreach ([['revision' => 0], ['revision' => 1, 'level' => 'shared']] as $asked) {
        $refused = $raise('view.save_board', ['key' => 'orders-board', 'limits' => ['new' => 3]] + $asked);
        storageViewExpect($refused['answer'] === 'refused' && $refused['reason'] === 'system_readonly' && $refused['code'] === 'view_config_system_readonly',
            'board limits of a system view: ' . json_encode($refused, JSON_UNESCAPED_UNICODE));
    }
    storageViewExpect($lanesOf('orders-board')['new']['limit'] === 2, 'the system view keeps its limits');
    // Without the right to change shared views, everyone's level is refused.
    $stranger = $port->raise('actor:admin:beta', $scope, $id, 'view.save_board', ['key' => 'team-board', 'level' => 'shared', 'revision' => 2, 'limits' => []]);
    storageViewExpect($stranger['answer'] === 'refused', 'everyone\'s limits without the right: ' . json_encode($stranger));
    // Limits a description refuses, a view that is no board, a payload of other keys.
    storageViewExpect($raise('view.save_board', ['key' => 'team-board', 'level' => 'shared', 'revision' => 2, 'limits' => ['new' => 0]])['reason']
        === 'storage_board_description_invalid:limits', 'a limit below 1');
    storageViewExpect($raise('view.save_board', ['key' => 'team-board', 'level' => 'shared', 'revision' => 2, 'limits' => ['new' => '2.5']])['reason']
        === 'storage_board_description_invalid:limits', 'a limit that is no whole number');
    storageViewExpect($raise('view.save_board', ['key' => '2026-q4', 'level' => 'shared', 'revision' => 1, 'limits' => ['new' => 2]])['reason']
        === 'dataview_list_saved_view_not_board', 'a table view has no lanes');
    storageViewExpect($raise('view.save_board', ['key' => 'team-board', 'revision' => 0, 'limits' => [], 'hard' => true])['reason']
        === 'view_fields_invalid', 'no hard limits in the contract');

    // The person's own copy first (simai.view-config/1 §4): view.open and the column layout read it, then the view
    // everyone has, then the package's. A's own columns are A's alone; a reset shows everyone's again.
    $as = static fn (string $person, string $intent, array $payload): array => $port->raise($person, $scope, $id, $intent, $payload);
    $widthOf = static function (array $answer): ?string {
        foreach ($answer['data']['columns'] ?? [] as $column) {
            if ($column['key'] === 'title') {
                return $column['width'] ?? null;
            }
        }

        return null;
    };
    $crew = StorageViewConfigCodec::document(['saved_view_id' => 'crew-board', 'structure_id' => $id, 'name' => 'Доска смены', 'revision' => 1,
        'roles' => [], 'layout' => ['columns' => ['title' => ['visible' => true, 'width' => '240px']]], 'settings' => [],
        'query' => ['dataview_id' => $id . '.kanban', 'per_page' => 20], 'board' => ['lane_field' => 'status']]);
    $store->save($list, ViewConfigLevel::Shared, $crew, 0);
    foreach ([$actor, $reader] as $person) {
        $opened = $as($person, 'view.open', ['key' => 'crew-board']);
        storageViewExpect($opened['answer'] === 'applied' && $widthOf($opened) === '240px'
            && $opened['data']['column_settings']['target'] === ['kind' => 'saved_view', 'revision' => 1, 'key' => 'crew-board'],
            'everyone\'s columns before anyone has a copy: ' . json_encode($opened['data']['column_settings'] ?? $opened));
    }
    // A makes a copy of their own (their lane limits), then changes its columns: the change goes into A's copy.
    storageViewExpect($as($actor, 'view.save_board', ['key' => 'crew-board', 'revision' => 0, 'limits' => ['new' => 4]])['revision'] === 1, 'A\'s own copy');
    $opened = $as($actor, 'view.open', ['key' => 'crew-board']);
    storageViewExpect($widthOf($opened) === '240px' && $opened['data']['column_settings']['target']['revision'] === 1, 'A\'s copy starts from everyone\'s columns');
    $changed = $as($actor, 'settings.save_personal', ['columnSettings' => ['title' => ['visible' => true, 'width' => '320px']], 'base_revision' => 1,
        'saved_view_id' => 'crew-board']);
    storageViewExpect($changed['answer'] === 'applied' && $widthOf($changed) === '320px' && $changed['data']['column_settings']['target']['revision'] === 2,
        'A changes the columns of their copy: ' . json_encode($changed['data']['column_settings'] ?? $changed));
    storageViewExpect($store->view($list, ViewConfigLevel::Shared, 'crew-board')['revision'] === 1
        && $store->view($list, ViewConfigLevel::Personal, 'crew-board', $actor)['document']['layouts']['board']['columns']['title']['width'] === '320px',
        'the change is in A\'s copy, the view for everyone untouched');
    $opened = $as($actor, 'view.open', ['key' => 'crew-board']);
    storageViewExpect($opened['answer'] === 'applied' && $widthOf($opened) === '320px'
        && $opened['data']['column_settings']['target'] === ['kind' => 'saved_view', 'revision' => 2, 'key' => 'crew-board'],
        'A opens their own copy: ' . json_encode($opened['data']['column_settings'] ?? $opened));
    storageViewExpect($widthOf($as($actor, 'query.change', ['sequence' => 2, 'query' => ['page' => 1, 'per_page' => 20, 'saved_view_id' => 'crew-board']])) === '320px',
        'the list with the view open reads A\'s copy too');
    // B does not see A's columns. B's column change makes B's own copy, the view for everyone stays as it is.
    $other = $as($reader, 'view.open', ['key' => 'crew-board']);
    storageViewExpect($other['answer'] === 'applied' && $widthOf($other) === '240px' && $other['data']['column_settings']['target']['revision'] === 1,
        'B does not see A\'s columns: ' . json_encode($other['data']['column_settings'] ?? $other));
    $mineToo = $as($reader, 'settings.save_personal', ['columnSettings' => ['title' => ['width' => '200px']], 'base_revision' => 1, 'saved_view_id' => 'crew-board']);
    storageViewExpect($mineToo['answer'] === 'applied' && $widthOf($mineToo) === '200px', 'B\'s change makes B\'s copy: ' . json_encode($mineToo));
    storageViewExpect($store->view($list, ViewConfigLevel::Shared, 'crew-board')['revision'] === 1
        && $store->view($list, ViewConfigLevel::Personal, 'crew-board', $reader)['revision'] === 1, 'only B\'s copy was written');
    storageViewExpect($widthOf($as($actor, 'view.open', ['key' => 'crew-board'])) === '320px', 'A keeps their columns');
    // A's reset to the level above: A sees everyone's columns again, B keeps their own.
    $back = $as($actor, 'views.reset', ['key' => 'crew-board', 'level' => 'personal', 'revision' => 2]);
    storageViewExpect($back['answer'] === 'applied' && $back['view']['level'] === 'shared', 'A\'s reset: ' . json_encode($back));
    $opened = $as($actor, 'view.open', ['key' => 'crew-board']);
    storageViewExpect($widthOf($opened) === '240px' && $opened['data']['column_settings']['target']['revision'] === 1,
        'after the reset A sees the shared columns: ' . json_encode($opened['data']['column_settings'] ?? $opened));
    storageViewExpect($widthOf($as($reader, 'view.open', ['key' => 'crew-board'])) === '200px', 'B\'s copy outlives A\'s reset');
    // A table view everyone has: a column change of anyone, an administrator too, makes their own copy (as lane limits
    // do); the view for everyone changes only through its shared save, by a person with the right.
    $desk = StorageViewConfigCodec::document(['saved_view_id' => 'desk-table', 'structure_id' => $id, 'name' => 'Стол', 'revision' => 1, 'roles' => [],
        'layout' => ['columns' => ['title' => ['visible' => true, 'width' => '240px']]], 'settings' => [], 'query' => ['per_page' => 20]]);
    $store->save($list, ViewConfigLevel::Shared, $desk, 0);
    $columnsOf = static fn (string $person, string $width, int $revision): array => $as($person, 'settings.save_personal',
        ['columnSettings' => ['title' => ['visible' => true, 'width' => $width]], 'base_revision' => $revision, 'saved_view_id' => 'desk-table']);
    $made = $columnsOf($reader, '210px', 1);
    storageViewExpect($made['answer'] === 'applied' && $widthOf($made) === '210px' && $made['data']['column_settings']['target']['revision'] === 1,
        'a non-admin\'s change makes their own copy: ' . json_encode($made['data']['column_settings'] ?? $made));
    storageViewExpect($store->view($list, ViewConfigLevel::Personal, 'desk-table', $reader)['document']['layouts']['table']['columns']['title']['width'] === '210px'
        && $store->view($list, ViewConfigLevel::Shared, 'desk-table')['revision'] === 1, 'the copy is B\'s, the view for everyone is untouched');
    storageViewExpect($widthOf($as($actor, 'view.open', ['key' => 'desk-table'])) === '240px', 'others still see the view everyone has');
    storageViewExpect($columnsOf($reader, '220px', 1)['answer'] === 'applied' && $widthOf($as($reader, 'view.open', ['key' => 'desk-table'])) === '220px',
        'B changes their copy again against its revision');
    // The conflict carries the columns as they are now with their revision: the copy's, or everyone's where there is no copy.
    $told = static fn (array $answer): array => [$answer['answer'], $answer['current_revision'] ?? null, $answer['data']['column_settings']['target']['revision'] ?? null,
        ((array) ($answer['data']['column_settings']['layers']['personal']['columns'] ?? []))['title']['width'] ?? null];
    $stale = $told($columnsOf($reader, '230px', 1));
    storageViewExpect($stale === ['conflict', 2, 2, '220px'], 'a stale change of the copy is a conflict: ' . json_encode($stale));
    // A stale read of the view everyone has is a conflict too, and makes no copy.
    $never = $told($columnsOf($actor, '250px', 7));
    storageViewExpect(array_slice($never, 0, 3) === ['conflict', 1, 1]
        && $store->view($list, ViewConfigLevel::Personal, 'desk-table', $actor) === null, 'a change against a revision never read');
    // The administrator's column change is their own copy too; the view for everyone stays.
    storageViewExpect($columnsOf($actor, '260px', 1)['answer'] === 'applied' && $store->view($list, ViewConfigLevel::Shared, 'desk-table')['revision'] === 1
        && $widthOf($as($actor, 'view.open', ['key' => 'desk-table'])) === '260px', 'an administrator\'s change is their own copy');
    // The explicit shared save changes the view for everyone; without the right it is not offered.
    $forAll = $as($actor, 'view.save', ['key' => 'desk-table', 'label' => 'Стол', 'revision' => 1, 'target' => 'shared', 'query' => ['per_page' => 20],
        'layout' => ['columns' => [['key' => 'title', 'visible' => true, 'width' => '300px']]]]);
    storageViewExpect($forAll === ['answer' => 'applied', 'key' => 'desk-table', 'revision' => 2] && $store->view($list, ViewConfigLevel::Shared, 'desk-table')['revision'] === 2,
        'the administrator\'s shared save: ' . json_encode($forAll));
    storageViewExpect($as($reader, 'view.save', ['key' => 'desk-table', 'label' => 'Стол', 'revision' => 2, 'target' => 'shared', 'query' => []])['answer'] === 'unavailable',
        'no shared save without the right');

    // A view for everyone is never written over in silence: its name taken, its key known without a revision, a person's
    // own view saved for everyone under the name; each is refused with words and the view stays as its author left it.
    $ours = static fn (string $key): ?array => $store->view($list, ViewConfigLevel::Shared, $key);
    $first = $as($actor, 'view.save', ['key' => 'view-first', 'label' => 'Отчёт', 'target' => 'shared', 'query' => ['per_page' => 50]]);
    storageViewExpect($first['answer'] === 'applied' && $first['revision'] === 1 && $ours($first['key'])['revision'] === 1, 'a free name: ' . json_encode($first));
    // The person holds as many views as a level takes: one goes to make room.
    $spare = array_values(array_filter($store->views($list, $actor), static fn (array $view): bool => $view['level'] === ViewConfigLevel::Personal
        && $view['document']['name'] === 'Вид 3'));
    storageViewExpect(count($spare) === 1 && $as($actor, 'view.delete', ['key' => $spare[0]['document']['id']])['answer'] === 'applied', 'room for one of one\'s own');
    $mineOfThat = $as($actor, 'view.save', ['key' => 'view-own', 'label' => 'отчёт', 'query' => ['per_page' => 20]]);
    storageViewExpect($mineOfThat['answer'] === 'applied' && $mineOfThat['key'] !== $first['key'], 'a person\'s own view may have the name: ' . json_encode($mineOfThat));
    $kept = $ours($first['key']);
    $many = count($store->views($list, null));
    foreach (['the name is taken' => ['key' => 'view-second', 'label' => 'Отчёт'],
        'the name in other letters' => ['key' => 'view-second', 'label' => ' ОТЧЁТ '],
        'the key known, no revision' => ['key' => $first['key'], 'label' => 'Отчёт'],
        'the key known, another name, no revision' => ['key' => $first['key'], 'label' => 'Отчёт за год'],
        'one\'s own view for everyone' => ['key' => $mineOfThat['key'], 'label' => 'Отчёт', 'revision' => 1],
        'a key nobody has with a revision that fits by chance' => ['key' => 'saved-view-' . str_repeat('0', 24), 'label' => 'Отчёт', 'revision' => 1]] as $case => $payload) {
        foreach (['view.save' => ['target' => 'shared'], 'view.save_shared' => []] as $intent => $how) {
            $said = $as($actor, $intent, $payload + $how + ['query' => ['per_page' => 100]]);
            storageViewExpect($said === ['answer' => 'refused', 'reason' => 'view_name_taken', 'message' => 'larena-storage::admin.section.view_name_taken'],
                $case . ', ' . $intent . ': ' . json_encode($said));
            storageViewExpect($ours($first['key']) == $kept && count($store->views($list, null)) === $many, $case . ': nothing is written');
        }
    }
    // Taken between the reading of the list and the write: the same words, not a code.
    try {
        $lists->storeView($actor, $scope, ['structure_id' => $id, 'name' => 'Отчёт', 'query' => [], 'level' => 'shared']);
        $late = null;
    } catch (InvalidArgumentException $refused) {
        $late = $refused->getMessage();
    }
    storageViewExpect($late === 'dataview_list_saved_view_revision_invalid' && $ours($first['key']) == $kept, 'a late one writes nothing: ' . json_encode($late));
    // The revision of the answer is the one the next save goes over; the one before it is a conflict with its words.
    $next = ['key' => $first['key'], 'label' => 'Отчёт', 'target' => 'shared', 'query' => ['per_page' => 20]];
    $second = $as($actor, 'view.save', $next + ['revision' => $first['revision']]);
    $third = $as($actor, 'view.save', $next + ['revision' => $second['revision'] ?? null]);
    storageViewExpect([$second['answer'], $second['revision'], $third['answer'], $third['revision']] === ['applied', 2, 'applied', 3]
        && $ours($first['key'])['revision'] === 3, 'saved again by the answer alone: ' . json_encode([$second, $third]));
    storageViewExpect($as($actor, 'view.save', ['revision' => 2, 'query' => ['per_page' => 100]] + $next)
        === ['answer' => 'conflict', 'current_revision' => 3, 'message' => 'larena-storage::admin.section.view_moved']
        && $ours($first['key'])['document']['query']['per_page'] === 20, 'a stale revision');
    // Without the right to the view for everyone a person keeps a copy under the same name, again and again.
    $beside = [];
    foreach ([20, 100] as $size) {
        $beside[] = $as($reader, 'view.save', ['key' => $first['key'], 'label' => 'Отчёт', 'revision' => 3, 'query' => ['per_page' => $size]]);
    }
    storageViewExpect(array_column($beside, 'answer') === ['applied', 'applied'] && $beside[0]['key'] === $beside[1]['key'] && $beside[1]['key'] !== $first['key']
        && array_column($beside, 'revision') === [1, 2] && $ours($first['key'])['revision'] === 3
        && $store->view($list, ViewConfigLevel::Personal, $beside[1]['key'], $reader)['document']['query']['per_page'] === 100,
        'one copy of one\'s own: ' . json_encode($beside));
    // A rename to a name another view has: the same words, for everyone's view and for one's own.
    $other = $as($actor, 'view.save', ['key' => 'view-other', 'label' => 'Сводка', 'target' => 'shared', 'query' => []]);
    $ownOther = $as($reader, 'view.save', ['key' => 'view-other', 'label' => 'Сводка', 'query' => []]);
    foreach ([[$actor, $other, ['target' => 'shared'], ViewConfigLevel::Shared, null], [$reader, $ownOther, [], ViewConfigLevel::Personal, $reader]] as [$who, $view, $how, $level, $person]) {
        storageViewExpect($as($who, 'view.save', ['key' => $view['key'], 'label' => 'Отчёт', 'revision' => $view['revision'], 'query' => []] + $how)
            === ['answer' => 'refused', 'reason' => 'dataview_list_saved_view_name_taken', 'message' => 'larena-storage::admin.section.view_name_taken']
            && $store->view($list, $level, $view['key'], $person)['document']['name'] === 'Сводка', 'a rename to a taken name: ' . $level->value);
    }
    $as($actor, 'view.delete', ['key' => $other['key']]);
    $as($actor, 'view.delete', ['key' => $first['key']]);

    // A reset brings the view everyone has back, with its new columns; B's copy went, the administrator's stays.
    $back = $as($reader, 'views.reset', ['key' => 'desk-table', 'level' => 'personal', 'revision' => 2]);
    storageViewExpect($back['answer'] === 'applied' && $back['view']['level'] === 'shared', 'B\'s reset: ' . json_encode($back));
    $opened = $as($reader, 'view.open', ['key' => 'desk-table']);
    storageViewExpect($widthOf($opened) === '300px' && $opened['data']['column_settings']['target']['revision'] === 2,
        'after the reset B sees the view everyone has: ' . json_encode($opened['data']['column_settings'] ?? $opened));
    storageViewExpect($widthOf($as($actor, 'view.open', ['key' => 'desk-table'])) === '260px', 'the administrator keeps their copy');

    // A system view stays read-only: it opens for both, its columns are changed by nobody, and nobody gets a copy of it.
    foreach ([$actor, $reader] as $person) {
        storageViewExpect($as($person, 'view.open', ['key' => 'orders-board'])['answer'] === 'applied', 'a system view opens');
        $refused = $as($person, 'settings.save_personal', ['columnSettings' => ['title' => ['width' => '260px']], 'base_revision' => 1,
            'saved_view_id' => 'orders-board']);
        storageViewExpect($refused['answer'] === 'refused' && $refused['reason'] === 'system_readonly', 'columns of a system view: ' . json_encode($refused));
        storageViewExpect($as($person, 'view.save_board', ['key' => 'orders-board', 'revision' => 0, 'limits' => ['new' => 1]])['reason'] === 'system_readonly',
            'no copy of a system view');
        storageViewExpect($store->view($list, ViewConfigLevel::Personal, 'orders-board', $person) === null, 'no copy was made');
    }
    storageViewExpect($store->view($list, ViewConfigLevel::System, 'orders-board')['revision'] === 1, 'the system view keeps its revision');

    // Every saved view and «Все записи» keep a set of columns of their own: a change of several columns in one of them is
    // read back whole there, and the other two stay as they were, column by column and by revision.
    $own = [];
    foreach (['A' => 'filter_template_51', 'B' => 'filter_template_52'] as $name => $key) {
        $made = $as($reader, 'view.save', ['key' => $key, 'label' => 'Столбцы ' . $name, 'query' => ['per_page' => 20]]);
        storageViewExpect($made['answer'] === 'applied', 'view ' . $name . ' of the person: ' . json_encode($made, JSON_UNESCAPED_UNICODE));
        $own[$name] = (string) $made['key'];
    }
    $own['all'] = null;
    $sorted = static function (mixed $columns): array {
        $columns = array_map(static function (mixed $options): array {
            $options = (array) $options;
            ksort($options);

            return $options;
        }, (array) $columns);
        ksort($columns);

        return $columns;
    };
    // What the person's layer holds, its revision, and what the list draws.
    $stateOf = static function (string $name) use ($as, $reader, $own, $sorted): array {
        $opened = $as($reader, 'view.open', ['key' => $own[$name] ?? 'default']);
        $settings = $opened['data']['column_settings'] ?? [];
        $target = $settings['target'] ?? [];
        storageViewExpect($opened['answer'] === 'applied' && ($target['kind'] ?? null) === ($own[$name] === null ? 'personal' : 'saved_view')
            && ($target['key'] ?? null) === $own[$name] && $settings['layers']['personal']['revision'] === $target['revision'],
            'the columns of ' . $name . ' are named by their own target: ' . json_encode($settings));

        return ['columns' => $sorted($settings['layers']['personal']['columns']), 'revision' => $target['revision'], 'drawn' => $opened['data']['columns']];
    };
    $states = static fn (): array => ['A' => $stateOf('A'), 'B' => $stateOf('B'), 'all' => $stateOf('all')];
    $before = $states();
    storageViewExpect(array_column($before, 'columns') === [[], [], []], 'no columns are set yet: ' . json_encode($before));
    $sets = [
        'A' => ['title' => ['visible' => true, 'width' => '310px', 'order' => 30], 'status' => ['visible' => false, 'width' => '110px', 'order' => 10],
            'amount' => ['visible' => true, 'width' => '120px', 'order' => 20]],
        'B' => ['title' => ['visible' => true, 'width' => '220px', 'order' => 20], 'status' => ['visible' => true, 'width' => '140px', 'order' => 30],
            'amount' => ['visible' => false, 'order' => 10]],
        'all' => ['title' => ['width' => '260px', 'order' => 10], 'status' => ['visible' => true, 'order' => -5], 'amount' => ['visible' => false, 'width' => '90px']],
    ];
    // The last round changes A once more: one option of one column, the rest of the set sent with it.
    $again = $sets['A'];
    $again['amount']['width'] = '180px';
    foreach ([['A', $sets['A']], ['B', $sets['B']], ['all', $sets['all']], ['A', $again]] as [$name, $columns]) {
        $saved = $as($reader, 'settings.save_personal', ['columnSettings' => $columns, 'base_revision' => $before[$name]['revision']]
            + ($own[$name] === null ? [] : ['saved_view_id' => $own[$name]]));
        storageViewExpect($saved['answer'] === 'applied' && $sorted($saved['data']['column_settings']['layers']['personal']['columns']) === $sorted($columns),
            'the save answers with the whole set of ' . $name . ': ' . json_encode($saved['data']['column_settings'] ?? $saved));
        $after = $states();
        storageViewExpect($after[$name]['columns'] === $sorted($columns) && $after[$name]['revision'] === $before[$name]['revision'] + 1,
            $name . ' reads its own set back whole: ' . json_encode($after[$name]));
        foreach ($after[$name]['drawn'] as $column) {
            foreach (($columns[$column['key']] ?? []) as $option => $value) {
                storageViewExpect(($column[$option] ?? null) === $value, $name . ' draws ' . $column['key'] . '.' . $option . ': ' . json_encode($column));
            }
        }
        foreach (array_diff(['A', 'B', 'all'], [$name]) as $other) {
            storageViewExpect(json_encode($after[$other]) === json_encode($before[$other]), 'a change in ' . $name . ' leaves ' . $other . ' as it was: '
                . json_encode(['before' => $before[$other], 'after' => $after[$other]]));
        }
        $before = $after;
    }
    // The list read with the view in its query draws the same set as opening it.
    foreach ($own as $name => $key) {
        $read = $as($reader, 'query.change', ['sequence' => 3, 'query' => ['page' => 1, 'per_page' => 20] + ($key === null ? [] : ['saved_view_id' => $key])]);
        storageViewExpect($read['answer'] === 'applied' && json_encode($read['data']['columns']) === json_encode($before[$name]['drawn']), 'the list of ' . $name . ': ' . json_encode($read['data']['columns'] ?? $read));
    }

    // «Сегодня» of a date filter is the day of the site («Общие»), the last moment of it included: 22:30 UTC is the next
    // day in Moscow. A zone that cannot be read leaves UTC.
    $visits = $workbench->readStructure($scope, $workbench->createStructure($scope, ['structure_id' => 'workbench.visits', 'label' => 'Visits', 'fields' => [
        storageViewField('title', 10, 'string', [], true),
        storageViewField('day', 20, 'date'),
        storageViewField('at', 30, 'datetime'),
    ]], $actor)->structureId, $actor);
    $sites = \Larena\Admin\Settings\AdminSiteSettings::class;
    $today = static fn (): array => array_column($lists->queryFilters($visits, ['day' => ['operator' => 'today'], 'at' => ['operator' => 'today']]), 'values');
    $serverZone = date_default_timezone_get();
    date_default_timezone_set('UTC');
    \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-12-31 22:30:00', 'UTC'));
    try {
        Container::getInstance()->instance($sites, new class { public function timezone(): string { return 'Europe/Moscow'; } });
        storageViewExpect($today() === [['2027-01-01', '2027-01-01'], ['2027-01-01T00:00:00', '2027-01-01T23:59:59']], 'today in the site zone: ' . json_encode($today()));
        // The fields of a record hold the site's local time, not UTC («a local date-time is not moved»), so its local day is
        // what they are compared with: one half an hour past midnight is today, one of three hours before is not.
        foreach (['before' => '2026-12-31T21:30:00', 'first' => '2027-01-01T00:00:00', 'last' => '2027-01-01T23:59:59', 'after' => '2027-01-02T00:00:00'] as $title => $at) {
            $workbench->createRecord($scope, $visits->structureId, ['title' => $title, 'day' => substr($at, 0, 10), 'at' => $at], $actor);
        }
        foreach (['day', 'at'] as $field) {
            $found = $workbench->listRecords(new \Larena\Storage\Contracts\StorageWorkbenchRecordQuery($scope, $visits->structureId, $lists->queryFilters($visits, [$field => ['operator' => 'today']])), $actor);
            $titles = array_map(static fn ($record): string => (string) $record->values['title'], $found->items);
            sort($titles);
            storageViewExpect($titles === ['first', 'last'], 'the records of today by ' . $field . ': ' . json_encode($titles));
        }
        $month = $lists->queryFilters($visits, ['day' => ['operator' => 'month']])['day']['values'];
        storageViewExpect($month === ['2027-01-01', '2027-01-31'], 'this month in the site zone: ' . json_encode($month));
        Container::getInstance()->instance($sites, new class { public function timezone(): string { throw new RuntimeException('settings_down'); } });
        storageViewExpect($today() === [['2026-12-31', '2026-12-31'], ['2026-12-31T00:00:00', '2026-12-31T23:59:59']], 'today without a zone: ' . json_encode($today()));
    } finally {
        \Illuminate\Support\Carbon::setTestNow();
        date_default_timezone_set($serverZone);
        Container::getInstance()->forgetInstance($sites);
    }

    // Saved filters of the person (port capability saved-filters), on a storage of its own: a view keeps how to show, a
    // saved filter what. The admin's helper keeps them; without it the list is as it was.
    storageViewExpect($port->capabilities($actor)['saved-filters'] === false && !array_key_exists('saved_filters', $query()['data'])
        && $raise('filter.save', ['filter' => ['name' => 'x', 'fields' => ['status'], 'filters' => []]])['answer'] === 'unavailable', 'no helper, no saved filters');
    $orders = $workbench->createStructure($scope, ['structure_id' => 'workbench.filtered', 'label' => 'Filtered', 'fields' => [
        storageViewField('title', 10, 'string', [], true),
        storageViewField('status', 20, 'choice', ['options' => [['value' => 'new', 'label' => 'New'], ['value' => 'paid', 'label' => 'Paid']]]),
        storageViewField('day', 30, 'date'),
    ]], $actor)->structureId;
    foreach (['A' => 'new', 'B' => 'new', 'C' => 'paid'] as $title => $status) {
        $workbench->createRecord($scope, $orders, ['title' => $title, 'status' => $status], $actor);
    }
    $asked = [];
    $answering = new class($scope, $orders, $asked) implements StorageWorkbenchGateway {
        /** @param list<array<string, mixed>> $asked */
        public function __construct(private string $scope, private string $structure, public array &$asked)
        {
        }

        public function snapshot(string $actor, ?string $requestedScope, array $query = []): array
        {
            if (($query['records'] ?? null) !== 'skip') {
                $this->asked[] = $query['filters'] ?? [];
            }

            return ['status' => 'ok', 'scope_ref' => $this->scope, 'selected_structure' => ['structure_id' => $this->structure, 'fields' => []],
                'permissions' => [], 'records' => ['items' => [], 'matched_count' => 0, 'matched_count_exact' => true]];
        }

        public function dispatch(string $actor, ?string $requestedScope, string $action, array $payload): array
        {
            return ['status' => 'rejected'];
        }
    };
    // Every request has a helper of its own: what one read is not what the next one reads.
    $helper = static fn (): \Larena\Admin\Dataview\AdminDataviewColumnSettings => new \Larena\Admin\Dataview\AdminDataviewColumnSettings(\Larena\Setting\Runtime\ViewSettings::on($connection));
    $filtering = static fn (): StorageWorkbenchDataviewPort => new StorageWorkbenchDataviewPort($answering, $workbench, $labels, $lists, $translator,
        new UrlGenerator(new RouteCollection(), Request::create('http://localhost/')), $exceptions, $helper());
    storageViewExpect($lists->filterFields($workbench->readStructure($scope, $orders, $actor)) === ['title', 'status', 'day'], 'the fields a person filters by');
    $on = static fn (string $intent, array $payload, ?string $who = null): array => $filtering()->raise($who ?? $actor, $scope, $orders, $intent, $payload);
    $start = static fn (array $more = [], string $reason = 'host-connected'): array => $on('query.change',
        ['sequence' => 4, 'reason' => $reason, 'query' => $more + ['filters' => [], 'search' => '', 'sort' => [], 'page' => 1, 'per_page' => 20]]);
    $plain = $start();
    storageViewExpect($plain['answer'] === 'applied' && $plain['sequence'] === 4 && $plain['data']['saved_filters'] === [] && $plain['data']['echo']['saved_filter'] === null
        && $plain['data']['capabilities']['saved-filters'] === true, 'the list says it keeps saved filters: ' . json_encode($plain));
    storageViewExpect(json_encode($plain['data']['echo']['filters']) === '{}', 'no conditions are an object, as the list sends them: `[]` read as other conditions and dropped the marks');
    $new = ['fields' => ['status', 'day'], 'filters' => ['status' => ['operator' => 'eq', 'value' => 'new'], 'day' => ['operator' => 'today']]];
    $saved = $on('filter.save', ['filter' => ['name' => 'Новые сегодня', 'default' => true] + $new]);
    storageViewExpect($saved['answer'] === 'applied' && $saved['data']['saved_filters'][0]['default'] === true, 'filter.save: ' . json_encode($saved, JSON_UNESCAPED_UNICODE));
    $set = $saved['data']['saved_filters'][0]['id'];
    // The default set opens the list, and comes back as it was saved: «today» is not turned into dates, a field without a
    // condition stays on screen, so the open set is not shown as changed.
    $opened = $start();
    storageViewExpect($opened['data']['echo']['saved_filter'] === $set && $opened['data']['echo']['filters_chosen'] === ['status', 'day']
        && json_encode($opened['data']['echo']['filters']) === json_encode($new['filters']), 'the default set opens the list: ' . json_encode($opened['data']['echo']));
    storageViewExpect(array_keys(end($answering->asked)) === ['status', 'day'] && end($answering->asked)['day']['operator'] === 'between', 'and Storage reads its rows');
    // An empty choice stays a choice: a field added in the head and not filled yet comes back.
    $chosen = $start(['saved_filter' => null, 'filters_chosen' => ['status', 'gone']], 'head');
    storageViewExpect($chosen['data']['echo']['filters_chosen'] === ['status'] && json_encode($chosen['data']['echo']['filters']) === '{}', json_encode($chosen['data']['echo']));
    // A view opens over the filter on screen; one saved with conditions of its own opens with them.
    $view = $on('view.save', ['key' => 'wide', 'label' => 'Широкий', 'query' => ['per_page' => 50]])['key'];
    $shown = ['filters' => $new['filters'], 'filters_chosen' => $new['fields'], 'saved_filter' => $set, 'search' => 'a'];
    foreach ([$view => 50, 'default' => 20] as $key => $size) {
        $over = $on('view.open', ['key' => $key, 'query' => $shown + ['page' => 3, 'include_archived' => true]]);
        storageViewExpect($over['answer'] === 'applied' && $over['data']['echo']['saved_filter'] === $set && $over['data']['echo']['search'] === 'a'
            && $over['data']['echo']['per_page'] === $size && $over['data']['echo']['page'] === 1 && $over['data']['echo']['include_archived'] === false
            && json_encode($over['data']['echo']['filters']) === json_encode($new['filters']) && count($over['data']['saved_filters']) === 1, $key . ' over the filter: ' . json_encode($over['data']['echo'] ?? $over));
    }
    storageViewExpect($on('view.open', ['key' => $view])['data']['echo']['saved_filter'] === null, 'a page that sends no conditions opens the view alone, the default set does not come in');
    $older = $on('view.save', ['key' => 'older', 'label' => 'Оплаченные', 'query' => ['filters' => ['status' => ['operator' => 'eq', 'value' => 'paid']]]])['key'];
    $over = $on('view.open', ['key' => $older, 'query' => $shown]);
    storageViewExpect($over['data']['echo']['saved_filter'] === null && end($answering->asked) === ['status' => ['operator' => 'eq', 'value' => 'paid']], 'the older view keeps its own conditions: ' . json_encode($over['data']['echo']));
    storageViewExpect($on('view.open', ['key' => $view, 'colour' => 'red'])['reason'] === 'view_unknown', 'nothing else is taken');
    // The mark is taken away (port 1.19.0 `default: false`): the list opens whole, the set stays.
    $cleared = $on('filter.default', ['id' => $set, 'default' => false]);
    storageViewExpect($cleared['answer'] === 'applied' && array_column($cleared['data']['saved_filters'], 'default', 'id') === [$set => false], 'filter.default false: ' . json_encode($cleared));
    $whole = $start();
    storageViewExpect($whole['data']['echo']['saved_filter'] === null && end($answering->asked) === [] && count($whole['data']['saved_filters']) === 1, 'the list opens whole');
    storageViewExpect($on('filter.default', ['id' => $set, 'default' => true])['data']['saved_filters'][0]['default'] === true && $start()['data']['echo']['saved_filter'] === $set, 'and marked again');
    // Another storage's list and another person have nothing of it; a stranger to the storage is refused as for its records.
    $elsewhere = new StorageWorkbenchDataviewPort($gateway, $workbench, $labels, $lists, $translator, new UrlGenerator(new RouteCollection(), Request::create('http://localhost/')), $exceptions, $helper());
    storageViewExpect($elsewhere->raise($actor, $scope, $id, 'query.change', ['sequence' => 1, 'query' => ['page' => 1, 'per_page' => 20]])['data']['saved_filters'] === [], 'one list, its own sets');
    storageViewExpect($on('filter.delete', ['id' => $set], $reader)['reason'] === 'filter_unknown' && $on('filter.share', ['id' => $set, 'shared' => true])['reason'] === 'forbidden', 'nobody else\'s, for nobody else');
    // A field hidden since is nobody's filter: the set is listed without its conditions, the list opens whole, a view opens
    // without it, and the set itself is refused in words.
    $structure = $workbench->readStructure($scope, $orders, $actor);
    storageViewExpect($lists->filterFields(new \Larena\Storage\Contracts\StorageWorkbenchStructure($structure->structureId, $structure->scopeRef, $structure->version, $structure->schema, $structure->label,
        array_map(static fn (array $field): array => match ($field['key']) {
            'day' => ['hidden' => true] + $field,
            'status' => ['encrypted' => true] + $field,
            default => $field,
        }, $structure->fields), $structure->descriptorHash, $structure->updatedAt)) === ['title'], 'a hidden field and an encrypted one are no filters');
    $connection->table('larena_view_settings')->where('component', 'admin.dataview-filters')->where('owner_ref', $actor . '/' . $set)
        ->update(['document' => json_encode(['fields' => ['gone'], 'filters' => ['gone' => ['operator' => 'eq', 'value' => 'secret']]])]);
    $denied = $start(['saved_filter' => $set, 'filters' => ['gone' => ['operator' => 'eq', 'value' => 'secret']]], 'head');
    storageViewExpect($denied['answer'] === 'refused' && $denied['reason'] === 'filter_denied' && $denied['sequence'] === 4 && !str_contains((string) json_encode($denied), 'secret'), json_encode($denied));
    $whole = $start();
    storageViewExpect($whole['answer'] === 'applied' && $whole['data']['echo']['saved_filter'] === null && !str_contains((string) json_encode($whole['data']['saved_filters']), 'secret'), json_encode($whole['data']['saved_filters']));
    storageViewExpect($on('view.open', ['key' => $view, 'query' => ['saved_filter' => $set]])['data']['echo']['saved_filter'] === null, 'the view opens without it');
    // The table of the filters is not there: the list answers its rows, whole, and nothing is said to be saved.
    $connection->getSchemaBuilder()->rename('larena_view_settings', 'larena_view_settings_away');
    try {
        $down = $start();
        storageViewExpect($down['answer'] === 'applied' && $down['data']['echo']['saved_filter'] === null && ($down['data']['saved_filters'] ?? []) === [], 'the list without its filters: ' . json_encode($down));
        $lost = $on('filter.save', ['filter' => ['name' => 'Ещё'] + $new]);
        storageViewExpect($lost['answer'] !== 'applied', 'not said to be saved: ' . json_encode($lost));
    } finally {
        $connection->getSchemaBuilder()->rename('larena_view_settings_away', 'larena_view_settings');
    }

    echo "StorageViewConfigPortTest passed.\n";
} finally {
    Facade::clearResolvedInstances();
    Container::setInstance(null);
    @unlink($path);
}
