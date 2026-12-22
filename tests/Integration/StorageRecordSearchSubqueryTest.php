<?php

declare(strict_types=1);

use Illuminate\Database\Query\Builder;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Contracts\StorageRecordSearchPage;
use Larena\Storage\Contracts\StorageRecordSearchQuery;
use Larena\Storage\Contracts\StorageRecordVersion;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Runtime\NullStorageSecurityEventSink;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\View\RecordIdSubquery;
use Larena\Storage\View\SqliteStorageViewDdl;
use Larena\Storage\View\StorageViewRegistry;
use Larena\Storage\View\StorageViewSync;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

/*
 * `within` and `without` of a search: the records a query of the package's own answers, or does not (the clients with
 * a licence, and those without one), beside every other condition. The plans and times on MySQL are
 * StorageRecordSearchSubqueryMySqlTest's.
 */

$path = versionedStorageFixtureTempPath('larena-storage-search-subquery-');
$otherPath = versionedStorageFixtureTempPath('larena-storage-search-subquery-other-');
$expect = versionedStorageFixtureExpect(...);
try {
    $other = versionedStorageFixtureConnection($otherPath);
    $connection = versionedStorageFixtureConnection($path);
    storageViewInstall($connection);
    $properties = PropertyTypeRegistry::builtIns();
    $views = new StorageViewSync($connection, new StorageViewRegistry($connection, 0.0), new SqliteStorageViewDdl($connection));
    $authorizer = new VersionedStorageFixtureAuthorizer();
    $storage = new VersionedStorage($connection, $properties, $authorizer, new NullStorageSecurityEventSink(), views: $views);
    $search = new DatabaseStorageRecordSearch($connection, $properties, $authorizer, $storage, $views);
    $field = static fn (string $key, string $type, array $constraints = []): array => [
        'key' => $key, 'type' => $type, 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => $constraints,
    ];
    $managers = $storage->registerSchemaVersion(['schema_id' => 'registration.manager', 'owner_package' => 'larena/registration', 'fields' => [$field('name', 'string')]], null, 'user:1')->ref;
    $clients = $storage->registerSchemaVersion(['schema_id' => 'registration.client', 'owner_package' => 'larena/registration', 'fields' => [
        $field('name', 'string'), $field('manager', 'record', ['target_schema_id' => 'registration.manager']),
    ]], null, 'user:1')->ref;
    $anna = $storage->create('manager:anna', $managers, ['name' => 'Анна'], 'user:1')->ref()->recordId;
    $oleg = $storage->create('manager:oleg', $managers, ['name' => 'Олег'], 'user:1')->ref()->recordId;

    // Clients 1–9, the odd ones Anna's; 1, 2, 3 and 9 have licences (1 has two, 2 an expired one), one licence names
    // nobody; 9 is archived.
    $connection->getSchemaBuilder()->create('registration_licences', static function (\Illuminate\Database\Schema\Blueprint $table): void {
        $table->id();
        $table->string('client_record_id', 39)->nullable();
        $table->string('state', 16);
    });
    $id = [];
    foreach (range(1, 9) as $i) {
        $written = $storage->create('client:' . $i, $clients, ['name' => 'Клиент ' . $i, 'manager' => $i % 2 === 1 ? $anna : $oleg], 'user:1')->version;
        $id[$i] = $written->ref->recordId;
        if ($i === 9) {
            $storage->transition('client:9', $written->ref, $clients, $written->values, 'delete', 'user:1');
        }
    }
    $connection->table('registration_licences')->insert([
        ['client_record_id' => $id[1], 'state' => 'active'], ['client_record_id' => $id[1], 'state' => 'active'],
        ['client_record_id' => $id[2], 'state' => 'expired'], ['client_record_id' => $id[3], 'state' => 'active'],
        ['client_record_id' => $id[9], 'state' => 'active'], ['client_record_id' => null, 'state' => 'active'],
    ]);
    $licences = static fn (string ...$states): Builder => $connection->table('registration_licences')
        ->when($states !== [], static fn (Builder $query): Builder => $query->whereIn('state', $states))->select('client_record_id');
    $find = static fn (mixed ...$with): StorageRecordSearchPage => $search->search(new StorageRecordSearchQuery('registration.client', ...$with,
        ...['sort' => [['field' => 'name', 'direction' => 'asc']], 'sortable' => ['name']]), 'user:1');
    $numbers = static fn (StorageRecordSearchPage $page): string => implode('', array_map(static fn (StorageRecordVersion $r): string => substr((string) $r->values['name'], -1), $page->records));
    $is = static function (StorageRecordSearchPage $page, string $wanted, string $message) use ($expect, $numbers): void {
        $expect($numbers($page) === $wanted && $page->total === strlen($wanted) && $page->totalExact, $message . ': ' . $numbers($page) . ' of ' . $page->total);
    };

    // 1. Within and without; an id named twice lists its record once, a NULL empties neither, the archive stays out.
    $is($find(within: $licences()), '123', 'the clients with a licence');
    $is($find(without: $licences()), '45678', 'the clients without one, a NULL among the ids');
    $is($find(within: $licences('active')), '13', 'the values of the query stay bindings');
    $is($find(within: $licences(), without: $licences('expired')), '13', 'both at once');
    $is($find(within: $licences('nobody')), '', 'none');
    $is($find(without: $licences('nobody')), '12345678', 'none left out');
    $is($find(within: $licences(), onlyArchived: true), '9', 'the archive');
    $is($find(within: $licences(), includeArchived: true), '1239', 'both states');

    // 2. Beside the other conditions, by pages, with the counts by reference of the narrowed list.
    $is($find(without: $licences(), text: 'клиент 5', textFields: ['name']), '5', 'with a text');
    $is($find(without: $licences(), recordIds: [$id[1], $id[4], $id[6]]), '46', 'with record ids');
    $is($find(within: $licences(), text: 'клиент 1', textFields: ['name'], alsoRecordIds: [$id[3], $id[5]]), '13', 'with a text or ids');
    $page = $find(without: $licences(), page: 2, perPage: 2);
    $expect($numbers($page) === '67' && $page->total === 5 && $page->totalExact, 'the second page: ' . $numbers($page));
    $page = $find(within: $licences(), referenceField: 'manager', referenceRecords: [$anna, $oleg]);
    $expect($page->referenceCounts === [$anna => 2, $oleg => 1] && $page->total === 3, 'the counts within: ' . json_encode($page->referenceCounts));
    $page = $find(without: $licences(), referenceField: 'manager', referenceRecords: [$anna]);
    $expect($page->referenceCounts === [$anna => 2] && $page->total === 2, 'the counts without: ' . json_encode($page->referenceCounts));

    // 3. The forms of one column: qualified, renamed, of a joined table, of a union; the query itself is not changed.
    $joined = $connection->table('registration_licences as l')->join('larena_storage_records as r', 'r.record_id', '=', 'l.client_record_id');
    $is($find(within: (clone $joined)->select('r.record_id as id')), '123', 'a joined and renamed column');
    $is($find(within: $licences('expired')->union($licences('active'))), '123', 'a union');
    $is($find(within: $licences('active')->whereNotNull('client_record_id')->orderBy('client_record_id')->limit(50)->distinct()), '13', 'an ordered and limited set');
    $query = $licences('active');
    $before = [$query->toSql(), $query->getBindings()];
    $find(within: $query, without: $query);
    $expect([$query->toSql(), $query->getBindings()] === $before, 'the package\'s query is not changed');
    // A value is never a part of the statement.
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    $find(within: $licences("x' or '1'='1"));
    $connection->disableQueryLog();
    foreach ($connection->getQueryLog() as $logged) {
        $expect(!str_contains($logged['query'], "'1'"), 'a value in the statement: ' . $logged['query']);
    }

    // 4. Refused: another connection, and anything but one named column, in either place and in a union's arm.
    $refused = static function (Builder $query, string $code, string $message) use ($find, $expect): void {
        foreach (['within', 'without'] as $place) {
            try {
                $find(...[$place => $query]);
            } catch (StorageRejected $exception) {
                $expect($exception->reasonCode === $code, $message . ', ' . $place . ': ' . $exception->reasonCode);
                continue;
            }
            throw new RuntimeException($message . ', ' . $place . ': not refused');
        }
    };
    $table = static fn (): Builder => $connection->table('registration_licences');
    $refused($other->table('registration_licences')->select('client_record_id'), RecordIdSubquery::CONNECTION_INVALID, 'another connection');
    foreach (['all of them' => $table(), 'a star' => $table()->select('*'), 'two' => $table()->select('client_record_id', 'state'),
        'a raw one' => $table()->selectRaw('client_record_id, state'), 'a function' => $table()->select('client_record_id->x'),
        'a union of two' => $licences()->union($table()->select('client_record_id', 'state'))] as $message => $query) {
        $refused($query, RecordIdSubquery::COLUMN_INVALID, $message);
    }

    // 5. The rights come first, and are the same: a query of the package opens nothing.
    foreach ([['storage.record.list'], ['storage.record.read']] as $allowed) {
        $limited = new DatabaseStorageRecordSearch($connection, $properties, new VersionedStorageFixtureAuthorizer($allowed), $storage, $views);
        foreach ([$licences(), $table()] as $query) {
            try {
                $limited->search(new StorageRecordSearchQuery('registration.client', within: $query), 'user:2');
                throw new RuntimeException('a search without its rights was answered');
            } catch (AccessMutationRejected) {
            }
        }
    }

    // 6. PHP only: the REST list and its operation neither take nor pass them.
    $root = dirname(__DIR__, 2);
    $handlers = (string) file_get_contents($root . '/src/Runtime/RecordOperationHandlers.php');
    $expect(preg_match('/\b(within|without):/', $handlers) === 0, 'the operation passes a query');
    foreach (['/api.yaml', '/operations.yaml'] as $file) {
        $expect(preg_match('/^\s*(- )?(name: )?(within|without):?\s*$/m', (string) file_get_contents($root . $file)) === 0, $file . ' offers it');
    }

    echo "StorageRecordSearchSubqueryTest passed.\n";
} finally {
    @unlink($path);
    @unlink($otherPath);
}
