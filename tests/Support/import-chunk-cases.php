<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Schema;
use Larena\Admin\Contracts\RecordFilterOptionsGateway;
use Larena\Queue\Contracts\QueueClock;
use Larena\Queue\Data\QueueJobSnapshot;
use Larena\Queue\Enums\JobStatus;
use Larena\Queue\Runtime\DurableQueueDispatcher;
use Larena\Queue\Runtime\DurableQueueWorker;
use Larena\Queue\Runtime\JobTypeRegistry;
use Larena\Queue\Runtime\QueueControlService;
use Larena\Queue\Storage\DatabaseQueueStore;
use Larena\Setting\Persistence\DatabaseSettingValueRepository;
use Larena\Setting\Persistence\DatabaseViewSettingsStore;
use Larena\Storage\Admin\Contracts\StorageSectionScope;
use Larena\Storage\Admin\Contracts\StorageWorkbenchGateway;
use Larena\Storage\Admin\StorageBackgroundJobs;
use Larena\Storage\Admin\StorageCsvExportRows;
use Larena\Storage\Admin\StorageCsvImport;
use Larena\Storage\Admin\StorageExportJobHandler;
use Larena\Storage\Admin\StorageExportReach;
use Larena\Storage\Admin\StorageImportJobHandler;
use Larena\Storage\Admin\StorageImportPlanJobHandler;
use Larena\Storage\Admin\StorageJobFiles;
use Larena\Storage\Admin\StorageJobLedger;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\View\StorageViewDdl;

require_once __DIR__ . '/record-reference-race-cases.php';

/*
 * A chunk of a file's rows is written whole or not at all (StorageImportJobHandler), on the real queue and the real
 * workbench: whatever the database does to the chunk, every row of the file is written once and counted, or named among
 * the errors, and the worker's connection is left outside any transaction. A row that is right is never named.
 */
const IMPORT_CHUNK_TICKETS = 'workbench.tickets';

/** Everybody may read the list here. */
final class ImportChunkRight implements \Larena\Access\Contracts\ActorOperationAuthorizer
{
    public function assertAllowed(string $actor, string $operation): void
    {
    }
}

final class ImportChunkClock implements QueueClock
{
    private DateTimeImmutable $value;

    public function __construct()
    {
        $this->value = new DateTimeImmutable('2026-12-23T10:00:00Z');
    }

    public function now(): DateTimeImmutable
    {
        return $this->value;
    }

    public function advance(int $seconds): void
    {
        $this->value = $this->value->modify('+' . $seconds . ' seconds');
    }
}

/** The section, its scope and the record form's choices, for one person who may do everything. */
final class ImportChunkSection implements StorageWorkbenchGateway, StorageSectionScope, RecordFilterOptionsGateway
{
    public function snapshot(string $actor, ?string $requestedScope, array $query = []): array
    {
        return ['status' => 'ok', 'selected_structure' => ['structure_id' => $query['structure_id'] ?? null],
            'permissions' => ['record.create' => true, 'record.update' => true]];
    }

    public function dispatch(string $actor, ?string $requestedScope, string $action, array $payload): array
    {
        throw new RuntimeException('not_used');
    }

    public function scopeForActor(string $actor): string
    {
        return SCHEMA_RACE_SCOPE;
    }

    public function fileBelongsToScope(string $logicalRef, string $scopeRef): bool
    {
        return false;
    }

    public function page(string $actorRef, string $scopeRef, string $structureId, string $fieldKey, ?string $cursor, int $limit, array $selectedValues): array
    {
        return ['items' => [], 'next_cursor' => null, 'searchable' => false,
            'selected' => array_map(static fn (string $id): array => ['value' => $id, 'label' => $id], $selectedValues)];
    }
}

/** A failure the database is to answer a statement with: after $skip such statements, and again after as many, $times in all. */
final class ImportChunkFault
{
    private int $passed = 0;

    public function __construct(private readonly string $statement, private readonly int $skip, private int $times, private readonly string $kind)
    {
    }

