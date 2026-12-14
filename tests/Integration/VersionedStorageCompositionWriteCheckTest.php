<?php

declare(strict_types=1);

use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Contracts\CompositionWriteCanonical;
use Larena\Storage\Contracts\CompositionWriteCheck;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\Runtime\VersionedStorage;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * A page document keeps only what its writer may put there, whoever writes it and however (larena-specs
 * `larena-page-assembly.md` §6.5): VersionedStorage asks the host's CompositionWriteCheck in the transaction of every
 * version it writes, for each language of a `composition` field the write changes, so the record card and the
 * administration API are asked as the page editor is. A refusal refuses the write as a whole (`source_not_allowed` on
 * the field) and nothing is kept; a language the write leaves as it was is not asked; no check bound: as before.
 */

$path = versionedStorageFixtureTempPath('larena-storage-composition-');
$expect = versionedStorageFixtureExpect(...);

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();

    // The host's check of this test: a paragraph that says «secret» is not this writer's to keep, unless the field
    // held it before the write.
    $check = new class implements CompositionWriteCheck {
        /** @var list<array{string, string, list<string>}> */
        public array $asked = [];

        public function refusals(string $actor, string $language, array $document, array $kept): array
        {
            $this->asked[] = [$actor, $language, array_map('strval', array_keys($kept))];
            if (str_contains((string) json_encode($kept), 'secret')) {
                return [];
            }
            foreach ($document['root']['slots']['default'] ?? [] as $index => $node) {
                if (($node['data']['content'][0]['value'] ?? null) === 'secret') {
                    return [['code' => 'source-not-allowed', 'path' => '/root/slots/default/' . $index]];
                }
            }

            return [];
        }
    };
    $storage = new VersionedStorage(
        $connection,
        PropertyTypeRegistry::builtIns(),
        new VersionedStorageFixtureAuthorizer(),
        new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]),
        compositionWrites: static fn (): CompositionWriteCheck => $check,
    );
    $plain = versionedStorageFixtureStorage($connection);

    $schema = $storage->registerSchemaVersion([
        'schema_id' => 'site.pages',
        'owner_package' => 'larena/storage',
        'fields' => [
            ['key' => 'title', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'public', 'constraints' => []],
            ['key' => 'document', 'type' => 'composition', 'type_version' => 1, 'required' => false, 'visibility' => 'public', 'constraints' => []],
        ],
    ], null, 'user:1')->ref;
    $document = static fn (string $locale, string $text): array => ['schema' => 'simai.composition.document', 'schema_version' => 1, 'id' => 'page',
        'profile' => 'ui-layout', 'locale' => $locale, 'root' => ['id' => 'root', 'type' => 'layout.page', 'slots' => ['default' => [
            ['id' => 'p1', 'type' => 'content.paragraph', 'data' => ['content' => [['type' => 'text', 'value' => $text]]]],
        ]]]];
    $refused = static function (callable $write) use ($expect): void {
        try {
            $write();
            throw new RuntimeException('a document the check refuses was kept');
        } catch (StorageValuesRejected $exception) {
            $expect($exception->reasonCode === 'storage_record_source_not_allowed', 'the refusal is storage_record_source_not_allowed: ' . $exception->reasonCode);
            $expect($exception->violations === [['field' => 'document', 'rule' => StorageValuesRejected::SOURCE_NOT_ALLOWED, 'detail' => 'source-not-allowed']],
                'the refusal names the field and the host code, never a value: ' . json_encode($exception->violations));
        }
    };

    // A new record with a document the check refuses is not made.
    $refused(static fn () => $storage->create('page:1', $schema, ['title' => 'Новости', 'document' => ['ru' => $document('ru', 'secret')]], 'user:2'));
    $expect($connection->table('larena_storage_records')->count() === 0, 'a refused create left a record');
    $expect(json_encode($check->asked) === json_encode([['user:2', 'ru', []]]), 'the create asked for the writer and the language, nothing kept: ' . json_encode($check->asked));

    // One the check passes is made; then an update that brings the refused block in is not kept, in any language.
    $created = $storage->create('page:1', $schema, ['title' => 'Новости', 'document' => ['ru' => $document('ru', 'Начало')]], 'user:2');
    $versions = $connection->table('larena_storage_record_versions')->count();
    $refused(static fn () => $storage->compareAndSwap('page:1', $created->ref(), $schema,
        ['title' => 'Новости', 'document' => ['ru' => $document('ru', 'Начало'), 'en' => $document('en', 'secret')]], 'user:2'));
    $expect($connection->table('larena_storage_record_versions')->count() === $versions, 'a refused update left a version');

    // A write that leaves the document as it was is not asked: only the title changes.
    $check->asked = [];
    $renamed = $storage->compareAndSwap('page:1', $created->ref(), $schema, ['title' => 'Главное', 'document' => ['ru' => $document('ru', 'Начало')]], 'user:2');
    $expect(json_encode($check->asked) === json_encode([]), 'an unchanged document is not asked: ' . json_encode($check->asked));

    // Without a check (an application that binds none) nothing is held back; what the field then holds is kept by the
    // next writer, as the host says.
    $open = $plain->compareAndSwap('page:1', $renamed->ref(), $schema, ['title' => 'Главное', 'document' => ['ru' => $document('ru', 'secret')]], 'user:1');
    $kept = $storage->compareAndSwap('page:1', $open->ref(), $schema,
        ['title' => 'Главное', 'document' => ['ru' => $document('ru', 'secret'), 'en' => $document('en', 'secret')]], 'user:2');
    $expect(json_encode($check->asked) === json_encode([['user:2', 'en', ['ru']]]), 'only the changed language is asked, with what the field held: ' . json_encode($check->asked));
    $expect($kept->version->ref->revision === 4, 'the write the host lets through is kept');

    // A check that is also the host's form (CompositionWriteCanonical): a changed document is kept in the host's words
    // (here «host» becomes «larena/storage»), on a create and an update alike; the check sees it so.
    $formed = new class implements CompositionWriteCheck, CompositionWriteCanonical {
        /** @var list<string> */
        public array $seen = [];

        public function canonical(string $actor, string $language, array $document): array
        {
            return json_decode(str_replace('"host"', '"larena\\/storage"', (string) json_encode($document)), true);
        }

        public function refusals(string $actor, string $language, array $document, array $kept): array
        {
            $this->seen[] = $document['root']['slots']['default'][0]['data']['content'][0]['value'] ?? '';

            return [];
        }
    };
    $forming = new VersionedStorage(
        $connection,
        PropertyTypeRegistry::builtIns(),
        new VersionedStorageFixtureAuthorizer(),
        new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]),
        compositionWrites: static fn (): CompositionWriteCheck => $formed,
    );
    $stored = static function (string $recordId) use ($connection): mixed {
        $row = $connection->table('larena_storage_record_versions')->where('record_id', $recordId)->orderByDesc('revision')->first();

        return json_decode((string) $row->values_json, true)['document']['ru']['root']['slots']['default'][0]['data']['content'][0]['value'] ?? null;
    };
    $made = $forming->create('page:2', $schema, ['title' => 'Форма', 'document' => ['ru' => $document('ru', 'host')]], 'user:2');
    $expect($stored($made->ref()->recordId) === 'larena/storage', 'a create keeps the host\'s form: ' . json_encode($stored($made->ref()->recordId)));
    $changed = $forming->compareAndSwap('page:2', $made->ref(), $schema, ['title' => 'Форма', 'document' => ['ru' => $document('ru', 'host')]], 'user:2');
    $expect($stored($made->ref()->recordId) === 'larena/storage' && $changed->version->ref->revision === 2, 'an update keeps it too');
    $expect($formed->seen === ['larena/storage', 'larena/storage'], 'the check sees the document as it is kept: ' . json_encode($formed->seen));

    // An imported history (importRecord(), a SitePack) is asked too, for the importer: a version that brings a block the
    // importer may not keep refuses the import whole (nothing made), and the host's form is kept in every version.
    $records = $connection->table('larena_storage_records')->count();
    $refused(static fn () => $storage->importRecord('page:import-1', $schema, null, [
        ['title' => 'Импорт', 'document' => ['ru' => $document('ru', 'Начало')]],
        ['title' => 'Импорт', 'document' => ['ru' => $document('ru', 'secret')]],
    ], false, 'user:2'));
    $expect($connection->table('larena_storage_records')->count() === $records, 'a refused import made no record');
    $refused(static fn () => $storage->importRecord('page:import-2', $schema, null, [['title' => 'Импорт', 'document' => ['ru' => $document('ru', 'secret')]]], false, 'user:2'));
    $seenFrom = count($formed->seen);
    $imported = $forming->importRecord('page:import-3', $schema, null, [
        ['title' => 'Импорт', 'document' => ['ru' => $document('ru', 'host')]],
        ['title' => 'Импорт 2', 'document' => ['ru' => $document('ru', 'host')]],
        ['title' => 'Импорт 3', 'document' => ['ru' => $document('ru', 'larena/storage')]],
    ], false, 'user:2');
    $history = $connection->table('larena_storage_record_versions')->where('record_id', $imported->ref()->recordId)->orderBy('revision')->pluck('values_json')->all();
    $owners = array_map(static fn (mixed $json): mixed => json_decode((string) $json, true)['document']['ru']['root']['slots']['default'][0]['data']['content'][0]['value'] ?? null, $history);
    $expect($owners === ['larena/storage', 'larena/storage', 'larena/storage'], 'every imported version keeps the host\'s form: ' . json_encode($owners));
    $seen = array_slice($formed->seen, $seenFrom);
    $expect($seen === ['larena/storage', 'larena/storage'], 'each version is asked as it is kept, one the version before already holds is not: ' . json_encode($seen));

    // The host's form is held to the field's type again: a document that fits as written but not as kept (its bytes
    // over CompositionDocument::MAX_BYTES once «host» is the longer «larena/storage») is refused, nothing is written.
    $full = static function (int $pad) use ($document): array {
        $page = $document('ru', 'host');
        $page['root']['slots']['default'][] = ['id' => 'p2', 'type' => 'content.paragraph', 'data' => ['content' => [['type' => 'text', 'value' => str_repeat('a', $pad)]]]];

        return $page;
    };
    $pad = \Larena\Property\Runtime\CompositionDocument::MAX_BYTES - 4 - \Larena\Property\Runtime\CompositionDocument::bytes($full(0));
    $edge = $full($pad);
    $expect(\Larena\Property\Runtime\CompositionDocument::bytes($edge) === \Larena\Property\Runtime\CompositionDocument::MAX_BYTES - 4, 'the document fits as written');
    $before = $connection->table('larena_storage_record_versions')->count();
    try {
        $forming->compareAndSwap('page:2', $changed->ref(), $schema, ['title' => 'Форма', 'document' => ['ru' => $edge]], 'user:2');
        throw new RuntimeException('a document over the limit as kept was written');
    } catch (StorageValuesRejected $exception) {
        $expect($exception->violations === [['field' => 'document', 'rule' => StorageValuesRejected::FIELD_INVALID, 'detail' => 'property_composition_too_large']],
            'refused as the type refuses a document too large: ' . json_encode($exception->violations));
    }
    $expect($connection->table('larena_storage_record_versions')->count() === $before, 'nothing was written');

    echo "VersionedStorageCompositionWriteCheckTest passed.\n";
} finally {
    @unlink($path);
}
