<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Larena\Storage\Enums\RelationKind;
use Larena\Storage\Enums\RelationStatus;
use Larena\Storage\Runtime\DatabasePublicationLifecycle;
use Larena\Storage\Runtime\DatabaseReadContracts;
use Larena\Storage\Runtime\DatabaseRecordRelations;
use Larena\Storage\Runtime\RelationPath;
use Larena\Storage\SitePage\SitePagePath;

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
 *
 * The list shows the records open to the person, and its limit counts those. Whether the sites, the rights or the open
 * records could be read is not answered by an empty list: the failure goes up to whoever asked.
 */
final readonly class StoragePublicationQueue
{
    public const CHANGED = 'changed';

    public const SCHEDULED = 'scheduled';

    public const LIMIT = 500;

    /** How many versions one query names. */
    private const TOGETHER = 100;

    /** A record's id as Storage gives it: only such an id is looked for in the tree's paths. */
    private const RECORD_ID = '/\Arecord-[0-9a-f]{32}\z/D';

    /**
     * @param (Closure(string, ?string): bool)|null $works whether the actor (none named: the person of the request) works in
     *     the site; without it, and without an actor, nothing is read
     * @param (Closure(?string): (array{schemas: list<string>, roots: list<string>}|null))|null $open the records open to the
     *     actor ({@see StorageOpenRecords::of()}): null for all of them, else the pages named and those under them; without
     *     it every record of the sites is
     * @param (Closure(?string): (array{schemas: list<string>, roots: list<string>}|null))|null $publishable those of them the
     *     actor may put out ({@see StorageOpenRecords::publishable()}), named the same way: each row then says `may_publish`;
     *     without it the rows say nothing of it
     */
    public function __construct(private Connection $database, private ?Closure $works = null, private ?Closure $open = null, private ?Closure $publishable = null)
    {
    }

    /**
     * What waits in these sites, of those the actor works in and of the records open to them, newest first. Called outside a person's request, it names its
     * actor itself: one of Larena's own ({@see \Larena\Storage\Sites\SchemaSites::INTERNAL}) or a person.
     *
     * @param list<string> $sites
     * @param string|null $actor none: the person of the request
     * @return list<array{schema_id: string, record_id: string, site: string, locale: string, kind: string, revision: int, current_revision: int, published_revision: ?int, scheduled_at: ?string, changed_by: string, changed_at: string, may_publish?: bool, title: string}>
     *
     * @phpstan-impure
     */
    public function pending(array $sites, int $limit = self::LIMIT, ?string $actor = null): array
    {
        return $this->titled($this->heads($sites, $limit, $actor));
    }

    /**
     * pending() without the titles, in one query whatever waits: a list reads the titles of the page it shows (titled()).
     *
     * @param list<string> $sites
     * @param string|null $actor none: the person of the request
     * @return list<array{schema_id: string, record_id: string, site: string, locale: string, kind: string, revision: int, current_revision: int, published_revision: ?int, scheduled_at: ?string, changed_by: string, changed_at: string, may_publish?: bool}>
     *
     * @phpstan-impure
     */
    public function heads(array $sites, int $limit = self::LIMIT, ?string $actor = null): array
    {
        $waiting = $this->waiting($sites, $actor);
        if ($waiting === null) {
            return [];
        }
        $scheduledRevision = $this->database->getSchemaBuilder()->hasColumn(DatabasePublicationLifecycle::STATES_TABLE, 'scheduled_revision');
        // The limit first, the author and the moment of the current version for those rows after.
        $rows = $this->database->query()->fromSub($waiting->select(['states.publication_id', 'states.schema_id', 'states.record_id', 'states.scope_ref',
            'states.locale', 'states.published_revision', 'states.scheduled_at', 'records.current_revision', 'records.updated_at',
            ...($scheduledRevision ? ['states.scheduled_revision'] : [])])
            ->orderByDesc('records.updated_at')->orderBy('states.publication_id')->limit(max(1, min($limit, self::LIMIT))), 'waiting')
            ->leftJoin(DatabaseReadContracts::VERSIONS_TABLE.' as versions', static function ($join): void {
                $join->on('versions.schema_id', '=', 'waiting.schema_id')->on('versions.record_id', '=', 'waiting.record_id')
                    ->on('versions.revision', '=', 'waiting.current_revision');
            })
            ->orderByDesc('waiting.updated_at')->orderBy('waiting.publication_id')
            ->get(['waiting.*', 'versions.created_by as version_by', 'versions.created_at as version_at']);
        $publishable = $this->mayPublish(array_map(static fn (\stdClass $row): string => (string) $row->publication_id, $rows->all()), $actor);
        $heads = [];
        foreach ($rows as $row) {
            $current = (int) $row->current_revision;
            $scheduled = $row->scheduled_at !== null;
            $heads[] = [
                'schema_id' => (string) $row->schema_id,
                'record_id' => (string) $row->record_id,
                'site' => (string) $row->scope_ref,
                'locale' => (string) $row->locale,
                'kind' => $scheduled ? self::SCHEDULED : self::CHANGED,
                'revision' => $scheduled && isset($row->scheduled_revision) ? (int) $row->scheduled_revision : $current,
                'current_revision' => $current,
                'published_revision' => $row->published_revision === null ? null : (int) $row->published_revision,
                'scheduled_at' => $scheduled ? (string) $row->scheduled_at : null,
                'changed_by' => (string) ($row->version_by ?? ''),
                'changed_at' => (string) ($row->version_at ?? $row->updated_at),
                ...($publishable === null ? [] : ['may_publish' => isset($publishable[(string) $row->publication_id])]),
            ];
        }

        return $heads;
    }

    /**
     * How many wait in these sites (the menu row's number): as many as pending() lists, counted by one query.
     *
     * @param list<string> $sites
     * @param string|null $actor none: the person of the request
     *
     * @phpstan-impure
     */
    public function count(array $sites, ?string $actor = null): int
    {
        $waiting = $this->waiting($sites, $actor);

        return $waiting === null ? 0 : $this->database->query()->fromSub($waiting->select('states.publication_id')->limit(self::LIMIT), 'waiting')->count();
    }

    /**
     * The publication heads that wait in these sites and are open to the actor: the one condition of the number and of the
     * list. Null when there is nothing to ask about.
     *
     * @param list<string> $sites
     */
    private function waiting(array $sites, ?string $actor): ?Builder
    {
        $sites = array_values(array_filter($sites, fn (string $site): bool => $this->works !== null && ($this->works)($site, $actor)));
        $schema = $this->database->getSchemaBuilder();
        if ($sites === [] || !$schema->hasTable(DatabasePublicationLifecycle::STATES_TABLE) || !$schema->hasTable(DatabaseReadContracts::RECORDS_TABLE)) {
            return null;
        }
        $open = $this->open === null ? null : ($this->open)($actor);

        return $open === null ? $this->inSites($sites) : $this->under($this->inSites($sites), $open);
    }

    /**
     * Which of the heads listed the actor may put out, by publication id, in one query at most whatever their number. Null
     * when nobody told how to ask.
     *
     * @param list<string> $ids
     * @return array<string, true>|null
     */
    private function mayPublish(array $ids, ?string $actor): ?array
    {
        if ($this->publishable === null) {
            return null;
        }
        if ($ids === []) {
            return [];
        }
        $area = ($this->publishable)($actor);
        // Most often it is everything the list has: nothing more is asked then.
        if ($area === null || ($area['roots'] !== [] && $this->open !== null && $area === ($this->open)($actor))) {
            return array_fill_keys($ids, true);
        }
        $query = $this->under($this->database->table(DatabasePublicationLifecycle::STATES_TABLE.' as states')->whereIn('states.publication_id', $ids), $area);

        return $query === null ? [] : array_fill_keys(array_map('strval', $query->pluck('states.publication_id')->all()), true);
    }

    /**
     * The heads of `states` that are of the pages of `roots` or of those under them. Null when there are none by the answer.
     *
     * @param array{schemas: list<string>, roots: list<string>} $open
     */
    private function under(Builder $query, array $open): ?Builder
    {
        $roots = array_values(array_filter($open['roots'], static fn (string $root): bool => preg_match(self::RECORD_ID, $root) === 1));
        if ($roots === [] || $open['schemas'] === []) {
            return null;
        }

        // A page lies under another when the path of its own place in the tree names it (SitePageTree::pathsUnder()).
        return $query
            ->leftJoin(DatabaseRecordRelations::TABLE.' as place', static function ($join): void {
                $join->on('place.from_record_id', '=', 'states.record_id')->on('place.schema_id', '=', 'states.schema_id')
                    ->where('place.relation_key', SitePagePath::RELATION)->where('place.kind', RelationKind::TreeParent->value)
                    ->where('place.status', RelationStatus::Active->value);
            })
            ->whereIn('states.schema_id', $open['schemas'])
            ->where(static function ($query) use ($roots): void {
                $query->whereIn('states.record_id', $roots);
                foreach ($roots as $root) {
                    $query->orWhere('place.path', 'like', $root.RelationPath::SEPARATOR.'%')
                        ->orWhere('place.path', 'like', '%'.RelationPath::SEPARATOR.$root.RelationPath::SEPARATOR.'%');
                }
            });
    }

    /**
     * The publication heads that wait in the sites, with their records, whoever asks.
     *
     * @param non-empty-list<string> $sites
     */
    private function inSites(array $sites): Builder
    {
        return $this->database->table(DatabasePublicationLifecycle::STATES_TABLE.' as states')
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
            });
    }

    /**
     * The heads with their titles: of the record's current version its `title`, else `name`, else `label`, else the record's id.
     *
     * @param list<array{schema_id: string, record_id: string, site: string, locale: string, kind: string, revision: int, current_revision: int, published_revision: ?int, scheduled_at: ?string, changed_by: string, changed_at: string, may_publish?: bool}> $heads
     * @return list<array{schema_id: string, record_id: string, site: string, locale: string, kind: string, revision: int, current_revision: int, published_revision: ?int, scheduled_at: ?string, changed_by: string, changed_at: string, may_publish?: bool, title: string}>
     *
     * @phpstan-impure
     */
    public function titled(array $heads): array
    {
        $titles = [];
        foreach (array_chunk($heads, self::TOGETHER) as $chunk) {
            $query = $this->database->table(DatabaseReadContracts::VERSIONS_TABLE);
            $query->where(static function ($query) use ($chunk): void {
                foreach ($chunk as $head) {
                    $query->orWhere(static function ($query) use ($head): void {
                        $query->where('schema_id', $head['schema_id'])->where('record_id', $head['record_id'])->where('revision', $head['current_revision']);
                    });
                }
            });
            foreach ($query->get(['schema_id', 'record_id', 'revision', 'values_json']) as $version) {
                $values = json_decode((string) $version->values_json, true);
                foreach (['title', 'name', 'label'] as $key) {
                    if (is_array($values) && is_string($values[$key] ?? null) && trim($values[$key]) !== '' && !StorageEncryptedFields::isEnvelope($values[$key])) {
                        $titles[$version->schema_id.'|'.$version->record_id.'|'.$version->revision] = mb_substr(trim($values[$key]), 0, 200);
                        break;
                    }
                }
            }
        }

        return array_map(static fn (array $head): array => $head
            + ['title' => $titles[$head['schema_id'].'|'.$head['record_id'].'|'.$head['current_revision']] ?? $head['record_id']], $heads);
    }
}
