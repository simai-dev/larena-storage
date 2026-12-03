<?php

declare(strict_types=1);

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Larena\Admin\Search\AdminSearchQuery;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Admin\Contracts\StorageSectionScope;
use Larena\Storage\Admin\Search\StorageSchemaRecordsSearchSource;
use Larena\Storage\Admin\StorageSchemaRecords;
use Larena\Storage\Admin\StorageSchemaScreens;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Runtime\NullStorageSecurityEventSink;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\View\SqliteStorageViewDdl;
use Larena\Storage\View\StorageViewRegistry;
use Larena\Storage\View\StorageViewSync;

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

/*
 * D-5 of larena-server-registration#22: the admin search finds the records of the schemas packages declare
 * (StorageSchemaRecordsSearchSource): in the declared `search` fields, through StorageRecordSearch (B1), for a person
 * who may read them, at most a few of each schema, a record opening on the schema's declared page. A schema without a
 * page, an archived record and a person without the right give nothing.
 */
$path = tempnam(sys_get_temp_dir(), 'larena-storage-schema-search-');
if (!is_string($path)) {
    throw new RuntimeException('storage_schema_search_tempfile_failed');
}
$container = new Container();
Container::setInstance($container);
$capsule = new Capsule($container);
$capsule->addConnection(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
$capsule->setAsGlobal();
$connection = $capsule->getConnection();
$container->instance('db', $capsule->getDatabaseManager());
$container->instance('db.schema', $connection->getSchemaBuilder());
Facade::clearResolvedInstances();
Schema::swap($connection->getSchemaBuilder());
DB::swap($capsule->getDatabaseManager());

try {
    $actor = 'actor:admin:alpha';
    $stranger = 'actor:admin:stranger';
    $scope = 'scope:tenant-alpha';
    storageViewInstall($connection);
    $properties = PropertyTypeRegistry::builtIns();
    $access = new StorageViewFixtureAccess($actor, $scope);
    $views = new StorageViewSync($connection, new StorageViewRegistry($connection, 0.0), new SqliteStorageViewDdl($connection));
    $storage = new VersionedStorage($connection, $properties, $access, new NullStorageSecurityEventSink(), $access,
        'storage-schema-search-cursor-key-minimum-32-bytes', null, $views);
    $field = static fn (string $key, string $type = 'string'): array => ['key' => $key, 'type' => $type, 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []];
    $clients = $storage->registerSchemaVersion(['schema_id' => 'registration.client', 'owner_package' => 'larena/registration',
        'fields' => [$field('name'), $field('note')]], null, $actor)->ref;
    $entities = $storage->registerSchemaVersion(['schema_id' => 'registration.legal_entity', 'owner_package' => 'larena/registration',
        'fields' => [$field('name'), $field('inn')]], null, $actor)->ref;
    $hidden = $storage->registerSchemaVersion(['schema_id' => 'registration.draft', 'owner_package' => 'larena/registration',
        'fields' => [$field('name')]], null, $actor)->ref;
    $screens = new StorageSchemaScreens();
    // Clients are searched by name only: a match in `note` is not a match.
    $screens->register(['schema_id' => 'registration.client', 'label' => 'Клиенты', 'search' => ['name'], 'page' => '/admin/registration/clients']);
    $screens->register(['schema_id' => 'registration.legal_entity', 'label' => 'Юрлица', 'page' => 'admin/registration/legal-entities']);
    $screens->register(['schema_id' => 'registration.draft', 'label' => 'Черновики']);
    foreach (['Ромашка один', 'Ромашка два', 'Ромашка три', 'Ромашка четыре', 'Лютик'] as $index => $name) {
        $storage->create('client:'.$index, $clients, ['name' => $name, 'note' => 'про ромашку'], $actor);
    }
    $storage->create('client:note', $clients, ['name' => 'Василёк', 'note' => 'Ромашка в заметке'], $actor);
    $gone = $storage->create('client:gone', $clients, ['name' => 'Ромашка в архиве'], $actor)->ref();
    $storage->transition('client:gone', $gone, $clients, ['name' => 'Ромашка в архиве'], 'delete', $actor);
    $entity = $storage->create('le:1', $entities, ['name' => 'ООО Ромашка', 'inn' => '7700000000'], $actor)->ref();
    $storage->create('draft:1', $hidden, ['name' => 'Ромашка черновик'], $actor);

    $records = new StorageSchemaRecords($screens, $storage, new DatabaseStorageRecordSearch($connection, $properties, $access, $storage, $views), $access);
    $scopes = new class($actor, $scope) implements StorageSectionScope {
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
    $source = new StorageSchemaRecordsSearchSource($records, $scopes, new class implements ConfigRepository {
        public function has($key)
        {
            return false;
        }

        public function get($key, $default = null)
        {
            return $default;
        }

        public function all()
        {
            return [];
        }

        public function set($key, $value = null)
        {
        }

        public function prepend($key, $value)
        {
        }

        public function push($key, $value)
        {
        }
    }, $translator);
    $search = static function (string $who, string $text, int $limit = 8) use ($source): ?array {
        $request = Request::create('/admin/search');
        $request->attributes->set('larena_access_actor', $who);

        return $source->search($request, AdminSearchQuery::fromInput($text) ?? throw new RuntimeException('query'), $limit);
    };

    $group = $search($actor, 'ромашк');
    storageViewExpect(is_array($group) && $group['key'] === 'storage.schema_records' && $group['label'] === 'larena-storage::admin.schema_screens.search_group',
        'a group of the declared schemas: ' . json_encode($group, JSON_UNESCAPED_UNICODE));
    $bySchema = [];
    foreach ($group['items'] as $item) {
        $bySchema[$item['subtext']][] = $item['text'];
    }
    storageViewExpect(count($bySchema['Клиенты'] ?? []) === StorageSchemaRecordsSearchSource::PER_SCHEMA
        && array_diff($bySchema['Клиенты'], ['Ромашка один', 'Ромашка два', 'Ромашка три', 'Ромашка четыре']) === []
        && ($bySchema['Юрлица'] ?? null) === ['ООО Ромашка'] && !isset($bySchema['Черновики']),
        'at most a few of a schema, from its search fields, none archived, none of a schema without a page: ' . json_encode($bySchema, JSON_UNESCAPED_UNICODE));
    $opened = array_values(array_filter($group['items'], static fn (array $item): bool => $item['subtext'] === 'Юрлица'))[0]['href'];
    storageViewExpect($opened === '/admin/registration/legal-entities?record_id=' . $entity->recordId . '&record_mode=view#admin-record-view',
        'a record opens on the declared page: ' . $opened);
    storageViewExpect(count($search($actor, 'ромашк', 2)['items']) === 2, 'the group keeps the limit');
    storageViewExpect($search($actor, 'ромашка ооо')['items'] === [array_values(array_filter($group['items'], static fn (array $item): bool => $item['subtext'] === 'Юрлица'))[0]],
        'every word of the query must match');
    storageViewExpect($search($actor, 'василёк') !== null && $search($actor, 'заметк') === null, 'only the declared search fields are searched');
    storageViewExpect($search($stranger, 'ромашк') === null, 'a person without the right finds nothing');

    echo "StorageSchemaRecordsSearchTest passed.\n";
} finally {
    @unlink($path);
}
