<?php

declare(strict_types=1);

use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Exceptions\LocalizedValueRejected;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\Runtime\DatabaseLocalizedValues;
use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\SchemaEvolution\SchemaDefinitionNormalizer;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * The one place a record write asks (RecordWriteRules, larena-specs storage write rules «Состав 0»), on a storage with
 * no admin and no site pages:
 * 1. An empty value is no value, whoever writes (SchemaDefinitionNormalizer::normalizeValues()): `null`, `""`, a blank
 *    string and `[]` are kept as no value, a required one is missing, `false`, `0` and `"0"` are values.
 * 2. An archived record takes no change but its restore (owner decision В-1 а, 2026-12-08), in a schema of its own as
 *    in any other: an update, a second archive and a translation are refused with storage_record_archived and write
 *    nothing; the restore goes through, and then the record changes again. The purge is not a change.
 * 3. The SitePack import's translations of a record it brings archived are written (DatabaseLocalizedValues::
 *    writeImported()).
 * 4. The same import again is the same record even when its version was written before «empty is no value»: a `""`
 *    stored then is no reason to call the import another one (VersionedStorage::importedAlready()).
 * 5. The place rule (an archived space) is the guard's: what it says refuses every write, inside the write.
 */

$path = versionedStorageFixtureTempPath('larena-storage-record-write-rules-');
$expect = versionedStorageFixtureExpect(...);
$refused = static function (callable $call, string $code, string $message) use ($expect): void {
    try {
        $call();
    } catch (StorageRejected $exception) {
        $expect($exception->reasonCode === $code, $message . ': ' . $exception->reasonCode);

        return;
    } catch (LocalizedValueRejected $exception) {
        $expect($exception->reasonCode === $code, $message . ': ' . $exception->reasonCode);

        return;
    }
    throw new RuntimeException($message . ': not refused');
};

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    (require __DIR__ . '/../../database/migrations/platform/2026_09_28_000001_create_larena_storage_localized_values_table.php')->up();
    $audit = new VersionedStorageFixtureAuditSink();
    // The schemas whose place is closed now (an archived space, as SitePageSpaces would say).
    /** @var ArrayObject<string, bool> $closed */
    $closed = new ArrayObject();
    $rules = new RecordWriteRules(static fn (string $schemaId, string ...$recordIds): ?string
        => isset($closed[$schemaId]) ? 'storage_record_space_archived' : null);
    $storage = new VersionedStorage(
        $connection,
        PropertyTypeRegistry::builtIns(),
        new VersionedStorageFixtureAuthorizer(),
        new AuditEventPipeline(new DefaultAuditRedactor(), [$audit]),
        rules: $rules,
    );
    $translations = new DatabaseLocalizedValues($connection, rules: $rules);
    $schema = $storage->registerSchemaVersion(['schema_id' => 'rules.client', 'owner_package' => 'larena/storage', 'fields' => [
        ['key' => 'name', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'admin', 'constraints' => [], 'localized' => true],
        ['key' => 'note', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => [], 'localized' => true],
        ['key' => 'main', 'type' => 'boolean', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
        ['key' => 'count', 'type' => 'integer', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
        ['key' => 'code', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
    ]], null, 'user:1')->ref;
    $versions = static fn (): int => $connection->table('larena_storage_record_versions')->count();

    // 1. Empty is no value, on create, update and import alike.
    foreach (['null' => null, 'an empty string' => '', 'a blank string' => " \t\u{00A0}", 'an empty list' => []] as $what => $empty) {
        $expect(SchemaDefinitionNormalizer::isEmptyValue($empty), $what . ' is a value');
        $created = $storage->create('client:' . bin2hex(random_bytes(4)), $schema, ['name' => 'Альфа', 'note' => $empty, 'code' => $empty], 'user:1');
        $expect($created->version->values === ['name' => 'Альфа'], $what . ' is kept on create: ' . json_encode($created->version->values));
        $refused(static fn () => $storage->create('client:x', $schema, ['name' => $empty], 'user:1'), 'storage_record_required_field_missing', $what . ' in a required field');
    }
    foreach ([false, 0, '0'] as $value) {
        $expect(!SchemaDefinitionNormalizer::isEmptyValue($value), json_encode($value) . ' is no value');
    }
    $kept = $storage->create('client:kept', $schema, ['name' => 'Бета', 'main' => false, 'count' => 0, 'code' => '0'], 'user:1');
    $expect($kept->version->values === ['name' => 'Бета', 'main' => false, 'count' => 0, 'code' => '0'], 'false, 0 and "0" are values: ' . json_encode($kept->version->values));
    $cleared = $storage->compareAndSwap('client:kept', $kept->ref(), $schema, ['name' => 'Бета', 'main' => false, 'count' => null, 'code' => ''], 'user:1');
    $expect($cleared->version->values === ['name' => 'Бета', 'main' => false], 'an update clears the fields sent empty: ' . json_encode($cleared->version->values));
    $imported = $storage->importRecord('client:imported', $schema, null, [['name' => 'Гамма', 'note' => '']], false, 'system:import');
    $expect($imported->version->values === ['name' => 'Гамма'], 'an import keeps no empty value: ' . json_encode($imported->version->values));
    try {
        $storage->create('client:y', $schema, ['name' => '', 'other' => ''], 'user:1');
        throw new RuntimeException('an unknown field sent empty was taken');
    } catch (StorageValuesRejected $exception) {
        $expect(array_column($exception->violations, 'rule') === [StorageValuesRejected::UNKNOWN_FIELD, StorageValuesRejected::REQUIRED_FIELD_MISSING],
            'a field the schema has not is refused whatever it holds: ' . json_encode($exception->violations));
    }

    // 2. An archived record takes no change but its restore.
    $record = $storage->create('client:archived', $schema, ['name' => 'Дельта'], 'user:1');
    $translations->write('rules.client', $record->ref()->recordId, 1, 'en', ['name' => 'Delta'], ['name', 'note'], 'user:1');
    $archived = $storage->transition('client:archived', $record->ref(), $schema, $record->version->values, 'delete', 'user:1');
    $before = $versions();
    $refused(static fn () => $storage->compareAndSwap('client:archived', $archived->ref(), $schema, ['name' => 'Дельта-2'], 'user:1'),
        RecordWriteRules::ARCHIVED_RECORD, 'an update of an archived record');
    $refused(static fn () => $storage->compareAndSwap('client:archived', $archived->ref(), $schema, ['name' => 'Дельта', 'note' => ''], 'user:1'),
        RecordWriteRules::ARCHIVED_RECORD, 'clearing a field of an archived record');
    $refused(static fn () => $storage->transition('client:archived', $archived->ref(), $schema, $archived->version->values, 'delete', 'user:1'),
        RecordWriteRules::ARCHIVED_RECORD, 'archiving an archived record again');
    $refused(static fn () => $translations->write('rules.client', $archived->ref()->recordId, $archived->ref()->revision, 'en', ['name' => 'Delta-2'], ['name', 'note'], 'user:1'),
        RecordWriteRules::ARCHIVED_RECORD, 'a translation of an archived record');
    $refused(static fn () => $translations->write('rules.client', $archived->ref()->recordId, 1, 'ru', ['note' => 'старая'], ['name', 'note'], 'user:1'),
        RecordWriteRules::ARCHIVED_RECORD, 'a translation of an older revision of an archived record');
    $expect($versions() === $before && $connection->table(DatabaseLocalizedValues::TABLE)->count() === 1, 'the refused changes wrote nothing');
    $restored = $storage->transition('client:archived', $archived->ref(), $schema, $archived->version->values, 'restore', 'user:1');
    $changed = $storage->compareAndSwap('client:archived', $restored->ref(), $schema, ['name' => 'Дельта-2'], 'user:1');
    $translations->write('rules.client', $changed->ref()->recordId, $changed->ref()->revision, 'en', ['name' => 'Delta-2'], ['name', 'note'], 'user:1');
    $expect($changed->version->values === ['name' => 'Дельта-2'] && $changed->ref()->revision === 4, 'a restored record changes again');
    // The purge removes an archived record: it is not a change of it.
    $gone = $storage->transition('client:archived', $changed->ref(), $schema, $changed->version->values, 'delete', 'user:1');
    $expect($storage->purge([$gone->ref()], 'user:1') >= 1, 'an archived record is purged');

    // 3. The import's own translations of a record it brings archived.
    $pack = $storage->importRecord('client:pack', $schema, null, [['name' => 'Эпсилон'], ['name' => 'Эпсилон-2']], true, 'system:import');
    $expect($pack->version->operation === 'delete', 'the pack brings the record archived');
    $translations->writeImported('rules.client', $pack->ref()->recordId, 1, 'en', ['name' => 'Epsilon'], ['name', 'note'], 'system:import');
    $translations->writeImported('rules.client', $pack->ref()->recordId, 2, 'en', ['name' => 'Epsilon-2'], ['name', 'note'], 'system:import');
    $refused(static fn () => $translations->write('rules.client', $pack->ref()->recordId, 2, 'ru', ['name' => 'Эпсилон-3'], ['name', 'note'], 'user:1'),
        RecordWriteRules::ARCHIVED_RECORD, 'a translation of the imported archived record by anyone else');

    // 4. The same import again: a version written before «empty is no value» kept `""` and `null`.
    $old = $storage->importRecord('client:old', $schema, null, [['name' => 'Дзета', 'note' => 'x']], false, 'system:import');
    $legacy = json_encode(['code' => null, 'name' => 'Дзета', 'note' => ''], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $connection->table('larena_storage_record_versions')->where('record_id', $old->ref()->recordId)->update(['values_json' => $legacy, 'content_hash' => hash('sha256', (string) $legacy)]);
    $connection->table('larena_storage_records')->where('record_id', $old->ref()->recordId)->update(['current_hash' => hash('sha256', (string) $legacy)]);
    $again = $storage->importRecord('client:old', $schema, null, [['name' => 'Дзета', 'note' => '', 'code' => null]], false, 'system:import');
    $expect($again->ref()->recordId === $old->ref()->recordId && $again->ref()->revision === 1, 'the same pack again is the record as it is');
    $refused(static fn () => $storage->importRecord('client:old', $schema, null, [['name' => 'Дзета', 'note' => 'другая']], false, 'system:import'),
        'storage_record_import_owner_taken', 'another pack under the same owner ref');

    // 5. The place rule refuses every write, and nothing is written.
    $open = $storage->create('client:place', $schema, ['name' => 'Эта'], 'user:1');
    $closed['rules.client'] = true;
    $before = $versions();
    $refused(static fn () => $storage->create('client:place-2', $schema, ['name' => 'Тета'], 'user:1'), 'storage_record_space_archived', 'a create in a closed place');
    $refused(static fn () => $storage->compareAndSwap('client:place', $open->ref(), $schema, ['name' => 'Эта-2'], 'user:1'), 'storage_record_space_archived', 'an update in a closed place');
    $refused(static fn () => $storage->importRecord('client:place-3', $schema, null, [['name' => 'Йота']], false, 'system:import'), 'storage_record_space_archived', 'an import in a closed place');
    $refused(static fn () => $translations->write('rules.client', $open->ref()->recordId, 1, 'en', ['name' => 'Eta'], ['name', 'note'], 'user:1'), 'storage_record_space_archived', 'a translation in a closed place');
    $expect($versions() === $before, 'nothing was written in a closed place');
    unset($closed['rules.client']);
    $storage->compareAndSwap('client:place', $open->ref(), $schema, ['name' => 'Эта-2'], 'user:1');

    echo "RecordWriteRulesTest passed.\n";
} finally {
    @unlink($path);
}