    public function met(): bool
    {
        return $this->times === 0;
    }

    /** @param array<array-key, mixed> $bindings */
    public function strike(string $sql, array $bindings, Connection $connection): void
    {
        if ($this->times === 0 || preg_match($this->statement, $sql) !== 1 || $this->passed++ < $this->skip) {
            return;
        }
        $this->passed = 0;
        $this->times--;
        [$state, $code, $words] = match ($this->kind) {
            'deadlock' => ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'],
            'timeout' => ['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'],
            'too long' => ['22001', 1406, 'Data too long for column'],
            default => throw new RuntimeException('unknown failure ' . $this->kind),
        };
        if ($this->kind === 'deadlock' && $connection->getPdo()->inTransaction()) {
            $connection->getPdo()->rollBack();
        }
        $failure = new PDOException('SQLSTATE[' . $state . ']: ' . $code . ' ' . $words);
        $failure->errorInfo = [$state, $code, $words];
        throw new QueryException('test', $sql, $bindings, $failure);
    }
}

/** One process's queue, import and workbench over a connection. */
final class ImportChunkWorld
{
    public readonly ImportChunkClock $clock;
    public readonly DurableQueueWorker $worker;
    public readonly StorageBackgroundJobs $jobs;
    public readonly StorageJobLedger $ledger;
    /** @var array<string, mixed> */
    public readonly array $on;
    private readonly StorageCsvImport $import;
    private readonly StorageJobFiles $files;

    public function __construct(public readonly Connection $connection, StorageViewDdl $ddl, string $folder)
    {
        $this->on = storageViewRuntime($connection, $ddl, SCHEMA_RACE_ACTOR, SCHEMA_RACE_SCOPE);
        $section = new ImportChunkSection();
        $this->clock = new ImportChunkClock();
        $this->ledger = new StorageJobLedger(new DatabaseSettingValueRepository($connection));
        $this->files = new StorageJobFiles($folder);
        $this->import = new StorageCsvImport($this->on['workbench'], $section, $connection, null, $section);
        $registry = new JobTypeRegistry();
        $store = new DatabaseQueueStore($connection);
        StorageBackgroundJobs::register($registry,
            new StorageImportJobHandler($this->import, $section, $section, $this->ledger, $this->files, $connection),
            new StorageExportJobHandler($section, $section, $this->ledger, $this->files, new StorageCsvExportRows(), new StorageExportReach(new ImportChunkRight())),
            new StorageImportPlanJobHandler($this->import, $section, $section, $this->ledger, $this->files));
        $this->jobs = new StorageBackgroundJobs($this->ledger, $this->files, new DurableQueueDispatcher($registry, $store, $this->clock),
            new QueueControlService($store, $this->clock), $registry);
        $this->worker = new DurableQueueWorker($registry, $store, $this->clock);
    }

    /** Queues a file of rows [ID or empty, name, the ticket named next or empty]; returns the job's reference. */
    public function queue(array $rows): string
    {
        $csv = "ID;Name;Next\n" . implode('', array_map(static fn (array $row): string => implode(';', $row) . "\n", $rows));
        $plan = $this->import->plan(SCHEMA_RACE_ACTOR, IMPORT_CHUNK_TICKETS, $csv, ['record.create' => true, 'record.update' => true]);
        storageViewExpect($plan['errors'] === [] && $plan['counts']['create'] + $plan['counts']['update'] === count($rows), 'the file is not planned: ' . json_encode($plan));
        $token = bin2hex(random_bytes(16));
        $this->files->keepUpload(SCHEMA_RACE_ACTOR, $token, $csv);
        $ref = $this->jobs->startImport(SCHEMA_RACE_ACTOR, SCHEMA_RACE_SCOPE, IMPORT_CHUNK_TICKETS, $token, $plan['digest'], count($rows));
        storageViewExpect(is_string($ref), 'the import is not queued');

        return $ref;
    }

