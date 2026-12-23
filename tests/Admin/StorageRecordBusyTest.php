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
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Larena\Admin\Record\AdminRecordLayoutStore;
use Larena\Filesystem\Contracts\PersistentLogicalFileInspector;
use Larena\Filesystem\ValueObjects\PersistentLogicalFileInspection;
use Larena\Setting\Persistence\DatabaseSettingValueRepository;
use Larena\Setting\Persistence\DatabaseViewSettingsStore;
use Larena\Setting\Runtime\PersistentSettingRuntime;
use Larena\Setting\Runtime\ViewSettings;
use Larena\Setting\ViewConfig\ViewConfigStore;
use Larena\Storage\Admin\Contracts\StorageSectionScope;
use Larena\Storage\Admin\DataviewListPreferences;
use Larena\Storage\Admin\StoragePropertyViewPort;
use Larena\Storage\Admin\StorageReferenceLabelResolver;
use Larena\Storage\Admin\StorageSectionGateway;
use Larena\Storage\Admin\StorageWorkbenchDataviewPort;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';
require_once __DIR__ . '/../Support/held-record.php';

/*
 * A record of the Storage section another change holds: the card (a create, a save, an archive), the list (a row, the
 * chosen rows, all under the filter) and the section's own actions write nothing and answer storage_record_busy in words,
 * also where only the record's earlier versions could not be removed. A stale revision stays a conflict. The records of a
 * package's schema: StorageSchemaRelatedActionsTest; REST: RecordRestPatchTest.
 */
