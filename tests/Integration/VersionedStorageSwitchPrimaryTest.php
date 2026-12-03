<?php

declare(strict_types=1);

use Larena\Storage\Contracts\StorageRecordVersionRef;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StoragePersistenceFailed;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\VersionedStorage;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * B2 (larena-server-registration#22): «one main» among the records of a group (the main legal entity of a client)
 * moves in one transaction, both revisions checked. Two requests that read the same state: the second, its revisions
 * stale, gets a conflict; the group never has two main records. The race is run for real too: two processes on one
 * SQLite database switch the same group at once.
 */

$path = versionedStorageFixtureTempPath('larena-storage-primary-');
$expect = versionedStorageFixtureExpect(...);

/** @return list<string> the ids of the group's main records, read from the current versions */
function switchPrimaryMains(Illuminate\Database\Connection $connection, string $client): array
{
    $mains = [];
    foreach ($connection->table('larena_storage_records as h')
        ->join('larena_storage_record_versions as v', static function ($join): void {
            $join->on('v.schema_id', '=', 'h.schema_id')->on('v.record_id', '=', 'h.record_id')->on('v.revision', '=', 'h.current_revision');
        })
        ->where('h.schema_id', 'registration.legal_entity')
        ->orderBy('h.record_id')
        ->get(['h.record_id', 'v.values_json']) as $row) {
        $values = json_decode((string) $row->values_json, true, 512, JSON_THROW_ON_ERROR);
        if (($values['client'] ?? null) === $client && ($values['is_main'] ?? null) === true) {
            $mains[] = (string) $row->record_id;
        }
    }

    return $mains;
}

function switchPrimaryHead(Illuminate\Database\Connection $connection, string $recordId): StorageRecordVersionRef
{
    return new StorageRecordVersionRef('registration.legal_entity', $recordId, (int) $connection->table('larena_storage_records')->where('record_id', $recordId)->value('current_revision'));
}

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    $audit = new VersionedStorageFixtureAuditSink();
    $authorizer = new VersionedStorageFixtureAuthorizer();
    $storage = versionedStorageFixtureStorage($connection, $authorizer, $audit);

    $schema = $storage->registerSchemaVersion([
        'schema_id' => 'registration.legal_entity',
        'owner_package' => 'larena/registration',
        'fields' => [
            ['key' => 'client', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'admin', 'constraints' => []],
            ['key' => 'name', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'admin', 'constraints' => []],
            ['key' => 'is_main', 'type' => 'boolean', 'type_version' => 1, 'required' => true, 'visibility' => 'admin', 'constraints' => []],
        ],
    ], null, 'user:1')->ref;
    $entity = static fn (string $owner, string $client, string $name, bool $main): StorageRecordVersionRef => $storage->create($owner, $schema, ['client' => $client, 'name' => $name, 'is_main' => $main], 'user:1')->ref();
    $a = $entity('le:a', 'client-1', 'ООО Альфа', true);
    $b = $entity('le:b', 'client-1', 'ООО Бета', false);
    $c = $entity('le:c', 'client-1', 'ООО Гамма', false);
    // Another client's main entity is another group: it is never touched nor counted.
    $other = $entity('le:z', 'client-2', 'ООО Зета', true);

    // A → B: both written, with the reason, in one go.
    $audit->events = [];
    $written = $storage->switchPrimary($schema, 'is_main', $a, $b, 'user:1', groupField: 'client', reason: 'Сменилось основное юрлицо');
    $expect(count($written) === 2 && $written[0]->ref()->recordId === $a->recordId && $written[1]->ref()->recordId === $b->recordId, 'the switch answers the old main, then the new');
    $expect($written[0]->version->values['is_main'] === false && $written[1]->version->values['is_main'] === true, 'the flags moved');
    $expect($written[0]->version->values['name'] === 'ООО Альфа' && $written[1]->version->values['name'] === 'ООО Бета', 'the other values stay');
    $expect(switchPrimaryMains($connection, 'client-1') === [$b->recordId], 'B is the only main');
    $expect(switchPrimaryMains($connection, 'client-2') === [$other->recordId], 'the other client keeps its main');
    $updates = $audit->ofType('storage.record.updated');
    $expect(count($updates) === 2 && $updates[0]->payload['reason'] === 'Сменилось основное юрлицо' && $updates[1]->payload['reason'] === 'Сменилось основное юрлицо', 'each write is audited with the reason');
    $expect(in_array('storage.record.update', $authorizer->asked, true), 'the switch asks storage.record.update');

    // Two requests read the same state (B main): the first moves it to C, the second (to A) comes with stale revisions.
    $bNow = switchPrimaryHead($connection, $b->recordId);
    $cNow = switchPrimaryHead($connection, $c->recordId);
    $aNow = switchPrimaryHead($connection, $a->recordId);
    $storage->switchPrimary($schema, 'is_main', $bNow, $cNow, 'user:1', groupField: 'client');
    $versions = $connection->table('larena_storage_record_versions')->count();
    try {
        $storage->switchPrimary($schema, 'is_main', $bNow, $aNow, 'user:2', groupField: 'client');
        throw new RuntimeException('a switch with a stale revision was written');
    } catch (StorageConflict $exception) {
        $expect($exception->reasonCode === 'storage_record_revision_conflict', 'a stale switch is storage_record_revision_conflict');
    }
    $expect($connection->table('larena_storage_record_versions')->count() === $versions, 'a refused switch wrote nothing');
    $expect(switchPrimaryMains($connection, 'client-1') === [$c->recordId], 'still one main after the stale switch');

    // Fresh revisions but the wrong «from»: A is not the main one, so nothing is written.
    try {
        $storage->switchPrimary($schema, 'is_main', switchPrimaryHead($connection, $a->recordId), switchPrimaryHead($connection, $b->recordId), 'user:1', groupField: 'client');
        throw new RuntimeException('a switch from a record that is not the main one was written');
    } catch (StorageConflict $exception) {
        $expect($exception->reasonCode === 'storage_record_primary_conflict', 'a wrong «from» is storage_record_primary_conflict');
    }
    // No «from» while the group has a main one.
    try {
        $storage->switchPrimary($schema, 'is_main', null, switchPrimaryHead($connection, $b->recordId), 'user:1', groupField: 'client');
        throw new RuntimeException('a first main was set while the group had one');
    } catch (StorageConflict $exception) {
        $expect($exception->reasonCode === 'storage_record_primary_conflict', 'a first main over an existing one is a conflict');
    }
    $expect(switchPrimaryMains($connection, 'client-1') === [$c->recordId], 'still one main after the refused switches');

    // A group with no main one gets its first.
    $d = $entity('le:d', 'client-3', 'ООО Дельта', false);
    $e = $entity('le:e', 'client-3', 'ООО Эпсилон', false);
    $first = $storage->switchPrimary($schema, 'is_main', null, $d, 'user:1', groupField: 'client');
    $expect(count($first) === 1 && switchPrimaryMains($connection, 'client-3') === [$d->recordId], 'a group gets its first main');

    // Bad calls are refused before anything is written.
    foreach ([
        'storage_record_primary_invalid' => static fn () => $storage->switchPrimary($schema, 'name', switchPrimaryHead($connection, $d->recordId), switchPrimaryHead($connection, $e->recordId), 'user:1', groupField: 'client'),
        'storage_record_primary_invalid ' => static fn () => $storage->switchPrimary($schema, 'is_main', switchPrimaryHead($connection, $d->recordId), switchPrimaryHead($connection, $d->recordId), 'user:1', groupField: 'client'),
        'storage_record_primary_invalid  ' => static fn () => $storage->switchPrimary($schema, 'is_main', switchPrimaryHead($connection, $d->recordId), switchPrimaryHead($connection, $e->recordId), 'user:1', groupField: 'missing'),
        'storage_record_primary_invalid   ' => static fn () => $storage->switchPrimary($schema, 'is_main', switchPrimaryHead($connection, $c->recordId), switchPrimaryHead($connection, $e->recordId), 'user:1', groupField: 'client'),
        'storage_record_reason_invalid' => static fn () => $storage->switchPrimary($schema, 'is_main', switchPrimaryHead($connection, $d->recordId), switchPrimaryHead($connection, $e->recordId), 'user:1', groupField: 'client', reason: ' '),
    ] as $code => $call) {
        try {
            $call();
            throw new RuntimeException('refused call was written: ' . trim($code));
        } catch (StorageRejected $exception) {
            $expect($exception->reasonCode === trim($code), 'expected ' . trim($code) . ', got ' . $exception->reasonCode);
        }
    }
    $expect(switchPrimaryMains($connection, 'client-3') === [$d->recordId], 'refused calls changed nothing');

    // Without the right nothing is written.
    $denied = versionedStorageFixtureStorage($connection, new VersionedStorageFixtureAuthorizer(['storage.record.read']));
    try {
        $denied->switchPrimary($schema, 'is_main', switchPrimaryHead($connection, $d->recordId), switchPrimaryHead($connection, $e->recordId), 'user:9', groupField: 'client');
        throw new RuntimeException('a switch without storage.record.update was written');
    } catch (Larena\Access\Exceptions\AccessMutationRejected) {
    }

    // Audit refuses the second write: the first is undone with it.
    $failing = versionedStorageFixtureStorage($connection, audit: new VersionedStorageFixtureAuditSink(refusedWrite: 2));
    $versions = $connection->table('larena_storage_record_versions')->count();
    try {
        $failing->switchPrimary($schema, 'is_main', switchPrimaryHead($connection, $d->recordId), switchPrimaryHead($connection, $e->recordId), 'user:1', groupField: 'client');
        throw new RuntimeException('a switch whose second Audit event failed was written');
    } catch (StoragePersistenceFailed) {
    }
    $expect($connection->table('larena_storage_record_versions')->count() === $versions && switchPrimaryMains($connection, 'client-3') === [$d->recordId], 'a refused Audit event undid the whole switch');

    // The race for real: processes switch the same group at once, each from the state they all read.
    $race = 'not run (no pcntl)';
    if (function_exists('pcntl_fork')) {
        $from = switchPrimaryHead($connection, $c->recordId);
        $targets = [switchPrimaryHead($connection, $a->recordId), switchPrimaryHead($connection, $b->recordId)];
        $connection->disconnect();
        $children = [];
        $results = [];
        foreach ($targets as $index => $target) {
            $resultFile = $path . '.race-' . $index;
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('fork failed');
            }
            if ($pid === 0) {
                $outcome = 'error';
                try {
                    $child = versionedStorageFixtureConnection($path);
                    $child->getPdo()->exec('PRAGMA busy_timeout = 5000');
                    usleep(20000);
                    versionedStorageFixtureStorage($child)->switchPrimary($schema, 'is_main', $from, $target, 'user:race-' . $index, groupField: 'client');
                    $outcome = 'written';
                } catch (StorageConflict $exception) {
                    $outcome = 'conflict:' . $exception->reasonCode;
                } catch (Throwable $exception) {
                    $outcome = 'error:' . get_class($exception) . ':' . $exception->getMessage();
                }
                file_put_contents($resultFile, $outcome);
                exit(0);
            }
            $children[$pid] = $resultFile;
        }
        foreach ($children as $pid => $resultFile) {
            pcntl_waitpid($pid, $status);
            $results[] = (string) @file_get_contents($resultFile);
            @unlink($resultFile);
        }
        $connection->reconnect();
        sort($results);
        $expect(count(array_filter($results, static fn (string $r): bool => $r === 'written')) === 1, 'exactly one racing switch is written: ' . implode(', ', $results));
        $expect(count(array_filter($results, static fn (string $r): bool => str_starts_with($r, 'conflict:'))) === 1, 'the other racing switch is a conflict: ' . implode(', ', $results));
        $mains = switchPrimaryMains($connection, 'client-1');
        $expect(count($mains) === 1 && in_array($mains[0], [$a->recordId, $b->recordId], true), 'after the race the group has one main');
        $race = implode(', ', $results);
    }

    echo 'VersionedStorageSwitchPrimaryTest passed; race of two processes: ' . $race . ".\n";
} finally {
    @unlink($path);
}
