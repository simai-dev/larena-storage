<?php

declare(strict_types=1);

use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Contracts\StoragePackageSchemas;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\PackageSchemaAuthorizer;
use Larena\Storage\PackageSchemas\PackageSchemaRegistration;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * Wave 1 of the Larena server «Clients»: a package registers its own schema with no person, from code (a migration or
 * its provider), as its package actor; the same registration again changes nothing, another definition is refused; the
 * storage it writes through lets nobody do anything else; no route or operation offers it; and the person's path still
 * needs storage.schema.create.
 */

$path = versionedStorageFixtureTempPath('larena-storage-package-schemas-');
$expect = versionedStorageFixtureExpect(...);
$refused = static function (callable $call, string $code, string $message) use ($expect): void {
    try {
        $call();
    } catch (StorageRejected|StorageConflict $exception) {
        $expect($exception->reasonCode === $code, $message . ': ' . $exception->reasonCode);

        return;
    }
    throw new RuntimeException($message . ': not refused');
};

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    $audit = new VersionedStorageFixtureAuditSink();
    $packageStorage = new \Larena\Storage\Runtime\VersionedStorage(
        $connection,
        PropertyTypeRegistry::builtIns(),
        new PackageSchemaAuthorizer(),
        new \Larena\Audit\Runtime\AuditEventPipeline(new \Larena\Audit\Runtime\DefaultAuditRedactor(), [$audit]),
    );
    $schemas = new PackageSchemaRegistration($packageStorage, PropertyTypeRegistry::builtIns());
    $definition = [
        'schema_id' => 'server_registration.client',
        'owner_package' => 'larena/server-registration',
        'fields' => [
            ['key' => 'name', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'admin', 'constraints' => ['min_length' => 1, 'max_length' => 200]],
            ['key' => 'email', 'type' => 'email', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
        ],
    ];

    // 1. Registered from code with no person: the package's actor in the version and its Audit event.
    $schema = $schemas->register('larena/server-registration', $definition);
    $expect($schema->ref->version === 1 && $schema->createdBy === StoragePackageSchemas::ACTOR_PREFIX . 'larena/server-registration', 'the package actor registered it');
    $events = $audit->ofType('storage.schema.created');
    $expect(count($events) === 1 && $events[0]->actor === 'system:package:larena/server-registration', 'the Audit event names the package');

    // 2. Again (a migration or provider that runs twice): the same version, nothing written.
    $again = $schemas->register('larena/server-registration', $definition);
    $expect($again->definitionHash === $schema->definitionHash && $again->ref->version === 1, 'the same registration returns the version');
    $expect(count($audit->ofType('storage.schema.created')) === 1 && $connection->table('larena_storage_schema_versions')->count() === 1, 'nothing written again');
    $changed = $definition;
    $changed['fields'][1]['required'] = true;
    $refused(static fn () => $schemas->register('larena/server-registration', $changed), 'storage_package_schema_changed', 'another definition is refused');

    // A schema whose every change needs a reason says so in its definition (G6), registered the same way.
    $strict = $schemas->register('larena/server-registration', ['schema_id' => 'server_registration.contact', 'reason_required' => true] + $definition);
    $expect($strict->reasonRequired && $packageStorage->schemaVersion($strict->ref)->reasonRequired, 'reason_required comes with the definition');

    // 3. A package registers only its own schemas.
    $refused(static fn () => $schemas->register('larena/other', $definition), 'storage_package_schema_owner_mismatch', 'another package\'s schema');
    $refused(static fn () => $schemas->register('Not A Package', ['owner_package' => 'Not A Package'] + $definition), 'storage_package_schema_package_invalid', 'a bad package name');

    // Storage's own name owns the storages people make: no schema is registered under it, nothing is written.
    $before = [$connection->table('larena_storage_schemas')->count(), $connection->table('larena_storage_schema_versions')->count(), count($audit->events)];
    $refused(static fn () => $schemas->register('larena/storage', ['schema_id' => 'storage.as_people', 'owner_package' => 'larena/storage'] + $definition),
        'storage_package_schema_package_reserved', 'a schema under larena/storage');
    $refused(static fn () => $schemas->register('larena/storage', $definition), 'storage_package_schema_package_reserved', 'refused before the owner is compared');
    $expect([$connection->table('larena_storage_schemas')->count(), $connection->table('larena_storage_schema_versions')->count(), count($audit->events)] === $before
        && !$connection->table('larena_storage_schemas')->where('schema_id', 'storage.as_people')->exists(), 'no schema and no Audit event');
    // The package's own registration is as before, and still returns its version without writing.
    $expect($schemas->register('larena/server-registration', $definition)->definitionHash === $schema->definitionHash
        && count($audit->events) === $before[2], 'its own registration is untouched');

    // 4. Its storage lets nobody do anything else: no records, no other actor, no new version.
    $refused(static fn () => $packageStorage->create('client:1', $schema->ref, ['name' => 'x'], 'system:package:larena/server-registration'),
        'storage_package_actor_denied', 'the package actor writes no record there');
    $refused(static fn () => $packageStorage->registerSchemaVersion(['schema_id' => 'x.y', 'owner_package' => 'larena/x', 'fields' => $definition['fields']], null, 'user:1'),
        'storage_package_actor_denied', 'a person is not let in there');
    $refused(static fn () => $packageStorage->readAdminCurrentVersion('server_registration.client', 'client:1', 'system:package:larena/server-registration'),
        'storage_package_actor_denied', 'nor reads records there');

    // 5. The person's path is as before: without storage.schema.create the schema is refused.
    $person = versionedStorageFixtureStorage($connection, new VersionedStorageFixtureAuthorizer(['storage.record.create']));
    try {
        $person->registerSchemaVersion(['schema_id' => 'x.person', 'owner_package' => 'larena/x', 'fields' => $definition['fields']], null, 'user:1');
        throw new RuntimeException('a person without storage.schema.create registered a schema');
    } catch (AccessMutationRejected) {
    }
    $personAll = versionedStorageFixtureStorage($connection, new VersionedStorageFixtureAuthorizer(['storage.schema.create']));
    $expect($personAll->registerSchemaVersion(['schema_id' => 'x.person', 'owner_package' => 'larena/x', 'fields' => $definition['fields']], null, 'user:1')->createdBy === 'user:1',
        'a person with the right still registers');

    // 6. Not offered outside code: no route, operation or command names it, and it is bound to its own storage.
    $root = dirname(__DIR__, 2);
    $outside = [];
    foreach ([$root . '/operations.yaml', $root . '/api.yaml', ...glob($root . '/routes/*/*.php') ?: [], ...glob($root . '/routes/*.php') ?: [], ...glob($root . '/src/Console/Commands/*.php') ?: [], ...glob($root . '/src/Admin/Http/Controllers/*.php') ?: []] as $file) {
        $text = (string) file_get_contents($file);
        if (preg_match('/StoragePackageSchemas|PackageSchemaRegistration|PackageSchemaAuthorizer/', $text) === 1) {
            $outside[] = basename($file);
        }
    }
    $expect($outside === [], 'a route, operation or command offers it: ' . implode(', ', $outside));
    $provider = (string) file_get_contents($root . '/src/Providers/StorageServiceProvider.php');
    $expect(str_contains($provider, 'new PackageSchemaRegistration(' . "\n" . '            self::versionedStorage($app, new PackageSchemaAuthorizer()),'),
        'the provider binds it over its own storage, not the application\'s');

    echo "StoragePackageSchemasTest passed.\n";
} finally {
    @unlink($path);
}
