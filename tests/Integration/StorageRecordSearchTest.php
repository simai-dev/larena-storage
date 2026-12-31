<?php

declare(strict_types=1);

use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Contracts\StorageRecordSearchPage;
use Larena\Storage\Contracts\StorageRecordSearchQuery;
use Larena\Storage\Contracts\StorageRecordVersion;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Runtime\NullStorageSecurityEventSink;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\View\SqliteStorageViewDdl;
use Larena\Storage\View\StorageViewRegistry;
use Larena\Storage\View\StorageViewSync;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

/*
 * B1 (larena-server-registration#22): a package schema's records searched by a part of the text in chosen fields,
 * sorted by the fields the caller allows, a page by number with the total, on the витрина the admin lists read.
 * A client is found by the fields of a related record (its legal entity's INN) in two steps.
 */

$path = versionedStorageFixtureTempPath('larena-storage-search-');
$expect = versionedStorageFixtureExpect(...);
$ids = static fn (array $records): array => array_map(static fn (StorageRecordVersion $record): string => (string) $record->values['name'], $records);

try {
    $connection = versionedStorageFixtureConnection($path);
    storageViewInstall($connection);
    $properties = PropertyTypeRegistry::builtIns();
    $authorizer = new VersionedStorageFixtureAuthorizer();
    $views = new StorageViewSync($connection, new StorageViewRegistry($connection, 0.0), new SqliteStorageViewDdl($connection));
    $storage = new VersionedStorage($connection, $properties, $authorizer, new NullStorageSecurityEventSink(), views: $views);
    $queued = [];
    $search = new DatabaseStorageRecordSearch($connection, $properties, $authorizer, $storage, $views, viewBuilds: static function (string $schemaId) use (&$queued): void {
        $queued[] = $schemaId;
    });

    $string = static fn (string $key): array => ['key' => $key, 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []];
    $clients = $storage->registerSchemaVersion([
        'schema_id' => 'registration.client',
        'owner_package' => 'larena/registration',
        'fields' => [
            $string('name'),
            $string('email'),
            ['key' => 'comment', 'type' => 'text', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
            ['key' => 'sites', 'type' => 'integer', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
        ],
    ], null, 'user:1')->ref;
    $entities = $storage->registerSchemaVersion([
        'schema_id' => 'registration.legal_entity',
        'owner_package' => 'larena/registration',
        'fields' => [$string('client'), $string('name'), $string('inn')],
    ], null, 'user:1')->ref;

    $written = [];
    $names = ['ООО Ромашка', 'ИП Ромашкин', 'АО Василёк', 'ООО Лютик', 'ООО Одуванчик'];
    for ($i = 0; $i < 30; $i++) {
        $name = sprintf('%s %02d', $names[$i % 5], $i);
        $written[$name] = $storage->create('client:' . $i, $clients, [
            'name' => $name,
            'email' => sprintf('client%02d@example.test', $i),
            'comment' => $i === 7 ? 'Просил счёт на ПОЛЕВЫЕ цветы' : 'обычный клиент',
            'sites' => (string) ($i % 4),
        ], 'user:1');
    }

    // The first search builds the витрина of the small schema; part of a word, any case, in the chosen fields.
    $page = $search->search(new StorageRecordSearchQuery('registration.client', text: 'РОМАШ', textFields: ['name', 'email'], sort: [['field' => 'name', 'direction' => 'asc']], sortable: ['name', '_created_at'], perPage: 5), 'user:1');
    $expect($page->total === 12 && $page->totalExact && $page->pages() === 3, 'twelve «ромаш» clients in three pages, got ' . $page->total);
    $expect(count($page->records) === 5 && $ids($page->records)[0] === 'ИП Ромашкин 01', 'the first page is sorted by name: ' . implode(', ', $ids($page->records)));
    $last = $search->search(new StorageRecordSearchQuery('registration.client', text: 'ромаш', textFields: ['name'], sort: [['field' => 'name', 'direction' => 'asc']], sortable: ['name'], page: 3, perPage: 5), 'user:1');
    $expect(count($last->records) === 2 && $last->total === 12 && $last->page === 3, 'the last page holds the rest');
    $expect($ids($last->records) === ['ООО Ромашка 20', 'ООО Ромашка 25'], 'the last page ends the sorted list: ' . implode(', ', $ids($last->records)));

    // The text is looked for only in the named fields: the middle of a word, a mail domain, a text field.
    $expect($search->search(new StorageRecordSearchQuery('registration.client', text: 'машк', textFields: ['name']), 'user:1')->total === 12, 'a part in the middle of a word is found');
    $expect($search->search(new StorageRecordSearchQuery('registration.client', text: 'example', textFields: ['name']), 'user:1')->total === 0, 'the mail is not searched when not named');
    $expect($search->search(new StorageRecordSearchQuery('registration.client', text: 'EXAMPLE.TEST', textFields: ['email']), 'user:1')->total === 30, 'the mail is searched when named');
    $polevye = $search->search(new StorageRecordSearchQuery('registration.client', text: 'полевые', textFields: ['name', 'comment']), 'user:1');
    $expect($polevye->total === 1 && $ids($polevye->records) === ['АО Василёк 07'], 'a text field is searched');
    $expect($search->search(new StorageRecordSearchQuery('registration.client', text: '50%', textFields: ['name']), 'user:1')->total === 0, 'LIKE wildcards in the text are literal');

    // Filters with the text, a descending sort by a number, the total over pages.
    $filtered = $search->search(new StorageRecordSearchQuery('registration.client', text: 'ооо', textFields: ['name'], filters: ['sites' => ['operator' => 'gte', 'value' => '2']], sort: [['field' => 'sites', 'direction' => 'desc'], ['field' => 'name', 'direction' => 'asc']], sortable: ['sites', 'name'], perPage: 4), 'user:1');
    $expect($filtered->total === 7 && count($filtered->records) === 4, 'text and filter together: ' . $filtered->total);
    $expect(array_map(static fn (StorageRecordVersion $r): int => (int) $r->values['sites'], $filtered->records) === [3, 3, 3, 3], 'sorted by sites descending');

    // A sort outside the allowed list, and other bad queries, are refused.
    foreach ([
        'storage_record_search_sort_not_allowed' => new StorageRecordSearchQuery('registration.client', sort: [['field' => 'email', 'direction' => 'asc']], sortable: ['name']),
        'storage_record_search_sortable_invalid' => new StorageRecordSearchQuery('registration.client', sortable: ['missing']),
        'storage_record_search_text_invalid' => new StorageRecordSearchQuery('registration.client', text: 'ромашка'),
        'storage_record_search_text_field_invalid' => new StorageRecordSearchQuery('registration.client', text: 'ромашка', textFields: ['sites']),
        'storage_record_search_invalid' => new StorageRecordSearchQuery('registration.client', perPage: 101),
        'storage_record_search_invalid ' => new StorageRecordSearchQuery('registration.client', page: 1000, perPage: 100),
        'storage_record_search_schema_unknown' => new StorageRecordSearchQuery('registration.unknown'),
        'storage_record_search_record_ids_invalid' => new StorageRecordSearchQuery('registration.client', recordIds: ['nope']),
    ] as $code => $query) {
        try {
            $search->search($query, 'user:1');
            throw new RuntimeException('a bad search was answered: ' . trim($code));
        } catch (StorageRejected $exception) {
            $expect($exception->reasonCode === trim($code), 'expected ' . trim($code) . ', got ' . $exception->reasonCode);
        }
    }

    // The time of the last change, from and until, both included, in any time zone; with the other filters, the text,
    // the total and the pages. The times are put back by hand: the head's and its row's, as one write puts them.
    $view = (string) $connection->table('larena_storage_views')->where('schema_id', 'registration.client')->value('table_name');
    foreach (array_values($written) as $i => $result) {
        foreach (['larena_storage_records', $view] as $table) {
            $connection->table($table)->where('record_id', $result->ref()->recordId)->update(['updated_at' => sprintf('2026-12-%02d 21:00:00', $i + 1)]);
        }
    }
    $between = static fn (?string $from, ?string $until, mixed ...$with): StorageRecordSearchPage => $search->search(new StorageRecordSearchQuery(
        'registration.client',
        ...$with,
        updatedFrom: $from === null ? null : new DateTimeImmutable($from),
        updatedUntil: $until === null ? null : new DateTimeImmutable($until),
    ), 'user:1');
    $expect($between('2026-12-11T21:00:00Z', '2026-12-20T21:00:00Z')->total === 10, 'both ends are included');
    $expect($between('2026-12-11T21:00:01Z', '2026-12-20T20:59:59Z')->total === 8, 'a second past the start or before the end leaves it out');
    $expect($between('2026-12-21T21:00:00Z', null)->total === 10 && $between(null, '2026-12-10T21:00:00Z')->total === 10, 'either end alone');
    $expect($between('2026-12-12T00:00:00+03:00', '2026-12-12T00:00:00+03:00')->total === 1, 'a moment in Moscow is the same moment in UTC');
    $expect($between('2027-01-15T00:00:00Z', null)->total === 0, 'nothing changed since then');
    $paged = $between('2026-12-01T00:00:00Z', '2026-12-20T21:00:00Z', text: 'ооо', textFields: ['name'], filters: ['sites' => ['operator' => 'gte', 'value' => '2']],
        sort: [['field' => 'name', 'direction' => 'asc']], sortable: ['name'], perPage: 2);
    $all = $between('2026-12-01T00:00:00Z', '2026-12-20T21:00:00Z', text: 'ооо', textFields: ['name'], filters: ['sites' => ['operator' => 'gte', 'value' => '2']]);
    $expected = count(array_filter(array_keys($written), static fn (string $name): bool => str_starts_with($name, 'ООО') && (int) substr($name, -2) < 20 && (int) substr($name, -2) % 4 >= 2));
    $expect($expected > 2 && $paged->total === $expected && $paged->totalExact && count($paged->records) === 2 && count($all->records) === $expected,
        'the range with the text, a filter and pages: ' . $paged->total . ' of ' . $expected);
    try {
        $between('2026-12-20T00:00:00Z', '2026-12-19T00:00:00Z');
        throw new RuntimeException('a range that ends before it starts was answered');
    } catch (StorageRejected $exception) {
        $expect($exception->reasonCode === DatabaseStorageRecordSearch::UPDATED_RANGE_INVALID, 'a backward range: ' . $exception->reasonCode);
    }
    // A write moves the record to its own time.
    $changed = $written['ИП Ромашкин 01'];
    $written['ИП Ромашкин 01'] = $storage->compareAndSwap('client:1', $changed->ref(), $clients, $changed->version->values, 'user:1');
    $expect($between('2026-12-02T21:00:00Z', '2026-12-02T21:00:00Z')->total === 0
        && $between($written['ИП Ромашкин 01']->version->createdAt . ' UTC', $written['ИП Ромашкин 01']->version->createdAt . ' UTC', text: 'Ромашкин 01', textFields: ['name'])->total === 1,
        'a changed record is found at its version\'s time');

    // The витрина follows writes: a new client and an archived one.
    $storage->create('client:new', $clients, ['name' => 'ООО Ромашка Плюс', 'email' => 'plus@example.test'], 'user:1');
    $archived = $written['ООО Ромашка 00'];
    $storage->transition('client:0', $archived->ref(), $clients, $archived->version->values, 'delete', 'user:1');
    $expect($search->search(new StorageRecordSearchQuery('registration.client', text: 'ромашка', textFields: ['name']), 'user:1')->total === 6, 'a new client is found and an archived one is not');
    $expect($search->search(new StorageRecordSearchQuery('registration.client', text: 'ромашка', textFields: ['name'], includeArchived: true), 'user:1')->total === 7, 'an archived client is found when asked for');
    // The archive alone: only the archived client, with or without the text, and a restored one leaves it.
    $only = $search->search(new StorageRecordSearchQuery('registration.client', text: 'ромашка', textFields: ['name'], onlyArchived: true), 'user:1');
    $expect($only->total === 1 && $ids($only->records) === ['ООО Ромашка 00'], 'only the archived client is read from the archive: ' . implode(', ', $ids($only->records)));
    $expect($search->search(new StorageRecordSearchQuery('registration.client', onlyArchived: true, includeArchived: false), 'user:1')->total === 1, 'the archive is read whatever includeArchived says');
    $inArchive = $storage->readAdminCurrentVersion('registration.client', 'client:0', 'user:1');
    $storage->transition('client:0', $inArchive->ref, $clients, $inArchive->values, 'restore', 'user:1');
    $expect($search->search(new StorageRecordSearchQuery('registration.client', onlyArchived: true), 'user:1')->total === 0, 'a restored client leaves the archive');
    $expect($search->search(new StorageRecordSearchQuery('registration.client', text: 'ромашка', textFields: ['name']), 'user:1')->total === 7, 'and is listed again');
    $again = $storage->readAdminCurrentVersion('registration.client', 'client:0', 'user:1');
    $storage->transition('client:0', $again->ref, $clients, $again->values, 'delete', 'user:1');

    // A client by the fields of its legal entity, in two steps: the entities by INN, then their clients by id.
    $byName = [];
    foreach ($written as $name => $result) {
        $byName[$name] = $result->ref()->recordId;
    }
    $storage->create('le:1', $entities, ['client' => $byName['АО Василёк 02'], 'name' => 'АО «Василёк»', 'inn' => '7701234567'], 'user:1');
    $storage->create('le:2', $entities, ['client' => $byName['ООО Лютик 03'], 'name' => 'ООО «Лютик»', 'inn' => '7701999999'], 'user:1');
    $storage->create('le:3', $entities, ['client' => $byName['ООО Лютик 08'], 'name' => 'ООО «Лютик-2»', 'inn' => '5001234567'], 'user:1');
    $found = $search->search(new StorageRecordSearchQuery('registration.legal_entity', text: '7701', textFields: ['inn', 'name']), 'user:1');
    $clientIds = array_values(array_unique(array_map(static fn (StorageRecordVersion $r): string => (string) $r->values['client'], $found->records)));
    $byEntity = $search->search(new StorageRecordSearchQuery('registration.client', recordIds: $clientIds, sort: [['field' => 'name', 'direction' => 'asc']], sortable: ['name']), 'user:1');
    $expect($ids($byEntity->records) === ['АО Василёк 02', 'ООО Лютик 03'] && $byEntity->total === 2, 'clients found by their entities\' INN: ' . implode(', ', $ids($byEntity->records)));
    $narrowed = $search->search(new StorageRecordSearchQuery('registration.client', text: 'лютик', textFields: ['name'], recordIds: $clientIds), 'user:1');
    $expect($ids($narrowed->records) === ['ООО Лютик 03'], 'the id narrowing goes with the text');

    // Rights: list and read both.
    $noRead = new DatabaseStorageRecordSearch($connection, $properties, new VersionedStorageFixtureAuthorizer(['storage.record.list']), $storage, $views);
    try {
        $noRead->search(new StorageRecordSearchQuery('registration.client'), 'user:2');
        throw new RuntimeException('a search without storage.record.read was answered');
    } catch (AccessMutationRejected) {
    }

    // A schema too large to build in the call is refused and its build queued; the rebuild makes it answer.
    $big = $storage->registerSchemaVersion(['schema_id' => 'registration.site', 'owner_package' => 'larena/registration', 'fields' => [$string('name')]], null, 'user:1')->ref;
    for ($i = 0; $i < 3; $i++) {
        $storage->create('site:' . $i, $big, ['name' => 'site' . $i . '.example.test'], 'user:1');
    }
    $small = new DatabaseStorageRecordSearch($connection, $properties, $authorizer, $storage, $views, viewBuilds: static function (string $schemaId) use (&$queued): void {
        $queued[] = $schemaId;
    }, inlineViewBuildLimit: 2);
    try {
        $small->search(new StorageRecordSearchQuery('registration.site'), 'user:1');
        throw new RuntimeException('a large schema without its витрина was answered');
    } catch (StorageRejected $exception) {
        $expect($exception->reasonCode === DatabaseStorageRecordSearch::NOT_READY && $queued === ['registration.site'], 'a large schema is refused and its build queued');
    }
    (new Larena\Storage\View\StorageViewRebuilder($views))->rebuild('registration.site');
    $expect($small->search(new StorageRecordSearchQuery('registration.site', text: 'site1', textFields: ['name']), 'user:1')->total === 1, 'after the rebuild the large schema answers');

    // «е» finds «ё» and «ё» finds «е», in either writing of «ё» and either case; equality keeps them apart.
    $bees = $storage->registerSchemaVersion(['schema_id' => 'registration.bee', 'owner_package' => 'larena/registration', 'fields' => [$string('name')]], null, 'user:1')->ref;
    foreach (['Пчёлка', 'Пчелка', 'ПЧЁЛКА', "Пч\u{0435}\u{0308}лка", 'Пчуолка'] as $i => $name) {
        $storage->create('bee:' . $i, $bees, ['name' => $name], 'user:1');
    }
    foreach (['пчелка', 'пчёлка', 'ПЧЁЛ', "пч\u{0435}\u{0308}"] as $asked) {
        foreach ([['text' => $asked, 'textFields' => ['name']], ['filters' => ['name' => ['operator' => 'contains', 'value' => $asked]]],
            ['filters' => ['name' => ['operator' => 'starts_with', 'value' => $asked]]]] as $with) {
            $expect($search->search(new StorageRecordSearchQuery('registration.bee', ...$with), 'user:1')->total === 4, '«ё» and «е»: ' . json_encode($with, JSON_UNESCAPED_UNICODE));
        }
    }
    $expect($search->search(new StorageRecordSearchQuery('registration.bee', filters: ['name' => ['operator' => 'eq', 'value' => 'Пчелка']]), 'user:1')->total === 1, 'equality is exact');

    echo "StorageRecordSearchTest passed.\n";
} finally {
    @unlink($path);
}
