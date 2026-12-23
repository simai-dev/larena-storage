<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\Dispatcher;
use Larena\Setting\Persistence\DatabaseViewSettingsStore;
use Larena\Storage\Contracts\StorageRecordVersionRef;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\View\StorageViewDdl;

require_once __DIR__ . '/schema-related-race-cases.php';

/*
 * A reference is checked together with the write (RecordWriteRules::assertReferences()): a record is written while the
 * record it names is archived, or takes another value in a field `target_same` compares, by a process with a connection
 * of its own. Whoever is first, no version that names the target is written after the target's own change, on every
 * database; that the later one waits, and what it is told, only where the database has row locks ($rowLocks, MySQL).
 * Nothing of the product is hooked: the write stops where the database is about to be given its version.
 */
const REFERENCE_RACE_CONTACT = 'registration.contact';
const REFERENCE_RACE_TICKET = 'registration.ticket';
/** How long the first process keeps its transaction open for the second one to come. */
const REFERENCE_RACE_PAUSE_US = 500000;

/** Waits for the other process to say $mark, but no longer than the pause: it may be waiting for this one. */
function referenceRaceGive(string $folder, string $mark): void
{
    for ($waited = 0; $waited < REFERENCE_RACE_PAUSE_US && !is_file($folder . '/' . $mark); $waited += 2000) {
        usleep(2000);
        clearstatcache();
    }
}

/** The write stops once, checked and not yet written: before its first record version goes to the database. */
function referenceRaceStopBeforeVersion(Connection $connection, string $folder): void
{
    $stopped = false;
    $connection->beforeExecuting(static function (string $sql) use (&$stopped, $folder): void {
        if (!$stopped && preg_match('/^insert into .larena_storage_record_versions./', $sql) === 1) {
            $stopped = true;
            touch($folder . '/checked');
            referenceRaceGive($folder, 'changed');
        }
    });
}

/** The process stops once, right after it took its first lock of a record. */
function referenceRaceStopAfterFirstLock(Connection $connection, string $folder, string $mark): void
{
    $stopped = false;
    $connection->setEventDispatcher($events = new Dispatcher());
    $events->listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$stopped, $folder, $mark): void {
        if (!$stopped && str_contains($query->sql, 'larena_storage_records') && preg_match('/(for update|for share|lock in share mode)$/', $query->sql) === 1) {
            $stopped = true;
            touch($folder . '/' . $mark);
            usleep(REFERENCE_RACE_PAUSE_US);
        }
    });
}

/** @param Closure(): mixed $write */
function referenceRaceSaid(Closure $write): string
{
    try {
        $write();

        return 'written';
    } catch (StorageValuesRejected $refused) {
        return 'refused:' . implode(',', array_map(static fn (array $violation): string => $violation['field'] . ':' . $violation['rule'], $refused->violations));
    } catch (StorageRejected | StorageConflict $refused) {
        return 'refused:' . $refused->reasonCode;
    }
}

/**
 * @param Closure(): Connection $connect a new connection to the test's database, which is empty
 * @param Closure(Connection): StorageViewDdl $ddl
 * @return string what the processes said, for the reader of the run
 */