$container = new Container();
Container::setInstance($container);
$capsule = new Capsule($container);
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
$capsule->setAsGlobal();
$connection = $capsule->getConnection();
$container->instance('db', $capsule->getDatabaseManager());
$container->instance('db.schema', $connection->getSchemaBuilder());
$container->instance('router', new Router(new Dispatcher($container), $container));
Facade::clearResolvedInstances();
Schema::swap($connection->getSchemaBuilder());
DB::swap($capsule->getDatabaseManager());
Route::swap($container->make('router'));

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
});
DatabaseViewSettingsStore::createSchema($connection->getSchemaBuilder());
$workbench = storageViewRuntime($connection, new SqliteStorageViewDdl($connection), $actor, $scope)['workbench'];
$access = new StorageViewFixtureAccess($actor, $scope);
$translator = new class implements Translator {
    public function get($key, array $replace = [], $locale = null)
    {
        $words = str_starts_with($key, 'larena-storage::admin.') ? Arr::get(require __DIR__ . '/../../resources/lang/ru/admin.php', substr($key, 22)) : null;

        return is_string($words) ? $words : $key;
    }

    public function choice($key, $number, array $replace = [], $locale = null)
    {
        return $this->get($key);
    }

    public function getLocale()
    {
        return 'ru';
    }

    public function setLocale($locale)
    {
    }
};
$container->instance('translator', $translator);
$gateway = new StorageSectionGateway($access, new class implements StorageSectionScope {
    public function scopeForActor(string $actor): string
    {
        return 'scope:site';
    }

    public function fileBelongsToScope(string $logicalRef, string $scopeRef): bool
    {
        return false;
    }
}, $workbench, new class implements PersistentLogicalFileInspector {
    public function inspect(string $logicalRef): PersistentLogicalFileInspection
    {
        throw new RuntimeException('not_used');
    }
});
$values = new DatabaseSettingValueRepository($connection);
$list = new StorageWorkbenchDataviewPort($gateway, $workbench, (new ReflectionClass(StorageReferenceLabelResolver::class))->newInstanceWithoutConstructor(),
    new DataviewListPreferences($access, $workbench, new PersistentSettingRuntime($values, $connection), $values, ViewConfigStore::on($connection)), $translator,
    new UrlGenerator(new RouteCollection(), Request::create('http://localhost/')), new class implements ExceptionHandler {
        public function report(Throwable $e)
        {
            throw $e;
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
    });
$card = new StoragePropertyViewPort($gateway, $workbench, new AdminRecordLayoutStore(ViewSettings::on($connection)));

$id = $workbench->createStructure($scope, ['structure_id' => 'workbench.clients', 'label' => 'Clients', 'fields' => [storageViewField('title', 10, 'string', [], true)]], $actor)->structureId;
// Two versions of a record are kept, so its third change removes the first.
$connection->table('larena_storage_workbench_structures')->where('structure_id', $id)->update(['history_keep' => 2]);
$one = $workbench->createRecord($scope, $id, ['title' => 'Первый'], $actor);
$one = $workbench->updateRecord($scope, $id, $one->recordId, $one->revision, ['title' => 'Первый клиент'], $actor);
$two = $workbench->createRecord($scope, $id, ['title' => 'Второй'], $actor);

$held = new HeldRecord($connection);
$version = 'insert into "larena_storage_record_versions"';
$state = static fn (): array => [$connection->table('larena_storage_records')->orderBy('record_id')->pluck('current_revision', 'record_id')->all(),
    $connection->table('larena_storage_record_versions')->count()];
$before = $state();
// What was sent is in no answer; nothing is reported either (the exception handler above throws).
$sent = 'Ответственный Другой Клиентович';
$repeats = static fn (array $answer): bool => str_contains((string) json_encode($answer, JSON_UNESCAPED_UNICODE), $sent);
$says = static fn (string $what): Closure => static function (array $answer, string $how) use ($what, $state, $before, $repeats): void {
    $said = [$answer['message'] ?? '', ...array_values($answer['errors'] ?? [])];
    storageViewExpect($answer['answer'] === 'refused' && $answer['reason'] === 'storage_record_busy'
        && array_filter($said, static fn (string $words): bool => str_ends_with($words, 'Не сохранено: запись сейчас меняет кто-то ещё. Повторите.')) !== [] && $state() === $before,
        $what . ', ' . $how . ': ' . json_encode($answer, JSON_UNESCAPED_UNICODE));
    storageViewExpect(!$repeats($answer), $what . ', ' . $how . ': the answer repeats the value');
};

// The card.
$raise = static fn (string $intent, array $payload): Closure => static fn (): array => $card->raise($actor, $scope, $intent, ['collection' => $id] + $payload);
$save = $raise('record.save', ['record_id' => $one->recordId, 'revision' => $one->revision, 'values' => ['title' => $sent]]);
$held->during($version, $raise('record.create', ['values' => ['title' => $sent]]), $says('a create'));
$held->during($version, $save, $says('a save'));
$held->during('delete from "larena_storage_record_versions"', $save, $says('a save whose earlier versions are held'));
$held->during($version, $raise('record.delete', ['record_id' => $one->recordId, 'revision' => $one->revision]), $says('an archive'));

// The list: a row, the chosen rows (the second held), all under the filter.
$ask = static fn (string $intent, array $payload): Closure => static fn (): array => $list->raise($actor, $scope, $id, $intent, $payload);
$revisions = [$one->recordId => $one->revision, $two->recordId => $two->revision];
$held->during($version, $ask('record.mutate', ['record_ids' => [$one->recordId], 'action_id' => 'archive', 'revisions' => [$one->recordId => $one->revision]]), $says('a row'));
$held->during($version, $ask('bulk.apply_selected', ['action_id' => 'archive', 'record_ids' => array_keys($revisions), 'revisions' => $revisions, 'confirmed' => true]), $says('the chosen rows'), 2);
// The section's own action, whose page says the same words.
$receipt = static fn (string $action, array $payload): Closure => static fn (): array => $gateway->dispatch($actor, $scope, $action, ['structure_id' => $id] + $payload);
$rejected = static fn (string $what): Closure => static fn (array $answer, string $how) => storageViewExpect($answer['status'] === 'rejected' && $answer['reason_code'] === 'storage_record_busy' && $state() === $before && !$repeats($answer),
    $what . ', ' . $how . ': ' . json_encode($answer));
$held->during($version, $receipt('record.bulk_archive_matching', ['confirmed' => '1', 'expected_count' => 2, 'filters' => []]), $rejected('all under the filter'), 2);
$held->during($version, $receipt('record.update', ['record_id' => $one->recordId, 'expected_revision' => $one->revision, 'values' => ['title' => $sent]]), $rejected('the form'));

// A stale revision is a conflict as before, and the held save is written when it is sent again.
$stale = $card->raise($actor, $scope, 'record.save', ['collection' => $id, 'record_id' => $one->recordId, 'revision' => $one->revision - 1, 'values' => ['title' => $sent]]);
storageViewExpect($stale['answer'] === 'conflict', 'a stale revision: ' . json_encode($stale));
storageViewExpect($save()['answer'] === 'applied', 'the save sent again is written');
foreach (['ru', 'en'] as $locale) {
    storageViewExpect(is_string((require __DIR__ . '/../../resources/lang/' . $locale . '/admin.php')['record_busy'] ?? null), 'the words in ' . $locale);
}

echo "StorageRecordBusyTest passed.\n";