    /** Runs the queue as a worker does, the retries included. @return list<string> what each run ended with */
    public function work(int $most = 6): array
    {
        $ends = [];
        while (count($ends) < $most) {
            $job = $this->worker->runNext('worker-' . getmypid());
            if (!$job instanceof QueueJobSnapshot) {
                break;
            }
            $ends[] = $job->status->value;
            if ($job->status !== JobStatus::Retrying) {
                break;
            }
            $this->clock->advance(60);
        }

        return $ends;
    }

    public function ticket(string $name): string
    {
        return $this->on['workbench']->createRecord(SCHEMA_RACE_SCOPE, IMPORT_CHUNK_TICKETS, ['name' => $name], SCHEMA_RACE_ACTOR)->recordId;
    }

    /**
     * Every version written, by its name: the records it is a version of. The values are read as JSON, not as text: MySQL
     * keeps a JSON column in a spelling of its own.
     *
     * @return array<array-key, list<string>>
     */
    public function written(): array
    {
        $written = [];
        foreach ($this->connection->table('larena_storage_record_versions')->orderBy('id')->get(['record_id', 'values_json']) as $row) {
            $values = json_decode((string) $row->values_json, true, 64, JSON_THROW_ON_ERROR);
            if (is_array($values) && is_string($values['name'] ?? null)) {
                $written[$values['name']][] = (string) $row->record_id;
            }
        }

        return $written;
    }

    /**
     * What is wrong with an import that has ended: with the rows of the database, its counts or the worker's connection.
     *
     * @param list<array{0: string, 1: string, 2: string}> $rows the file's
     * @param list<int> $refused the lines that are to be named, and no other
     * @return list<string>
     */
    public function wrong(array $rows, string $ref, array $refused = []): array
    {
        $wrong = [];
        if ($this->connection->transactionLevel() !== 0) {
            $wrong[] = 'the connection is left at transaction level ' . $this->connection->transactionLevel();
        }
        $progress = $this->ledger->progress(SCHEMA_RACE_ACTOR, $ref);
        $named = array_map(static fn (array $error): int => (int) $error['line'], $progress['errors'] ?? []);
        if ($named !== $refused) {
            $wrong[] = 'lines named: ' . json_encode($progress['errors'] ?? []) . ', to be named: ' . json_encode($refused);
        }
        $written = $this->written();
        $created = $updated = 0;
        foreach ($rows as $index => [$id, $name]) {
            $versions = count(array_filter($written[$name] ?? [], static fn (string $record): bool => $id === '' || $record === $id));
            $counted = !in_array($index + 2, $named, true);
            if ($versions !== ($counted ? 1 : 0)) {
                $wrong[] = 'line ' . ($index + 2) . ' (' . $name . ') is ' . ($counted ? 'counted' : 'named') . ' and written ' . $versions . ' times';
            }
            $created += $counted && $id === '' ? 1 : 0;
            $updated += $counted && $id !== '' ? 1 : 0;
        }
        $told = [$progress['phase'] ?? null, $progress['done'] ?? null, $progress['created'] ?? null, $progress['updated'] ?? null, $progress['failed'] ?? null];
        if ($told !== ['done', count($rows), $created, $updated, count($named)]) {
            $wrong[] = 'the import counts ' . json_encode($told);
        }

        return $wrong;
    }
}

