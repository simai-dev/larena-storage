<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Larena\Storage\Enums\SitePageFilesAccess;
use Larena\Storage\Runtime\RelationTreePaths;
use Larena\Storage\SitePage\SitePageAddressChanges;

/**
 * Once over the trees of records: the path of a record is made again of the edges above it (child => parent), and what
 * is kept of the pages by their place (addresses, the search index) follows. A path that is right already is not
 * written, so a second run changes nothing. A record whose way up is a circle, or ends at a record that is not there,
 * is left as it is and named by its id in the application's log.
 */
return new class extends Migration
{
    /** Each batch is a transaction of its own. */
    public $withinTransaction = false;

    private const BATCH = 500;

    private const NAMED = 100;

    /** Updates the access to the files of the site's pages, whatever was done of it here. */
    private const COMMAND = 'php artisan larena:site:protect-space-files';

    public function up(): void
    {
        if (!Schema::hasTable('larena_storage_record_relations')) {
            return;
        }
        $rewritten = [];
        $report = (new RelationTreePaths(Schema::getConnection()))->repair(self::BATCH, static function (string $relationKey, string $schemaId, array $recordIds) use (&$rewritten): void {
            if ($rewritten === []) {
                // Said before the rest is done: a run that is cut short here is not known to the next one.
                Log::warning('storage_tree_paths_rewriting', ['if_interrupted' => self::COMMAND]);
            }
            $rewritten[$relationKey][$schemaId] = [...($rewritten[$relationKey][$schemaId] ?? []), ...$recordIds];
        });
        foreach ($rewritten as $relationKey => $schemas) {
            foreach ($schemas as $schemaId => $recordIds) {
                self::follow((string) $relationKey, (string) $schemaId, $recordIds);
            }
        }
        $left = array_filter(['circle' => $report['circle'], 'too_deep' => $report['too_deep'], 'parent_missing' => $report['parent_missing']]);
        if ($left !== []) {
            Log::warning('storage_tree_paths_left', array_map(static fn (array $ids): array => ['count' => count($ids), 'records' => array_slice($ids, 0, self::NAMED)], $left));
        }
        if ($report['rewritten'] > 0) {
            Log::info('storage_tree_paths_rewritten', ['count' => $report['rewritten']]);
        }
    }

    /**
     * What is kept of the pages by their place, once for all of them.
     *
     * @param list<string> $recordIds
     */
    private static function follow(string $relationKey, string $schemaId, array $recordIds): void
    {
        try {
            $files = Container::getInstance()->make(SitePageAddressChanges::class)->pathsRewritten($relationKey, $schemaId, $recordIds);
            $failure = null;
        } catch (Throwable $failure) {
            $files = SitePageFilesAccess::NotUpdated;
        }
        if ($files === SitePageFilesAccess::Later) {
            Log::warning('storage_tree_paths_files_later', ['schema' => $schemaId, 'command' => self::COMMAND]);
        } elseif ($files === SitePageFilesAccess::NotUpdated) {
            Log::error('storage_tree_paths_files_not_updated', ['schema' => $schemaId, 'command' => self::COMMAND]
                + ($failure === null ? [] : ['kind' => $failure::class]));
        }
    }

    public function down(): void
    {
        // The paths say what the edges say: there is nothing to take back.
    }
};
