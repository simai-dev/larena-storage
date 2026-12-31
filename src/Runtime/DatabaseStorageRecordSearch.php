<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Closure;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Property\Contracts\PropertyTypeRegistry;
use Larena\Storage\Contracts\StorageRecordSearch;
use Larena\Storage\Contracts\StorageRecordSearchPage;
use Larena\Storage\Contracts\StorageRecordSearchQuery;
use Larena\Storage\Contracts\StorageRecordVersion;
use Larena\Storage\Contracts\StorageRecordVersionRef;
use Larena\Storage\Contracts\StorageRelatedRecords;
use Larena\Storage\Contracts\StorageSchemaVersion;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Contracts\VersionedStorage;
use Larena\Storage\Encryption\StorageEncryptionPolicy;
use Larena\Storage\Enums\StorageWorkbenchCountMode;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StoragePersistenceFailed;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\ShortTokenSchemas;
use Larena\Storage\SchemaEvolution\StorageRecordConverter;
use Larena\Storage\SitePage\SpaceRecordArea;
use Larena\Storage\View\StorageRecordQueryNormalizer;
use Larena\Storage\View\StorageViewColumn;
use Larena\Storage\View\StorageViewCounter;
use Larena\Storage\View\StorageViewQuery;
use Larena\Storage\View\StorageViewQueryCompiler;
use Larena\Storage\View\StorageViewRebuilder;
use Larena\Storage\View\StorageViewRegistration;
use Larena\Storage\View\StorageViewSync;
use stdClass;
use Throwable;

/**
 * StorageRecordSearch on the витрина the admin's lists read (StorageViewSync), with their compiler and counter: no
 * second list engine. A package schema has a витрина as an admin storage has: every write through VersionedStorage
 * keeps its row; it is built here on the first search of a small schema, or by the queued rebuild of a large one.
 *
 * Archived records (a current version written by transition('delete'), or the admin's `larena_record_state` archived)
 * are left out unless the query asks for them; `onlyArchived` reads them alone, by the same two marks.
 */
final class DatabaseStorageRecordSearch implements StorageRecordSearch
{
    public const MAX_TEXT_FIELDS = 8;
    public const MAX_TEXT_LENGTH = 200;
    public const MAX_RECORD_IDS = 500;
    /** The most record ids a query adds to its text search (`alsoRecordIds`). */
    public const MAX_ALSO_RECORD_IDS = 1000;
    /** The deepest a page may start: as the admin lists, a page number reaches the first 10 000 records. */
    public const MAX_OFFSET = 10000;
    public const NOT_READY = 'storage_record_search_not_ready';
    /** A reference filter's field is none of the schema's record@1 fields (or is not sent with its record). */
    public const REFERENCE_FIELD_INVALID = 'storage_record_search_reference_field_invalid';
    /** A reference filter's record is no record id (or is not sent with its field). */
    public const REFERENCE_RECORD_INVALID = 'storage_record_search_reference_record_invalid';
    /** The record ids added to the text search: no list of 1–1000 record ids. */
    public const ALSO_RECORD_IDS_INVALID = 'storage_record_search_also_record_ids_invalid';
    /** The most records a query's reference filter names at once (`referenceRecords`). */
    public const MAX_REFERENCE_RECORDS = 100;
    /** Several referenced records: no list of 1–100 record ids, or sent beside a single one. */
    public const REFERENCE_RECORDS_INVALID = 'storage_record_search_reference_records_invalid';
    /** The time range of the last change ends before it starts. */
    public const UPDATED_RANGE_INVALID = 'storage_record_search_updated_range_invalid';

    /** The most conditions on related records of one kind (`alsoRelated`, `related`). */
    public const MAX_RELATED = 4;
    /** Conditions on related records: no list of up to four of them, or a filter that is none. */
    public const RELATED_INVALID = 'storage_record_search_related_invalid';
    /** The field of a related schema is no plain record@1 field whose target is the searched schema. */
    public const RELATED_FIELD_INVALID = 'storage_record_search_related_field_invalid';
    /** The caller may not read a schema a `related` condition is on. */
    public const RELATED_DENIED = 'storage_record_search_related_denied';