function recordReferenceRaceCases(Closure $connect, Closure $ddl, bool $rowLocks): string
{
    $connection = $connect();
    storageViewInstall($connection);
    (require __DIR__ . '/../../database/migrations/platform/2026_12_11_000001_create_larena_storage_record_keys_table.php')->up();
    DatabaseViewSettingsStore::createSchema($connection->getSchemaBuilder());
    $runtime = storageViewRuntime($connection, $ddl($connection), SCHEMA_RACE_ACTOR, SCHEMA_RACE_SCOPE);
    [$storage, $workbench] = [$runtime['storage'], $runtime['workbench']];

    // A package's schemas: a ticket of a client names one of that client's contacts, and the ticket after it.
    $field = static fn (string $key, ?string $target = null, array $more = []): array => $more + ['key' => $key, 'type' => $target === null ? 'string' : 'record', 'type_version' => 1,
        'required' => false, 'visibility' => 'admin', 'constraints' => $target === null ? [] : ['target_schema_id' => $target]];
    $register = static fn (string $id, array $fields): object => $storage->registerSchemaVersion(['schema_id' => $id, 'owner_package' => 'larena/registration', 'fields' => $fields], null, SCHEMA_RACE_ACTOR)->ref;
    $clients = $register(SCHEMA_RACE_CLIENT, [$field('name')]);
    $contacts = $register(REFERENCE_RACE_CONTACT, [$field('name'), $field('client', SCHEMA_RACE_CLIENT), $field('deputy', REFERENCE_RACE_CONTACT, ['target_same' => ['client']])]);
    $tickets = $register(REFERENCE_RACE_TICKET, [$field('name'), $field('client', SCHEMA_RACE_CLIENT), $field('contact', REFERENCE_RACE_CONTACT, ['target_same' => ['client']]), $field('next', REFERENCE_RACE_TICKET)]);
    $schemas = [SCHEMA_RACE_CLIENT => $clients, REFERENCE_RACE_CONTACT => $contacts, REFERENCE_RACE_TICKET => $tickets];
    // The same three as sections, where a client names its main contact too.
    $of = static fn (string $target): array => ['target_structure_id' => $target];
    $section = $workbench->createStructure(SCHEMA_RACE_SCOPE, ['structure_id' => 'workbench.clients', 'label' => 'Клиенты', 'fields' => [storageViewField('name', 10, 'string')]], SCHEMA_RACE_ACTOR);
    $workbench->createStructure(SCHEMA_RACE_SCOPE, ['structure_id' => 'workbench.contacts', 'label' => 'Контакты',
        'fields' => [storageViewField('name', 10, 'string'), storageViewField('client', 20, 'record', $of('workbench.clients'))]], SCHEMA_RACE_ACTOR);
    $workbench->createStructure(SCHEMA_RACE_SCOPE, ['structure_id' => 'workbench.tickets', 'label' => 'Обращения',
        'fields' => [storageViewField('name', 10, 'string'), storageViewField('client', 20, 'record', $of('workbench.clients')), storageViewField('contact', 30, 'record', $of('workbench.contacts'))],
        'rules' => ['fields' => ['contact' => ['target_same' => ['client']]]]], SCHEMA_RACE_ACTOR);
    $workbench->updateStructure(SCHEMA_RACE_SCOPE, 'workbench.clients', $section->version, ['structure_id' => 'workbench.clients', 'label' => 'Клиенты',
        'fields' => [storageViewField('name', 10, 'string'), storageViewField('main_contact', 20, 'record', $of('workbench.contacts'))]], SCHEMA_RACE_ACTOR);

    // A client with its contact, and another client; every write is by the id, so a process says it in one line.
    $places = [
        'package' => [
            'create' => static fn (array $on, string $what, array $values): string => $on['storage']->create('race:' . bin2hex(random_bytes(8)), $schemas['registration.' . $what], $values, SCHEMA_RACE_ACTOR)->ref()->recordId,
            'edit' => static function (array $on, string $what, string $id, int $revision, array $values) use ($schemas): void {
                $schema = $schemas['registration.' . $what];
                $ref = new StorageRecordVersionRef($schema->schemaId, $id, $revision);
                $on['storage']->compareAndSwap($on['storage']->readAdminVersion($ref, SCHEMA_RACE_ACTOR)->ownerRef, $ref, $schema, $values, SCHEMA_RACE_ACTOR);
            },
            'move' => static function (array $on, string $what, string $id, int $revision, string $operation) use ($schemas): void {
                $schema = $schemas['registration.' . $what];
                $version = $on['storage']->readAdminVersion(new StorageRecordVersionRef($schema->schemaId, $id, $revision), SCHEMA_RACE_ACTOR);
                $on['storage']->transition($version->ownerRef, $version->ref, $schema, $version->values, $operation, SCHEMA_RACE_ACTOR);
            },
        ],
        'section' => [
            'create' => static fn (array $on, string $what, array $values): string => $on['workbench']->createRecord(SCHEMA_RACE_SCOPE, 'workbench.' . $what . 's', $values, SCHEMA_RACE_ACTOR)->recordId,
            'edit' => static function (array $on, string $what, string $id, int $revision, array $values): void {
                $on['workbench']->updateRecord(SCHEMA_RACE_SCOPE, 'workbench.' . $what . 's', $id, $revision, $values, SCHEMA_RACE_ACTOR);
            },
            'move' => static function (array $on, string $what, string $id, int $revision, string $operation): void {
                $on['workbench']->{$operation === 'delete' ? 'archiveRecord' : 'restoreRecord'}(SCHEMA_RACE_SCOPE, 'workbench.' . $what . 's', $id, $revision, SCHEMA_RACE_ACTOR);
            },
        ],
    ];
    $race = static function (array $jobs) use (&$connection, &$runtime, $connect, $ddl): array {
        $connection->disconnect();
        $said = schemaRace($connect, $ddl, array_map(static fn (Closure $job): Closure => static fn (array $of, string $folder, Connection $on): string => $job(
            storageViewRuntime($on, $ddl($on), SCHEMA_RACE_ACTOR, SCHEMA_RACE_SCOPE) + ['records' => $of['records']], $folder, $on), $jobs));
        $connection = $connect();
        $runtime = storageViewRuntime($connection, $ddl($connection), SCHEMA_RACE_ACTOR, SCHEMA_RACE_SCOPE);

        return $said;
    };
    // The number the database gave the last version of a record that $which chooses: which was written first.
    $last = static fn (string $recordId): int => (int) $connection->table('larena_storage_record_versions')->where('record_id', $recordId)->max('id');
    $seen = [];
    $wrong = [];

    // One ticket of each first: what a storage's first record builds is not what is raced here.
    foreach ($places as $place) {
        $place['create']($runtime, 'ticket', ['name' => 'Первое']);
    }

    // 1. The write and the target's change at once: the write is checked and not yet written when the change comes
    //    («write first»), or the change is written and not yet committed when the write comes («change first»).
    $changes = [
        'client archived' => ['client', static fn (array $place, array $on, string $id, string $other) => $place['move']($on, 'client', $id, 1, 'delete')],
        'contact archived' => ['contact', static fn (array $place, array $on, string $id, string $other) => $place['move']($on, 'contact', $id, 1, 'delete')],
        'contact of another client' => ['contact', static fn (array $place, array $on, string $id, string $other) => $place['edit']($on, 'contact', $id, 1, ['name' => 'Контакт', 'client' => $other])],
    ];
    // What a write refused is told: by the write, by the change.
    $told = [
        'client archived' => ['client:' . RecordWriteRules::REFERENCE_UNAVAILABLE, 'client:' . RecordWriteRules::OWNER_ARCHIVED],
        'contact archived' => ['contact:' . RecordWriteRules::REFERENCE_UNAVAILABLE],
        'contact of another client' => ['contact:' . RecordWriteRules::REFERENCE_FOREIGN],
    ];
    foreach ($places as $placeName => $place) {
        foreach (['create', 'edit', 'restore', 'in a batch'] as $way) {
            foreach ($changes as $changeName => [$changed, $change]) {
                // A restore asks its owner only: what it named before, it keeps.
                if ($way === 'restore' && $changed !== 'client') {
                    continue;
                }
                foreach (['write first', 'change first'] as $order) {
                    $case = $placeName . ', ' . $way . ', ' . $changeName . ', ' . $order;
                    $client = $place['create']($runtime, 'client', ['name' => 'Клиент']);
                    $other = $place['create']($runtime, 'client', ['name' => 'Другой']);
                    $contact = $place['create']($runtime, 'contact', ['name' => 'Контакт', 'client' => $client]);
                    $values = ['name' => 'Обращение', 'client' => $client, 'contact' => $contact];
                    $ticket = match ($way) {
                        'edit' => $place['create']($runtime, 'ticket', ['name' => 'Обращение']),
                        'restore' => $place['create']($runtime, 'ticket', $values),
                        default => null,
                    };
                    if ($way === 'restore') {
                        $place['move']($runtime, 'ticket', (string) $ticket, 1, 'delete');
                    }
                    $before = (int) $connection->table('larena_storage_record_versions')->max('id');
                    $target = $changed === 'client' ? $client : $contact;
                    $write = static function (array $on, Connection $by) use ($place, $way, $ticket, $values): void {
                        match ($way) {
                            'create' => $place['create']($on, 'ticket', $values),
                            'edit' => $place['edit']($on, 'ticket', (string) $ticket, 1, $values),
                            'restore' => $place['move']($on, 'ticket', (string) $ticket, 2, 'restore'),
                            // As a file's rows are written: one transaction, each row within it.
                            'in a batch' => $by->transaction(static function () use ($by, $place, $on, $values): void {
                                foreach (['Первое', 'Второе'] as $name) {
                                    $by->transaction(static fn () => $place['create']($on, 'ticket', ['name' => $name] + $values));
                                }
                            }),
                        };
                    };
                    $said = $race($order === 'write first' ? [
                        static function (array $on, string $folder, Connection $by) use ($write): string {
                            referenceRaceStopBeforeVersion($by, $folder);

                            return referenceRaceSaid(static fn () => $write($on, $by));
                        },
                        static function (array $on, string $folder) use ($change, $place, $target, $other): string {
                            schemaRaceAwait($folder, 'checked');
                            $said = referenceRaceSaid(static fn () => $change($place, $on, $target, $other));
                            touch($folder . '/changed');

                            return $said;
                        },
                    ] : [
                        static function (array $on, string $folder, Connection $by) use ($write): string {
                            schemaRaceAwait($folder, 'changed');
                            $said = referenceRaceSaid(static fn () => $write($on, $by));
                            touch($folder . '/written');

                            return $said;
                        },
                        static fn (array $on, string $folder, Connection $by): string => referenceRaceSaid(static fn () => $by->transaction(static function () use ($change, $place, $on, $target, $other, $folder): void {
                            $change($place, $on, $target, $other);
                            touch($folder . '/changed');
                            referenceRaceGive($folder, 'written');
                        })),
                    ]);
                    $line = $case . ': ' . implode(' + ', $said);
                    $seen[] = $line;
                    $written = (int) $connection->table('larena_storage_record_versions')->where('id', '>', $before)
                        ->where('schema_id', $placeName === 'package' ? REFERENCE_RACE_TICKET : $connection->table('larena_storage_workbench_structures')->where('structure_id', 'workbench.tickets')->value('storage_schema_id'))->max('id');
                    if (($written > 0) !== ($said[0] === 'written')) {
                        $wrong[] = $line . ' — the rows are not what the process was told';
                    }
                    if ($written > 0 && $said[1] === 'written' && $written > $last($target)) {
                        $wrong[] = $line . ' — the reference was written after its target had changed';
                    }
                    $expected = $order === 'write first' ? $said === ['written', 'written']
                        : $said[1] === 'written' && in_array($said[0], array_map(static fn (string $rule): string => 'refused:' . $rule, $told[$changeName]), true);
                    if ($rowLocks && !$expected) {
                        $wrong[] = $line . ' — not the answer of a write that waits';
                    }
                }
            }
        }
    }

    // 2. Records that are written towards each other never stand still. Every process stops after its first lock, so
    //    locks taken in different orders would always meet.
    $package = $places['package'];
    $started = microtime(true);
    // 2.1. Two records of one schema that name each other: both are written.
    $first = $package['create']($runtime, 'ticket', ['name' => 'Первое']);
    $second = $package['create']($runtime, 'ticket', ['name' => 'Второе']);
    $naming = static fn (string $id, string $next, string $mark): Closure => static function (array $on, string $folder, Connection $by) use ($package, $id, $next, $mark): string {
        referenceRaceStopAfterFirstLock($by, $folder, $mark);

        return referenceRaceSaid(static fn () => $package['edit']($on, 'ticket', $id, 1, ['name' => 'Дальше', 'next' => $next]));
    };
    $said = $race([$naming($first, $second, 'one'), $naming($second, $first, 'two')]);
    $seen[] = $line = 'two records naming each other: ' . implode(' + ', $said);
    if ($rowLocks && $said !== ['written', 'written']) {
        $wrong[] = $line;
    }
    // 2.2. A contact edited by itself and from its client's card: the client's id is before the contact's, and after it.
    foreach (['before', 'after'] as $side) {
        do {
            $client = $package['create']($runtime, 'client', ['name' => 'Клиент']);
            $contact = $package['create']($runtime, 'contact', ['name' => 'Контакт', 'client' => $client]);
        } while ((strcmp($client, $contact) < 0) !== ($side === 'before'));
        $said = $race([
            static function (array $on, string $folder, Connection $by) use ($package, $client, $contact): string {
                referenceRaceStopAfterFirstLock($by, $folder, 'locked');

                return referenceRaceSaid(static fn () => $package['edit']($on, 'contact', $contact, 1, ['name' => 'Сам', 'client' => $client]));
            },
            static function (array $on, string $folder) use ($package, $client, $contact, $rowLocks): string {
                $rowLocks ? schemaRaceAwait($folder, 'locked') : referenceRaceGive($folder, 'locked');

                return referenceRaceSaid(static fn () => $on['records']->underOwner(SCHEMA_RACE_CLIENT, $client, SCHEMA_RACE_ACTOR, static function () use ($on, $package, $client, $contact): void {
                    $now = (int) $on['storage']->connection()->table('larena_storage_records')->where('record_id', $contact)->value('current_revision');
                    $package['edit']($on, 'contact', $contact, $now, ['name' => 'Из карточки', 'client' => $client]);
                }));
            },
        ]);
        $seen[] = $line = 'a contact and its client\'s card, the client ' . $side . ': ' . implode(' + ', $said);
        if ($rowLocks && $said !== ['written', 'written']) {
            $wrong[] = $line;
        }
    }
    // 2.3. Records of two sections that take each other at once: both are written, or one is told that its record was
    //      changed meanwhile; neither waits for ever.
    $section = $places['section'];
    $client = $section['create']($runtime, 'client', ['name' => 'Клиент']);
    $contact = $section['create']($runtime, 'contact', ['name' => 'Контакт']);
    $taking = static fn (string $what, string $id, array $values, string $mark): Closure => static function (array $on, string $folder, Connection $by) use ($section, $what, $id, $values, $mark): string {
        referenceRaceStopAfterFirstLock($by, $folder, $mark);

        return referenceRaceSaid(static fn () => $section['edit']($on, $what, $id, 1, ['name' => 'Правка'] + $values));
    };
    $said = $race([$taking('client', $client, ['main_contact' => $contact], 'one'), $taking('contact', $contact, ['client' => $client], 'two')]);
    $seen[] = $line = 'a client and its contact naming each other: ' . implode(' + ', $said);
    sort($said);
    if ($rowLocks && !in_array($said, [['written', 'written'], ['refused:storage_workbench_record_revision_conflict', 'written']], true)) {
        $wrong[] = $line;
    }
    if ($rowLocks && microtime(true) - $started > 20) {
        $wrong[] = 'the writes towards each other stood still for ' . round(microtime(true) - $started) . ' s';
    }
    storageViewExpect($wrong === [], count($wrong) . " wrong:\n  " . implode("\n  ", $wrong) . "\nall:\n  " . implode("\n  ", $seen));

    return '  ' . implode("\n  ", $seen);
}
