<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Larena\Core\Runtime\DatabaseFailure;
use Larena\Storage\Contracts\RelationTargets;
use Larena\Storage\Exceptions\RelationRejected;
use Larena\Storage\Runtime\DatabaseRecordRelations;
use Larena\Storage\Runtime\RelationTreePaths;

require_once __DIR__ . '/record-relation-schema.php';
require_once __DIR__ . '/schema-related-race-cases.php';

/*
 * Two people change one tree at once, each in a process with a connection of its own. Whoever is first, and whether
 * the later one waits, is refused or is told the database is busy, every stored path is the one its edges make, and
 * no two records stand above each other.
 */

/** Every record is a page of one site; with targets the records are held as on a site. */
function relationTreePathsRelations(Connection $on): DatabaseRecordRelations
{
    return new DatabaseRecordRelations($on, new class implements RelationTargets {
        public function schemaOf(string $recordId): string
        {
            return 'site.pages';
        }

        public function scopeOf(string $recordId): string
        {
            return 'scope:main';
        }

        public function playsRole(string $schemaId, string $roleCode): bool
        {
            return true;
        }

        public function declaredRelations(string $recordId): ?array
        {
            return null;
        }
    });
}

/** @param Closure(): Connection $connect a new connection to the test's database, which is empty */
function relationTreePathsRaceCases(Closure $connect, int $rounds = 12): string
{
    $connection = $connect();
    larena_storage_relation_table($connection);
    $connection->getSchemaBuilder()->create('larena_storage_records', static function (Blueprint $table): void {
        $table->string('record_id', 39)->primary();
    });
    $tree = larena_storage_tree_descriptor();
    $define = static fn (string $child, string $parent): Closure => static fn (Connection $on) => relationTreePathsRelations($on)->define($tree, 'site.pages', $child, $parent, 'actor:a');
    $move = static fn (string $child, ?string $parent): Closure => static fn (Connection $on) => relationTreePathsRelations($on)->move('site_tree_parent', $child, $parent, 'actor:a');
    $repair = static fn (Connection $on) => (new RelationTreePaths($on))->repair(2);
    $cases = [
        // Two pages of the top level, each with a page below, put under each other.
        'define towards define' => [[['aa', 'a'], ['bb', 'b']], [$define('a', 'b'), $define('b', 'a')]],
        // The branch and the page above it are placed at once.
        'define under define' => [[['aa', 'a'], ['aaa', 'aa']], [$define('a', 'b'), $define('b', 'c')]],
        // The page the branch comes under moves meanwhile.
        'define under move' => [[['aa', 'a'], ['b', 'c']], [$define('a', 'b'), $move('b', 'd')]],
        // Both move: the page, and the one it comes under.
        'move under move' => [[['aa', 'a'], ['a', 'd'], ['b', 'c']], [$move('a', 'b'), $move('b', 'd')]],
        'move towards move' => [[['a', 'd'], ['aa', 'a'], ['b', 'c'], ['bb', 'b']], [$move('a', 'bb'), $move('b', 'aa')]],
        'the same page twice' => [[['aa', 'a'], ['a', 'd']], [$move('a', 'b'), $move('a', 'c')]],
        // One goes back to the top level with its branch, while somebody puts it elsewhere or does the same.
        'to the top and elsewhere' => [[['aa', 'a'], ['a', 'd']], [$move('a', null), $move('a', 'b')]],
        'to the top twice' => [[['aa', 'a'], ['a', 'd']], [$move('a', null), $move('a', null)]],
        // The page above goes to the top while the one below does.
        'to the top under the top' => [[['aa', 'a'], ['aaa', 'aa'], ['a', 'd']], [$move('a', null), $move('aa', null)]],
        // The paths are put right while a page moves.
        'repair and move' => [[['aa', 'a'], ['aaa', 'aa'], ['a', 'd']], [$repair, $move('a', 'b')]],
        // A page leaves the branch while the branch is placed.
        'define over move' => [[['aa', 'a'], ['aaa', 'aa']], [$define('a', 'b'), $move('aa', 'c')]],
    ];
    $said = [];
    foreach ($cases as $name => [$before, $jobs]) {
        for ($round = 0; $round < $rounds; ++$round) {
            $connection->table(DatabaseRecordRelations::TABLE)->delete();
            $connection->table('larena_storage_records')->delete();
            foreach (['a', 'aa', 'aaa', 'b', 'bb', 'c', 'd'] as $id) {
                $connection->table('larena_storage_records')->insert(['record_id' => $id]);
            }
            foreach ($before as [$child, $parent]) {
                $define($child, $parent)($connection);
            }
            $connection->disconnect();
            $answers = relationTreePathsRace($connect, $round % 2 === 0 ? $jobs : array_reverse($jobs));
            $connection = $connect();
            foreach ($answers as $answer) {
                larena_storage_role_assert(in_array($answer, ['written', 'busy', 'refused:cycle_detected', 'refused:tree_parent_changed'], true), $name . ': ' . $answer);
                $said[$name . ' ' . $answer] = ($said[$name . ' ' . $answer] ?? 0) + 1;
            }
            relationTreePathsRaceCheck($connection, $name);
        }
    }

    return implode("\n", array_map(static fn (string $answer, int $times): string => '  ' . $answer . ': ' . $times, array_keys($said), $said));
}