    private const FILTER_INVALID = 'storage_workbench_record_filter_invalid';
    private const TEXT_TYPES = ['string', 'text'];

    private readonly StorageRecordQueryNormalizer $normalizer;
    private readonly StorageRecordConverter $converter;
    private readonly StorageViewQueryCompiler $compiler;
    private readonly StorageViewCounter $counter;
    /** The collation of the versions table's record id on MySQL, read once; '' when it is not one of utf8mb4. */
    private ?string $versionsCollation = null;

    /** @param (Closure(string): void)|null $viewBuilds queues the витрина build of a large schema */
    public function __construct(
        private readonly ConnectionInterface $database,
        PropertyTypeRegistry $propertyTypes,
        private readonly ActorOperationAuthorizer $authorizer,
        private readonly VersionedStorage $storage,
        private readonly StorageViewSync $views,
        ?StorageViewCounter $counter = null,
        private readonly ?Closure $viewBuilds = null,
        private readonly int $inlineViewBuildLimit = DatabaseStorageWorkbench::INLINE_VIEW_BUILD_LIMIT,
        private readonly StorageMetrics $metrics = new StorageMetrics(),
        // Through another server's short token only the schemas their packages opened are searched (T-039).
        private readonly ShortTokenSchemas $shortTokenSchemas = new ShortTokenSchemas(),
        // Whose right to read ends at the spaces they work in; without it nobody is limited.
        private readonly ?SpaceRecordArea $area = null,
    ) {
        $this->normalizer = new StorageRecordQueryNormalizer($propertyTypes);
        $this->converter = new StorageRecordConverter($database, $propertyTypes);
        $this->compiler = new StorageViewQueryCompiler();
        $this->counter = $counter ?? new StorageViewCounter();
    }

    public function search(StorageRecordSearchQuery $query, string $actor): StorageRecordSearchPage
    {
        if (trim($actor) === '' || strlen($actor) > 191) {
            throw new StorageRejected('storage_actor_invalid');
        }
        if (preg_match('/\A[a-z][a-z0-9_.:-]{1,119}\z/D', $query->schemaId) !== 1
            || $query->page < 1 || $query->perPage < 1 || $query->perPage > 100
            || ($query->page - 1) * $query->perPage > self::MAX_OFFSET) {
            throw new StorageRejected('storage_record_search_invalid');
        }
        $this->authorizer->assertAllowed($actor, 'storage.record.list');
        $this->authorizer->assertAllowed($actor, 'storage.record.read');
        $this->shortTokenSchemas->assertReachable($actor, $query->schemaId);
        if (!$this->database instanceof Connection || !$this->views->enabled()) {
            throw new StorageRejected('storage_view_unavailable');
        }

        [$also, $skipped] = $this->reachable($query->alsoRelated, $actor, true);
        [$required] = $this->reachable($query->related, $actor, false);

        return $this->metrics->timeRead(fn (): StorageRecordSearchPage => $this->answer($query, $this->database, $also, $required, $skipped));
    }

    /**
     * The conditions on related records whose schemas the caller may read. A schema they may not read refuses the search,
     * or ($skip) is left out and named; a schema that is not there, or is another site's, refuses it in the same words.
     *
     * @param array<array-key, mixed> $conditions
     * @return array{list<StorageRelatedRecords>, list<string>} the conditions, and the schemas left out
     */
    private function reachable(array $conditions, string $actor, bool $skip): array
    {
        if (!array_is_list($conditions) || count($conditions) > self::MAX_RELATED) {
            throw new StorageRejected(self::RELATED_INVALID);
        }
        $reachable = $skipped = [];
        foreach ($conditions as $condition) {
            if (!$condition instanceof StorageRelatedRecords || preg_match('/\A[a-z][a-z0-9_.:-]{1,119}\z/D', $condition->schemaId) !== 1) {
                throw new StorageRejected(self::RELATED_INVALID);
            }
            try {
                $this->shortTokenSchemas->assertReachable($actor, $condition->schemaId);
            } catch (AccessMutationRejected $refused) {
                // Only the right itself: a right that could not be asked about fails the search.
                if (!in_array($refused->reasonCode, ['access_denied', ShortTokenSchemas::REFUSAL], true)) {
                    throw $refused;
                }
                if (!$skip) {
                    throw new StorageRejected(self::RELATED_DENIED);
                }
                $skipped[$condition->schemaId] = $condition->schemaId;
                continue;
            }
            // A schema of spaces is read by such a person in part, and nothing here narrows it: the number and the list
            // would tell of the records of other spaces.
            if ($this->area?->isLimited($actor, 'storage.record.read') === true
                && $this->area->opensStorage($actor, $condition->schemaId, 'storage.record.read')) {
                if (!$skip) {
                    throw new StorageRejected(self::RELATED_DENIED);
                }
                $skipped[$condition->schemaId] = $condition->schemaId;
                continue;
            }
            $reachable[] = $condition;
        }

        return [$reachable, array_values($skipped)];
    }

