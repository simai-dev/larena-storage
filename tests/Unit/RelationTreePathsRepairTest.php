<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/record-relation-schema.php';

use Illuminate\Database\Schema\Blueprint;
use Larena\Storage\Enums\RelationDeletePolicy;
use Larena\Storage\Runtime\DatabaseRecordRelations;
use Larena\Storage\Runtime\RelationTreePaths;

/*
 * The paths of a tree made again of its edges: what is wrong is written, what is right is not, what cannot be told is
 * left and named; the size of a batch changes nothing, and a second run finds nothing to do.
 */
foreach ([1, 2, 500] as $batch) {
    $connection = larena_storage_relation_connection();
    $connection->getSchemaBuilder()->create('larena_storage_records', static function (Blueprint $table): void {
        $table->string('record_id', 39)->primary();
    });
    $relations = new DatabaseRecordRelations($connection);
    $tree = larena_storage_tree_descriptor(RelationDeletePolicy::Detach);
    $edges = ['a' => 'top', 'b' => 'a', 'c' => 'b', 'd' => 'c', 'side' => 'top', 'x' => 'gone', 'y' => 'x', 'r1' => 'top', 'r2' => 'r1', 'f' => 'top', 'fc' => 'f', 'back' => 'f'];
    foreach ($edges as $child => $parent) {
        $relations->define($tree, 'site.pages', $child, $parent, 'actor:a');
    }
    $relations->move('site_tree_parent', 'f', null, 'actor:a');
    $relations->deleteRecord('site_tree_parent', 'f', 'actor:a');
    foreach (['top', 'gone', ...array_keys($edges)] as $id) {
        if ($id !== 'gone' && $id !== 'f') {
            $connection->table('larena_storage_records')->insert(['record_id' => $id]);
        }
    }
    $table = static fn () => $connection->table(DatabaseRecordRelations::TABLE);
    // As they were written before: below a placed record the old paths; a circle; a record moved after it was detached.
    $table()->where('from_record_id', 'b')->update(['path' => 'a/b', 'depth' => 2]);
    $table()->where('from_record_id', 'c')->update(['path' => 'b/c', 'depth' => 2]);
    $table()->where('from_record_id', 'd')->update(['depth' => 9]);
    $table()->where('from_record_id', 'y')->update(['path' => 'x/y']);
    $table()->where('from_record_id', 'r1')->update(['to_record_id' => 'r2', 'path' => 'r2/r1']);
    $table()->where('from_record_id', 'back')->update(['to_record_id' => 'side', 'path' => 'top/side/back', 'depth' => 3]);
    $table()->update(['updated_at' => '2026-01-01 00:00:00']);
    $rows = static function () use ($table): array {
        $rows = [];
        foreach ($table()->orderBy('from_record_id')->get() as $row) {
            $rows[$row->from_record_id] = $row->path . ' ' . $row->depth . ' ' . $row->status . ($row->updated_at === '2026-01-01 00:00:00' ? '' : ' *');
        }

        return $rows;
    };
    $heard = [];
    $report = (new RelationTreePaths($connection))->repair($batch, static function (string $key, string $schema, array $ids) use (&$heard): void {
        larena_storage_role_assert($key === 'site_tree_parent' && $schema === 'site.pages');
        $heard = [...$heard, ...$ids];
    });
    larena_storage_role_assert($rows() === [
        'a' => 'top/a 2 active', 'b' => 'top/a/b 3 active *', 'back' => 'top/side/back 3 active *', 'c' => 'top/a/b/c 4 active *', 'd' => 'top/a/b/c/d 5 active *',
        'fc' => 'fc 1 detached', 'r1' => 'r2/r1 2 active', 'r2' => 'top/r1/r2 3 active', 'side' => 'top/side 2 active', 'x' => 'gone/x 2 active', 'y' => 'x/y 3 active',
    ], 'batch ' . $batch . ': ' . json_encode($rows()));
    larena_storage_role_assert($report === ['rewritten' => 4, 'circle' => ['r1', 'r2'], 'too_deep' => [], 'parent_missing' => ['x', 'y']], json_encode($report));
    sort($heard);
    larena_storage_role_assert($heard === ['b', 'back', 'c', 'd']);

    $before = $rows();
    $again = (new RelationTreePaths($connection))->repair($batch, static fn () => throw new RuntimeException('nothing to say'));
    larena_storage_role_assert($again['rewritten'] === 0 && $rows() === $before, 'a second run writes nothing');
}

echo "RelationTreePathsRepairTest passed.\n";
