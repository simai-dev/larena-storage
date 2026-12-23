<?php

declare(strict_types=1);

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Connection;
use Larena\Admin\Record\AdminRecordLayoutStore;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Setting\Persistence\DatabaseViewSettingsStore;
use Larena\Setting\Runtime\ViewSettings;
use Larena\Storage\Admin\StorageSchemaPropertyViewPort;
use Larena\Storage\Admin\StorageSchemaRecords;
use Larena\Storage\Admin\StorageSchemaScreens;
use Larena\Storage\Contracts\StorageRecordVersion;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\View\StorageViewDdl;

require_once __DIR__ . '/storage-view-fixture.php';

/*
 * Two people at once over the related lists of a package's schemas (Z-056), as separate processes with connections of
 * their own: two «main» entities of one client, and a client archived while an entity is added from its card. What is
 * true of the rows afterwards is checked on every database; which of the two is refused, and with which words, only
 * where the database has row locks ($rowLocks, MySQL): SQLite answers the loser that the file is locked.
 */
const SCHEMA_RACE_ACTOR = 'actor:admin:alpha';
const SCHEMA_RACE_SCOPE = 'scope:site';
const SCHEMA_RACE_CLIENT = 'registration.client';
const SCHEMA_RACE_ENTITY = 'registration.legal_entity';

/** @return array{storage: VersionedStorage, records: StorageSchemaRecords, card: StorageSchemaPropertyViewPort} */
function schemaRaceRuntime(Connection $connection, StorageViewDdl $ddl): array
{
    $runtime = storageViewRuntime($connection, $ddl, SCHEMA_RACE_ACTOR, SCHEMA_RACE_SCOPE);
    $access = new StorageViewFixtureAccess(SCHEMA_RACE_ACTOR, SCHEMA_RACE_SCOPE);
    $screens = new StorageSchemaScreens();
    $screens->register(['schema_id' => SCHEMA_RACE_CLIENT, 'label' => 'Клиенты', 'fields' => ['name' => 'Название'], 'owner_prefix' => 'client:',
        'related' => [['schema_id' => SCHEMA_RACE_ENTITY, 'field' => 'client', 'create' => true]], 'page' => 'admin/registration/clients']);
    $screens->register(['schema_id' => SCHEMA_RACE_ENTITY, 'label' => 'Юрлица', 'fields' => ['name' => 'Название', 'client' => 'Клиент', 'is_main' => 'Основное'],
        'primary' => ['field' => 'is_main', 'group' => 'client'], 'owner_prefix' => 'legal-entity:', 'page' => 'admin/registration/entities']);
    $translator = new class implements Translator {
        public function get($key, array $replace = [], $locale = null)
        {
            return $key;
        }

        public function choice($key, $number, array $replace = [], $locale = null)
        {
            return $key;
        }

        public function getLocale()
        {
            return 'ru';
        }

        public function setLocale($locale)
        {
        }
    };
    $records = new StorageSchemaRecords($screens, $runtime['storage'],
        new DatabaseStorageRecordSearch($connection, PropertyTypeRegistry::builtIns(), $access, $runtime['storage'], $runtime['views']), $access, $translator);

    return ['storage' => $runtime['storage'], 'records' => $records,
        'card' => new StorageSchemaPropertyViewPort($records, new AdminRecordLayoutStore(ViewSettings::on($connection)))];
}

/** Waits for the other process to say $mark; it says it soon or the test is broken. */
function schemaRaceAwait(string $folder, string $mark): void
{
    for ($waited = 0; !is_file($folder . '/' . $mark); $waited++) {
        if ($waited > 5000) {
            throw new RuntimeException('the other process never said ' . $mark);
        }
        usleep(2000);
        clearstatcache();
    }
}

/**
 * Runs each job in a process of its own, all let go at once, and returns what they said, in their order.
 *
 * @param Closure(): Connection $connect
 * @param Closure(Connection): StorageViewDdl $ddl
 * @param list<Closure(array{storage: VersionedStorage, records: StorageSchemaRecords, card: StorageSchemaPropertyViewPort}, string, Connection): string> $jobs
 * @return list<string>
 */
