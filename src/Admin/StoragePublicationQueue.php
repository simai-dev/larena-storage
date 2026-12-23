<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Closure;
use Illuminate\Database\Connection;
use Larena\Storage\Runtime\DatabasePublicationLifecycle;
use Larena\Storage\Runtime\DatabaseReadContracts;

/**
 * The records part of «Изменения к публикации» (owner decision 2026-12-07, journal 68, admin-navigation piece 5): what
 * waits to go out on a site, per record and language, read in one query from the publication heads and the records.
 *
 * - `changed`: the record is out and a newer revision was saved after it (a draft of someone who may not publish, or
 *   of anyone while the site checks changes first);
 * - `scheduled`: a revision waits for its time («Опубликовать позже»), whether an older one is out meanwhile or not.
 *
 * A record never put out and one taken back from the site are not waiting: they are drafts of their own list. The
 * settings' drafts (larena/setting) are the other part of the queue; the admin shows both, each published by its own
 * mechanism.
 */
final readonly class StoragePublicationQueue
{
    public const CHANGED = 'changed';

    public const SCHEDULED = 'scheduled';

    public const LIMIT = 500;

    /**
     * @param (Closure(string, ?string): bool)|null $works whether the actor (none named: the person of the request) works in
     *     the site; without it, and without an actor, nothing is read
     */
    public function __construct(private Connection $database, private ?Closure $works = null)
    {
    }

    /**
     * What waits in these sites, of those the actor works in, newest first. Called outside a person's request, it names its
     * actor itself: one of Larena's own ({@see \Larena\Storage\Sites\SchemaSites::INTERNAL}) or a person.
     *
     * @param list<string> $sites
     * @param string|null $actor none: the person of the request
     * @return list<array{schema_id: string, record_id: string, site: string, locale: string, kind: string, revision: int, published_revision: ?int, scheduled_at: ?string, changed_by: string, changed_at: string, title: string}>
     *
     * @phpstan-impure
     */
    public function pending(array $sites, int $limit = self::LIMIT, ?string $actor = null): array
    {
        $sites = array_values(array_filter($sites, fn (string $site): bool => $this->works !== null && ($this->works)($site, $actor)));
        $schema = $this->database->getSchemaBuilder();
        if ($sites === [] || !$schema->hasTable(DatabasePublicationLifecycle::STATES_TABLE) || !$schema->hasTable(DatabaseReadContracts::RECORDS_TABLE)) {
            return [];
        }
        $scheduledRevision = $schema->hasColumn(DatabasePublicationLifecycle::STATES_TABLE, 'scheduled_revision');
        $rows = $this->database->table(DatabasePublicationLifecycle::STATES_TABLE.' as states')
            ->join(DatabaseReadContracts::RECORDS_TABLE.' as records', static function ($join): void {
                $join->on('records.record_id', '=', 'states.record_id')->on('records.schema_id', '=', 'states.schema_id');
            })
            ->whereIn('states.scope_ref', $sites)
            ->where(static function ($query): void {
                $query->where('states.state', 'scheduled')
                    ->orWhere(static function ($query): void {
                        $query->where('states.state', 'published')->whereNotNull('states.scheduled_at');
                    })
                    ->orWhere(static function ($query): void {
                        $query->where('states.state', 'published')->whereColumn('records.current_revision', '>', 'states.published_revision');
                    });
            })
            ->orderByDesc('records.updated_at')
            ->orderBy('states.publication_id')
            ->limit(max(1, min($limit, self::LIMIT)))
            ->get(['states.schema_id', 'states.record_id', 'states.scope_ref', 'states.locale', 'states.state', 'states.published_revision',
                'states.scheduled_at', 'records.current_revision', 'records.updated_at', ...($scheduledRevision ? ['states.scheduled_revision'] : [])]);
        $versions = $this->versions(array_map(static fn (object $row): array => [(string) $row->schema_id, (string) $row->record_id, (int) $row->current_revision], $rows->all()));
        $pending = [];
        foreach ($rows as $row) {
            $current = (int) $row->current_revision;
            $scheduled = $row->scheduled_at !== null;
            $revision = $scheduled && isset($row->scheduled_revision) ? (int) $row->scheduled_revision : $current;
            $version = $versions[$row->schema_id.'|'.$row->record_id.'|'.$current] ?? ['by' => '', 'at' => (string) $row->updated_at, 'title' => ''];
            $pending[] = [
                'schema_id' => (string) $row->schema_id,
                'record_id' => (string) $row->record_id,
                'site' => (string) $row->scope_ref,
                'locale' => (string) $row->locale,
                'kind' => $scheduled ? self::SCHEDULED : self::CHANGED,
                'revision' => $revision,
                'published_revision' => $row->published_revision === null ? null : (int) $row->published_revision,
                'scheduled_at' => $scheduled ? (string) $row->scheduled_at : null,
                'changed_by' => $version['by'],
                'changed_at' => $version['at'],
                'title' => $version['title'] !== '' ? $version['title'] : (string) $row->record_id,
            ];
        }

        return $pending;
    }

    /**
     * How many wait in these sites (the menu row's number).
     *
     * @param list<string> $sites
     * @param string|null $actor none: the person of the request
     *
     * @phpstan-impure
     */
    public function count(array $sites, ?string $actor = null): int
    {
        return count($this->pending($sites, actor: $actor));
    }

    /**
     * Who saved each current revision, when, and the record's title then (its `title`, else `name`, else `label`).
     *
     * @param list<array{0: string, 1: string, 2: int}> $heads
     * @return array<string, array{by: string, at: string, title: string}>
     */
    private function versions(array $heads): array
    {
        if ($heads === []) {
            return [];
        }
        $found = [];
        foreach (array_chunk($heads, 100) as $chunk) {
            $query = $this->database->table(DatabaseReadContracts::VERSIONS_TABLE);
            $query->where(static function ($query) use ($chunk): void {
                foreach ($chunk as [$schema, $record, $revision]) {
                    $query->orWhere(static function ($query) use ($schema, $record, $revision): void {
                        $query->where('schema_id', $schema)->where('record_id', $record)->where('revision', $revision);
                    });
                }
            });
            foreach ($query->get(['schema_id', 'record_id', 'revision', 'created_by', 'created_at', 'values_json']) as $version) {
                $values = json_decode((string) $version->values_json, true);
                $title = '';
                foreach (['title', 'name', 'label'] as $key) {
                    if (is_array($values) && is_string($values[$key] ?? null) && trim($values[$key]) !== '' && !StorageEncryptedFields::isEnvelope($values[$key])) {
                        $title = mb_substr(trim($values[$key]), 0, 200);
                        break;
                    }
                }
                $found[$version->schema_id.'|'.$version->record_id.'|'.$version->revision] = ['by' => (string) $version->created_by,
                    'at' => (string) $version->created_at, 'title' => $title];
            }
        }

        return $found;
    }
}
