<?php

declare(strict_types=1);

use Illuminate\Database\DatabaseTransactionsManager;
use Larena\Access\Compatibility\Audit\AuditAccessSecurityEventSink;
use Larena\Access\Contracts\AccessSubjectDirectory;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Access\Persistence\PersistentAccessStore;
use Larena\Access\Runtime\AccessMutationAuditor;
use Larena\Access\Runtime\AccessOperationRegistry;
use Larena\Access\Runtime\PersistentActorOperationAuthorizer;
use Larena\Access\ValueObjects\AccessOperationDescriptor;
use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Contracts\StoragePackageRecords;
use Larena\Storage\Contracts\StorageRecordSearchQuery;
use Larena\Storage\Contracts\StorageRecordVersionRef;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageRecords\PackageRecordAuthorizer;
use Larena\Storage\PackageRecords\PackageRecordStore;
use Larena\Storage\PackageSchemas\PackageSchemaAuthorizer;
use Larena\Storage\PackageSchemas\PackageSchemaRegistration;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\View\SqliteStorageViewDdl;
use Larena\Storage\View\StorageViewRegistry;
use Larena\Storage\View\StorageViewSync;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

/*
 * The Larena server «Clients»: a package keeps the records of its own schemas with no person — import, read, list,
 * create, change, archive, restore — as its package actor, on a database where Access knows nobody and with no
 * larena/admin. Each change is in Audit under that actor; reason_required still holds; another package's schema, a
 * schema people made and an unknown one are refused and nothing is written; purge is not given; the person's path
 * (Access's own authorizer) still refuses a `system:package:…` actor that does not come through the contract.
 */

final class PackageRecordsNobody implements AccessSubjectDirectory
{
    public function exists(string $subjectRef): bool
    {
        return false;
    }

    public function isActive(string $subjectRef): bool
    {
        return false;
    }
}

$path = versionedStorageFixtureTempPath('larena-storage-package-records-');
$expect = versionedStorageFixtureExpect(...);
$refused = static function (callable $call, string $code, string $message) use ($expect): void {
    try {
        $call();
    } catch (StorageRejected|StorageConflict|AccessMutationRejected $exception) {
        $expect($exception->reasonCode === $code, $message . ': ' . $exception->reasonCode);

        return;
    }
    throw new RuntimeException($message . ': not refused');
};