function importChunkInstall(Connection $connection, StorageViewDdl $ddl, string $folder): ImportChunkWorld
{
    storageViewInstall($connection);
    (require __DIR__ . '/../../database/migrations/platform/2026_12_11_000001_create_larena_storage_record_keys_table.php')->up();
    DatabaseViewSettingsStore::createSchema($connection->getSchemaBuilder());
    Schema::swap($connection->getSchemaBuilder());
    $vendor = dirname(__DIR__, 2) . '/vendor/larena';
    foreach (['setting/database/migrations/2026_07_10_000006_create_larena_setting_values_table.php',
        'setting/database/migrations/2026_08_21_000007_add_revision_to_larena_setting_values_table.php'] as $file) {
        (require $vendor . '/' . $file)->up();
    }
    foreach (glob($vendor . '/queue/database/migrations/*.php') ?: [] as $file) {
        (require $file)->up();
    }
    $world = new ImportChunkWorld($connection, $ddl, $folder);
    $structure = $world->on['workbench']->createStructure(SCHEMA_RACE_SCOPE, ['structure_id' => IMPORT_CHUNK_TICKETS, 'label' => 'Обращения',
        'fields' => [storageViewField('name', 10, 'string')]], SCHEMA_RACE_ACTOR);
    $world->on['workbench']->updateStructure(SCHEMA_RACE_SCOPE, IMPORT_CHUNK_TICKETS, $structure->version, ['structure_id' => IMPORT_CHUNK_TICKETS, 'label' => 'Обращения',
        'fields' => [storageViewField('name', 10, 'string'), storageViewField('next', 20, 'record', ['target_structure_id' => IMPORT_CHUNK_TICKETS])]], SCHEMA_RACE_ACTOR);
    // The reading itself: a record nothing stood in the way of is found, once and by its own id. Else no case below says anything.
    $first = $world->ticket('Первое');
    storageViewExpect(($world->written()['Первое'] ?? []) === [$first], 'THE TEST READS WRONG: it does not find a record written without any collision');

    return $world;
}

/**
 * The database fails a write of the chunk, one connection: what MySQL does then is done to it, a deadlock has rolled the
 * whole transaction back, a wait for a lock that ran out has refused one statement.
 *
 * @param Closure(int): ImportChunkWorld $install a world of its own for each case
 */
function importChunkFailureCases(Closure $install): string
{
    $version = '/^insert into .larena_storage_record_versions./';
    $seen = [];
    $wrong = [];
    foreach ([
        // name => [the statement that fails, how many pass before, how many times it fails, what it is, runs of the job, lines named]
        'a deadlock in the middle of the chunk' => [$version, 4, 1, 'deadlock', ['completed'], []],
        'a deadlock while an existing record is written' => [$version, 2, 1, 'deadlock', ['completed'], []],
        'a deadlock while the history is shortened' => ['/^delete from .larena_storage_record_versions./', 0, 1, 'deadlock', ['completed'], []],
        'a wait for a lock that ran out' => [$version, 4, 1, 'timeout', ['completed'], []],
        'a wait that ran out while the history is shortened' => ['/^delete from .larena_storage_record_versions./', 0, 1, 'timeout', ['completed'], []],
        'a deadlock more often than the chunk is tried' => [$version, 4, 4, 'deadlock', ['retrying', 'completed'], []],
        'a value the database does not take' => [$version, 4, 1, 'too long', ['completed'], [6]],
    ] as $case => [$on, $skip, $times, $kind, $ends, $refused]) {
        $world = $install(count($seen));
        $first = $world->ticket('Есть ' . $case);
        $world->on['workbench']->updateRecord(SCHEMA_RACE_SCOPE, IMPORT_CHUNK_TICKETS, $first, 1, ['name' => 'Было ' . $case], SCHEMA_RACE_ACTOR);
        $rows = [];
        for ($i = 0; $i < 7; $i++) {
            $rows[] = $i === 2 ? [$first, 'Стало ' . $case, ''] : ['', $i . ' ' . $case, $first];
        }
        if (str_contains($on, 'delete')) {
            $world->connection->table('larena_storage_workbench_structures')->where('structure_id', IMPORT_CHUNK_TICKETS)->update(['history_keep' => 1]);
        }
        $ref = $world->queue($rows);
        $fault = new ImportChunkFault($on, $skip, $times, $kind);
        $world->connection->beforeExecuting($fault->strike(...));
        try {
            $said = $world->work();
        } catch (Throwable $failure) {
            $said = ['the worker died: ' . $failure->getMessage()];
        }
        $found = [...($fault->met() ? [] : ['the failure was not met']), ...($said === $ends ? [] : ['the runs ended ' . implode(', ', $said)]), ...$world->wrong($rows, $ref, $refused)];
        $seen[] = $case . ': ' . implode(', ', $said);
        foreach ($found as $line) {
            $wrong[] = $case . ': ' . $line;
        }
    }
    storageViewExpect($wrong === [], count($wrong) . " wrong:\n  " . implode("\n  ", $wrong) . "\nall:\n  " . implode("\n  ", $seen));

    return '  ' . implode("\n  ", $seen);
}