/** @param list<Closure(Connection): mixed> $jobs @return list<string> */
function relationTreePathsRace(Closure $connect, array $jobs): array
{
    $folder = sys_get_temp_dir() . '/larena-tree-race-' . bin2hex(random_bytes(6));
    mkdir($folder, 0700);
    $children = [];
    foreach ($jobs as $index => $job) {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('fork failed');
        }
        if ($pid === 0) {
            try {
                $on = $connect();
                $on->getPdo();
                // Whoever holds something first gives the other one time to come.
                $held = false;
                $on->setEventDispatcher($events = new Dispatcher());
                $events->listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$held): void {
                    if (!$held && ($query->connection->transactionLevel() > 0) && preg_match('/(for update|for share|lock in share mode)$/', $query->sql) === 1) {
                        $held = true;
                        usleep(30000);
                    }
                });
                touch($folder . '/ready-' . $index);
                schemaRaceAwait($folder, 'go');
                $job($on);
                $said = 'written';
            } catch (RelationRejected $refused) {
                $said = 'refused:' . $refused->reasonCode;
            } catch (Throwable $failure) {
                $said = DatabaseFailure::isBusy($failure) ? 'busy' : 'error:' . $failure::class;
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

/** Every stored path is the way up its edges. */
function relationTreePathsRaceCheck(Connection $connection, string $name): void
{
    $rows = $connection->table(DatabaseRecordRelations::TABLE)->get()->all();
    $parents = [];
    foreach ($rows as $row) {
        larena_storage_role_assert(!isset($parents[(string) $row->from_record_id]), $name . ': two places of ' . $row->from_record_id);
        $parents[(string) $row->from_record_id] = (string) $row->to_record_id;
    }
    // A record of the top level that was once below another one points at itself.
    $parents = array_filter($parents, static fn (string $parent, int|string $child): bool => $parent !== (string) $child, ARRAY_FILTER_USE_BOTH);
    foreach ($rows as $row) {
        $chain = [(string) $row->from_record_id];
        while (isset($parents[$chain[0]])) {
            larena_storage_role_assert(!in_array($parents[$chain[0]], $chain, true), $name . ': a circle ' . json_encode($parents));
            array_unshift($chain, $parents[$chain[0]]);
        }
        larena_storage_role_assert($row->path === implode('/', $chain) && (int) $row->depth === count($chain), $name . ': ' . $row->path . ' is not ' . implode('/', $chain) . ' ' . $row->depth);
    }
}
