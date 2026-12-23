<?php

declare(strict_types=1);

use Larena\Storage\Contracts\StorageRecordVersion;
use Larena\Storage\Contracts\StorageRecordVersionRef;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\View\SqliteStorageViewDdl;
use Larena\Setting\Persistence\DatabaseViewSettingsStore;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/mysql-disposable-database.php';
require_once __DIR__ . '/../Support/schema-related-race-cases.php';

/*
 * An archived record is no group's main one: a switch goes past it whether it is named as the main one until now or not,
 * and leaves it in the archive as it is. A schema's `primary` rule means the same by «taken», so a restore of a main record
 * whose group has another is refused; it is restored once the group has none, or with its mark taken off.
 */
$connection = larena_storage_mysql_connect(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
storageViewInstall($connection);
(require __DIR__ . '/../../database/migrations/platform/2026_12_11_000001_create_larena_storage_record_keys_table.php')->up();
DatabaseViewSettingsStore::createSchema($connection->getSchemaBuilder());
['storage' => $storage, 'records' => $records] = schemaRaceRuntime($connection, new SqliteStorageViewDdl($connection));
$field = static fn (string $key, string $type = 'string'): array => ['key' => $key, 'type' => $type, 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []];
$wrong = [];
$is = static function (mixed $got, mixed $expected, string $what) use (&$wrong): void {
    if ($got !== $expected) {
        $wrong[] = $what . ': ' . json_encode($got, JSON_UNESCAPED_UNICODE) . ', not ' . json_encode($expected, JSON_UNESCAPED_UNICODE);
    }
};
foreach ([SCHEMA_RACE_ENTITY => true, 'registration.plain' => false] as $schemaId => $ruled) {
    $schema = $storage->registerSchemaVersion(['schema_id' => $schemaId, 'owner_package' => 'larena/registration', 'fields' => [$field('client'), $field('name'), $field('is_main', 'boolean')]]
        + ($ruled ? ['primary' => ['field' => 'is_main', 'group' => ['client']]] : []), null, SCHEMA_RACE_ACTOR)->ref;
    $kind = $ruled ? 'a schema with the rule, ' : 'a schema without the rule, ';
    $head = static fn (string $id): StorageRecordVersion => $storage->readAdminVersion(new StorageRecordVersionRef($schemaId, $id,
        (int) $connection->table('larena_storage_records')->where('record_id', $id)->value('current_revision')), SCHEMA_RACE_ACTOR);
    $add = static fn (string $client, string $name, bool $main): string => $storage->create('legal-entity:' . bin2hex(random_bytes(8)), $schema,
        ['client' => $client, 'name' => $name, 'is_main' => $main], SCHEMA_RACE_ACTOR)->ref()->recordId;
    $move = static function (string $id, string $operation, array $values = []) use ($storage, $schema, $head): void {
        $now = $head($id);
        $storage->transition($now->ownerRef, $now->ref, $schema, $values + $now->values, $operation, SCHEMA_RACE_ACTOR);
    };
    $said = static function (Closure $write): string {
        try {
            return 'written ' . count((array) $write());
        } catch (StorageValuesRejected $refused) {
            return implode(',', array_map(static fn (array $violation): string => $violation['field'] . ':' . $violation['rule'], $refused->violations));
        } catch (StorageRejected $refused) {
            return $refused->reasonCode;
        }
    };
    $switch = static fn (?string $from, string $to): string => $said(static fn () => $storage->switchPrimary($schema, 'is_main', $from === null ? null : $head($from)->ref, $head($to)->ref, SCHEMA_RACE_ACTOR, 'client'));
    $state = static fn (string $id): array => [$head($id)->operation, $head($id)->ref->revision, $head($id)->values['is_main'] ?? null];

    // Past the archived one, not named and named.
    foreach (['not named' => false, 'named' => true] as $way => $named) {
        $client = 'client ' . $way;
        [$old, $new] = [$add($client, 'Прежнее', true), $add($client, 'Новое', false)];
        $move($old, 'delete');
        $is($switch($named ? $old : null, $new), 'written 1', $kind . 'the main one is in the archive and is ' . $way);
        $is($state($new), ['update', 2, true], $kind . $way . ': the new main one');
        $is($state($old), ['delete', 2, true], $kind . $way . ': the archived one is as it was');
        // With a main one in force the archived one is not «the main one until now».
        $third = $add($client, 'Третье', false);
        $is($switch($old, $third), 'storage_record_primary_conflict', $kind . $way . ': the archived one is named while another is the main one');
        $is($switch(null, $third), 'storage_record_primary_conflict', $kind . $way . ': nobody is named while another is the main one');
        $is($said(static fn () => $storage->switchPrimary($schema, 'is_main', new StorageRecordVersionRef($schemaId, $old, 1), $head($third)->ref, SCHEMA_RACE_ACTOR, 'client')),
            'storage_record_revision_conflict', $kind . $way . ': the archived one is named as it was before the archive');
        $is($switch($new, $old), 'storage_record_archived', $kind . $way . ': an archived one becomes no main one');
        $is([$state($new)[2], $state($old)[0]], [true, 'delete'], $kind . $way . ': the refused switch wrote nothing');

        if (!$ruled) {
            // What the schema does not declare no write asks: two may be marked, by a create as by a restore.
            continue;
        }
        // The rule: the archived one takes nothing from a new record, and does not come back beside another main one.
        $is($said(static fn () => $add($client, 'Второе основное', true)), 'is_main:primary_taken', $way . ': a second main one is created');
        $is($said(static fn () => $move($old, 'restore')), 'is_main:primary_taken', $way . ': the archived main one is restored beside another');
        $is($state($old), ['delete', 2, true], $way . ': the refused restore wrote nothing');
        $is($said(static fn () => $move($old, 'restore', ['is_main' => false])), 'written 0', $way . ': it is restored with its mark taken off');
        $is([$state($old)[0], $state($old)[2], $state($new)[2]], ['restore', false, true], $way . ': one main one after that restore');
    }
    if ($ruled) {
        // Without another main one the archived one comes back as it was, and a new main one may be created meanwhile.
        $alone = $add('client alone', 'Единственное', true);
        $move($alone, 'delete');
        $is($said(static fn () => $move($alone, 'restore')), 'written 0', 'restored where nobody took its place');
        $is($state($alone), ['restore', 3, true], 'it is the main one again');
        $move($alone, 'delete');
        $created = $add('client alone', 'Создано основным', true);
        $is($state($created), ['create', 1, true], 'a main one is created while the former is in the archive');
        // «Сделать основным» of the admin finds no main one in force.
        $move($created, 'delete');
        $next = $add('client alone', 'Из карточки', false);
        $is($said(static fn () => $records->makePrimary($head($next), SCHEMA_RACE_ACTOR)), 'written 1', '«Сделать основным» with the main one in the archive');
        $is($said(static fn () => $records->makePrimary($head($add('client alone', 'Ещё одно', false)), SCHEMA_RACE_ACTOR)), 'written 2', '«Сделать основным» past the archived ones, from the one in force');
    }
}
if ($wrong !== []) {
    throw new RuntimeException(count($wrong) . " wrong:\n  " . implode("\n  ", $wrong));
}
echo "PrimaryOfArchivedTest passed.\n";
