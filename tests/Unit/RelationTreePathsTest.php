<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/record-relation-schema.php';

use Larena\Storage\Contracts\StorageSecurityEvent;
use Larena\Storage\Contracts\StorageSecurityEventSink;
use Larena\Storage\Enums\RelationDeletePolicy;
use Larena\Storage\Exceptions\RelationRejected;
use Larena\Storage\Runtime\DatabaseRecordRelations;

/*
 * A record of the top level that already has records under it is placed: every path below follows, whoever writes the
 * edge and in whatever order the edges come.
 */
$events = new class implements StorageSecurityEventSink {
    /** @var list<StorageSecurityEvent> */
    public array $all = [];

    /** @return list<list<string>|null> the records each event names as moved; what was heard is forgotten */
    public function moved(): array
    {
        $moved = [];
        foreach ($this->all as $event) {
            $ids = $event->payload['moved_record_ids'] ?? null;
            if (is_array($ids)) {
                sort($ids);
            }
            $moved[] = $ids;
        }
        $this->all = [];

        return $moved;
    }

    public function emit(StorageSecurityEvent $event): void
    {
        $this->all[] = $event;
    }
};
$connection = larena_storage_relation_connection();
$relations = new DatabaseRecordRelations($connection, null, $events);
$tree = larena_storage_tree_descriptor(RelationDeletePolicy::Detach);
$key = 'site_tree_parent';
$place = static function (string $child, string $parent) use (&$relations, &$tree): void {
    $relations->define($tree, 'site.pages', $child, $parent, 'actor:a');
};
$places = static function () use (&$connection): array {
    $rows = [];
    foreach ($connection->table(DatabaseRecordRelations::TABLE)->orderBy('from_record_id')->get() as $row) {
        $rows[(string) $row->from_record_id] = $row->path . ' ' . $row->depth;
    }

    return $rows;
};
$refused = static function (callable $call): ?string {
    try {
        $call();
    } catch (RelationRejected $refusal) {
        return $refusal->reasonCode;
    }

    return null;
};

// Three levels, written from the bottom up.
$place('d', 'c');
$place('c', 'b');
$place('b', 'a');
$place('aa', 'b');
$events->moved();
$place('a', 'top');
larena_storage_role_assert($places() === ['a' => 'top/a 2', 'aa' => 'top/a/b/aa 4', 'b' => 'top/a/b 3', 'c' => 'top/a/b/c 4', 'd' => 'top/a/b/c/d 5'],
    'every path under a placed record follows it: ' . json_encode($places()));
larena_storage_role_assert($events->moved() === [['a', 'aa', 'b', 'c', 'd']], 'one event names every record whose path changed');
$place('leaf', 'top');
larena_storage_role_assert($events->moved() === [null], 'a record with nothing under it moves nobody');

// A circle is refused by the edges: also where the stored paths do not know of it.
larena_storage_role_assert($refused(static fn () => $place('top', 'd')) === 'cycle_detected');
$connection->table(DatabaseRecordRelations::TABLE)->where('from_record_id', 'd')->update(['path' => 'c/d', 'depth' => 2]);
larena_storage_role_assert($refused(static fn () => $place('top', 'd')) === 'cycle_detected', 'an old path does not hide a circle from define');
larena_storage_role_assert($refused(static fn () => $relations->move($key, 'a', 'd', 'actor:a')) === 'cycle_detected', 'nor from move');
// An old path of the parent and of the records below does not pass on.
$place('e', 'd');
larena_storage_role_assert($places()['e'] === 'top/a/b/c/d/e 6', 'the path is made of the edges: ' . $places()['e']);
$relations->move($key, 'a', 'leaf', 'actor:a');
larena_storage_role_assert($places()['d'] === 'top/leaf/a/b/c/d 6', 'a move brings the whole branch: ' . $places()['d']);
$relations->move($key, 'a', null, 'actor:a');
larena_storage_role_assert($places()['d'] === 'a/b/c/d 4' && $places()['a'] === 'a 1');

// The depth limit refuses the whole write.
$deep = 'n0';
foreach (range(1, 30) as $level) {
    $place('n' . $level, $deep);
    $deep = 'n' . $level;
}
$before = $places();
$place('m1', 'm0');
larena_storage_role_assert($refused(static fn () => $place('n0', 'm1')) === 'depth_exceeded');
larena_storage_role_assert($places() === $before + ['m1' => 'm0/m1 2'] || array_diff_assoc($places(), $before) === ['m1' => 'm0/m1 2'], 'a refused place leaves every path as it was');

// A record detached from a deleted parent stands at the top; placed under another one it is there for every reader.
$relations->deleteRecord($key, 'a', 'actor:a');
$row = static fn (string $id): array => (array) $connection->table(DatabaseRecordRelations::TABLE)->where('from_record_id', $id)->first(['to_record_id', 'path', 'status']);
larena_storage_role_assert($row('b') === ['to_record_id' => 'b', 'path' => 'b', 'status' => 'detached'] && $places()['d'] === 'b/c/d 3', json_encode($row('b')));
$relations->move($key, 'b', 'leaf', 'actor:a');
larena_storage_role_assert($row('b') === ['to_record_id' => 'leaf', 'path' => 'top/leaf/b', 'status' => 'active'], 'a moved record is in the tree again: ' . json_encode($row('b')));
larena_storage_role_assert($relations->children($key, 'leaf')->count() === 1);

// A record at the top has no edge of its own: the policy of the tree holds for those under it all the same.
$connection = larena_storage_relation_connection();
$relations = new DatabaseRecordRelations($connection);
$tree = larena_storage_tree_descriptor(RelationDeletePolicy::Restrict);
$place('b', 'a');
$place('c', 'b');
larena_storage_role_assert($refused(static fn () => $relations->deleteRecord($key, 'a', 'actor:a')) === 'delete_restricted');
larena_storage_role_assert($places() === ['b' => 'a/b 2', 'c' => 'a/b/c 3']);
$connection = larena_storage_relation_connection();
$relations = new DatabaseRecordRelations($connection);
$tree = larena_storage_tree_descriptor(RelationDeletePolicy::Detach);
$place('b', 'a');
$place('c', 'b');
larena_storage_role_assert($relations->deleteRecord($key, 'a', 'actor:a')['detached'] === ['b']);
larena_storage_role_assert($places() === ['b' => 'b 1', 'c' => 'b/c 2'], json_encode($places()));

echo "RelationTreePathsTest passed.\n";
