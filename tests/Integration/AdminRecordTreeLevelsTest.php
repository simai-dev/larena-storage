<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\DatabaseAdminRecordTreeReader;

// A tree bigger than one tree() read (the admin's «Страницы» past the first 500, Сверка 1.7.58): a record past the
// limit with the records above it, a level a page at a time with which records have records under them, how many
// records the structure holds, a record's ancestors by its edge's path, and how many live records stand under a record. The rows are tree()'s: the current head,
// the values at the schema's current version; and a search anywhere in the tree, page №600 of a section included.

function tree_levels_expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class TreeLevelsRights implements ActorOperationAuthorizer
{
    /** @var list<string> */
    public array $asked = [];

    public function assertAllowed(string $actor, string $operation): void
    {
        $this->asked[] = $operation;
        if ($actor !== 'actor:admin') {
            throw new AccessMutationRejected('access_actor_forbidden');
        }
    }
}

$database = (string) tempnam(sys_get_temp_dir(), 'larena-storage-tree-levels-');
try {
    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => $database, 'prefix' => '']);
    $connection = $capsule->getConnection();
    $schema = $connection->getSchemaBuilder();
    // The columns the tree reads.
    $schema->create('larena_storage_schema_versions', static function (Blueprint $table): void {
        $table->string('schema_id');
        $table->integer('version');
        $table->text('definition');
    });
    $schema->create('larena_storage_records', static function (Blueprint $table): void {
        $table->string('schema_id');
        $table->string('record_id');
        $table->string('owner_ref');
        $table->integer('current_revision');
        $table->integer('current_schema_version');
        $table->string('created_at');
    });
    $schema->create('larena_storage_record_versions', static function (Blueprint $table): void {
        $table->string('schema_id');
        $table->string('record_id');
        $table->integer('revision');
        $table->text('values_json');
    });
    $schema->create('larena_storage_record_relations', static function (Blueprint $table): void {
        $table->increments('relation_id');
        $table->string('relation_key');
        $table->string('schema_id');
        $table->string('kind');
        $table->string('status');
        $table->string('from_record_id');
        $table->string('to_record_id');
        $table->integer('order_index');
        $table->string('tree_child_key')->nullable();
        $table->string('path', 2048)->nullable();
    });
    $connection->table('larena_storage_schema_versions')->insert(['schema_id' => 'site.pages', 'version' => 1, 'definition' => '{"fields":[]}']);

    // Home, «Docs» under it and 30 pages under «Docs», made one after another; each record's current head is revision 2
    // (revision 1 is an older title that must not be read). Another structure's records share nothing with these.
    $made = static function (int $n, string $id, ?string $parent, ?string $path = null, string $schemaId = 'site.pages', string $status = 'active') use ($connection): void {
        $connection->table('larena_storage_records')->insert(['schema_id' => $schemaId, 'record_id' => $id, 'owner_ref' => $schemaId . ':' . $id,
            'current_revision' => 2, 'current_schema_version' => 1, 'created_at' => sprintf('2026-12-07 10:%02d:%02d', intdiv($n, 60), $n % 60)]);
        foreach ([1 => 'Old ' . $id, 2 => 'Page ' . $id] as $revision => $title) {
            $connection->table('larena_storage_record_versions')->insert(['schema_id' => $schemaId, 'record_id' => $id, 'revision' => $revision,
                'values_json' => json_encode(['title' => $title, 'slug' => $id])]);
        }
        if ($parent !== null) {
            $connection->table('larena_storage_record_relations')->insert(['relation_key' => 'site_tree_parent', 'schema_id' => $schemaId, 'kind' => 'tree_parent',
                'status' => $status, 'from_record_id' => $id, 'to_record_id' => $parent, 'order_index' => $n, 'tree_child_key' => $id, 'path' => $path]);
        }
    };
    $made(1, 'home', null);
    $made(2, 'docs', 'home', 'home/docs');
    foreach (range(3, 32) as $n) {
        $made($n, sprintf('p%03d', $n), 'docs', sprintf('home/docs/p%03d', $n));
    }
    $made(33, 'about', null);
    $made(34, 'loose', 'docs', 'home/docs/loose', 'site.pages', 'detached');
    $made(35, 'elsewhere', 'home', null, 'other.schema');

    $rights = new TreeLevelsRights();
    $reader = new DatabaseAdminRecordTreeReader($connection, $rights);

    // A tree() of 20 stops at the limit; the structure says it holds more.
    tree_levels_expect(count($reader->tree('site.pages', 'site_tree_parent', 'actor:admin', 20)) === 20, 'a tree read of 20');
    tree_levels_expect($reader->countUpTo('site.pages', 'actor:admin', 21) === 21 && $reader->countUpTo('site.pages', 'actor:admin', 100) === 34, 'the structure holds 34 records');

    // (1) The record past the limit, by its id, with the records above it: the record first, the top last.
    $lineage = $reader->lineage('site.pages', 'site_tree_parent', 'actor:admin', 'p030');
    tree_levels_expect(array_column($lineage, 'record_id') === ['p030', 'docs', 'home'], 'the lineage of p030: ' . json_encode(array_column($lineage, 'record_id')));
    tree_levels_expect($lineage[0]['parent_record_id'] === 'docs' && $lineage[0]['order_index'] === 30 && $lineage[0]['revision'] === 2
        && $lineage[0]['values']['title'] === 'Page p030' && $lineage[0]['owner_ref'] === 'site.pages:p030' && $lineage[2]['parent_record_id'] === null,
        'the lineage rows are the current heads: ' . json_encode($lineage[0]));
    tree_levels_expect(array_column($reader->lineage('site.pages', 'site_tree_parent', 'actor:admin', 'loose'), 'record_id') === ['loose'], 'a detached record stands at the top');
    tree_levels_expect($reader->lineage('site.pages', 'site_tree_parent', 'actor:admin', 'nothing') === [] && $reader->lineage('site.pages', 'site_tree_parent', 'actor:admin', '') === []
        && $reader->lineage('site.pages', 'site_tree_parent', 'actor:admin', 'elsewhere') === [], 'a record not there, or of another structure, has no lineage');

    // (2) A level a page at a time: the top by id, a parent's children in sibling order, who has children.
    $top = $reader->level('site.pages', 'site_tree_parent', 'actor:admin', null, 0, 10);
    tree_levels_expect(array_column($top['rows'], 'record_id') === ['about', 'home', 'loose'] && $top['total'] === 3 && $top['has_children'] === ['home'],
        'the top level: ' . json_encode($top));
    $first = $reader->level('site.pages', 'site_tree_parent', 'actor:admin', 'docs', 0, 10);
    tree_levels_expect(array_column($first['rows'], 'record_id') === array_map(static fn (int $n): string => sprintf('p%03d', $n), range(3, 12)) && $first['total'] === 30
        && $first['has_children'] === [] && $first['rows'][0]['parent_record_id'] === 'docs' && $first['rows'][0]['order_index'] === 3, 'the first page under docs');
    $last = $reader->level('site.pages', 'site_tree_parent', 'actor:admin', 'docs', 25, 10);
    tree_levels_expect(array_column($last['rows'], 'record_id') === ['p028', 'p029', 'p030', 'p031', 'p032'], 'the last page under docs');
    $among = $reader->level('site.pages', 'site_tree_parent', 'actor:admin', 'docs', 0, 10, ['p007', 'p004', 'docs']);
    tree_levels_expect(array_column($among['rows'], 'record_id') === ['p004', 'p007'] && $among['total'] === 2, 'a level among some records');
    $under = $reader->level('site.pages', 'site_tree_parent', 'actor:admin', 'home', 0, 10);
    tree_levels_expect(array_column($under['rows'], 'record_id') === ['docs'] && $under['has_children'] === ['docs'], 'home holds docs, which has children');
    foreach ([[0, 0], [0, 2001], [-1, 10]] as [$offset, $limit]) {
        $refused = null;
        try {
            $reader->level('site.pages', 'site_tree_parent', 'actor:admin', null, $offset, $limit);
        } catch (StorageRejected $rejected) {
            $refused = $rejected->reasonCode;
        }
        tree_levels_expect($refused === 'storage_record_tree_limit_invalid', 'a level of ' . $limit . ' from ' . $offset . ' is refused');
    }

    // (3) A record's ancestors by its edge's path, top first; a detached edge has none.
    tree_levels_expect($reader->ancestorIds('site.pages', 'site_tree_parent', 'p030') === ['home', 'docs'], 'the ancestors of p030');
    tree_levels_expect($reader->ancestorIds('site.pages', 'site_tree_parent', 'home') === [] && $reader->ancestorIds('site.pages', 'site_tree_parent', 'loose') === [], 'no ancestors at the top');

    // (4) How many live records stand under a record, at any depth: an archived page (its current head says so, an
    // older revision did not) and a removed one (its record row gone, its edge left behind) are not counted, nor is a
    // detached edge, the record itself or another structure's record; a page under an archived one still is.
    $made(36, 'deep', 'p030', 'home/docs/p030/deep');
    $made(37, 'gone', 'p030', 'home/docs/p030/gone');
    $connection->table('larena_storage_records')->where('record_id', 'gone')->delete();
    $made(38, 'old', 'docs', 'home/docs/old');
    $connection->table('larena_storage_record_versions')->where('record_id', 'old')->where('revision', 2)
        ->update(['values_json' => json_encode(['title' => 'Page old', 'slug' => 'old', 'larena_record_state' => 'archived'])]);
    $connection->table('larena_storage_record_versions')->where('record_id', 'p031')->where('revision', 1)
        ->update(['values_json' => json_encode(['title' => 'Old p031', 'slug' => 'p031', 'larena_record_state' => 'archived'])]);
    $connection->table('larena_storage_record_versions')->where('record_id', 'p032')->where('revision', 2)
        ->update(['values_json' => json_encode(['title' => 'Page p032', 'slug' => 'p032', 'larena_record_state' => 'active'])]);
    $made(39, 'under-old', 'old', 'home/docs/old/under-old');
    tree_levels_expect($reader->liveCountBelow('site.pages', 'site_tree_parent', 'actor:admin', 'docs') === 32,
        'under docs: p003–p032, deep and under-old (not old, gone or loose): ' . $reader->liveCountBelow('site.pages', 'site_tree_parent', 'actor:admin', 'docs'));
    tree_levels_expect($reader->liveCountBelow('site.pages', 'site_tree_parent', 'actor:admin', 'home') === 33, 'under home: docs and the 32 under it');
    tree_levels_expect($reader->liveCountBelow('site.pages', 'site_tree_parent', 'actor:admin', 'p030') === 1, 'under p030: deep, not gone');
    tree_levels_expect($reader->liveCountBelow('site.pages', 'site_tree_parent', 'actor:admin', 'p003') === 0
        && $reader->liveCountBelow('site.pages', 'site_tree_parent', 'actor:admin', 'nothing') === 0
        && $reader->liveCountBelow('site.pages', 'site_tree_parent', 'actor:admin', '') === 0
        && $reader->liveCountBelow('other.schema', 'site_tree_parent', 'actor:admin', 'home') === 0, 'nothing live below a leaf, a record not there or another structure');

    // (5) A search anywhere in a tree past any tree() read: 600 pages under «Big», page №600 found by part of its title,
    // case aside; by its slug; the current head only (not an older revision's title); an archived page not found; a
    // page of another structure not found; page by page with whether more follow; % and _ are letters.
    $made(40, 'big', 'home', 'home/big');
    foreach (range(1, 600) as $n) {
        $id = sprintf('b%03d', $n);
        $connection->table('larena_storage_records')->insert(['schema_id' => 'site.pages', 'record_id' => $id, 'owner_ref' => 'site.pages:' . $id,
            'current_revision' => 1, 'current_schema_version' => 1, 'created_at' => sprintf('2026-12-07 11:%02d:%02d', intdiv($n, 60), $n % 60)]);
        $connection->table('larena_storage_record_versions')->insert(['schema_id' => 'site.pages', 'record_id' => $id, 'revision' => 1,
            'values_json' => json_encode(['title' => 'Article №' . $n . ($n === 600 ? ' Six_Hundred 100% пчёлка' : ''), 'slug' => 'article-' . $n])]);
        $connection->table('larena_storage_record_relations')->insert(['relation_key' => 'site_tree_parent', 'schema_id' => 'site.pages', 'kind' => 'tree_parent',
            'status' => 'active', 'from_record_id' => $id, 'to_record_id' => 'big', 'order_index' => $n, 'tree_child_key' => $id, 'path' => 'home/big/' . $id]);
    }
    tree_levels_expect($reader->countUpTo('site.pages', 'actor:admin', 501) === 501, 'the structure is past one tree read of 500');
    $six = $reader->search('site.pages', 'site_tree_parent', 'actor:admin', '  six_HUNDRED ', 0, 50);
    tree_levels_expect(array_column($six['rows'], 'record_id') === ['b600'] && $six['more'] === false, 'page №600 by its title, case aside: ' . json_encode($six));
    tree_levels_expect($six['rows'][0]['parent_record_id'] === 'big' && $six['rows'][0]['order_index'] === 600 && $six['rows'][0]['revision'] === 1
        && $six['rows'][0]['owner_ref'] === 'site.pages:b600' && str_starts_with((string) $six['rows'][0]['values']['title'], 'Article №600'), 'the found row is the head with its parent');
    tree_levels_expect(array_column($reader->lineage('site.pages', 'site_tree_parent', 'actor:admin', 'b600'), 'record_id') === ['b600', 'big', 'home'], 'the path above page №600');
    tree_levels_expect(array_column($reader->search('site.pages', 'site_tree_parent', 'actor:admin', 'ARTICLE-600', 0, 50)['rows'], 'record_id') === ['b600'], 'page №600 by its slug');
    tree_levels_expect(array_column($reader->search('site.pages', 'site_tree_parent', 'actor:admin', '100%', 0, 50)['rows'], 'record_id') === ['b600']
        && $reader->search('site.pages', 'site_tree_parent', 'actor:admin', 'article_600', 0, 50)['rows'] === []
        && $reader->search('site.pages', 'site_tree_parent', 'actor:admin', 'Six%Hundred', 0, 50)['rows'] === [], '% and _ are letters, not wildcards');
    foreach (['пчелка', 'ПЧЁЛКА', "пче\u{0308}л"] as $asked) {
        tree_levels_expect(array_column($reader->search('site.pages', 'site_tree_parent', 'actor:admin', $asked, 0, 50)['rows'], 'record_id') === ['b600'], '«ё» and «е» find each other: ' . $asked);
    }
    $articles = $reader->search('site.pages', 'site_tree_parent', 'actor:admin', 'article №', 0, 50);
    tree_levels_expect(count($articles['rows']) === 50 && $articles['more'] === true && $articles['rows'][0]['record_id'] === 'b001', 'the first 50 articles, more follow');
    $tail = $reader->search('site.pages', 'site_tree_parent', 'actor:admin', 'article №', 550, 50);
    tree_levels_expect(count($tail['rows']) === 50 && $tail['more'] === false && $tail['rows'][49]['record_id'] === 'b600', 'the last 50 articles, none past them');
    tree_levels_expect(array_column($reader->search('site.pages', 'site_tree_parent', 'actor:admin', 'page old', 0, 50)['rows'], 'record_id') === [], 'an archived page is not found');
    tree_levels_expect(array_column($reader->search('site.pages', 'site_tree_parent', 'actor:admin', 'old p031', 0, 50)['rows'], 'record_id') === [], 'an older revision\'s title is not found');
    tree_levels_expect(array_column($reader->search('site.pages', 'site_tree_parent', 'actor:admin', 'page p032', 0, 50)['rows'], 'record_id') === ['p032'], 'a page whose state is active is found');
    tree_levels_expect(array_column($reader->search('site.pages', 'site_tree_parent', 'actor:admin', 'page elsewhere', 0, 50)['rows'], 'record_id') === [], 'another structure\'s page is not found');
    $loose = $reader->search('site.pages', 'site_tree_parent', 'actor:admin', 'page loose', 0, 50);
    tree_levels_expect(array_column($loose['rows'], 'record_id') === ['loose'] && $loose['rows'][0]['parent_record_id'] === null, 'a detached page is found at the top');
    tree_levels_expect($reader->search('site.pages', 'site_tree_parent', 'actor:admin', '   ', 0, 50) === ['rows' => [], 'more' => false], 'an empty text finds nothing');
    foreach ([[0, 0], [0, 2001], [-1, 10]] as [$offset, $limit]) {
        $refused = null;
        try {
            $reader->search('site.pages', 'site_tree_parent', 'actor:admin', 'page', $offset, $limit);
        } catch (StorageRejected $rejected) {
            $refused = $rejected->reasonCode;
        }
        tree_levels_expect($refused === 'storage_record_tree_limit_invalid', 'a search of ' . $limit . ' from ' . $offset . ' is refused');
    }

    // The reads ask the tree's right; a person without it reads nothing.
    tree_levels_expect(array_unique($rights->asked) === ['storage.record.read'], 'the reads ask storage.record.read: ' . json_encode(array_unique($rights->asked)));
    foreach ([
        static fn () => $reader->search('site.pages', 'site_tree_parent', 'actor:guest', 'page', 0, 50),
        static fn () => $reader->lineage('site.pages', 'site_tree_parent', 'actor:guest', 'p030'),
        static fn () => $reader->level('site.pages', 'site_tree_parent', 'actor:guest', 'docs', 0, 10),
        static fn () => $reader->countUpTo('site.pages', 'actor:guest', 10),
        static fn () => $reader->liveCountBelow('site.pages', 'site_tree_parent', 'actor:guest', 'docs'),
    ] as $index => $read) {
        $refused = false;
        try {
            $read();
        } catch (AccessMutationRejected) {
            $refused = true;
        }
        tree_levels_expect($refused, 'a person without the right read the tree in parts (' . $index . ')');
    }
} finally {
    @unlink($database);
}

echo "Admin record tree levels: OK\n";
