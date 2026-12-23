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
use Larena\Admin\Record\AdminRecordLayoutStore;
use Larena\Audit\Contracts\AuditEvent;
use Larena\Audit\Contracts\AuditEventDescriptor;
use Larena\Audit\Contracts\AuditSink;
use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Filesystem\ValueObjects\PersistentLogicalFileInspection;
use Larena\Filesystem\Contracts\PersistentLogicalFileInspector;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Setting\Persistence\DatabaseSettingValueRepository;
use Larena\Setting\Persistence\DatabaseViewSettingsStore;
use Larena\Setting\Runtime\PersistentSettingRuntime;
use Larena\Setting\ViewConfig\ViewConfigStore;
use Larena\Storage\Admin\Contracts\StorageSectionScope;
use Larena\Storage\Admin\DataviewListPreferences;
use Larena\Storage\Admin\StorageReferenceLabelResolver;
use Larena\Storage\Admin\StorageSchemaDataviewPort;
use Larena\Storage\Admin\StorageSchemaPropertyViewPort;
use Larena\Storage\Admin\StorageSchemaRecords;
use Larena\Storage\Admin\StorageSchemaScreens;
use Larena\Storage\Admin\StorageSectionGateway;
use Larena\Storage\Admin\StorageWorkbenchDataviewPort;
use Larena\Storage\Exceptions\StoragePersistenceFailed;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Runtime\DatabaseStorageWorkbench;
use Larena\Storage\Runtime\NullStorageSecurityEventSink;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\SchemaEvolution\StorageSchemaEvolutionOwnerPolicyRegistry;
use Larena\Storage\View\SqliteStorageViewDdl;
use Larena\Storage\View\StorageViewRegistry;
use Larena\Storage\View\StorageViewSync;

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

/*
 * D-4 of larena-server-registration#22, Storage's part: why a person archives, restores or changes a record reaches the
 * change's Audit event (`reason`), the same rules as B3:
 * - the workbench's archiveRecord, restoreRecord and bulkArchive (StorageWorkbenchChangeReason);
 * - the Storage section's ports pass the payload's `reason`: the workbench list (a row's archive, bulk.apply_selected)
 *   and record card (record.delete), a declared schema's list (bulk.apply_selected, make_primary) and card (record.save,
 *   record.delete, record.make_primary);
 * - a reason too long, or one that is not text, is refused and nothing is written; a refused Audit event undoes the
 *   change; no reason writes as before (no `reason` key);
 * - a declared schema's card offers the record's history (historySchema(), panelContext(); larena-admin#10) and reads
 *   the reason of a save and an archive from the base port (changeReason(); larena-admin#11).
 */
final class ChangeReasonAudit implements AuditSink
{
    /** @var list<AuditEvent> */
    public array $events = [];
    public bool $refuse = false;

    public function accepts(AuditEventDescriptor $descriptor): bool
    {
        return true;
    }

    public function write(AuditEvent $event): void
    {
        if ($this->refuse && str_starts_with($event->type, 'storage.record.')) {
            throw new RuntimeException('forced_storage_audit_failure');
        }
        $this->events[] = $event;
    }

    /** @return list<?string> the reasons of the events of this type, in order */
    public function reasons(string $type): array
    {
        return array_values(array_map(static fn (AuditEvent $event): ?string => is_string($event->payload['reason'] ?? null) ? $event->payload['reason'] : null,
            array_filter($this->events, static fn (AuditEvent $event): bool => $event->type === $type)));
    }
}

