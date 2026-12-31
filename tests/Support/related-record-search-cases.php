<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Larena\Access\ValueObjects\AdminArea;
use Larena\Access\ValueObjects\AdminAreaRoot;
use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Contracts\StoragePackageSchemas;
use Larena\Storage\Contracts\StorageRecordSearchPage;
use Larena\Storage\Contracts\StorageRecordSearchQuery;
use Larena\Storage\Contracts\StorageRelatedRecords;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\PackageSchemaRights;
use Larena\Storage\PackageSchemas\ShortTokenSchemas;
use Larena\Storage\Runtime\DatabaseLocalizedValues;
use Larena\Storage\Runtime\DatabaseReadContracts;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Runtime\DatabaseStructureRoleRegistry;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\SitePage\SitePagePath;
use Larena\Storage\SitePage\SitePageTree;
use Larena\Storage\SitePage\SpaceRecordArea;
use Larena\Storage\Sites\SchemaSites;
use Larena\Storage\Sites\WorkingSites;
use Larena\Storage\View\StorageViewDdl;
use Larena\Storage\View\StorageViewRebuilder;
use Larena\Storage\View\StorageViewRegistry;
use Larena\Storage\View\StorageViewSync;

/**
 * A client found by its related records (StorageRecordSearchQuery $alsoRelated, $related), the same on SQLite and MySQL:
 * complete and counted at 201 and 5000 matches, paged without gaps; archived relations, rights and refusals.
 */
