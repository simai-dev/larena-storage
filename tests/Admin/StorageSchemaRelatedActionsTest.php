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
require_once __DIR__ . '/../Support/held-record.php';

/*
 * Z-056: what a card's list of related records offers beside opening (StorageSchemaScreens related[].create, .actions), for
 * every package schema at once, on SQLite:
 * - named by the ports only: declared, within the person's rights, and while the open record is not archived;
 * - a create asked from a card is tied to that card's record by the server: filled, read-only, another value refused, the
 *   right, the archive and the record itself asked again at the write;
 * - «Изменить» and «Сделать основным» only for a row of that card, a stale row and a refusal in words;
 * - the rows never go beyond the card, whatever filter the page sends.
 */
$path = tempnam(sys_get_temp_dir(), 'larena-storage-schema-related-');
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
    (require __DIR__ . '/../../database/migrations/platform/2026_12_11_000001_create_larena_storage_record_keys_table.php')->up();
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
        'fields' => [$field('name', 'string', true)]], null, $actor)->ref;
    // The package's entities need a reason for a change, as the registration server's do.
    $entities = $storage->registerSchemaVersion(['schema_id' => 'registration.legal_entity', 'owner_package' => 'larena/registration', 'reason_required' => true,
        'fields' => [$field('client', 'string', true), $field('name', 'string', true), $field('inn'), $field('is_main', 'boolean')],
        'primary' => ['field' => 'is_main', 'group' => ['client']]], null, $actor)->ref;
    $declare = static function (array $offers, array $entity = []): StorageSchemaScreens {
        $screens = new StorageSchemaScreens();
        $screens->register(['schema_id' => 'registration.client', 'label' => 'Клиенты', 'fields' => ['name' => 'Название'], 'owner_prefix' => 'client:',
            'related' => [['schema_id' => 'registration.legal_entity', 'field' => 'client'] + $offers], 'page' => 'admin/registration/clients']);
        $screens->register($entity + ['schema_id' => 'registration.legal_entity', 'label' => 'Юрлица', 'fields' => ['name' => 'Название', 'inn' => 'ИНН', 'client' => 'Клиент', 'is_main' => 'Основное'],
            'primary' => ['field' => 'is_main', 'group' => 'client'], 'owner_prefix' => 'legal-entity:', 'page' => 'admin/registration/entities']);

        return $screens;
    };
    foreach ([['create' => 'yes'], ['actions' => 'edit'], ['actions' => ['delete']], ['actions' => ['a' => 'edit']]] as $bad) {
        try {
            $declare($bad);
            throw new RuntimeException('a bad declaration was taken: ' . json_encode($bad));
        } catch (InvalidArgumentException) {
        }
    }
    $ids = [];
    foreach (['Ромашка', 'Василёк', 'Архивный', 'Новый'] as $n => $name) {
        $ids[$name] = $storage->create('client:' . $n, $clients, ['name' => $name], $actor)->ref()->recordId;
    }
    [$client, $other, $closed, $fresh] = array_values($ids);
    $entity = static fn (string $owner, string $of, string $name, bool $main): string => $storage->create($owner, $entities, ['client' => $of, 'name' => $name, 'inn' => '7701', 'is_main' => $main], $actor)->ref()->recordId;
    $alpha = $entity('legal-entity:a', $client, 'Альфа', true);
    $beta = $entity('legal-entity:b', $client, 'Бета', false);
    $foreign = $entity('legal-entity:c', $other, 'Чужое', false);
    $entity('legal-entity:d', $other, 'Чужое главное', true);
    $kept = $entity('legal-entity:e', $closed, 'Юрлицо архивного', false);

    $translator = new class implements Translator {
        /** @var array<string, string> */
        public array $words = ['larena-storage::admin.schema_screens.make_primary' => 'Сделать основным'];

        public function get($key, array $replace = [], $locale = null)
        {
            if ($this->words === []) {
                return $key;
            }
            // The package's own Russian words, so that a refusal without them is seen.
            $words = $this->words[$key] ?? (str_starts_with($key, 'larena-storage::admin.') ? Illuminate\Support\Arr::get(require __DIR__ . '/../../resources/lang/ru/admin.php', substr($key, 22)) : null);
            $words = is_string($words) ? $words : $key;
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
    $values = new DatabaseSettingValueRepository($connection);
    $labels = (new ReflectionClass(StorageReferenceLabelResolver::class))->newInstanceWithoutConstructor();
    // A person who only reads: every write of a record refused.
    $rights = new class($access) implements ActorOperationAuthorizer {
        /** @var array<string, list<string>> */
        public array $denied = [];

        public function __construct(private ActorOperationAuthorizer $inner)
        {
        }

        public function assertAllowed(string $actor, string $operation): void
        {
            if (in_array($operation, $this->denied[$actor] ?? [], true)) {
                throw new RuntimeException('denied');
            }
            $this->inner->assertAllowed($actor, $operation);
        }
    };
    $rights->denied[$viewer] = ['storage.record.create', 'storage.record.update', 'storage.record.delete'];
    $ports = static function (StorageSchemaScreens $screens) use ($storage, $search, $rights, $access, $translator, $runtime, $values, $connection, $labels, $exceptions): array {
        $records = new StorageSchemaRecords($screens, $storage, $search, $rights, $translator);
        $lists = new DataviewListPreferences($access, $runtime['workbench'], new PersistentSettingRuntime($values, $connection), $values, ViewConfigStore::on($connection), $records);

        return [$records, new StorageSchemaDataviewPort($records, $lists, $labels, $translator, $exceptions),
            new StorageSchemaPropertyViewPort($records, new AdminRecordLayoutStore(\Larena\Setting\Runtime\ViewSettings::on($connection)))];
    };
    [$records, $list, $card] = $ports($declare(['create' => true, 'actions' => ['edit', 'make_primary']]));
    $group = StorageSchemaPropertyViewPort::relatedGroupKey('registration.legal_entity', 'client');
    $of = static fn (string $owner): array => ['related' => ['collection' => 'registration.client', 'group' => $group, 'record_id' => $owner]];
    $related = static function (StorageSchemaPropertyViewPort $card, string $owner, ?string $who = null) use ($actor, $scope, $group): array {
        $loaded = $card->raise($who ?? $actor, $scope, 'record.load', ['collection' => 'registration.client', 'record_id' => $owner]);
        storageViewExpect($loaded['answer'] === 'applied', 'the card loads: ' . json_encode($loaded));

        return $loaded['record']['larena_related'][$group];
    };
    $rows = static function (array $payload, ?string $who = null, ?StorageSchemaDataviewPort $of = null) use (&$list, $actor, $scope): array {
        return ($of ?? $list)->raise($who ?? $actor, $scope, 'registration.legal_entity', 'query.change', $payload + ['sequence' => 3, 'query' => ['page' => 1, 'per_page' => 20]]);
    };
    $act = static fn (string $action, string $id, int $revision, array $more, ?string $who = null): array => $list->raise($who ?? $actor, $scope, 'registration.legal_entity', 'record.mutate',
        ['record_ids' => [$id], 'action_id' => $action, 'revisions' => [$id => $revision]] + $more);
    $create = static fn (array $sent, array $more, ?string $who = null): array => $card->raise($who ?? $actor, $scope, 'record.create', ['collection' => 'registration.legal_entity', 'values' => $sent] + $more);
    $archive = static function (string $id) use ($card, $records, $actor, $scope): void {
        $done = $card->raise($actor, $scope, 'record.delete', ['collection' => 'registration.client', 'record_id' => $id, 'revision' => $records->read('registration.client', $id, $actor)->ref->revision]);
        storageViewExpect($done['answer'] === 'applied', 'archived: ' . json_encode($done));
    };
    $count = static fn (): int => $connection->table('larena_storage_records')->where('schema_id', 'registration.legal_entity')->count();
    $archive($closed);

    // 1. What the card names: by the declaration, the rights and the archive.
    $offered = $related($card, $client);
    storageViewExpect($offered['actions'] === ['edit', 'make_primary'] && $offered['group'] === $group && $offered['owner'] === 'registration.client', 'the offers: ' . json_encode($offered));
    storageViewExpect($offered['create']['href'] === '/admin/registration/entities?record_mode=create&related_to=' . rawurlencode('registration.client~' . $group . '~' . $client) . '#admin-record-editor',
        'the create address: ' . json_encode($offered['create']));
    storageViewExpect(!isset($related($card, $closed)['create']) && !isset($related($card, $closed)['actions']), 'nothing for an archived record');
    storageViewExpect(!isset($related($card, $client, $viewer)['create']) && !isset($related($card, $client, $viewer)['actions']), 'nothing for a person who only reads');
    [, $plainList, $plainCard] = $ports($declare([]));
    $plain = $related($plainCard, $client);
    storageViewExpect(!isset($plain['create']) && !isset($plain['actions']), 'nothing without a declaration');
    storageViewExpect(array_unique(array_merge(...array_column($rows($of($client), null, $plainList)['data']['records'], 'actions'))) === ['record.view'], 'and its rows only open');
    [, , $noPage] = $ports($declare(['create' => true, 'actions' => ['edit', 'make_primary']], ['page' => null]));
    storageViewExpect(!isset($related($noPage, $client)['create']) && $related($noPage, $client)['actions'] === ['make_primary'], 'without a page there is nowhere to create or edit');

    // 2. The rows are the card's own whatever the page asks.
    $names = static fn (array $answer): array => array_map(static fn (array $row): string => (string) $row['display_values']['name'], $answer['data']['records']);
    $own = $rows($of($client));
    storageViewExpect($own['answer'] === 'applied' && $own['data']['total'] === 2, 'two entities: ' . json_encode($own['data']['total'] ?? $own));
    $byId = array_column($own['data']['records'], null, 'id');
    storageViewExpect($byId[$alpha]['actions'] === ['record.view', 'record.edit'] && $byId[$beta]['actions'] === ['record.view', 'record.edit', 'record.make_primary'], 'the rows\' actions: ' . json_encode($byId));
    foreach ([['client' => ['operator' => 'eq', 'value' => $other]], ['client' => ['operator' => 'in', 'values' => [$client, $other]]], ['client' => ['operator' => 'not_empty']],
        ['inn' => ['operator' => 'nonsense', 'value' => 'x']], ['nothing' => ['operator' => 'eq', 'value' => 'x']], []] as $filters) {
        $answer = $rows($of($client) + ['query' => ['page' => 1, 'per_page' => 20, 'filters' => $filters]]);
        storageViewExpect($answer['answer'] !== 'applied' || array_diff($names($answer), ['Альфа', 'Бета']) === [], 'a filter does not widen the list: ' . json_encode([$filters, $answer]));
    }
    storageViewExpect($names($rows($of($client) + ['query' => ['page' => 1, 'per_page' => 20, 'filters' => ['name' => ['operator' => 'eq', 'value' => 'Бета']]]])) === ['Бета'], 'a filter of the person\'s own narrows it');
    foreach ([['record_id' => 'record-' . str_repeat('0', 32)], ['group' => 'related-000000000000'], ['collection' => 'registration.legal_entity'], ['record_id' => ['x']]] as $wrong) {
        $answer = $rows(['related' => $wrong + $of($client)['related']]);
        storageViewExpect($answer['answer'] === 'refused' && !isset($answer['data']) && ($answer['message'] ?? '') !== '', 'a card that is not one shows no rows: ' . json_encode($answer));
    }
    storageViewExpect(array_unique(array_merge(...array_column($rows($of($closed))['data']['records'], 'actions'))) === ['record.view'], 'the rows of an archived record only open');
    storageViewExpect($list->raise($actor, $scope, 'registration.legal_entity', 'bulk.apply_selected', $of($client) + ['action_id' => 'archive', 'record_ids' => [$beta], 'revisions' => [$beta => 1]])['answer'] === 'refused',
        'no bulk action from a card');

    // 3. The empty card asked from a card: the tie filled and closed.
    $empty = $card->raise($actor, $scope, 'record.load', ['collection' => 'registration.legal_entity', 'record_id' => null, 'mode' => 'create'] + $of($client));
    $fields = [];
    foreach ($empty['record']['sections'] ?? [] as $section) {
        foreach ($section['groups'] as $one) {
            foreach ($one['fields'] ?? [] as $shown) {
                $fields[$shown['key']] = $shown;
            }
        }
    }
    storageViewExpect(($fields['client']['readonly'] ?? false) === true && $fields['client']['value'] === $client && ($fields['name']['readonly'] ?? false) !== true, 'filled and closed: ' . json_encode($fields ?: $empty));
    storageViewExpect($card->raise($actor, $scope, 'record.load', ['collection' => 'registration.legal_entity', 'record_id' => null, 'mode' => 'create'] + $of($closed))['reason'] === StorageSchemaRecords::OWNER_ARCHIVED, 'no empty card from an archived record');

    // 4. The write: the tie is the server's.
    $before = $count();
    $made = $create(['name' => 'Гамма', 'inn' => '1'], $of($client));
    storageViewExpect($made['answer'] === 'applied' && $records->read('registration.legal_entity', $made['record_id'], $actor)->values['client'] === $client, 'created and tied: ' . json_encode($made));
    $same = $create(['name' => 'Дельта', 'client' => $client], $of($client));
    storageViewExpect($same['answer'] === 'applied', 'the shown value sent back is taken: ' . json_encode($same));
    $swapped = $create(['name' => 'Подмена', 'client' => $other], $of($client));
    storageViewExpect($swapped['answer'] === 'refused' && $swapped['reason'] === 'related_changed' && $swapped['message'] !== '', 'another owner in the values: ' . json_encode($swapped));
    $refusals = ['archived owner' => $create(['name' => 'x'], $of($closed)), 'no right' => $create(['name' => 'x'], $of($client), $viewer),
        'unknown owner' => $create(['name' => 'x'], $of('record-' . str_repeat('0', 32))), 'broken' => $create(['name' => 'x'], ['related' => 'x']),
        'another group' => $create(['name' => 'x'], ['related' => ['group' => 'related-000000000000'] + $of($client)['related']])];
    foreach ($refusals as $what => $answer) {
        storageViewExpect($answer['answer'] !== 'applied', $what . ': ' . json_encode($answer));
    }
    storageViewExpect($refusals['archived owner']['message'] === 'Запись, из которой вы работаете, в архиве: связанные записи у неё не добавляются и не меняются.', 'said in words: ' . json_encode($refusals['archived owner']));
    storageViewExpect($plainCard->raise($actor, $scope, 'record.create', ['collection' => 'registration.legal_entity', 'values' => ['name' => 'x']] + $of($client))['answer'] === 'refused', 'a list that does not offer it');
    storageViewExpect($count() === $before + 2, 'the refused wrote nothing');
    // Hidden from the card, the pointing field is written all the same.
    [$hiddenRecords, , $hidden] = $ports($declare(['create' => true], ['fields' => ['name' => 'Название']]));
    $blind = $hidden->raise($actor, $scope, 'record.create', ['collection' => 'registration.legal_entity', 'values' => ['name' => 'Без поля']] + $of($client));
    storageViewExpect($blind['answer'] === 'applied' && $hiddenRecords->read('registration.legal_entity', $blind['record_id'], $actor)->values['client'] === $client, 'the tie of a field not shown: ' . json_encode($blind));
    // Archived between the check and the write: asked again under the lock.
    try {
        $records->underOwner('registration.client', $closed, $actor, static fn () => throw new LogicException('written under an archived owner'));
        throw new LogicException('not refused');
    } catch (Larena\Storage\Exceptions\StorageRejected $refused) {
        storageViewExpect($refused->getMessage() === StorageSchemaRecords::OWNER_ARCHIVED, 'refused under the lock: ' . $refused->getMessage());
    }

    // 5. The row actions.
    $revision = static fn (string $id): int => $records->read('registration.legal_entity', $id, $actor)->ref->revision;
    $main = static fn (string $id): bool => $records->read('registration.legal_entity', $id, $actor)->values['is_main'] === true;
    storageViewExpect($act('edit', $beta, $revision($beta), $of($client))['answer'] === 'applied', 'the edit may open');
    $asked = $act('make_primary', $beta, $revision($beta), $of($client));
    storageViewExpect($asked['reason'] === 'confirm_required' && $asked['data']['confirm']['reason']['required'] === true && !$main($beta), 'a reason is asked first: ' . json_encode($asked));
    $confirm = ['confirm' => $asked['data']['confirm']['digest']];
    $without = $act('make_primary', $beta, $revision($beta), $of($client) + $confirm);
    storageViewExpect($without['answer'] === 'refused' && $without['reason'] === 'reason_required' && !$main($beta), 'not without the reason: ' . json_encode($without));
    $stale = $act('make_primary', $beta, $revision($beta) + 1, $of($client) + $confirm + ['reason' => 'x']);
    storageViewExpect($stale['answer'] === 'conflict' && $stale['message'] === 'Запись уже изменили. Список обновлён: проверьте её и повторите.', 'a stale row in words: ' . json_encode($stale));
    $done = $act('make_primary', $beta, $revision($beta), $of($client) + $confirm + ['reason' => 'Сменили реквизиты']);
    storageViewExpect($done['answer'] === 'applied' && $done['message'] === 'Запись стала основной.' && $main($beta) && !$main($alpha), 'made main in place: ' . json_encode($done));
    $again = $act('make_primary', $beta, $revision($beta), $of($client));
    storageViewExpect($again['answer'] === 'refused', 'the main one again: ' . json_encode($again));
    $alien = $act('make_primary', $foreign, $revision($foreign), $of($client) + ['reason' => 'x']);
    storageViewExpect($alien['reason'] === StorageSchemaRecords::RELATION_FOREIGN && $alien['message'] !== '' && !$main($foreign), 'a row of another card: ' . json_encode($alien));
    foreach (['edit', 'make_primary'] as $action) {
        $late = $act($action, $kept, $revision($kept), $of($closed) + ['reason' => 'x']);
        storageViewExpect($late['reason'] === StorageSchemaRecords::OWNER_ARCHIVED && $late['message'] !== '', $action . ' under an archived record: ' . json_encode($late));
        $denied = $act($action, $alpha, $revision($alpha), $of($client) + ['reason' => 'x'], $viewer);
        storageViewExpect($denied['answer'] === 'refused' && $denied['message'] === 'Это действие вам здесь недоступно.', $action . ' without the right: ' . json_encode($denied));
    }
    storageViewExpect($act('delete', $alpha, $revision($alpha), $of($client))['answer'] === 'refused', 'an action the card does not offer');
    storageViewExpect($exceptions->reported === [], 'nothing broke: ' . json_encode(array_map(static fn (Throwable $e): string => $e->getMessage(), $exceptions->reported)));

    // 6. The schema's rule `primary`: at most one main record of a client, whoever writes. A new record may be marked main
    // at once; a second one is refused under its own field, in words, and nothing is written.
    $mark = static fn (string $name, bool $main): array => $card->raise($actor, $scope, 'record.create', ['collection' => 'registration.legal_entity',
        'values' => ['name' => $name, 'is_main' => $main]] + $of($fresh));
    $first = $mark('Первое', true);
    storageViewExpect($first['answer'] === 'applied' && $main($first['record_id']), 'the first record marked main: ' . json_encode($first, JSON_UNESCAPED_UNICODE));
    $count = static fn (): int => $connection->table('larena_storage_records')->where('schema_id', 'registration.legal_entity')->count();
    $before = $count();
    $taken = $mark('Второе', true);
    storageViewExpect($taken['answer'] === 'refused' && $taken['reason'] === 'storage_record_primary_taken' && array_keys($taken['errors'] ?? []) === ['is_main']
        && str_starts_with($taken['errors']['is_main'], 'Основная запись в этой группе уже есть.') && $count() === $before,
        'a second main record is refused under its field: ' . json_encode($taken, JSON_UNESCAPED_UNICODE));
    $second = $mark('Второе', false);
    storageViewExpect($second['answer'] === 'applied' && !$main($second['record_id']), 'without the mark it is added: ' . json_encode($second, JSON_UNESCAPED_UNICODE));
    $marked = $card->raise($actor, $scope, 'record.save', ['collection' => 'registration.legal_entity', 'record_id' => $second['record_id'], 'revision' => $revision($second['record_id']),
        'values' => ['is_main' => true, 'inn' => '7702'], 'reason' => 'Проверка']);
    storageViewExpect($marked['answer'] === 'refused' && array_keys($marked['errors'] ?? []) === ['is_main'], 'so is the mark set by an edit, and only its field: ' . json_encode($marked, JSON_UNESCAPED_UNICODE));
    $asked = $act('make_primary', $second['record_id'], $revision($second['record_id']), $of($fresh));
    $moved = $act('make_primary', $second['record_id'], $revision($second['record_id']), $of($fresh) + ['confirm' => $asked['data']['confirm']['digest'], 'reason' => 'Сменили']);
    storageViewExpect($moved['answer'] === 'applied' && $main($second['record_id']) && !$main($first['record_id']), '«Сделать основным» moves the mark: ' . json_encode($moved, JSON_UNESCAPED_UNICODE));

    // 7. Another change holds a record: nothing is written, and the person is told that, not a code, a conflict or a success.
    $busy = 'Не сохранено: запись сейчас меняет кто-то ещё. Повторите.';
    $held = new HeldRecord($connection);
    $version = 'insert into "larena_storage_record_versions"';
    $lock = 'select "record_id" from "larena_storage_records" where "schema_id" = ? and "record_id" = ? limit 1';
    [$old, $new] = [$first['record_id'], $second['record_id']];
    $state = static fn (): array => [$connection->table('larena_storage_records')->orderBy('record_id')->pluck('current_revision', 'record_id')->all(),
        $connection->table('larena_storage_record_versions')->count()];
    $before = $state();
    $says = static fn (string $what): Closure => static function (array $answer, string $how) use ($what, $busy, $state, $before): void {
        $said = [$answer['message'] ?? '', ...array_values($answer['errors'] ?? [])];
        storageViewExpect($answer['answer'] === 'refused' && $answer['reason'] === 'storage_record_busy' && array_filter($said, static fn (string $words): bool => str_ends_with($words, $busy)) !== []
            && $state() === $before, $what . ', ' . $how . ': ' . json_encode($answer, JSON_UNESCAPED_UNICODE));
    };
    // «Сделать основным» in the card's list: the owner is held; the main one is (the first of the two is written already).
    $primary = static function () use ($act, $of, $fresh, $revision, $old): array {
        $asked = $act('make_primary', $old, $revision($old), $of($fresh));

        return $act('make_primary', $old, $revision($old), $of($fresh) + ['confirm' => $asked['data']['confirm']['digest'], 'reason' => 'Вернули']);
    };
    foreach ([[$lock, 1], [$version, 1], [$version, 2]] as [$query, $nth]) {
        $held->during($query, $primary, $says('«Сделать основным» from the card\'s list, ' . $query . ' ' . $nth), $nth);
        storageViewExpect($main($new) && !$main($old), 'the main record until now stays the main one');
    }
    $own = static fn (string $intent, array $more): Closure => static fn (): array => $card->raise($actor, $scope, $intent, ['collection' => 'registration.legal_entity', 'record_id' => $old, 'revision' => $revision($old), 'reason' => 'Вернули'] + $more);
    $held->during($version, $own('record.make_primary', []), $says('«Сделать основным» of the card'), 2);
    $held->during($version, static fn (): array => $list->raise($actor, $scope, 'registration.legal_entity', 'record.mutate', ['record_ids' => [$old], 'action_id' => 'make_primary',
        'revisions' => [$old => $revision($old)], 'reason' => 'Вернули']), $says('«Сделать основным» of the list'), 2);
    storageViewExpect($main($new) && !$main($old), 'and after those too');
    // The card's save and archive, «Добавить» (the owner held, the record itself), a create of no card, a batch.
    $held->during($version, $own('record.save', ['values' => ['name' => 'Другое']]), $says('a save'));
    $held->during($version, $own('record.delete', []), $says('an archive'));
    $held->during($lock, static fn (): array => $mark('Третье', false), $says('«Добавить», the owner held'));
    $held->during($version, static fn (): array => $mark('Третье', false), $says('«Добавить»'));
    $held->during($version, static fn (): array => $card->raise($actor, $scope, 'record.create', ['collection' => 'registration.client', 'values' => ['name' => 'Пятый']]), $says('a create'));
    $batch = ['action_id' => 'archive', 'record_ids' => [$old, $new], 'revisions' => [$old => $revision($old), $new => $revision($new)], 'reason' => 'Пачка'];
    $batch['confirm'] = $list->raise($actor, $scope, 'registration.legal_entity', 'bulk.apply_selected', $batch)['data']['confirm']['digest'];
    $held->during($version, static fn (): array => $list->raise($actor, $scope, 'registration.legal_entity', 'bulk.apply_selected', $batch), $says('a batch, its second record held'), 2);
    // The same request again is written.
    storageViewExpect($primary()['answer'] === 'applied' && $main($old) && !$main($new), 'asked again, the record is the main one');

    // Both languages have the words.
    $words = array_map(static fn (string $locale): array => (require __DIR__ . '/../../resources/lang/' . $locale . '/admin.php')['schema_screens']['related'], ['ru', 'en']);
    storageViewExpect(array_keys($words[0]) === array_keys($words[1]) && !in_array('', [...array_values($words[0]), ...array_values($words[1])], true), 'the words in ru and en');


    echo "StorageSchemaRelatedActionsTest passed.\n";

    // 6. A record field pointing to another schema of the package opens that record on its schema's page: for who may read
    // that schema, and only when it has a page.
    $contracts = $storage->registerSchemaVersion(['schema_id' => 'registration.contract', 'owner_package' => 'larena/registration', 'fields' => [$field('number', 'string', true),
        ['constraints' => ['target_schema_id' => 'registration.client']] + $field('client', 'record')]], null, $actor)->ref;
    $contract = $storage->create('contract:1', $contracts, ['number' => '1', 'client' => $client], $actor)->ref()->recordId;
    $named = new class implements \Larena\Property\Contracts\PropertyReferenceLabelResolver {
        public function resolveLabel(\Larena\Property\Contracts\PropertyFieldDefinition $field, int $version, string $reference, \Larena\Property\Contracts\PropertyRenderContext $context): string
        {
            return 'Ромашка';
        }
    };
    foreach (['admin/registration/clients', null] as $page) {
        $screens = new StorageSchemaScreens();
        $screens->register(['schema_id' => 'registration.client', 'label' => 'Клиенты', 'fields' => ['name' => 'Название'], 'owner_prefix' => 'client:', 'page' => $page]);
        $screens->register(['schema_id' => 'registration.contract', 'label' => 'Договоры', 'fields' => ['number' => 'Номер', 'client' => 'Клиент'], 'owner_prefix' => 'contract:', 'page' => 'admin/registration/contracts']);
        $contractCard = new StorageSchemaPropertyViewPort(new StorageSchemaRecords($screens, $storage, $search, $rights, $translator),
            new AdminRecordLayoutStore(\Larena\Setting\Runtime\ViewSettings::on($connection)), labels: $named);
        $address = $page === null ? null : '/' . $page . '?record_id=' . $client . '&record_mode=view#admin-record-view';
        $loaded = $contractCard->raise($viewer, $scope, 'record.load', ['collection' => 'registration.contract', 'record_id' => $contract]);
        preg_match_all('~"href":"([^"]*' . $client . '[^"]*)"~', json_encode($loaded, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $links);
        storageViewExpect($links[1] === ($address === null ? [] : [$address]), 'the related record\'s address in the card: ' . json_encode([$page, $links[1], $loaded['reason'] ?? null]));
        $opened = $contractCard->raise($viewer, $scope, 'record.open', ['collection' => 'registration.contract', 'record_id' => $contract, 'field' => 'client', 'value' => ['value' => $client]]);
        storageViewExpect($address === null ? $opened['reason'] === 'related_unavailable' : $opened['target'] === ['collection' => 'registration.client', 'record_id' => $client, 'href' => $address],
            'the related record opened: ' . json_encode($opened));
        $rights->denied['actor:stranger'] = ['storage.record.read'];
        storageViewExpect((new ReflectionMethod($contractCard, 'relatedSchemaHref'))->invoke($contractCard, 'registration.client', $client, 'actor:stranger') === null, 'an address for who may not read the schema');
    }
} finally {
    @unlink($path);
}