$path = tempnam(sys_get_temp_dir(), 'larena-storage-change-reason-');
if (!is_string($path)) {
    throw new RuntimeException('storage_change_reason_tempfile_failed');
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

    // The workbench of storageViewRuntime(), its versioned storage writing Audit events.
    $audit = new ChangeReasonAudit();
    $properties = PropertyTypeRegistry::builtIns();
    $access = new StorageViewFixtureAccess($actor, $scope);
    $views = new StorageViewSync($connection, new StorageViewRegistry($connection, 0.0), new SqliteStorageViewDdl($connection));
    $cursorKey = 'storage-change-reason-cursor-key-minimum-32-bytes';
    $storage = new VersionedStorage($connection, $properties, $access, new AuditEventPipeline(new DefaultAuditRedactor(), [$audit]), $access, $cursorKey, null, $views);
    $policies = new StorageSchemaEvolutionOwnerPolicyRegistry();
    $policies->protect('larena/storage', static function (): void {
    }, 'workbench.');
    $policies->seal();
    $workbench = new DatabaseStorageWorkbench($connection, $properties, $access, $access, $storage, $policies, $cursorKey, new NullStorageSecurityEventSink(), $views);
    $id = $workbench->createStructure($scope, ['structure_id' => 'workbench.clients', 'label' => 'Clients', 'fields' => [
        storageViewField('title', 10, 'string', [], true),
    ]], $actor)->structureId;
    $make = static fn (string $title) => $workbench->createRecord($scope, $id, ['title' => $title], $actor);
    $long = str_repeat('я', VersionedStorage::CHANGE_REASON_MAX + 1);

    // 1. The workbench: archive, restore and a batch carry the reason; none leaves no key.
    $one = $make('Первый');
    $archived = $workbench->archiveRecord($scope, $id, $one->recordId, $one->revision, $actor, null, '  Дубль клиента  ');
    $restored = $workbench->restoreRecord($scope, $id, $one->recordId, $archived->revision, $actor, null, 'Архивировали по ошибке');
    storageViewExpect($audit->reasons('storage.record.deleted') === ['Дубль клиента'] && $audit->reasons('storage.record.restored') === ['Архивировали по ошибке'],
        'archive and restore carry their reasons: ' . json_encode([$audit->reasons('storage.record.deleted'), $audit->reasons('storage.record.restored')]));
    $two = $make('Второй');
    $workbench->bulkArchive($scope, $id, [$restored->recordId => $restored->revision, $two->recordId => $two->revision], $actor, null, 'Закрыли договор');
    storageViewExpect($audit->reasons('storage.record.deleted') === ['Дубль клиента', 'Закрыли договор', 'Закрыли договор'], 'each record of the batch carries the reason');
    $three = $make('Третий');
    $plain = $workbench->archiveRecord($scope, $id, $three->recordId, $three->revision, $actor);
    $last = array_values(array_filter($audit->events, static fn (AuditEvent $e): bool => $e->type === 'storage.record.deleted'));
    storageViewExpect(!array_key_exists('reason', $last[count($last) - 1]->payload), 'no reason, no key');

    // Too long: refused before anything is written. A refused Audit event undoes the change.
    $four = $make('Четвёртый');
    storageViewRejects(static fn () => $workbench->archiveRecord($scope, $id, $four->recordId, $four->revision, $actor, null, $long), 'storage_record_reason_invalid');
    $five = $make('Пятый');
    storageViewRejects(static fn () => $workbench->bulkArchive($scope, $id, [$four->recordId => $four->revision, $five->recordId => $five->revision], $actor, null, $long),
        'storage_record_reason_invalid');
    $audit->refuse = true;
    try {
        $workbench->restoreRecord($scope, $id, $three->recordId, $plain->revision, $actor, null, 'Вернуть');
        throw new RuntimeException('a restore whose Audit event was refused was written');
    } catch (StoragePersistenceFailed|StorageRejected) {
    }
    $audit->refuse = false;
    storageViewExpect($workbench->readRecord($scope, $id, $four->recordId, $actor)->revision === $four->revision
        && $workbench->readRecord($scope, $id, $five->recordId, $actor)->state === 'active'
        && $workbench->readRecord($scope, $id, $three->recordId, $actor)->revision === $plain->revision, 'nothing of a refused change stays');

    // 2. The workbench's ports, through the Storage section's gateway.
    $sectionScope = new class($actor, $scope) implements StorageSectionScope {
        public function __construct(private string $actor, private string $scope)
        {
        }

        public function scopeForActor(string $actor): string
        {
            return $actor === $this->actor ? $this->scope : throw new RuntimeException(StorageSectionScope::SCOPE_DENIED);
        }

        public function fileBelongsToScope(string $logicalRef, string $scopeRef): bool
        {
            return false;
        }
    };
    $inspector = new class implements PersistentLogicalFileInspector {
        public function inspect(string $logicalRef): PersistentLogicalFileInspection
        {
            throw new RuntimeException('not_used');
        }
    };
    $gateway = new StorageSectionGateway($access, $sectionScope, $workbench, $inspector);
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
    $values = new DatabaseSettingValueRepository($connection);
    $lists = new DataviewListPreferences($access, $workbench, new PersistentSettingRuntime($values, $connection), $values, ViewConfigStore::on($connection));
    $labels = (new ReflectionClass(StorageReferenceLabelResolver::class))->newInstanceWithoutConstructor();
    $list = new StorageWorkbenchDataviewPort($gateway, $workbench, $labels, $lists, $translator,
        new UrlGenerator(new RouteCollection(), Request::create('http://localhost/')), $exceptions);

    $six = $make('Шестой');
    $row = $list->raise($actor, $scope, $id, 'record.mutate', ['record_ids' => [$six->recordId], 'action_id' => 'archive',
        'revisions' => [$six->recordId => $six->revision], 'reason' => 'Клиент ушёл']);
    storageViewExpect($row['answer'] === 'applied' && end($audit->events)->payload['reason'] === 'Клиент ушёл', 'a row archived from the list: ' . json_encode($row));
    $seven = $make('Седьмой');
    $eight = $make('Восьмой');
    $batch = ['action_id' => 'archive', 'record_ids' => [$seven->recordId, $eight->recordId],
        'revisions' => [$seven->recordId => $seven->revision, $eight->recordId => $eight->revision]];
    $confirm = $list->raise($actor, $scope, $id, 'bulk.apply_selected', $batch)['data']['confirm']['digest'];
    $tooLong = $list->raise($actor, $scope, $id, 'bulk.apply_selected', $batch + ['confirm' => $confirm, 'reason' => $long]);
    storageViewExpect($tooLong['answer'] === 'refused' && $tooLong['reason'] === 'storage_record_reason_invalid'
        && $workbench->readRecord($scope, $id, $seven->recordId, $actor)->state === 'active', 'a reason too long archives nothing: ' . json_encode($tooLong));
    storageViewExpect($list->raise($actor, $scope, $id, 'bulk.apply_selected', $batch + ['confirm' => $confirm, 'reason' => ['нет']])['reason'] === 'reason_invalid',
        'a reason that is not text');
    $before = count($audit->reasons('storage.record.deleted'));
    $applied = $list->raise($actor, $scope, $id, 'bulk.apply_selected', $batch + ['confirm' => $confirm, 'reason' => 'Пачка']);
    storageViewExpect($applied['answer'] === 'applied' && array_slice($audit->reasons('storage.record.deleted'), $before) === ['Пачка', 'Пачка'],
        'the batch from the list: ' . json_encode($applied));
    $empty = $make('Без причины');
    $list->raise($actor, $scope, $id, 'record.mutate', ['record_ids' => [$empty->recordId], 'action_id' => 'archive',
        'revisions' => [$empty->recordId => $empty->revision], 'reason' => '   ']);
    storageViewExpect(!array_key_exists('reason', end($audit->events)->payload), 'an empty reason is no reason');

    $layouts = new AdminRecordLayoutStore(\Larena\Setting\Runtime\ViewSettings::on($connection));
    $workbenchCard = new \Larena\Storage\Admin\StoragePropertyViewPort($gateway, $workbench, $layouts);
    $nine = $make('Девятый');
    $deleted = $workbenchCard->raise($actor, $scope, 'record.delete', ['collection' => $id, 'record_id' => $nine->recordId, 'revision' => $nine->revision, 'reason' => 'Из карточки']);
    storageViewExpect($deleted['answer'] === 'applied' && end($audit->events)->payload['reason'] === 'Из карточки', 'archived from the workbench card: ' . json_encode($deleted));

    // 3. A declared schema's list and card.
    $field = static fn (string $key, string $type = 'string'): array => ['key' => $key, 'type' => $type, 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []];
    $clients = $storage->registerSchemaVersion(['schema_id' => 'registration.client', 'owner_package' => 'larena/registration',
        'fields' => [$field('name')]], null, $actor)->ref;
    $entities = $storage->registerSchemaVersion(['schema_id' => 'registration.legal_entity', 'owner_package' => 'larena/registration',
        'fields' => [$field('client'), $field('name'), $field('is_main', 'boolean')]], null, $actor)->ref;
    $screens = new StorageSchemaScreens();
    $screens->register(['schema_id' => 'registration.client', 'label' => 'Клиенты', 'owner_prefix' => 'client:']);
    $screens->register(['schema_id' => 'registration.legal_entity', 'label' => 'Юрлица', 'primary' => ['field' => 'is_main', 'group' => 'client']]);
    $records = new StorageSchemaRecords($screens, $storage, new DatabaseStorageRecordSearch($connection, $properties, $access, $storage, $views), $access);
    $schemaList = new StorageSchemaDataviewPort($records, $lists, $labels, $translator, $exceptions);
    $card = new StorageSchemaPropertyViewPort($records, $layouts);
    $client = $storage->create('client:1', $clients, ['name' => 'ООО Ромашка'], $actor)->ref();
    $saved = $card->raise($actor, $scope, 'record.save', ['collection' => 'registration.client', 'record_id' => $client->recordId,
        'revision' => $client->revision, 'values' => ['name' => 'ООО «Ромашка»'], 'reason' => 'Письмо клиента']);
    storageViewExpect($saved['answer'] === 'applied' && $audit->reasons('storage.record.updated') === ['Письмо клиента'], 'a save from the card: ' . json_encode($saved));
    $refused = $card->raise($actor, $scope, 'record.save', ['collection' => 'registration.client', 'record_id' => $client->recordId,
        'revision' => $client->revision + 1, 'values' => ['name' => 'Другое'], 'reason' => $long]);
    storageViewExpect($refused['answer'] === 'refused' && $records->read('registration.client', $client->recordId, $actor)->values['name'] === 'ООО «Ромашка»',
        'a reason too long saves nothing: ' . json_encode($refused));
    $deleted = $card->raise($actor, $scope, 'record.delete', ['collection' => 'registration.client', 'record_id' => $client->recordId,
        'revision' => $client->revision + 1, 'reason' => 'Дубль']);
    storageViewExpect($deleted['answer'] === 'applied' && end($audit->events)->payload['reason'] === 'Дубль', 'archived from the card: ' . json_encode($deleted));

    // The card's «История» (record.history of the base port, larena-admin#10): offered where Storage keeps the versions
    // and Access grants the right, for a declared schema only.
    storageViewExpect($card->panelContext($actor, 'registration.client') === [], 'no versioned storage bound, no history');
    $container->instance(\Larena\Storage\Contracts\VersionedStorage::class, $storage);
    $container->instance(\Larena\Access\Contracts\ActorOperationAuthorizer::class, $access);
    storageViewExpect($card->panelContext($actor, 'registration.client') === ['record_history' => true]
        && $card->panelContext($actor, 'registration.unknown') === [] && $card->panelContext('actor:admin:stranger', 'registration.client') === [],
        'the history is offered for a declared schema to a person who may read it');
    $history = $card->raise($actor, $scope, 'record.history', ['collection' => 'registration.client', 'record_id' => $client->recordId]);
    storageViewExpect(($history['answer'] ?? null) === 'applied' && array_column($history['events'], 'kind') === ['delete', 'update', 'create']
        && $history['events'][1]['changes'][0]['after'] === 'ООО «Ромашка»', 'the card reads the record\'s history: ' . json_encode($history, JSON_UNESCAPED_UNICODE));
    $unknown = $card->raise($actor, $scope, 'record.history', ['collection' => 'registration.unknown', 'record_id' => $client->recordId]);
    storageViewExpect(($unknown['answer'] ?? null) === 'unavailable', 'no history for a schema that is not declared');

    $a = $storage->create('le:a', $entities, ['client' => 'c1', 'name' => 'Альфа', 'is_main' => true], $actor)->ref();
    $b = $storage->create('le:b', $entities, ['client' => 'c1', 'name' => 'Бета', 'is_main' => false], $actor)->ref();
    $before = count($audit->reasons('storage.record.updated'));
    $made = $schemaList->raise($actor, StorageSchemaScreens::PAGE_SCOPE, 'registration.legal_entity', 'record.mutate', ['record_ids' => [$b->recordId], 'action_id' => 'make_primary',
        'revisions' => [$b->recordId => $b->revision], 'reason' => 'Сменилось основное']);
    storageViewExpect($made['answer'] === 'applied' && array_slice($audit->reasons('storage.record.updated'), $before) === ['Сменилось основное', 'Сменилось основное'],
        'make_primary from the list: ' . json_encode($made));
    $before = count($audit->reasons('storage.record.updated'));
    $back = $card->raise($actor, $scope, 'record.make_primary', ['collection' => 'registration.legal_entity', 'record_id' => $a->recordId,
        'revision' => $a->revision + 1, 'reason' => 'Вернули']);
    storageViewExpect($back['answer'] === 'applied' && array_slice($audit->reasons('storage.record.updated'), $before) === ['Вернули', 'Вернули'],
        'make_primary from the card: ' . json_encode($back));

    $c = $storage->create('le:c', $entities, ['client' => 'c2', 'name' => 'Гамма', 'is_main' => false], $actor)->ref();
    $d = $storage->create('le:d', $entities, ['client' => 'c2', 'name' => 'Дельта', 'is_main' => false], $actor)->ref();
    $batch = ['action_id' => 'archive', 'record_ids' => [$c->recordId, $d->recordId], 'revisions' => [$c->recordId => $c->revision, $d->recordId => $d->revision]];
    $confirm = $schemaList->raise($actor, StorageSchemaScreens::PAGE_SCOPE, 'registration.legal_entity', 'bulk.apply_selected', $batch)['data']['confirm']['digest'];
    $tooLong = $schemaList->raise($actor, StorageSchemaScreens::PAGE_SCOPE, 'registration.legal_entity', 'bulk.apply_selected', $batch + ['confirm' => $confirm, 'reason' => $long]);
    storageViewExpect($tooLong['answer'] === 'refused' && $tooLong['reason'] === 'storage_record_reason_invalid'
        && !StorageSchemaRecords::archived($records->read('registration.legal_entity', $c->recordId, $actor)), 'a reason too long archives none of the batch');
    $before = count($audit->reasons('storage.record.deleted'));
    $applied = $schemaList->raise($actor, StorageSchemaScreens::PAGE_SCOPE, 'registration.legal_entity', 'bulk.apply_selected', $batch + ['confirm' => $confirm, 'reason' => 'Ликвидированы']);
    storageViewExpect($applied === ['answer' => 'applied', 'count' => 2] && array_slice($audit->reasons('storage.record.deleted'), $before) === ['Ликвидированы', 'Ликвидированы'],
        'the batch from a declared schema\'s list: ' . json_encode($applied));

    echo "StorageChangeReasonTest passed.\n";
} finally {
    @unlink($path);
}