function relatedRecordSearchCases(Connection $connection, StorageViewDdl $ddl, callable $expect): void
{
    storageViewInstall($connection);
    $properties = PropertyTypeRegistry::builtIns();
    $authorizer = new VersionedStorageFixtureAuthorizer();
    $views = new StorageViewSync($connection, new StorageViewRegistry($connection, 0.0), $ddl);
    $storage = new VersionedStorage($connection, $properties, $authorizer,
        new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]), views: $views);
    // «limited» acts through a short token, which reaches the clients and the contacts, not the legal entities.
    $tokens = new ShortTokenSchemas($connection, static fn (string $actor): ?string => $actor === 'user:limited' ? 'service:portal' : null, static fn (): bool => false);
    $search = new DatabaseStorageRecordSearch($connection, $properties, $authorizer, $storage, $views, shortTokenSchemas: $tokens);

    [$client, $entity, $contact] = ['registration.client', 'registration.legal_entity', 'registration.contact'];
    $field = static fn (string $key, string $type, array $constraints = []): array => [
        'key' => $key, 'type' => $type, 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => $constraints,
    ];
    $names = $field('client', 'record', ['target_schema_id' => $client]);
    foreach ([
        'registration.manager' => [$field('name', 'string')],
        $client => [$field('name', 'string'), $field('manager', 'record', ['target_schema_id' => 'registration.manager'])],
        $entity => [$field('name', 'string'), $field('inn', 'ru.inn'), $field('shares', 'integer'), $names],
        $contact => [$field('name', 'string'), $names, $field('manager', 'record', ['target_schema_id' => 'registration.manager'])],
    ] as $schemaId => $fields) {
        $storage->registerSchemaVersion(['schema_id' => $schemaId, 'owner_package' => 'larena/registration', 'fields' => $fields], null, StoragePackageSchemas::ACTOR_PREFIX . 'larena/registration');
    }
    $tokens->open('larena/registration', $client);
    $tokens->open('larena/registration', $contact);

    // 6000 clients. Contacts «Синица» name the first 5000, «Чиж» the first 201, two of them the same client; an archived
    // contact «Чиж» names one more client, one names nobody.
    $id = static fn (string $kind, int $i): string => 'record-' . md5($kind . ' ' . $i);
    $rows = [];
    for ($i = 0; $i < 6000; $i++) {
        $rows[] = [$client, $id('client', $i), ['name' => ($i % 3 === 0 ? 'Ромашка ' : 'Лютик ') . $i], 'create'];
        if ($i < 5000) {
            $rows[] = [$contact, $id('sinitsa', $i), ['name' => 'Синица ' . $i, 'client' => $id('client', $i)], 'create'];
        }
        if ($i < 201) {
            $rows[] = [$contact, $id('chizh', $i), ['name' => 'Чиж ' . $i, 'client' => $id('client', $i)], 'create'];
        }
    }
    $rows[] = [$contact, $id('chizh', 9001), ['name' => 'Чиж второй', 'client' => $id('client', 0)], 'create'];
    $rows[] = [$contact, $id('chizh', 9002), ['name' => 'Чиж из архива', 'client' => $id('client', 5500)], 'delete'];
    $rows[] = [$contact, $id('chizh', 9003), ['name' => 'Чиж ничей'], 'create'];
    $rows[] = [$entity, $id('entity', 1), ['name' => 'ООО Клён', 'inn' => '7707083893', 'shares' => 5, 'client' => $id('client', 5900)], 'create'];
    $at = '2026-12-01 00:00:00';
    $heads = $versions = [];
    foreach ($rows as [$schemaId, $recordId, $values, $operation]) {
        ksort($values);
        $json = json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $hash = hash('sha256', $json);
        $heads[] = ['record_id' => $recordId, 'schema_id' => $schemaId, 'owner_ref' => $recordId, 'current_revision' => 1,
            'current_schema_version' => 1, 'current_hash' => $hash, 'created_at' => $at, 'updated_at' => $at];
        $versions[] = ['schema_id' => $schemaId, 'record_id' => $recordId, 'revision' => 1, 'owner_ref' => $recordId, 'schema_version' => 1,
            'values_json' => $json, 'content_hash' => $hash, 'operation' => $operation, 'created_by' => 'user:1', 'correlation_id' => null, 'created_at' => $at];
    }
    foreach (array_chunk($heads, 1000) as $chunk) {
        $connection->table('larena_storage_records')->insert($chunk);
    }
    foreach (array_chunk($versions, 1000) as $chunk) {
        $connection->table('larena_storage_record_versions')->insert($chunk);
    }
    foreach ([$client, $contact, $entity] as $schemaId) {
        (new StorageViewRebuilder($views))->rebuild($schemaId, StorageViewRebuilder::DEFAULT_CHUNK);
    }

    $find = static fn (string $actor = 'user:1', mixed ...$with): StorageRecordSearchPage => $search->search(new StorageRecordSearchQuery($client, ...$with), $actor);
    $contacts = static fn (string $text): StorageRelatedRecords => new StorageRelatedRecords($contact, 'client', text: $text, textFields: ['name']);
    $byInn = static fn (string $inn): StorageRelatedRecords => new StorageRelatedRecords($entity, 'client', filters: ['inn' => ['operator' => 'eq', 'value' => $inn]]);
    $ids = static fn (StorageRecordSearchPage $page): array => array_map(static fn (object $record): string => $record->ref->recordId, $page->records);
    $refused = static function (callable $call, string $reason) use ($expect): void {
        try {
            $call();
        } catch (StorageRejected $rejected) {
            $expect($rejected->reasonCode === $reason, 'refused as ' . $rejected->reasonCode . ', not ' . $reason);

            return;
        }
        $expect(false, 'not refused: ' . $reason);
    };

    // 1. Complete and counted: 201, 5000, every page once, with the text, a sort and an id beside them.
    foreach (['alsoRelated', 'related'] as $as) {
        foreach (['чиж' => 201, 'синица' => 5000] as $text => $many) {
            $page = $find(...[$as => [$contacts($text)]], perPage: 100);
            $expect($page->total === $many && $page->totalExact, $as . ' ' . $text . ': ' . json_encode([$page->total, $page->totalExact]));
        }
        $all = [];
        for ($number = 1; $number <= 3; $number++) {
            array_push($all, ...$ids($find(...[$as => [$contacts('чиж')]], sort: [['field' => 'name', 'direction' => 'asc']], sortable: ['name'], page: $number, perPage: 100)));
        }
        $expected = array_map(static fn (int $i): string => $id('client', $i), range(0, 200));
        sort($expected);
        $sorted = $all;
        sort($sorted);
        $expect($sorted === $expected, $as . ': every page together lists each client once');
    }
    // «Ромашка»: every third of 6000; 134 of the 201 «чиж» clients are not among them. One more is named by its id.
    $page = $find(text: 'ромашка', textFields: ['name'], alsoRelated: [$contacts('чиж'), $byInn('7707083893')], alsoRecordIds: [$id('client', 5999)]);
    $expect($page->total === 2000 + 134 + 2 && $page->totalExact, 'the text, the relations and the id are one union: ' . $page->total);
    $expect($find(text: 'ромашка', textFields: ['name'], related: [$contacts('чиж')])->total === 67, 'the text and the relation');
    $expect($find(related: [$contacts('чиж'), $contacts('синица 7')])->total > 0 && $find(related: [$contacts('чиж'), $byInn('7707083893')])->total === 0, 'each of two relations holds');
    $expect($find(related: [new StorageRelatedRecords($entity, 'client')])->total === 1, 'any related record');
    $expect($find(alsoRelated: [$contacts('чиж')], filters: ['name' => ['operator' => 'contains', 'value' => 'лютик']])->total === 134, 'a filter narrows the union');

    // 2. An archived relation is as if it were not there, in the archive of the list too.
    $expect(!in_array($id('client', 5500), $all, true) && $find(alsoRelated: [$contacts('архива')])->total === 0
        && $find(alsoRelated: [$contacts('архива')], includeArchived: true)->total === 0, 'an archived contact finds nobody');
    // 3. One naming nobody finds nobody.
    $expect($find(alsoRelated: [$contacts('ничей')])->total === 0, 'a contact without a client');

    // 4. A value that does not fit its field: nothing by it in the union, a refusal where it must hold.
    $odd = new StorageRelatedRecords($entity, 'client', filters: ['shares' => ['operator' => 'eq', 'value' => 'пять']]);
    $expect($find(alsoRelated: [$odd])->total === 0 && $find(text: 'ромашка', textFields: ['name'], alsoRelated: [$odd])->total === 2000, 'a value of another kind adds nothing');
    $refused(static fn () => $find(related: [$odd]), 'storage_workbench_record_filter_invalid');
    // A condition the field does not take is a mistake of the caller, not a value that finds nothing.
    $unsupported = new StorageRelatedRecords($entity, 'client', filters: ['shares' => ['operator' => 'contains', 'value' => '5']]);
    foreach (['alsoRelated', 'related'] as $as) {
        $refused(static fn () => $find(...['text' => 'ромашка', 'textFields' => ['name'], $as => [$unsupported]]), 'storage_query_filter_operator_unsupported');
    }

    // 5. A source the caller may not read: left out and named, the same whether it holds a match or not; refused where it must hold.
    $answers = array_map(static function (string $inn) use ($find, $byInn, $ids): string {
        $page = $find('user:limited', text: 'ромашка', textFields: ['name'], alsoRelated: [$byInn($inn)]);

        return json_encode([$ids($page), $page->total, $page->totalExact, $page->skippedRelated], JSON_THROW_ON_ERROR);
    }, ['7707083893', '7728168971']);
    $expect($answers[0] === $answers[1] && str_contains($answers[0], '2000,true,["registration.legal_entity"]'), 'a closed source says nothing of its records: ' . $answers[0]);
    $expect($find('user:limited', alsoRelated: [$byInn('7707083893')])->total === 0, 'a closed source alone finds nothing');
    $expect($find('user:limited', alsoRelated: [$contacts('чиж')])->skippedRelated === [] && $find(alsoRelated: [$byInn('7707083893')])->skippedRelated === [], 'an open one is not named');
    $refused(static fn () => $find('user:limited', related: [$byInn('7707083893')]), DatabaseStorageRecordSearch::RELATED_DENIED);

    // A right that could not be asked about is no refusal of the right: the search fails, it does not come back shorter.
    $rights = new PackageSchemaRights();
    $rights->declare('larena/registration', $entity, 'registration.read');
    $works = new class implements WorkingSites {
        public function worksIn(string $subjectRef, string $siteRef): bool
        {
            return false;
        }

        public function worksInEverySite(string $subjectRef): bool
        {
            return false;
        }
    };
    $holds = static fn (string $actor, string $right): bool => $actor === 'user:refused' ? false : throw new RuntimeException('access is down');
    $asking = new DatabaseStorageRecordSearch($connection, $properties, $authorizer, $storage, $views,
        shortTokenSchemas: $tokens->askingSites((new SchemaSites($connection, $works, rights: $rights, holds: $holds))->except($client)));
    $byEntity = new StorageRecordSearchQuery($client, text: 'ромашка', textFields: ['name'], alsoRelated: [$byInn('7707083893')]);
    $page = $asking->search($byEntity, 'user:refused');
    $expect($page->total === 2000 && $page->totalExact && $page->skippedRelated === [$entity], 'the right is not held: the source is left out');
    $down = null;
    try {
        $asking->search($byEntity, 'user:9');
    } catch (Throwable $failure) {
        $down = $failure;
    }
    $expect($down instanceof RuntimeException && $down->getMessage() === 'access is down', 'the right could not be asked about: the search fails');

    // A person whose roles come from a space: a schema of spaces is closed as a source, any other is not.
    (require __DIR__ . '/../../database/migrations/platform/2026_09_26_000001_create_larena_storage_structure_role_tables.php')->up();
    $connection->table(DatabaseStructureRoleRegistry::BINDINGS_TABLE)->insert(['binding_id' => 'binding:contacts', 'bound_by' => 'user:1', 'role_ref' => SitePagePath::ROLE,
        'schema_id' => $contact, 'scope_ref' => 'site:main', 'status' => 'active', 'created_at' => $at, 'updated_at' => $at]);
    $area = new SpaceRecordArea(
        static fn (string $actor): AdminArea => $actor === 'user:space'
            ? AdminArea::nodes($actor, [new AdminAreaRoot('space:one', 'plane-one', 'node', 'authors', 'editor', 'storage.record:*', 'authors')]) : AdminArea::whole($actor),
        new SitePageTree($connection, new DatabaseReadContracts($connection, new DatabaseLocalizedValues($connection))),
        new DatabaseScopeRegistry($connection),
    );
    $spaces = new DatabaseStorageRecordSearch($connection, $properties, $authorizer, $storage, $views, shortTokenSchemas: $tokens, area: $area);
    $asks = static fn (string $actor, mixed ...$with): StorageRecordSearchPage => $spaces->search(new StorageRecordSearchQuery($client, ...$with), $actor);
    $page = $asks('user:space', text: 'ромашка', textFields: ['name'], alsoRelated: [$contacts('чиж')]);
    $expect($page->total === 2000 && $page->totalExact && $page->skippedRelated === [$contact], 'a schema of spaces is left out for a person of one space');
    $refused(static fn () => $asks('user:space', related: [$contacts('чиж')]), DatabaseStorageRecordSearch::RELATED_DENIED);
    $expect($asks('user:space', related: [$byInn('7707083893')])->total === 1, 'a schema of no space stays open to them');
    $expect($asks('user:1', related: [$contacts('чиж')])->total === 201, 'a person of the whole site is not limited');

    // 6. What is no condition.
    foreach (['alsoRelated', 'related'] as $as) {
        $refused(static fn () => $find(...[$as => array_fill(0, 5, $contacts('чиж'))]), DatabaseStorageRecordSearch::RELATED_INVALID);
        $refused(static fn () => $find(...[$as => [['schema_id' => $contact]]]), DatabaseStorageRecordSearch::RELATED_INVALID);
        $refused(static fn () => $find(...[$as => [new StorageRelatedRecords($contact, 'client', filters: ['nobody' => ['operator' => 'eq', 'value' => 'x']])]]), DatabaseStorageRecordSearch::RELATED_INVALID);
        $refused(static fn () => $find(...[$as => [new StorageRelatedRecords('registration.nothing', 'client')]]), 'storage_schema_unknown');
        foreach (['name', 'manager', 'nobody'] as $wrong) {
            $refused(static fn () => $find(...[$as => [new StorageRelatedRecords($contact, $wrong)]]), DatabaseStorageRecordSearch::RELATED_FIELD_INVALID);
        }
    }
    $many = array_map(static fn (int $i): string => $id('client', $i), range(0, 1000));
    $expect($find(alsoRecordIds: array_slice($many, 0, 1000))->total === 1000, 'a thousand ids');
    $refused(static fn () => $find(alsoRecordIds: $many), DatabaseStorageRecordSearch::ALSO_RECORD_IDS_INVALID);
}
