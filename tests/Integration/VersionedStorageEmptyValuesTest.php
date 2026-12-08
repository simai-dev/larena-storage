<?php

declare(strict_types=1);

use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\SchemaEvolution\SchemaDefinitionNormalizer;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * A record version without a single value — a record of a schema with no required field, none of whose fields is
 * filled — is a legal state: it is written, and it is read back as no values. It was written and then refused on every
 * read as storage_record_values_corrupt, because the empty set of values is stored as `[]` (canonicalJson() of an
 * empty array) and the read took an empty array for a list.
 */

$path = versionedStorageFixtureTempPath('larena-storage-empty-values-');
$expect = versionedStorageFixtureExpect(...);

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    $storage = versionedStorageFixtureStorage($connection);
    $schema = $storage->registerSchemaVersion([
        'schema_id' => 'registration.memo',
        'owner_package' => 'larena/registration',
        'fields' => [
            ['key' => 'note', 'type' => 'text', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
            ['key' => 'title', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
        ],
    ], null, 'user:1')->ref;
    $storedJson = static fn (string $recordId, int $revision): string => (string) $connection->table('larena_storage_record_versions')
        ->where('record_id', $recordId)->where('revision', $revision)->value('values_json');
    $emptyHash = hash('sha256', '[]');

    // 1. Created without values: written, and read as no values.
    $created = $storage->create('memo:1', $schema, [], 'user:1');
    $recordId = $created->version->ref->recordId;
    $expect($created->version->values === [] && $storedJson($recordId, 1) === '[]' && $created->version->contentHash === $emptyHash, 'a record without values is written as []');
    $read = $storage->readAdminCurrentVersion('registration.memo', 'memo:1', 'user:1');
    $expect($read !== null && $read->values === [] && $read->ref->revision === 1 && $read->contentHash === $emptyHash, 'a record without values is read as no values');

    // 2. Filled, emptied and filled again: every step is written over the one before and read.
    $filled = $storage->compareAndSwap('memo:1', $read->ref, $schema, ['title' => 'T'], 'user:1');
    $emptied = $storage->compareAndSwap('memo:1', $filled->version->ref, $schema, [], 'user:1');
    $expect($emptied->version->ref->revision === 3 && $storedJson($recordId, 3) === '[]', 'the values of a record are emptied');
    $read = $storage->readAdminCurrentVersion('registration.memo', 'memo:1', 'user:1');
    $expect($read !== null && $read->values === [] && $read->ref->revision === 3, 'an emptied record is read as no values');
    $again = $storage->compareAndSwap('memo:1', $read->ref, $schema, ['note' => 'N'], 'user:1');
    $expect($again->version->ref->revision === 4 && $storage->readAdminCurrentVersion('registration.memo', 'memo:1', 'user:1')?->values === ['note' => 'N'], 'an emptied record is written over');

    // 3. Its history reads every version, the empty ones among them.
    $history = $storage->readRecordHistory('registration.memo', $recordId, 'user:1', limit: 10);
    $expect(array_map(static fn ($version): array => $version->values, $history->versions) === [['note' => 'N'], [], ['title' => 'T'], []], 'the history reads the versions without values');

    // 4. Archived and restored without values.
    $current = $storage->compareAndSwap('memo:1', $again->version->ref, $schema, [], 'user:1');
    $archived = $storage->transition('memo:1', $current->version->ref, $schema, [], 'delete', 'user:1');
    $read = $storage->readAdminCurrentVersion('registration.memo', 'memo:1', 'user:1');
    $expect($read !== null && $read->operation === 'delete' && $read->values === [] && $read->ref->revision === $archived->version->ref->revision, 'an archived record without values is read');

    // 5. An import of versions without values, and the same import again (the stored last version is read and compared).
    $imported = $storage->importRecord('memo:2', $schema, null, [[], ['title' => 'T'], []], false, 'system:import');
    $importedId = $imported->version->ref->recordId;
    $expect($imported->version->ref->revision === 3 && $imported->version->values === [] && $storedJson($importedId, 1) === '[]' && $storedJson($importedId, 3) === '[]', 'versions without values are imported');
    $before = $connection->table('larena_storage_record_versions')->count();
    $repeated = $storage->importRecord('memo:2', $schema, null, [[], ['title' => 'T'], []], false, 'system:import');
    $expect($repeated->version->ref->recordId === $importedId && $repeated->version->values === []
        && $connection->table('larena_storage_record_versions')->count() === $before, 'the same import again finds the record without values and writes nothing');

    // 6. What is read as values: an object, or nothing at all (`[]` as written, `{}` too); never a list, nor a scalar.
    $normalizer = new SchemaDefinitionNormalizer(PropertyTypeRegistry::builtIns());
    $expect($normalizer->decodeValues('[]') === [] && $normalizer->decodeValues('{}') === [] && $normalizer->decodeValues('{"title":"T","tags":[]}') === ['title' => 'T', 'tags' => []],
        'no values and an object of values are read');
    foreach (['["T"]', '[[]]', '"T"', '1', 'null', '', '{'] as $corrupt) {
        try {
            $normalizer->decodeValues($corrupt);
            throw new RuntimeException('read as values: ' . $corrupt);
        } catch (StorageRejected $rejected) {
            $expect($rejected->reasonCode === 'storage_record_values_corrupt', 'what is no set of values is corrupt: ' . $corrupt);
        }
    }
    // A stored list of values is still refused on a read of the record.
    $connection->table('larena_storage_record_versions')->where('record_id', $importedId)->where('revision', 3)->update(['values_json' => '["T"]']);
    try {
        $storage->readAdminCurrentVersion('registration.memo', 'memo:2', 'user:1');
        throw new RuntimeException('a list was read as the values of a record');
    } catch (StorageRejected $rejected) {
        $expect($rejected->reasonCode === 'storage_record_values_corrupt', 'a stored list is corrupt');
    }
    // An object that has to have content (a schema definition, a plan) is read as before: an empty one is refused.
    try {
        $normalizer->decodeObject('[]', 'storage_schema_definition_corrupt');
        throw new RuntimeException('an empty definition was read');
    } catch (StorageRejected $rejected) {
        $expect($rejected->reasonCode === 'storage_schema_definition_corrupt', 'an empty definition is corrupt, as before');
    }

    echo "VersionedStorageEmptyValuesTest passed.\n";
} finally {
    @unlink($path);
}