function schemaRace(Closure $connect, Closure $ddl, array $jobs): array
{
    $folder = sys_get_temp_dir() . '/larena-schema-race-' . bin2hex(random_bytes(6));
    mkdir($folder, 0700);
    $children = [];
    foreach ($jobs as $index => $job) {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('fork failed');
        }
        if ($pid === 0) {
            try {
                $connection = $connect();
                $runtime = schemaRaceRuntime($connection, $ddl($connection));
                $connection->getPdo();
                touch($folder . '/ready-' . $index);
                schemaRaceAwait($folder, 'go');
                $said = $job($runtime, $folder, $connection);
            } catch (StorageRejected | StorageConflict $refused) {
                $said = 'refused:' . $refused->reasonCode;
            } catch (Throwable $failure) {
                $said = 'error:' . get_class($failure);
            }
            file_put_contents($folder . '/said-' . $index, $said);
            exit(0);
        }
        $children[] = $pid;
    }
    try {
        foreach (array_keys($jobs) as $index) {
            schemaRaceAwait($folder, 'ready-' . $index);
        }
    } finally {
        touch($folder . '/go');
        $said = [];
        foreach ($children as $index => $pid) {
            pcntl_waitpid($pid, $status);
            $said[] = (string) @file_get_contents($folder . '/said-' . $index);
        }
        foreach (glob($folder . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($folder);
    }

    return $said;
}

/**
 * @param Closure(): Connection $connect a new connection to the test's database, which is empty
 * @param Closure(Connection): StorageViewDdl $ddl
 * @return string what the processes said, for the reader of the run
 */
function schemaRelatedRaceCases(Closure $connect, Closure $ddl, bool $rowLocks, int $rounds = 8): string
{
    $connection = $connect();
    storageViewInstall($connection);
    (require __DIR__ . '/../../database/migrations/platform/2026_12_11_000001_create_larena_storage_record_keys_table.php')->up();
    DatabaseViewSettingsStore::createSchema($connection->getSchemaBuilder());
    $runtime = schemaRaceRuntime($connection, $ddl($connection));
    [$storage, $records] = [$runtime['storage'], $runtime['records']];
    $field = static fn (string $key, string $type = 'string', bool $required = false): array => ['key' => $key, 'type' => $type, 'type_version' => 1, 'required' => $required, 'visibility' => 'admin', 'constraints' => []];
    $clients = $storage->registerSchemaVersion(['schema_id' => SCHEMA_RACE_CLIENT, 'owner_package' => 'larena/registration', 'fields' => [$field('name', 'string', true)]], null, SCHEMA_RACE_ACTOR)->ref;
    $entities = $storage->registerSchemaVersion(['schema_id' => SCHEMA_RACE_ENTITY, 'owner_package' => 'larena/registration',
        'fields' => [$field('client', 'string', true), $field('name', 'string', true), $field('is_main', 'boolean')],
        'primary' => ['field' => 'is_main', 'group' => ['client']]], null, SCHEMA_RACE_ACTOR)->ref;
    $client = static fn (): string => $storage->create('client:' . bin2hex(random_bytes(8)), $clients, ['name' => 'Клиент'], SCHEMA_RACE_ACTOR)->ref()->recordId;
    // One of each first: what a schema's first record builds is not what is raced here.
    $storage->create('legal-entity:first', $entities, ['client' => $client(), 'name' => 'Первое', 'is_main' => true], SCHEMA_RACE_ACTOR);

    $group = StorageSchemaPropertyViewPort::relatedGroupKey(SCHEMA_RACE_ENTITY, 'client');
    $add = static fn (string $owner, string $name, bool $main): Closure => static function (array $of) use ($owner, $name, $main, $group): string {
        $answer = $of['card']->raise(SCHEMA_RACE_ACTOR, SCHEMA_RACE_SCOPE, 'record.create', ['collection' => SCHEMA_RACE_ENTITY, 'values' => ['name' => $name, 'is_main' => $main],
            'related' => ['collection' => SCHEMA_RACE_CLIENT, 'group' => $group, 'record_id' => $owner]]);

        // The card names the reason of a field under that field.
        return $answer['answer'] === 'applied' ? 'written'
            : 'refused:' . (str_contains((string) json_encode($answer), 'storage_record_primary_taken') ? 'storage_record_primary_taken' : $answer['reason']);
    };
    $archive = static fn (string $owner): Closure => static function (array $of) use ($owner): string {
        $of['records']->archive($of['records']->read(SCHEMA_RACE_CLIENT, $owner, SCHEMA_RACE_ACTOR), SCHEMA_RACE_ACTOR);

        return 'archived';
    };
    $race = static function (array $jobs) use (&$connection, $connect, $ddl, &$records): array {
        $connection->disconnect();
        $said = schemaRace($connect, $ddl, $jobs);
        $connection = $connect();
        $records = schemaRaceRuntime($connection, $ddl($connection))['records'];

        return $said;
    };
    $of = static function (string $owner) use (&$connection, &$records): array {
        $found = [];
        foreach ($connection->table('larena_storage_records')->where('schema_id', SCHEMA_RACE_ENTITY)->pluck('record_id') as $id) {
            $record = $records->read(SCHEMA_RACE_ENTITY, (string) $id, SCHEMA_RACE_ACTOR);
            if ($record !== null && $record->values['client'] === $owner) {
                $found[(string) $id] = $record;
            }
        }

        return $found;
    };
    // Which of the two versions was written first: the number the database gave each.
    $order = static fn (string $recordId): int => (int) $connection->table('larena_storage_record_versions')->where('record_id', $recordId)->max('id');
    $seen = [];

    // 1. Two «main» entities of one client at once: from its card, and past it, where nothing but the database's own unique
    //    key stands between them.
    foreach (['from the card', 'past the card'] as $way) {
        for ($round = 0; $round < $rounds; $round++) {
            $owner = $client();
            $jobs = $way === 'from the card' ? [$add($owner, 'Первое', true), $add($owner, 'Второе', true)]
                : array_map(static fn (string $name): Closure => static function (array $of) use ($owner, $name): string {
                    $of['records']->create(SCHEMA_RACE_ENTITY, ['client' => $owner, 'name' => $name, 'is_main' => true], SCHEMA_RACE_ACTOR);

                    return 'written';
                }, ['Первое', 'Второе']);
            $said = $race($jobs);
            sort($said);
            $seen[$way . ': ' . implode(' + ', $said)] = ($seen[$way . ': ' . implode(' + ', $said)] ?? 0) + 1;
            storageViewExpect(count($of($owner)) === 1 && array_values($of($owner))[0]->values['is_main'] === true, $way . ': one entity, the main one: ' . implode(', ', $said));
            storageViewExpect(count(array_keys($said, 'written', true)) === 1, $way . ': one is written: ' . implode(', ', $said));
            storageViewExpect(!$rowLocks || $said === ['refused:storage_record_primary_taken', 'written'], $way . ': the other is told the main one is taken: ' . implode(', ', $said));
        }
    }

    // 2. The client archived while an entity is added from its card: whoever is first, no entity is written after.
    for ($round = 0; $round < $rounds; $round++) {
        $owner = $client();
        $said = $race([$add($owner, 'Опоздавшее', false), $archive($owner)]);
        $seen['archive: ' . implode(' + ', $said)] = ($seen['archive: ' . implode(' + ', $said)] ?? 0) + 1;
        $written = $of($owner);
        storageViewExpect(count($written) === ($said[0] === 'written' ? 1 : 0), 'the rows are what the person was told: ' . implode(', ', $said));
        if ($written !== [] && $said[1] === 'archived') {
            storageViewExpect($order((string) array_key_first($written)) < $order($owner), 'an entity written after its client was archived');
        }
        storageViewExpect(!$rowLocks || ($said[1] === 'archived' && in_array($said[0], ['written', 'refused:' . StorageSchemaRecords::OWNER_ARCHIVED], true)), 'said in words: ' . implode(', ', $said));
    }

    // 3. The archive begun first and not yet committed: the create waits for it and is refused.
    $owner = $client();
    $said = $race([
        static function (array $of, string $folder, Connection $connection) use ($owner, $archive): string {
            return $connection->transaction(static function () use ($of, $folder, $owner, $archive): string {
                $done = $archive($owner)($of);
                touch($folder . '/archiving');
                schemaRaceAwait($folder, 'adding');
                usleep(400000);

                return $done;
            });
        },
        static function (array $of, string $folder) use ($owner, $add): string {
            schemaRaceAwait($folder, 'archiving');
            touch($folder . '/adding');

            return $add($owner, 'После архива', false)($of);
        },
    ]);
    $seen['archive first: ' . implode(' + ', $said)] = 1;
    storageViewExpect($of($owner) === [] && $said[1] !== 'written', 'nothing is written under a client being archived: ' . implode(', ', $said));
    storageViewExpect(!$rowLocks || $said === ['archived', 'refused:' . StorageSchemaRecords::OWNER_ARCHIVED], 'the create waited and was refused in words: ' . implode(', ', $said));

    // 4. The create begun first: the archive waits for it.
    $owner = $client();
    $said = $race([
        static function (array $of, string $folder) use ($owner): string {
            $of['records']->underOwner(SCHEMA_RACE_CLIENT, $owner, SCHEMA_RACE_ACTOR, static function () use ($of, $folder, $owner): void {
                touch($folder . '/adding');
                schemaRaceAwait($folder, 'archiving');
                usleep(400000);
                $of['records']->create(SCHEMA_RACE_ENTITY, ['client' => $owner, 'name' => 'До архива'], SCHEMA_RACE_ACTOR);
            });

            return 'written';
        },
        static function (array $of, string $folder) use ($owner, $archive): string {
            schemaRaceAwait($folder, 'adding');
            touch($folder . '/archiving');

            return $archive($owner)($of);
        },
    ]);
    $seen['create first: ' . implode(' + ', $said)] = 1;
    $written = $of($owner);
    storageViewExpect($written === [] || $said[1] !== 'archived' || $order((string) array_key_first($written)) < $order($owner), 'the archive went past an entity being written');
    storageViewExpect(!$rowLocks || ($said === ['written', 'archived'] && count($written) === 1), 'the archive waited: ' . implode(', ', $said));

    // 5. The main entity archived, or restored from the archive, while another is made the main one: never two in force, and
    //    whoever was second is told so in words. Then the other is made the main one, archived former or not.
    $mains = static fn (array $entities): array => array_keys(array_filter($entities,
        static fn (StorageRecordVersion $entity): bool => $entity->values['is_main'] === true && !StorageSchemaRecords::archived($entity)));
    $told = ['refused:storage_record_revision_conflict', 'refused:storage_record_primary_conflict', 'refused:storage_record_primary_taken'];
    foreach (['archived', 'restored'] as $moved) {
        for ($round = 0; $round < $rounds; $round++) {
            $owner = $client();
            $main = $storage->create('legal-entity:' . bin2hex(random_bytes(8)), $entities, ['client' => $owner, 'name' => 'Прежнее', 'is_main' => true], SCHEMA_RACE_ACTOR)->ref()->recordId;
            $other = $storage->create('legal-entity:' . bin2hex(random_bytes(8)), $entities, ['client' => $owner, 'name' => 'Новое', 'is_main' => false], SCHEMA_RACE_ACTOR)->ref()->recordId;
            if ($moved === 'restored') {
                $records->archive($records->read(SCHEMA_RACE_ENTITY, $main, SCHEMA_RACE_ACTOR), SCHEMA_RACE_ACTOR);
            }
            // Half of the rounds name the main one until now, half ask as the card does, which looks for it itself.
            $named = $round % 2 === 0;
            $said = $race([
                static function (array $of) use ($main, $entities, $moved): string {
                    $now = $of['records']->read(SCHEMA_RACE_ENTITY, $main, SCHEMA_RACE_ACTOR);
                    try {
                        $of['storage']->transition($now->ownerRef, $now->ref, $entities, $now->values, $moved === 'archived' ? 'delete' : 'restore', SCHEMA_RACE_ACTOR);
                    } catch (StorageValuesRejected $refused) {
                        return 'refused:storage_record_' . $refused->violations[0]['rule'];
                    }

                    return $moved;
                },
                static function (array $of) use ($main, $other, $entities, $named): string {
                    $to = $of['records']->read(SCHEMA_RACE_ENTITY, $other, SCHEMA_RACE_ACTOR);
                    if ($named) {
                        $of['storage']->switchPrimary($entities, 'is_main', $of['records']->read(SCHEMA_RACE_ENTITY, $main, SCHEMA_RACE_ACTOR)->ref, $to->ref, SCHEMA_RACE_ACTOR);
                    } else {
                        $of['records']->makePrimary($to, SCHEMA_RACE_ACTOR);
                    }

                    return 'switched';
                },
            ]);
            $what = $moved . ($named ? ' and named: ' : ' and asked from the card: ') . implode(' + ', $said);
            $seen[$what] = ($seen[$what] ?? 0) + 1;
            $after = $of($owner);
            storageViewExpect(count($mains($after)) <= 1, 'two main ones: ' . $what);
            storageViewExpect(($after[$other]->values['is_main'] === true) === ($said[1] === 'switched')
                && StorageSchemaRecords::archived($after[$main]) === (($said[0] === 'archived') || ($moved === 'restored' && $said[0] !== 'restored')), 'the rows are what each was told: ' . $what);
            storageViewExpect(!$rowLocks || $said[0] === $moved || $said[1] === 'switched', 'one of the two is written: ' . $what);
            storageViewExpect(!$rowLocks || array_diff($said, [$moved, 'switched'], $told) === [], 'said in words: ' . $what);
            if ($said[1] !== 'switched') {
                $records->makePrimary($after[$other], SCHEMA_RACE_ACTOR);
            }
            $last = $of($owner);
            storageViewExpect($mains($last) === [$other], 'the other is the main one in the end: ' . $what);
            storageViewExpect(StorageSchemaRecords::archived($last[$main]) === StorageSchemaRecords::archived($after[$main]), 'the switch moved the former one out of the archive: ' . $what);
        }
    }
    ksort($seen);

    return implode("\n", array_map(static fn (string $what, int $times): string => '  ' . $times . ' x ' . $what, array_keys($seen), $seen));
}
