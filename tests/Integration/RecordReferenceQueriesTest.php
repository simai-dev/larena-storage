<?php

declare(strict_types=1);

use Larena\Storage\Contracts\StorageRecordVersionRef;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/mysql-disposable-database.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';

/*
 * What a reference checked together with the write costs in queries (SQLite; the queries are the same on MySQL):
 * 1. a write that names no record asks nothing more, whether its schema has reference fields or not;
 * 2. a new record's targets are read in one query, however many it names, so the rows of a file cost one each;
 * 3. a change that leaves its references as they were reads its own version once more and no target; one that changes
 *    them locks the targets and reads them, once for all.
 */
const REFERENCE_QUERIES_ACTOR = 'actor:admin:alpha';
const REFERENCE_QUERIES_SCOPE = 'scope:site';

$path = (string) tempnam(sys_get_temp_dir(), 'larena-storage-reference-queries-');
try {
    $connection = larena_storage_mysql_connect(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
    storageViewInstall($connection);
    ['storage' => $storage, 'workbench' => $workbench] = storageViewRuntime($connection, new SqliteStorageViewDdl($connection), REFERENCE_QUERIES_ACTOR, REFERENCE_QUERIES_SCOPE);
    $count = static function (callable $write) use ($connection): int {
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $write();
        $asked = count($connection->getQueryLog());
        $connection->disableQueryLog();

        return $asked;
    };
    $field = static fn (string $key, ?string $target = null, array $more = []): array => $more + ['key' => $key, 'type' => $target === null ? 'string' : 'record', 'type_version' => 1,
        'required' => false, 'visibility' => 'admin', 'constraints' => $target === null ? [] : ['target_schema_id' => $target]];
    $schema = static fn (string $id, array $fields): object => $storage->registerSchemaVersion(['schema_id' => $id, 'owner_package' => 'larena/registration', 'fields' => $fields], null, REFERENCE_QUERIES_ACTOR)->ref;
    $targets = $schema('registration.target', [$field('name')]);
    $plain = $schema('registration.plain', [$field('name'), $field('one', null, ['create_only' => true])]);
    $naming = $schema('registration.naming', [$field('name'), $field('one', 'registration.target'), $field('two', 'registration.target'), $field('three', 'registration.target')]);
    $create = static fn (object $schema, array $values): StorageRecordVersionRef => $storage->create('queries:' . bin2hex(random_bytes(8)), $schema, ['name' => 'Запись'] + $values, REFERENCE_QUERIES_ACTOR)->ref();
    $edit = static function (object $schema, StorageRecordVersionRef $ref, array $values) use ($storage): void {
        $storage->compareAndSwap($storage->readAdminVersion($ref, REFERENCE_QUERIES_ACTOR)->ownerRef, $ref, $schema, $values, REFERENCE_QUERIES_ACTOR);
    };
    $named = array_map(static fn (int $n): string => $create($targets, [])->recordId, range(1, 4));
    $three = ['one' => $named[0], 'two' => $named[1], 'three' => $named[2]];
    // The first write of a schema builds what the next ones find.
    $create($plain, []);
    $create($naming, []);

    // 1. No record named. (`plain` has a rule of another kind, so both go through the rules.)
    $createNone = $count(static fn () => $create($plain, []));
    storageViewExpect($count(static fn () => $create($naming, [])) === $createNone, 'a new record that names none asks nothing more');
    [$a, $b] = [$create($plain, []), $create($naming, [])];
    $editNone = $count(static fn () => $edit($plain, $a, ['name' => 'Правка']));
    storageViewExpect($count(static fn () => $edit($naming, $b, ['name' => 'Правка'])) === $editNone, 'a change that names none asks nothing more');

    // 2. Records named by new ones.
    $createOne = $count(static fn () => $create($naming, ['one' => $named[0]]));
    $createThree = $count(static fn () => $create($naming, $three));
    storageViewExpect([$createOne, $createThree] === [$createNone + 1, $createNone + 1], 'the targets of a new record are one query, whether one or three: ' . "$createNone, $createOne, $createThree");
    $rows = $count(static fn () => $connection->transaction(static function () use ($create, $naming, $three): void {
        for ($row = 0; $row < 20; $row++) {
            $create($naming, $three);
        }
    }));
    storageViewExpect($rows === 20 * $createThree, 'twenty rows cost twenty times one: ' . $rows);

    // 3. Changes.
    $ref = $create($naming, $three);
    $editSame = $count(static fn () => $edit($naming, $ref, ['name' => 'Правка'] + $three));
    storageViewExpect($editSame === $editNone + 1, 'a change that keeps its references reads no target: ' . "$editNone, $editSame");
    $ref = $create($naming, $three);
    $editChanged = $count(static fn () => $edit($naming, $ref, ['name' => 'Правка', 'one' => $named[3], 'two' => $named[0], 'three' => $named[1]]));
    storageViewExpect($editChanged === $editNone + 3, 'a change of three references: ' . "$editNone, $editChanged");

    // The same in a section, whose storage is found by the structure's id: one query for a structure named by two fields.
    $of = static fn (string $target): array => ['target_structure_id' => $target];
    $workbench->createStructure(REFERENCE_QUERIES_SCOPE, ['structure_id' => 'workbench.targets', 'label' => 'Цели', 'fields' => [storageViewField('name', 10, 'string')]], REFERENCE_QUERIES_ACTOR);
    $workbench->createStructure(REFERENCE_QUERIES_SCOPE, ['structure_id' => 'workbench.naming', 'label' => 'Записи', 'fields' => [storageViewField('name', 10, 'string'),
        storageViewField('one', 20, 'record', $of('workbench.targets')), storageViewField('two', 30, 'record', $of('workbench.targets'))]], REFERENCE_QUERIES_ACTOR);
    $row = static fn (string $structure, array $values = []): object => $workbench->createRecord(REFERENCE_QUERIES_SCOPE, 'workbench.' . $structure, ['name' => 'Запись'] + $values, REFERENCE_QUERIES_ACTOR);
    [$one, $two] = [$row('targets')->recordId, $row('targets')->recordId];
    $row('naming');
    $rowNone = $count(static fn () => $row('naming'));
    $row('naming', ['one' => $one]);
    $rowTwo = $count(static fn () => $row('naming', ['one' => $one, 'two' => $two]));
    storageViewExpect($rowTwo === $rowNone + 2, 'a section\'s record that names two: ' . "$rowNone, $rowTwo");
    $kept = $row('naming', ['one' => $one, 'two' => $two])->recordId;
    $sectionPlain = $row('targets')->recordId;
    $save = static fn (string $structure, string $id, array $values): object => $workbench->updateRecord(REFERENCE_QUERIES_SCOPE, 'workbench.' . $structure, $id, 1, ['name' => 'Правка'] + $values, REFERENCE_QUERIES_ACTOR);
    $savePlain = $count(static fn () => $save('targets', $sectionPlain, []));
    $saveKept = $count(static fn () => $save('naming', $kept, ['one' => $one, 'two' => $two]));
    storageViewExpect($saveKept === $savePlain + 2, 'a section\'s change that keeps its references: ' . "$savePlain, $saveKept");
    echo "RecordReferenceQueriesTest passed: create $createNone/$createOne/$createThree, twenty rows $rows, edit $editNone/$editSame/$editChanged, section create $rowNone/$rowTwo, edit $savePlain/$saveKept.\n";
} finally {
    @unlink($path);
}