try {
    $connection = versionedStorageFixtureConnection($path);
    $connection->setTransactionManager(new DatabaseTransactionsManager());
    storageViewInstall($connection);
    $properties = PropertyTypeRegistry::builtIns();
    $audit = new VersionedStorageFixtureAuditSink();
    $pipeline = new AuditEventPipeline(new DefaultAuditRedactor(), [$audit]);
    $views = new StorageViewSync($connection, new StorageViewRegistry($connection, 0.0), new SqliteStorageViewDdl($connection));

    // The contract as the provider builds it: a storage and a search of its own under PackageRecordAuthorizer.
    $authorizer = new PackageRecordAuthorizer();
    $packageStorage = new VersionedStorage($connection, $properties, $authorizer, $pipeline, views: $views);
    $records = new PackageRecordStore($packageStorage, new DatabaseStorageRecordSearch($connection, $properties, $authorizer, $packageStorage, $views));
    $schemas = new PackageSchemaRegistration(new VersionedStorage($connection, $properties, new PackageSchemaAuthorizer(), $pipeline), $properties);

    $package = 'larena/server-registration';
    $actor = 'system:package:larena/server-registration';
    $fields = [
        ['key' => 'name', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'admin', 'constraints' => ['min_length' => 1, 'max_length' => 200]],
        ['key' => 'email', 'type' => 'email', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
        ['key' => 'is_main', 'type' => 'boolean', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
    ];
    $client = $schemas->register($package, ['schema_id' => 'server_registration.client', 'owner_package' => $package, 'fields' => $fields])->ref;
    $strict = $schemas->register($package, ['schema_id' => 'server_registration.contact', 'owner_package' => $package, 'reason_required' => true, 'fields' => $fields])->ref;
    $foreign = $schemas->register('larena/other', ['schema_id' => 'other.thing', 'owner_package' => 'larena/other', 'fields' => $fields])->ref;
    // A storage people made in the admin: its owner is larena/storage.
    $people = versionedStorageFixtureStorage($connection, null, $audit);
    $personal = $people->registerSchemaVersion(['schema_id' => 'storage.people_made', 'owner_package' => 'larena/storage', 'fields' => $fields], null, 'user:1')->ref;
    $foreignRecord = $people->create('thing:1', $foreign, ['name' => 'Чужая'], 'user:1')->version;
    $personalRecord = $people->create('row:1', $personal, ['name' => 'Запись человека'], 'user:1')->version;

    // 1. The person's path is as strict as before. Access itself, with its tables and nobody in them: the package
    //    actor that comes to the application's storage (a REST call, an operation) is refused, whatever it is named.
    foreach (['2026_07_10_000001_create_larena_access_role_tables.php', '2026_07_12_000001_add_custom_role_fields_to_larena_access_roles.php'] as $migration) {
        (require __DIR__ . '/../../vendor/larena/access/database/migrations/' . $migration)->up();
    }
    $operations = new AccessOperationRegistry();
    foreach (PackageRecordAuthorizer::OPERATIONS as $code) {
        $operations->register(new AccessOperationDescriptor($code, 'larena/storage', 'larena-storage::operations.x', 'storage.record:all', 'write'));
    }
    $access = new PersistentActorOperationAuthorizer(
        new PersistentAccessStore($connection),
        $operations,
        new PackageRecordsNobody(),
        new AccessMutationAuditor(new AuditAccessSecurityEventSink($pipeline)),
    );
    $application = new VersionedStorage($connection, $properties, $access, $pipeline, views: $views);
    $refused(static fn () => $application->importRecord('client:cli_1', $client, null, [['name' => 'ООО Ромашка']], false, $actor),
        'access_actor_forbidden', 'the application\'s storage refuses the package actor\'s import');
    $refused(static fn () => $application->create('client:cli_1', $client, ['name' => 'ООО Ромашка'], $actor),
        'access_actor_forbidden', 'and its create');
    $refused(static fn () => $application->readAdminCurrentVersion('server_registration.client', 'client:cli_1', $actor),
        'access_actor_forbidden', 'and its read');
    $expect($connection->table('larena_storage_records')->where('schema_id', 'server_registration.client')->count() === 0, 'nothing was written past Access');

    // 2. Through the contract the package imports its own record: its actor in the version and in Audit.
    $imported = $records->importRecord($package, 'client:cli_1', $client, null, [['name' => 'ООО Ромашка'], ['name' => 'ООО «Ромашка»', 'email' => 'a@example.test']], false, null, 'Перенос клиентов');
    $expect($imported->version->createdBy === $actor && $imported->version->ref->revision === 2, 'imported as the package actor');
    $events = $audit->ofType('storage.record.imported');
    $expect(count($events) === 1 && $events[0]->actor === $actor && $events[0]->payload['reason'] === 'Перенос клиентов' && $events[0]->payload['owner_ref'] === 'client:cli_1',
        'the import is in Audit under the package actor');
    $again = $records->importRecord($package, 'client:cli_1', $client, null, [['name' => 'ООО Ромашка'], ['name' => 'ООО «Ромашка»', 'email' => 'a@example.test']]);
    $expect($again->version->ref->key() === $imported->version->ref->key() && count($audit->ofType('storage.record.imported')) === 1, 'the same import again writes nothing');

    // 3. Read, by key and by version; create, change, archive, restore — each in Audit under the package actor.
    $read = $records->read($package, 'server_registration.client', 'client:cli_1');
    $expect($read !== null && $read->values['name'] === 'ООО «Ромашка»' && $records->read($package, 'server_registration.client', 'client:none') === null, 'reads its record by key');
    $expect($records->readVersion($package, new StorageRecordVersionRef('server_registration.client', $read->ref->recordId, 1))->values['name'] === 'ООО Ромашка', 'reads a saved version');
    $created = $records->create($package, 'client:cli_2', $client, ['name' => 'ИП Лютик', 'is_main' => false]);
    $expect($created->version->createdBy === $actor && $audit->ofType('storage.record.created')[2]->actor === $actor, 'creates as the package actor');
    $updated = $records->update($package, 'client:cli_2', $created->ref(), $client, ['name' => 'ИП Лютиков', 'is_main' => false], null, 'Опечатка');
    $event = $audit->ofType('storage.record.updated')[0];
    $expect($updated->version->ref->revision === 2 && $event->actor === $actor && $event->payload['reason'] === 'Опечатка', 'changes as the package actor, with the reason in Audit');
    $refused(static fn () => $records->update($package, 'client:cli_2', $created->ref(), $client, ['name' => 'Старая ревизия']), 'storage_record_revision_conflict', 'a stale revision is still a conflict');
    $archived = $records->archive($package, 'client:cli_2', $updated->ref(), $client, $updated->version->values);
    $expect($archived->version->operation === 'delete' && $audit->ofType('storage.record.deleted')[0]->actor === $actor, 'archives as the package actor');
    $restored = $records->restore($package, 'client:cli_2', $archived->ref(), $client, $archived->version->values);
    $expect($restored->version->operation === 'restore' && $audit->ofType('storage.record.restored')[0]->actor === $actor, 'restores as the package actor');
    $history = $records->history($package, 'server_registration.client', $created->ref()->recordId);
    $expect(array_map(static fn ($version): int => $version->ref->revision, $history->versions) === [4, 3, 2, 1], 'reads the history of its record');

    // «The main one» moves among its records.
    $main = $records->create($package, 'client:cli_3', $client, ['name' => 'АО Василёк', 'is_main' => true]);
    $switched = $records->switchPrimary($package, $client, 'is_main', $main->ref(), $restored->ref());
    $expect(count($switched) === 2 && $switched[1]->version->values['is_main'] === true && $switched[1]->version->createdBy === $actor, 'the main record moves');

    // The list: a page of its records on the витрина, values as stored.
    $page = $records->search($package, new StorageRecordSearchQuery('server_registration.client', text: 'лютик', textFields: ['name'], sort: [['field' => 'name', 'direction' => 'asc']], sortable: ['name']));
    $expect($page->total === 1 && $page->records[0]->values['name'] === 'ИП Лютиков', 'the list finds its record');
    $expect($records->search($package, new StorageRecordSearchQuery('server_registration.client'))->total === 3, 'the list holds its three records');

    // 4. reason_required of the schema holds for the package as for anybody.
    $contact = $records->create($package, 'contact:1', $strict, ['name' => 'Иван']);
    $refused(static fn () => $records->update($package, 'contact:1', $contact->ref(), $strict, ['name' => 'Пётр']), 'storage_record_reason_required', 'a change without a reason');
    $refused(static fn () => $records->archive($package, 'contact:1', $contact->ref(), $strict, ['name' => 'Иван']), 'storage_record_reason_required', 'an archive without a reason');
    $refused(static fn () => $records->importRecord($package, 'contact:2', $strict, null, [['name' => 'Анна']]), 'storage_record_reason_required', 'an import without a reason');
    $expect($records->update($package, 'contact:1', $contact->ref(), $strict, ['name' => 'Пётр'], null, 'Смена контакта')->version->ref->revision === 2, 'with a reason it is written');

    // 5. Only its own schemas. Another package's, people's and an unknown one: refused, by every operation.
    $writes = static fn (): array => [$connection->table('larena_storage_record_versions')->count(), count($audit->events)];
    $before = $writes();
    foreach ([[$foreign, $foreignRecord, 'storage_package_record_schema_foreign'], [$personal, $personalRecord, 'storage_package_record_schema_foreign']] as [$schema, $record, $code]) {
        $id = $schema->schemaId;
        $refused(static fn () => $records->importRecord($package, 'x:1', $schema, null, [['name' => 'x']]), $code, 'import into ' . $id);
        $refused(static fn () => $records->create($package, 'x:1', $schema, ['name' => 'x']), $code, 'create in ' . $id);
        $refused(static fn () => $records->update($package, $record->ownerRef, $record->ref, $schema, ['name' => 'x'], null, 'r'), $code, 'update in ' . $id);
        $refused(static fn () => $records->archive($package, $record->ownerRef, $record->ref, $schema, $record->values, null, 'r'), $code, 'archive in ' . $id);
        $refused(static fn () => $records->restore($package, $record->ownerRef, $record->ref, $schema, $record->values, null, 'r'), $code, 'restore in ' . $id);
        $refused(static fn () => $records->switchPrimary($package, $schema, 'is_main', null, $record->ref), $code, 'switch in ' . $id);
        $refused(static fn () => $records->read($package, $id, $record->ownerRef), $code, 'read from ' . $id);
        $refused(static fn () => $records->readVersion($package, $record->ref), $code, 'read a version from ' . $id);
        $refused(static fn () => $records->history($package, $id, $record->ref->recordId), $code, 'history from ' . $id);
        $refused(static fn () => $records->search($package, new StorageRecordSearchQuery($id)), $code, 'list of ' . $id);
    }
    $unknown = new StorageSchemaVersionRef('server_registration.nothing', 1);
    $refused(static fn () => $records->create($package, 'x:1', $unknown, ['name' => 'x']), 'storage_package_record_schema_unknown', 'an unknown schema');
    $refused(static fn () => $records->read($package, 'Not A Schema', 'x:1'), 'storage_package_record_schema_unknown', 'a bad schema id');
    // Another package does not reach this package's records, and a name that is not a package is nobody.
    $refused(static fn () => $records->read('larena/other', 'server_registration.client', 'client:cli_1'), 'storage_package_record_schema_foreign', 'another package reads this one\'s record');
    $refused(static fn () => $records->update('larena/other', 'client:cli_1', $imported->ref(), $client, ['name' => 'x']), 'storage_package_record_schema_foreign', 'another package changes it');
    foreach (['', 'server-registration', 'Larena/Server', 'larena/server-registration/x', 'user:1', '*/*'] as $bad) {
        $refused(static fn () => $records->read($bad, 'server_registration.client', 'client:cli_1'), 'storage_package_record_package_invalid', 'a bad package name «' . $bad . '»');
    }
    // Storage's own name owns every storage people made: it is no package here, for any operation, before anything is read.
    $own = 'larena/storage';
    $reserved = 'storage_package_record_package_reserved';
    $refused(static fn () => $records->importRecord($own, 'x:1', $personal, null, [['name' => 'x']]), $reserved, 'larena/storage imports');
    $refused(static fn () => $records->create($own, 'x:1', $personal, ['name' => 'x']), $reserved, 'larena/storage creates');
    $refused(static fn () => $records->update($own, $personalRecord->ownerRef, $personalRecord->ref, $personal, ['name' => 'x'], null, 'r'), $reserved, 'larena/storage updates');
    $refused(static fn () => $records->archive($own, $personalRecord->ownerRef, $personalRecord->ref, $personal, $personalRecord->values, null, 'r'), $reserved, 'larena/storage archives');
    $refused(static fn () => $records->restore($own, $personalRecord->ownerRef, $personalRecord->ref, $personal, $personalRecord->values, null, 'r'), $reserved, 'larena/storage restores');
    $refused(static fn () => $records->switchPrimary($own, $personal, 'is_main', null, $personalRecord->ref), $reserved, 'larena/storage switches');
    $refused(static fn () => $records->read($own, 'storage.people_made', $personalRecord->ownerRef), $reserved, 'larena/storage reads');
    $refused(static fn () => $records->readVersion($own, $personalRecord->ref), $reserved, 'larena/storage reads a version');
    $refused(static fn () => $records->history($own, 'storage.people_made', $personalRecord->ref->recordId), $reserved, 'larena/storage reads the history');
    $refused(static fn () => $records->search($own, new StorageRecordSearchQuery('storage.people_made')), $reserved, 'larena/storage lists');
    $refused(static fn () => $records->read($own, 'server_registration.nothing', 'x:1'), $reserved, 'larena/storage is refused before the schema is looked for');
    $expect($people->readAdminVersion($personalRecord->ref, 'user:1')->values['name'] === 'Запись человека', 'the record people made is as it was');
    // Its own schema named with a ref of another schema's record: the refs must agree.
    $refused(static fn () => $records->update($package, $foreignRecord->ownerRef, $foreignRecord->ref, $client, ['name' => 'x']), 'storage_package_record_schema_mismatch', 'a record of another schema under its own schema');
    $refused(static fn () => $records->switchPrimary($package, $client, 'is_main', null, $foreignRecord->ref), 'storage_package_record_schema_mismatch', 'a switch to another schema\'s record');
    $expect($writes() === $before, 'none of the refused calls wrote a version or an Audit event');
    $expect($people->readAdminVersion($foreignRecord->ref, 'user:1')->values['name'] === 'Чужая', 'the other package\'s record is as it was');

    // 6. No purge and no schema for a package: the contract has no such call, and its storage refuses them to anybody.
    $methods = array_map(static fn (ReflectionMethod $method): string => $method->getName(), (new ReflectionClass(StoragePackageRecords::class))->getMethods());
    sort($methods);
    $expect($methods === ['archive', 'create', 'history', 'importRecord', 'read', 'readVersion', 'restore', 'search', 'switchPrimary', 'update'], 'the contract offers: ' . implode(', ', $methods));
    $refused(static fn () => $packageStorage->purge([$imported->ref()], $actor), 'storage_package_actor_denied', 'the package actor purges nothing there');
    $refused(static fn () => $packageStorage->registerSchemaVersion(['schema_id' => 'x.y', 'owner_package' => $package, 'fields' => $fields], null, $actor), 'storage_package_actor_denied', 'nor registers a schema there');
    $refused(static fn () => $packageStorage->create('client:cli_9', $client, ['name' => 'x'], 'user:1'), 'storage_package_actor_denied', 'a person is not let in there');
    $refused(static fn () => $packageStorage->readAdminCurrentVersion('server_registration.client', 'client:cli_1', 'system:import'), 'storage_package_actor_denied', 'nor another system actor');
    $expect($connection->table('larena_storage_records')->where('record_id', $imported->ref()->recordId)->exists(), 'the record is still there');

    // 7. Not offered outside code: no route, operation or command names it, and it is bound over its own storage.
    $root = dirname(__DIR__, 2);
    $outside = [];
    foreach ([$root . '/operations.yaml', $root . '/api.yaml', ...glob($root . '/routes/*/*.php') ?: [], ...glob($root . '/routes/*.php') ?: [], ...glob($root . '/src/Console/Commands/*.php') ?: [], ...glob($root . '/src/Admin/Http/Controllers/*.php') ?: [], ...glob($root . '/src/Runtime/*OperationHandlers.php') ?: []] as $file) {
        if (preg_match('/StoragePackageRecords|PackageRecordStore|PackageRecordAuthorizer/', (string) file_get_contents($file)) === 1) {
            $outside[] = basename($file);
        }
    }
    $expect($outside === [], 'a route, operation or command offers it: ' . implode(', ', $outside));
    $provider = (string) file_get_contents($root . '/src/Providers/StorageServiceProvider.php');
    $expect(str_contains($provider, '$authorizer = new PackageRecordAuthorizer();' . "\n" . '            $storage = self::versionedStorage($app, $authorizer);' . "\n\n" . '            return new PackageRecordStore($storage, new DatabaseStorageRecordSearch('),
        'the provider binds it over its own storage, not the application\'s');
    $expect(substr_count($provider, 'PackageRecordAuthorizer') === 2, 'the package authorizer is used nowhere else in the provider');

    echo "StoragePackageRecordsTest passed.\n";
} finally {
    @unlink($path);
}