/**
 * Two workers and other writers at once, on a database with row locks.
 *
 * @param Closure(): Connection $connect
 * @param Closure(Connection): StorageViewDdl $ddl
 */
function importChunkRaceCases(Closure $connect, Closure $ddl, string $folder): string
{
    $world = importChunkInstall($connect(), $ddl($connect()), $folder);
    $seen = [];
    $wrong = [];
    $race = static function (array $jobs) use (&$world, $connect, $ddl, $folder): array {
        $world->connection->disconnect();
        $said = schemaRace($connect, $ddl, array_map(static fn (Closure $job): Closure =>
            static fn (array $of, string $marks, Connection $on): string => $job(new ImportChunkWorld($on, $ddl($on), $folder), $marks), $jobs));
        $connection = $connect();
        $world = new ImportChunkWorld($connection, $ddl($connection), $folder);

        return $said;
    };
    $work = static function (ImportChunkWorld $world): string {
        $said = implode(', ', $world->work());

        return $said . ($world->connection->transactionLevel() === 0 ? '' : ', left at transaction level ' . $world->connection->transactionLevel());
    };
    $afterFirstLock = static function (Connection $connection, Closure $then): void {
        $stopped = false;
        $connection->setEventDispatcher($events = new Dispatcher());
        $events->listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$stopped, $then): void {
            if (!$stopped && str_contains($query->sql, 'larena_storage_records') && preg_match('/(for update|for share|lock in share mode)$/', $query->sql) === 1) {
                $stopped = true;
                $then();
            }
        });
    };
    $judge = static function (string $case, array $said, array $expected, array $files) use (&$world, &$seen, &$wrong): void {
        $seen[] = $case . ': ' . implode(' + ', $said);
        if ($said !== $expected) {
            $wrong[] = $case . ': ended ' . implode(' + ', $said);
        }
        foreach ($files as $index => [$rows, $ref]) {
            foreach ($world->wrong($rows, $ref) as $line) {
                $wrong[] = $case . ', file ' . ($index + 1) . ': ' . $line;
            }
        }
    };

    // 1. Two files at once: each names the record the other one changes, so their chunks wait for each other. Every row of
    //    both is right, and none stands in the way of another once a chunk is written.
    foreach ([1, 2, 3] as $round) {
        [$one, $two] = [$world->ticket('Одно ' . $round), $world->ticket('Другое ' . $round)];
        $file = static function (string $who, string $names, string $changes) use ($round): array {
            $rows = [];
            for ($i = 0; $i < 9; $i++) {
                $rows[] = $i === 5 ? [$changes, 'Правка ' . $who . ' ' . $round, ''] : ['', 'Файл ' . $who . ' ' . $round . ' строка ' . $i . '.', $names];
            }

            return $rows;
        };
        $files = [];
        foreach ([$file('А', $one, $two), $file('Б', $two, $one)] as $rows) {
            $files[] = [$rows, $world->queue($rows)];
        }
        $said = $race([
            static function (ImportChunkWorld $world, string $marks) use ($work, $afterFirstLock): string {
                $afterFirstLock($world->connection, static function () use ($marks): void {
                    touch($marks . '/one');
                    schemaRaceAwait($marks, 'two');
                });

                return $work($world);
            },
            static function (ImportChunkWorld $world, string $marks) use ($work, $afterFirstLock): string {
                schemaRaceAwait($marks, 'one');
                $afterFirstLock($world->connection, static fn () => touch($marks . '/two'));

                return $work($world);
            },
        ]);
        $judge('two files towards each other, ' . $round, $said, ['completed', 'completed'], $files);
    }

    // 2. Somebody holds the named record longer than the database waits: once let go, the rows are written.
    $named = $world->ticket('Занятое');
    $rows = [];
    for ($i = 0; $i < 6; $i++) {
        $rows[] = ['', 'Ждёт строка ' . $i . '.', $i < 3 ? '' : $named];
    }
    $ref = $world->queue($rows);
    $said = $race([
        static function (ImportChunkWorld $world, string $marks) use ($work): string {
            $world->connection->statement('set session innodb_lock_wait_timeout = 1');
            schemaRaceAwait($marks, 'held');

            return $work($world);
        },
        static function (ImportChunkWorld $world, string $marks) use ($named): string {
            $world->connection->transaction(static function () use ($world, $marks, $named): void {
                $world->connection->table('larena_storage_records')->where('record_id', $named)->lockForUpdate()->first();
                touch($marks . '/held');
                usleep(1700000);
            });

            return 'let go';
        },
    ]);
    $judge('a named record held longer than the database waits', $said, ['completed', 'let go'], [[$rows, $ref]]);

    // 3. How long a chunk keeps the records its rows name: a popular record is changed again and again while a file that
    //    names it in every row is written.
    $popular = $world->ticket('Популярное');
    $rows = [];
    for ($i = 0; $i < 1000; $i++) {
        $rows[] = ['', 'Много строка ' . $i . '.', $popular];
    }
    $ref = $world->queue($rows);
    $said = $race([
        static function (ImportChunkWorld $world, string $marks) use ($work): string {
            schemaRaceAwait($marks, 'ready');
            $started = microtime(true);
            $said = $work($world);
            touch($marks . '/finished');

            return $said . '|' . round((microtime(true) - $started) * 1000);
        },
        static function (ImportChunkWorld $world, string $marks) use ($popular): string {
            touch($marks . '/ready');
            $waited = [];
            $refused = 0;
            while (!is_file($marks . '/finished') && count($waited) < 5000) {
                $revision = (int) $world->connection->table('larena_storage_records')->where('record_id', $popular)->value('current_revision');
                $started = microtime(true);
                try {
                    $world->on['workbench']->updateRecord(SCHEMA_RACE_SCOPE, IMPORT_CHUNK_TICKETS, $popular, $revision, ['name' => 'Популярное ' . $revision], SCHEMA_RACE_ACTOR);
                } catch (StorageRejected) {
                    $refused++;
                }
                $waited[] = (microtime(true) - $started) * 1000;
                usleep(20000);
                clearstatcache();
            }
            sort($waited);

            return count($waited) . ' (отказано ' . $refused . ')|' . round($waited[intdiv(count($waited), 2)]) . '|' . round($waited[count($waited) - 1]);
        },
    ]);
    [$ended, $took] = explode('|', $said[0]) + [1 => '?'];
    [$changes, $usual, $longest] = explode('|', $said[1]) + [1 => '?', 2 => '?'];
    // The chunk may meet a change more often than it is tried: the queue then runs the job again.
    $judge('a popular record', [$ended], [str_ends_with($ended, 'completed') ? $ended : 'completed'], [[$rows, $ref]]);
    $seen[] = 'ЗАМЕР: порция ' . StorageImportJobHandler::CHUNK . ' строк, 1000 строк за ' . $took . ' мс; правок популярной записи ' . $changes
        . ', обычно ' . $usual . ' мс, дольше всего ' . $longest . ' мс';
    // How long a change waits is measured, not judged: it follows the machine's load.
    storageViewExpect($wrong === [], count($wrong) . " wrong:\n  " . implode("\n  ", $wrong) . "\nall:\n  " . implode("\n  ", $seen));

    return '  ' . implode("\n  ", $seen);
}

/** Runs $cases with a private folder for the jobs' files, removed afterwards. @param Closure(string): string $cases */
function importChunkFolder(Closure $cases): string
{
    $folder = sys_get_temp_dir() . '/larena-import-chunk-' . bin2hex(random_bytes(6));
    mkdir($folder, 0700);
    try {
        return $cases($folder);
    } finally {
        $left = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($left as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($folder);
    }
}