    private function schema(Connection $connection, string $schemaId, string $unknown): StorageSchemaVersion
    {
        try {
            $head = $connection->table('larena_storage_schemas')->where('schema_id', $schemaId)->first();
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
        if (!$head instanceof stdClass) {
            throw new StorageRejected($unknown);
        }
        $schema = $this->storage->schemaVersion(new StorageSchemaVersionRef($schemaId, (int) $head->current_version));
        if (!hash_equals((string) $head->current_hash, $schema->definitionHash)) {
            throw new StorageRejected('storage_schema_definition_corrupt');
        }

        return $schema;
    }

    /** @return array<string, array<string, mixed>> */
    private static function fieldsOf(StorageSchemaVersion $schema): array
    {
        $fields = [];
        foreach ($schema->fields as $field) {
            $fields[(string) $field['key']] = $field;
        }

        return $fields;
    }

    /**
     * The query on the schema's витрина, which is built now when it is small and not there yet.
     *
     * @param array<string, array<string, mixed>> $fields
     * @param array{filters: array<string, array{operator: string, value?: mixed, values?: list<mixed>}>, search: ?string, sort: list<array{field: string, direction: string}>, include_archived: bool, any_contains?: array{fields: list<string>, value: string, record_ids?: list<string>, record_queries?: list<Builder>}} $normalized
     * @return array{StorageViewRegistration, StorageViewQuery}
     */
    private function compiled(Connection $connection, StorageSchemaVersion $schema, array $fields, array $normalized): array
    {
        $view = $this->readyView($schema);
        $compiled = $view === null ? null : $this->compiler->compile($connection, $view, $fields, $normalized);
        if ($view === null || $compiled === null) {
            // Not built yet, or still filling a column this query reads.
            $this->prepareView($schema, $connection);
            $view = $this->readyView($schema, true);
            $compiled = $view === null ? null : $this->compiler->compile($connection, $view, $fields, $normalized);
            if ($view === null || $compiled === null) {
                $this->requestBuild($schema->ref->schemaId);
                throw new StorageRejected(self::NOT_READY);
            }
        }

        return [$view, $compiled];
    }

    /**
     * Without the archived records: a package schema archives a record by transition('delete'), not by the admin's state
     * field, so its current version is left out by its operation (one primary-key read per row).
     */
    private static function withoutArchived(StorageViewQuery $compiled, string $schemaId, string $sameRecord): StorageViewQuery
    {
        return $compiled->narrowed(static function (Builder $where) use ($schemaId, $sameRecord): void {
            $where->whereNotExists(static function (Builder $archived) use ($schemaId, $sameRecord): void {
                $archived->selectRaw('1')->from('larena_storage_record_versions as archived')
                    ->where('archived.schema_id', '=', $schemaId)
                    ->whereRaw($sameRecord)
                    ->whereColumn('archived.revision', '=', StorageViewQuery::ALIAS . '.revision')
                    ->where('archived.operation', '=', 'delete');
            });
        });
    }

    /**
     * The ids of $target's records that the condition's records name, as a query of its own; null when its value does not fit its field and $lenient finds nothing then.
     */
    private function relatedIds(Connection $connection, StorageRelatedRecords $condition, string $target, bool $lenient): ?Builder
    {
        $schema = $this->schema($connection, $condition->schemaId, 'storage_schema_unknown');
        $fields = self::fieldsOf($schema);
        $field = $fields[$condition->field] ?? null;
        $constraints = is_array($field) && is_array($field['constraints'] ?? null) ? $field['constraints'] : [];
        if (!is_array($field) || ($field['type'] ?? null) !== 'record' || (int) ($field['type_version'] ?? 1) !== 1
            || StorageEncryptionPolicy::isEncrypted($field) || ($constraints['target_schema_id'] ?? null) !== $target) {
            throw new StorageRejected(self::RELATED_FIELD_INVALID);
        }
        foreach ($condition->filters as $key => $filter) {
            if (!is_string($key) || !isset($fields[$key]) || !is_array($filter) || !is_string($filter['operator'] ?? null)) {
                throw new StorageRejected(self::RELATED_INVALID);
            }
        }
        try {
            $normalized = $this->normalizer->normalize($fields, $condition->filters, null, [], false, []);
        } catch (StorageRejected $refused) {
            if ($lenient && $refused->reasonCode === self::FILTER_INVALID) {
                return null;
            }
            throw $refused;
        }
        if ($condition->text !== null) {
            $normalized['any_contains'] = $this->textCondition($condition->text, $condition->textFields, $fields);
        }
        [$view, $compiled] = $this->compiled($connection, $schema, $fields, $normalized);
        $column = null;
        foreach ($view->layout->columns as $candidate) {
            if ($candidate->fieldKey === $condition->field && $candidate->state === StorageViewColumn::STATE_READY) {
                $column = $candidate->column;
            }
        }
        if ($column === null) {
            throw new StorageRejected(self::NOT_READY);
        }
        $name = StorageViewQuery::ALIAS . '.' . $column;

        return self::withoutArchived($compiled, $condition->schemaId, $this->archivedVersionOf($connection))
            ->filtered()->select([$name])->whereNotNull($name);
    }

    /**
     * @param list<StorageRelatedRecords> $also
     * @param list<StorageRelatedRecords> $required
     * @param list<string> $skipped
     */
    private function answer(StorageRecordSearchQuery $query, Connection $connection, array $also, array $required, array $skipped): StorageRecordSearchPage
    {
        $schema = $this->schema($connection, $query->schemaId, 'storage_record_search_schema_unknown');
        $fields = self::fieldsOf($schema);
        $normalized = $this->normalizeQuery($query, $fields);
        $alsoIds = $requiredIds = [];
        foreach ($also as $condition) {
            $ids = $this->relatedIds($connection, $condition, $query->schemaId, true);
            if ($ids !== null) {
                $alsoIds[] = $ids;
            }
        }
        foreach ($required as $condition) {
            $ids = $this->relatedIds($connection, $condition, $query->schemaId, false);
            if ($ids !== null) {
                $requiredIds[] = $ids;
            }
        }
        if (isset($normalized['any_contains'])) {
            $normalized['any_contains']['record_queries'] = $alsoIds;
        }

        [$view, $compiled] = $this->compiled($connection, $schema, $fields, $normalized);
        $sameRecord = $this->archivedVersionOf($connection);
        if ($query->onlyArchived) {
            // The archive: a row whose state is not active, or whose current version was written by transition('delete').
            $schemaId = $query->schemaId;
            $compiled = $compiled->narrowed(static function (Builder $where) use ($schemaId, $sameRecord): void {
                $where->where(static function (Builder $archive) use ($schemaId, $sameRecord): void {
                    $archive->where(StorageViewQuery::ALIAS . '.state', '<>', 'active')
                        ->orWhereExists(static function (Builder $archived) use ($schemaId, $sameRecord): void {
                            $archived->selectRaw('1')->from('larena_storage_record_versions as archived')
                                ->where('archived.schema_id', '=', $schemaId)
                                ->whereRaw($sameRecord)
                                ->whereColumn('archived.revision', '=', StorageViewQuery::ALIAS . '.revision')
                                ->where('archived.operation', '=', 'delete');
                        });
                });
            });
        } elseif (!$query->includeArchived) {
            $compiled = self::withoutArchived($compiled, $query->schemaId, $sameRecord);
        }
        // When the current version was written: the head's time, which every write puts in the витрина's row with it
        // (UTC, to the second; the admin table's (state, updated_at, record_id) index serves it).
        $bounds = [];
        foreach (['>=' => $query->updatedFrom, '<=' => $query->updatedUntil] as $operator => $moment) {
            if ($moment !== null) {
                $bounds[$operator] = self::stored($moment);
            }
        }
        if ($bounds !== []) {
            $compiled = $compiled->narrowed(static function (Builder $where) use ($bounds): void {
                foreach ($bounds as $operator => $moment) {
                    $where->where(StorageViewQuery::ALIAS . '.updated_at', $operator, $moment);
                }
            });
        }
        if ($query->recordIds !== null) {
            $ids = $query->recordIds;
            $compiled = $compiled->narrowed(static function (Builder $where) use ($ids): void {
                $where->whereIn(StorageViewQuery::ALIAS . '.record_id', $ids);
            });
        }
        if ($query->text === null && ($query->alsoRecordIds !== null || $query->alsoRelated !== [])) {
            // No text to add them to: these records alone (checked by normalizeQuery), beside every other narrowing.
            $named = array_values(array_unique($query->alsoRecordIds ?? []));
            $compiled = $compiled->narrowed(static function (Builder $where) use ($named, $alsoIds): void {
                $where->where(static function (Builder $any) use ($named, $alsoIds): void {
                    // An empty list is false: with no condition left to look by, nothing is found.
                    $any->whereIn(StorageViewQuery::ALIAS . '.record_id', $named);
                    foreach ($alsoIds as $ids) {
                        $any->orWhereIn(StorageViewQuery::ALIAS . '.record_id', $ids);
                    }
                });
            });
        }
        if ($requiredIds !== []) {
            $compiled = $compiled->narrowed(static function (Builder $where) use ($requiredIds): void {
                foreach ($requiredIds as $ids) {
                    $where->whereIn(StorageViewQuery::ALIAS . '.record_id', $ids);
                }
            });
        }

        if ($alsoIds !== [] || $requiredIds !== []) {
            $compiled = $compiled->counting(StorageViewCounter::BUDGET_MS);
        }

        try {
            $offset = ($query->page - 1) * $query->perPage;
            $rows = $compiled->page($query->perPage, $offset);
            $more = count($rows) > $query->perPage;
            $rows = array_slice($rows, 0, $query->perPage);
            $records = $this->currentRecords($connection, $schema, array_column($rows, 'record_id'));
            $referenceCounts = $query->referenceRecords === null ? null
                : $this->referenceCounts($compiled, $view, (string) $query->referenceField, $query->referenceRecords);
            // A record names one of the references, so their counts add up to the total. Else the last page read by
            // offset knows the total; otherwise the counter answers (exact up to its threshold).
            if ($referenceCounts !== null) {
                $total = array_sum($referenceCounts);
                $exact = true;
            } elseif (!$more && ($rows !== [] || $offset === 0)) {
                $total = $offset + count($rows);
                $exact = true;
            } else {
                $count = $this->counter->count($compiled, StorageWorkbenchCountMode::Auto);
                $total = $count['exact'] ? $count['count'] : max($count['count'], $offset + count($rows) + ($more ? 1 : 0));
                $exact = $count['exact'];
            }

            return new StorageRecordSearchPage($records, $query->page, $query->perPage, $total, $exact, $referenceCounts, $skipped);
        } catch (StorageRejected $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
    }

    /**
     * How many of the matched records name each of the referenced ones: one GROUP BY on the field's column over the
     * page's own conditions (state, filters, search, a person's spaces), so nothing the page leaves out is counted.
     *
     * @param array<array-key, mixed> $referenceRecords checked by referenceFilters
     * @return array<string, int>
     */
    private function referenceCounts(StorageViewQuery $compiled, StorageViewRegistration $view, string $field, array $referenceRecords): array
    {
        $column = null;
        foreach ($view->layout->columns as $candidate) {
            if ($candidate->fieldKey === $field) {
                $column = $candidate->column;
            }
        }
        if ($column === null) {
            throw new StorageRejected(self::NOT_READY);
        }
        $counts = array_fill_keys(array_filter($referenceRecords, 'is_string'), 0);
        $name = StorageViewQuery::ALIAS . '.' . $column;
        $rows = $compiled->filtered()->select([$name . ' as reference'])->selectRaw('count(*) as matched')->groupBy($name)->get();
        foreach ($rows as $row) {
            $counts[(string) $row->reference] = (int) $row->matched;
        }

        return $counts;
    }

    /**
     * The query's filters with its reference filter, if any: the records whose record@1 field names the record, or one
     * of several ($referenceRecords). The same equality the admin's related lists filter by, compiled on the field's
     * column of the витрина (a record field's column is indexed: Property declares record auto_indexed). Checked here,
     * after the rights and the schema: a caller who may not list the schema is refused as without the filter.
     *
     * @param array<string, array<string, mixed>> $fields
     * @return array<array-key, mixed>
     */
    private function referenceFilters(StorageRecordSearchQuery $query, array $fields): array
    {
        $filters = $query->filters;
        if ($query->referenceField === null && $query->referenceRecord === null && $query->referenceRecords === null) {
            return $filters;
        }
        $key = $query->referenceField;
        $field = $key === null ? null : ($fields[$key] ?? null);
        if ($key === null || !is_array($field) || ($field['type'] ?? null) !== 'record' || (int) ($field['type_version'] ?? 1) !== 1
            || StorageEncryptionPolicy::isEncrypted($field) || array_key_exists($key, $filters)) {
            throw new StorageRejected(self::REFERENCE_FIELD_INVALID);
        }
        if ($query->referenceRecords !== null) {
            $records = $query->referenceRecords;
            if ($query->referenceRecord !== null || $records === [] || count($records) > self::MAX_REFERENCE_RECORDS || !array_is_list($records)) {
                throw new StorageRejected(self::REFERENCE_RECORDS_INVALID);
            }
            foreach ($records as $recordId) {
                if (!is_string($recordId) || preg_match('/\Arecord-[a-f0-9]{32}\z/D', $recordId) !== 1) {
                    throw new StorageRejected(self::REFERENCE_RECORDS_INVALID);
                }
            }
            $filters[$key] = ['operator' => 'in', 'values' => array_values(array_unique($records))];

            return $filters;
        }
        if ($query->referenceRecord === null || preg_match('/\Arecord-[a-f0-9]{32}\z/D', $query->referenceRecord) !== 1) {
            throw new StorageRejected(self::REFERENCE_RECORD_INVALID);
        }
        $filters[$key] = ['operator' => 'eq', 'value' => $query->referenceRecord];

        return $filters;
    }

    /**
     * @param array<string, array<string, mixed>> $fields
     * @return array{filters: array<string, array{operator: string, value?: mixed, values?: list<mixed>}>, search: ?string, sort: list<array{field: string, direction: string}>, include_archived: bool, any_contains?: array{fields: list<string>, value: string, record_ids?: list<string>}}
     */
    private function normalizeQuery(StorageRecordSearchQuery $query, array $fields): array
    {
        $sortable = [];
        foreach ($query->sortable as $key) {
            if (!is_string($key) || (!isset($fields[$key]) && $key !== StorageViewQueryCompiler::SORT_CREATED_AT)) {
                throw new StorageRejected('storage_record_search_sortable_invalid');
            }
            $sortable[$key] = true;
        }
        foreach ($query->sort as $item) {
            if (!is_array($item) || !is_string($item['field'] ?? null) || !isset($sortable[$item['field']])) {
                throw new StorageRejected('storage_record_search_sort_not_allowed');
            }
        }
        $normalized = $this->normalizer->normalize(
            $fields,
            $this->referenceFilters($query, $fields),
            null,
            $query->sort,
            $query->includeArchived || $query->onlyArchived,
            [StorageViewQueryCompiler::SORT_CREATED_AT],
        );
        if ($query->text !== null) {
            $normalized['any_contains'] = $this->textCondition($query->text, $query->textFields, $fields);
        }
        if ($query->alsoRecordIds !== null) {
            // Checked as sent (at most 1000, each a record id), then folded: a record named twice is listed once.
            if ($query->alsoRecordIds === [] || count($query->alsoRecordIds) > self::MAX_ALSO_RECORD_IDS || !array_is_list($query->alsoRecordIds)) {
                throw new StorageRejected(self::ALSO_RECORD_IDS_INVALID);
            }
            foreach ($query->alsoRecordIds as $recordId) {
                if (!is_string($recordId) || preg_match('/\Arecord-[a-f0-9]{32}\z/D', $recordId) !== 1) {
                    throw new StorageRejected(self::ALSO_RECORD_IDS_INVALID);
                }
            }
            if (isset($normalized['any_contains'])) {
                // In the text search's own OR: (a LIKE … OR b LIKE … OR record_id IN (…)).
                $normalized['any_contains']['record_ids'] = array_values(array_unique($query->alsoRecordIds));
            }
        }
        if ($query->updatedFrom !== null && $query->updatedUntil !== null
            && $query->updatedFrom->getTimestamp() > $query->updatedUntil->getTimestamp()) {
            throw new StorageRejected(self::UPDATED_RANGE_INVALID);
        }
        if ($query->recordIds !== null) {
            if ($query->recordIds === [] || count($query->recordIds) > self::MAX_RECORD_IDS || !array_is_list($query->recordIds)) {
                throw new StorageRejected('storage_record_search_record_ids_invalid');
            }
            foreach ($query->recordIds as $recordId) {
                if (!is_string($recordId) || preg_match('/\Arecord-[a-f0-9]{32}\z/D', $recordId) !== 1) {
                    throw new StorageRejected('storage_record_search_record_ids_invalid');
                }
            }
        }

        return $normalized;
    }

    /**
     * @param array<array-key, mixed> $textFields
     * @param array<string, array<string, mixed>> $fields
     * @return array{fields: list<string>, value: string}
     */
    private function textCondition(string $text, array $textFields, array $fields): array
    {
        $text = trim($text);
        if ($text === '' || preg_match('//u', $text) !== 1 || mb_strlen($text, 'UTF-8') > self::MAX_TEXT_LENGTH
            || preg_match('/\p{Cc}/u', $text) === 1
            || $textFields === [] || count($textFields) > self::MAX_TEXT_FIELDS || !array_is_list($textFields)) {
            throw new StorageRejected('storage_record_search_text_invalid');
        }
        $named = [];
        foreach ($textFields as $key) {
            if (!is_string($key) || !in_array($fields[$key]['type'] ?? null, self::TEXT_TYPES, true)) {
                throw new StorageRejected('storage_record_search_text_field_invalid');
            }
            if (StorageEncryptionPolicy::isEncrypted($fields[$key])) {
                throw new StorageRejected(StorageEncryptionPolicy::SEARCH_UNSUPPORTED);
            }
            $named[$key] = $key;
        }

        return ['fields' => array_values($named), 'value' => StorageViewQueryCompiler::lower($text)];
    }

    /**
     * The version row of a витрина's row, by its record id, in the collation of the versions table's own column. The
     * витрина keeps record ids in utf8mb4_bin and the versions table in the collation of the database; compared across
     * the two, MySQL reads the versions' unique index by the schema alone, so each row of a list walked every version
     * of the schema, and its count ran out of its time budget. Record ids are lowercase, so both collations find the
     * same row.
     */
    private function archivedVersionOf(Connection $connection): string
    {
        $grammar = $connection->getQueryGrammar();
        $same = $grammar->wrap('archived.record_id') . ' = ' . $grammar->wrap(StorageViewQuery::ALIAS . '.record_id');
        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $same;
        }
        if ($this->versionsCollation === null) {
            $row = $connection->selectOne(
                'select collation_name as name from information_schema.columns where table_schema = database() and table_name = ? and column_name = ?',
                [$connection->getTablePrefix() . 'larena_storage_record_versions', 'record_id'],
            );
            $name = is_object($row) ? array_values((array) $row)[0] ?? null : null;
            // A name to put in the statement: only what a collation of the витрина's character set is called.
            $this->versionsCollation = is_string($name) && preg_match('/\Autf8mb4_[a-z0-9_]+\z/D', $name) === 1 ? $name : '';
        }

        return $this->versionsCollation === '' ? $same : $same . ' COLLATE ' . $this->versionsCollation;
    }

    /** A moment as Storage keeps its times: UTC, to the second. */
    private static function stored(DateTimeInterface $moment): string
    {
        return gmdate('Y-m-d H:i:s', $moment->getTimestamp());
    }

    private function readyView(StorageSchemaVersion $schema, bool $fresh = false): ?StorageViewRegistration
    {
        try {
            $view = $this->views->registry()->find($schema->ref->schemaId, $fresh);
        } catch (Throwable) {
            return null;
        }
        if ($view === null || $view->state !== StorageViewRegistration::STATE_READY
            || $view->builtSchemaVersion !== $schema->ref->version
            || $view->layout->schemaVersion !== $schema->ref->version) {
            return null;
        }

        return $view;
    }

    /** Builds the витрина of a small schema now; a large one, or one that cannot be built here, is queued. */
    private function prepareView(StorageSchemaVersion $schema, Connection $connection): void
    {
        $schemaId = $schema->ref->schemaId;
        try {
            $large = $connection->table('larena_storage_records')
                ->where('schema_id', $schemaId)
                ->orderBy('record_id')
                ->offset(max(0, $this->inlineViewBuildLimit))
                ->limit(1)
                ->exists();
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
        $ddl = $this->views->ddl();
        if ($large || $ddl === null || ($connection->transactionLevel() > 0 && !$ddl->transactional())) {
            $this->requestBuild($schemaId);
            throw new StorageRejected(self::NOT_READY);
        }
        try {
            (new StorageViewRebuilder($this->views, $this->metrics))->rebuild($schemaId, StorageViewRebuilder::DEFAULT_CHUNK);
        } catch (StorageRejected|StorageConflict) {
            // Another build took the walk over, or the schema moved under it: that build finishes it.
            $this->requestBuild($schemaId);
            throw new StorageRejected(self::NOT_READY);
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
    }

    private function requestBuild(string $schemaId): void
    {
        if ($this->viewBuilds === null || $this->database->transactionLevel() > 0) {
            return;
        }
        try {
            ($this->viewBuilds)($schemaId);
        } catch (Throwable) {
        }
    }

    /**
     * The current versions of the listed records, in list order, each checked against its head's hash and read in
     * the schema's current version.
     *
     * @param list<string> $recordIds
     * @return list<StorageRecordVersion>
     */
    private function currentRecords(Connection $connection, StorageSchemaVersion $schema, array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }
        /** @var list<stdClass> $rows */
        $rows = $connection->table('larena_storage_records as heads')
            ->join('larena_storage_record_versions as versions', static function ($join): void {
                $join->on('versions.schema_id', '=', 'heads.schema_id')
                    ->on('versions.record_id', '=', 'heads.record_id')
                    ->on('versions.revision', '=', 'heads.current_revision');
            })
            ->where('heads.schema_id', $schema->ref->schemaId)
            ->whereIn('heads.record_id', $recordIds)
            ->select([
                'versions.schema_id', 'versions.record_id', 'versions.revision', 'versions.owner_ref',
                'versions.schema_version', 'versions.values_json', 'versions.content_hash',
                'versions.operation', 'versions.created_by', 'versions.correlation_id', 'versions.created_at',
                'heads.current_hash as head_hash',
            ])
            ->get()
            ->all();
        $byId = [];
        foreach ($rows as $row) {
            $byId[(string) $row->record_id] = $row;
        }
        $records = [];
        foreach ($recordIds as $recordId) {
            $row = $byId[$recordId] ?? null;
            // A record purged between the page and this read is left out.
            if ($row === null) {
                continue;
            }
            $values = json_decode((string) $row->values_json, true);
            if (!is_array($values) || ($values !== [] && array_is_list($values))
                || !hash_equals((string) $row->content_hash, (string) $row->head_hash)
                || (int) $row->schema_version > $schema->ref->version) {
                throw new StorageRejected('storage_record_head_corrupt');
            }
            /** @var array<string, mixed> $values */
            $records[] = new StorageRecordVersion(
                new StorageRecordVersionRef((string) $row->schema_id, (string) $row->record_id, (int) $row->revision),
                (string) $row->owner_ref,
                $schema->ref,
                $this->converter->convert($schema->ref->schemaId, (int) $row->schema_version, $schema->ref->version, $values),
                (string) $row->content_hash,
                (string) $row->operation,
                (string) $row->created_by,
                $row->correlation_id === null ? null : (string) $row->correlation_id,
                (string) $row->created_at,
            );
        }

        return $records;
    }
}
