<?php

declare(strict_types=1);

use Larena\Storage\Enums\StoragePackageRecordState as State;
use Larena\Storage\Exceptions\StoragePersistenceFailed;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\DatabasePackageRecordStates;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * A package asks, with no person, whether the records of its own schema are archived: a state per owner ref and
 * nothing else. The locks of a call inside a transaction are StoragePackageRecordStatesMySqlTest's.
 */

$path = versionedStorageFixtureTempPath('larena-storage-package-record-states-');
$expect = versionedStorageFixtureExpect(...);
$refused = static function (callable $call, string $code, string $message) use ($expect): StorageRejected {
    try {
        $call();
    } catch (StorageRejected $exception) {
        $expect($exception->reasonCode === $code, $message . ': ' . $exception->reasonCode);

        return $exception;
    }
    throw new RuntimeException($message . ': not refused');
};

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    $storage = versionedStorageFixtureStorage($connection);
    $package = 'larena/server-registration';
    $schemaId = 'server_registration.client';
    $define = static fn (string $id, string $owner): \Larena\Storage\Contracts\StorageSchemaVersion => $storage->registerSchemaVersion(['schema_id' => $id, 'owner_package' => $owner, 'fields' => [
        ['key' => 'name', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
    ]], null, 'user:1');
    $schema = $define($schemaId, $package);
    $states = new DatabasePackageRecordStates($connection);
    $ask = static fn (string ...$refs): array => $states->states($package, $schemaId, array_values($refs));

    // 1. The three states, and back from the archive; outside a transaction and inside one the same.
    $active = $storage->create('client:active', $schema->ref, ['name' => 'SECRET-NAME'], 'user:1')->version;
    $moved = $storage->create('client:moved', $schema->ref, ['name' => 'Б'], 'user:1')->version;
    $moved = $storage->transition('client:moved', $moved->ref, $schema->ref, ['name' => 'Б'], 'delete', 'user:1')->version;
    $all = ['client:none' => State::Missing, 'client:moved' => State::Archived, 'client:active' => State::Active];
    $expect($ask('client:none', 'client:moved', 'client:active') === $all, 'the three states, in the order asked');
    $expect($connection->transaction(static fn (): array => $ask('client:none', 'client:moved', 'client:active')) === $all, 'the same in a transaction');
    $moved = $storage->transition('client:moved', $moved->ref, $schema->ref, ['name' => 'Б'], 'restore', 'user:1')->version;
    $expect($ask('client:moved') === ['client:moved' => State::Active], 'restored from the archive');
    $moved = $storage->compareAndSwap('client:moved', $moved->ref, $schema->ref, ['name' => 'В'], 'user:1')->version;
    $expect($ask('client:moved') === ['client:moved' => State::Active], 'changed after the restore');
    $storage->purge([$moved->ref], 'user:1');
    $expect($ask('client:moved') === ['client:moved' => State::Missing], 'purged for good');

    // 2. How many refs: none and 101 are refused, 100 are answered, one given twice is answered once.
    $hundred = array_map(static fn (int $i): string => 'client:n' . $i, range(1, 99));
    $answer = $ask('client:active', ...$hundred);
    $expect(count($answer) === 100 && $answer['client:active'] === State::Active && $answer['client:n99'] === State::Missing, 'a hundred refs');
    $refused(static fn () => $ask(), 'storage_package_record_refs_invalid', 'no ref');
    $refused(static fn () => $ask('client:active', 'client:none', ...$hundred), 'storage_package_record_refs_invalid', '101 refs');
    $expect($ask('client:active', 'client:none', 'client:active') === ['client:active' => State::Active, 'client:none' => State::Missing], 'a ref given twice');
    foreach (['', 'Client:active', "client:active\n", 'client active'] as $bad) {
        $refused(static fn () => $ask('client:active', $bad), 'storage_owner_ref_invalid', 'a bad ref');
    }

    // 3. Only the package's own schemas: not another package's, not people's, whoever names itself.
    $define('server_updates.release', 'larena/server-updates');
    $define('workbench.pages', 'larena/storage');
    $define('site.people', 'larena/storage');
    // A schema in the ids of people's storages is theirs, even under a package's name.
    $define('workbench.taken', $package);
    foreach (['server_updates.release', 'workbench.pages', 'site.people', 'workbench.taken'] as $foreign) {
        $refused(static fn () => $states->states($package, $foreign, ['client:active']), 'storage_package_schema_owner_mismatch', $foreign);
        $connection->transaction(static fn () => $refused(static fn () => $states->states($package, $foreign, ['client:active']), 'storage_package_schema_owner_mismatch', $foreign . ' in a transaction'));
    }
    $refused(static fn () => $states->states('larena/server-updates', $schemaId, ['client:active']), 'storage_package_schema_owner_mismatch', 'another package');
    $refused(static fn () => $states->states('larena/storage', 'workbench.pages', ['client:active']), 'storage_package_schema_package_reserved', 'in the name of Storage');
    $refused(static fn () => $states->states('Not A Package', $schemaId, ['client:active']), 'storage_package_schema_package_invalid', 'a bad package name');
    $refused(static fn () => $states->states($package, 'Server_registration.client', ['client:active']), 'storage_schema_id_invalid', 'a bad schema id');
    $refused(static fn () => $states->states($package, 'server_registration.unknown', ['client:active']), 'storage_schema_unknown', 'a schema not registered');

    // 4. It reads no value, author or time, and asks no right of anybody.
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    $ask('client:active');
    $connection->transaction(static fn (): array => $ask('client:active'));
    $connection->disableQueryLog();
    foreach ($connection->getQueryLog() as $query) {
        $expect(preg_match('/values_json|created_by|correlation_id|created_at|updated_at|definition|\*/', $query['query']) === 0, 'it reads more than it tells: ' . $query['query']);
    }
    $constructor = (new ReflectionClass(DatabasePackageRecordStates::class))->getConstructor();
    $expect($constructor?->getNumberOfParameters() === 1, 'it holds a connection alone');

    // 5. Not offered outside code: no route, operation, command or controller names it.
    $root = dirname(__DIR__, 2);
    $files = [$root . '/operations.yaml', $root . '/api.yaml'];
    foreach (['/routes', '/src/Console', '/src/Admin', '/src/Compatibility', '/src/Registry', '/src/Runtime'] as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . $directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = (string) $file;
        }
    }
    foreach ($files as $file) {
        $expect(!str_contains((string) file_get_contents($file), 'PackageRecordState'), 'offered outside code: ' . $file);
    }
    $expect(str_contains((string) file_get_contents($root . '/src/Providers/StorageServiceProvider.php'), '$this->app->singleton(StoragePackageRecordStates::class'), 'the provider binds it');

    // 6. A record that cannot be told is an error, never «missing»: a head without its version, or with another's hash.
    $versions = $connection->table('larena_storage_record_versions')->where('record_id', $active->ref->recordId);
    $inBoth = static function (string $code, string $message) use ($refused, $ask, $connection): void {
        $refused(static fn () => $ask('client:active'), $code, $message);
        $connection->transaction(static fn () => $refused(static fn () => $ask('client:active'), $code, $message . ' in a transaction'));
    };
    (clone $versions)->update(['content_hash' => str_repeat('0', 64)]);
    $inBoth('storage_record_head_corrupt', 'a version of another hash');
    (clone $versions)->update(['content_hash' => $active->contentHash, 'revision' => 7]);
    $inBoth('storage_record_head_corrupt', 'a head without its version');
    (clone $versions)->update(['revision' => 1]);
    $expect($ask('client:active') === ['client:active' => State::Active], 'whole again');
    // Two records under one ref, were the unique index ever lost: neither is chosen.
    $connection->getSchemaBuilder()->table('larena_storage_records', static fn (\Illuminate\Database\Schema\Blueprint $table) => $table->dropUnique('storage_schema_owner_unique'));
    $head = (array) $connection->table('larena_storage_records')->where('record_id', $active->ref->recordId)->first();
    $version = (array) (clone $versions)->first();
    $twin = 'record-' . str_repeat('f', 32);
    $connection->table('larena_storage_records')->insert(['record_id' => $twin] + $head);
    $connection->table('larena_storage_record_versions')->insert(['record_id' => $twin, 'id' => 999] + $version);
    $inBoth('storage_record_head_corrupt', 'two records under one ref');

    // 7. The database fails: an error with its cause.
    $connection->getSchemaBuilder()->drop('larena_storage_record_versions');
    $failed = $refused(static fn () => $ask('client:active'), 'storage_persistence_failed', 'a failed read');
    $expect($failed instanceof StoragePersistenceFailed && $failed->getPrevious() !== null, 'the cause is kept');
    $connection->transaction(static fn () => $refused(static fn () => $ask('client:active'), 'storage_persistence_failed', 'a failed read in a transaction'));

    echo "StoragePackageRecordStatesTest passed.\n";
} finally {
    @unlink($path);
}
