<?php

declare(strict_types=1);

namespace Larena\Storage\SitePack;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Larena\Core\Contracts\SiteBindings;
use Larena\Core\Exceptions\SiteBindingRejected;
use Larena\Core\Scope\ScopeRef;
use Larena\Storage\Contracts\LocalizedValues;
use Larena\Storage\Contracts\PublicationLifecycle;
use Larena\Storage\Contracts\StorageRecordVersionRef;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Contracts\StorageSitePackPlan;
use Larena\Storage\Contracts\StorageSitePackRun;
use Larena\Storage\Contracts\StructureRoleRegistry;
use Larena\Storage\Contracts\VersionedStorage;
use Larena\Storage\Enums\RelationDeletePolicy;
use Larena\Storage\Enums\RelationKind;
use Larena\Storage\Exceptions\PublicationRejected;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\DatabaseLocalizedValues;
use Larena\Storage\Runtime\DatabaseStorageWorkbench;
use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\Runtime\RelationPath;
use Larena\Storage\Runtime\StorageTransaction;
use Larena\Storage\DocumentPort\DatabaseDocumentPortStore;
use Larena\Storage\FirstRun\SitePagesStorage;
use Larena\Storage\SitePage\SitePageBlocksGuard;
use Larena\Storage\View\Site\PublishedSiteViewRegistry;
use stdClass;
use Throwable;

/**
 * The import engine of one run: it writes what its plan decided, phase by phase, each chunk with the run's position in
 * the same transaction (DatabaseStorageSitePack's lease-checked save), so a resumed import continues after the last
 * saved chunk and never writes a record twice.
 *
 * - structure: the new structure, «importing» (hidden, refusing workbench reads and writes) until finalize;
 * - files: the files the plan creates or remaps, through StorageSitePackFileImports (each content copied out of the
 *   pack, digest checked);
 * - records: CHUNK records a transaction (VersionedStorage::importRecord under the planned id, revisions renumbered
 *   1..n in source order, the values rewritten through the id map), their translations through the localized-values
 *   write path;
 * - relations: a second pass, in depth order, so a tree edge finds its parent's path;
 * - publications (only with `keep`): the role bindings first, then each publication state through the publication
 *   lifecycle: a key another record holds leaves that locale a draft (`publication_key_conflicts`); a schedule in
 *   the past is published by the sweep;
 * - finalize: counts against the plan, the role bindings (when not bound yet), the importing state cleared, the run
 *   done and audited, in one transaction.
 *
 * A merge (the plan put the records into the target's adopted structure, the site pages) writes no structure: it
 * checks the structure is still the one planned, removes the record the plan replaces (the starter Home page, still
 * untouched) before the first record is written, writes the records under the adopted schema's current version, each
 * owner ref the structure's prefix and owner field value (DatabaseStorageWorkbench::fieldOwnerRef()), else the pack's
 * owner ref when it has that prefix, else the prefix and a random part, never one another record holds.
 */
final class StorageSitePackImporter
{
    private const string RECORDS = 'larena_storage_records';
    private const string RELATIONS = 'larena_storage_record_relations';
    private const string BINDINGS = 'larena_storage_structure_role_bindings';

    private StorageSitePackValues $values;

    /** @var list<string> */
    private readonly array $localizedKeys;

    /**
     * @param array<string, mixed> $import the run's import options: structure_id, schema_id, descriptor, history_keep
     * @param Closure(array<string, mixed>): void $save saves the run under its lease (in the caller's transaction)
     * @param Closure(): void $tick between chunks
     * @param Closure(string, array<string, mixed>): void $emit the run's audit event
     */
    public function __construct(
        private readonly Connection $database,
        private readonly StorageSitePackRuns $runs,
        private readonly VersionedStorage $storage,
        private readonly DatabaseStorageWorkbench $workbench,
        private readonly StorageSitePackFileImports $fileImports,
        private readonly ?LocalizedValues $localized,
        private readonly ?PublicationLifecycle $publication,
        private readonly ?StructureRoleRegistry $roles,
        private readonly StorageSitePackPlan $plan,
        private readonly array $import,
        private readonly string $runRef,
        private readonly string $scopeRef,
        private readonly string $siteRef,
        private readonly string $actor,
        private readonly string $correlationId,
        private readonly string $staging,
        private readonly int $chunk,
        private readonly int $fileChunk,
        private readonly Closure $save,
        private readonly Closure $tick,
        private readonly Closure $emit,
        private readonly ?SiteBindings $siteBindings = null,
        // Whether a record takes a write (RecordWriteRules: an archived space). The tree's edges are written here, not
        // through DatabaseRecordRelations, so the rule is asked here as well.
        private readonly ?RecordWriteRules $rules = null,
        // Takes over the pack's marks of content moved into the page editor (SitePageBlocksGuard::carried()).
        private readonly ?SitePageBlocksGuard $pageContent = null,
    ) {
        $descriptor = is_array($import['descriptor'] ?? null) ? $import['descriptor'] : [];
        $keys = [];
        foreach (is_array($descriptor['fields'] ?? null) ? $descriptor['fields'] : [] as $field) {
            if (is_array($field) && ($field['localized'] ?? false) === true) {
                $keys[] = (string) $field['key'];
            }
        }
        $this->localizedKeys = $keys;
    }

    /**
     * Walks the import from its saved phase to its end.
     *
     * @param array<string, mixed> $cursor
     * @param array<string, int> $counts
     */
    public function walk(StorageSitePackSource $source, string $phase, array $cursor, array $counts, int $done): void
    {
        $structure = $source->structure;
        $sourceFields = is_array($structure['fields'] ?? null) ? $structure['fields'] : [];
        // The values are rewritten as the pack describes its fields (their record@1 targets as the pack names them).
        $this->values = new StorageSitePackValues($sourceFields, (string) $structure['id'], StorageSitePackIdMap::listTargets(
            $this->database, $this->scopeRef, $this->runRef, $source->sourceSchemaId(),
            is_string($this->import['schema_id'] ?? null) ? $this->import['schema_id'] : null,
        ));
        if ($phase === StorageSitePackRun::PHASE_STRUCTURE) {
            $this->structure();
            $phase = StorageSitePackRun::PHASE_FILES;
            $cursor = ['line' => 0];
            ($this->save)(['phase' => $phase, 'cursor' => self::json($cursor)]);
        }
        if ($phase === StorageSitePackRun::PHASE_FILES) {
            $counts = $this->files($source, (int) ($cursor['line'] ?? 0), $counts);
            $phase = StorageSitePackRun::PHASE_RECORDS;
            $cursor = ['part' => 1, 'line' => 0, 'depths' => []];
        }
        if ($phase === StorageSitePackRun::PHASE_RECORDS) {
            [$counts, $done, $depths] = $this->records($source, $cursor, $counts, $done);
            $phase = StorageSitePackRun::PHASE_RELATIONS;
            $cursor = ['depths' => $depths, 'index' => 0, 'part' => 1, 'line' => 0];
        }
        if ($phase === StorageSitePackRun::PHASE_RELATIONS) {
            $counts = $this->relations($source, $cursor, $counts);
            $phase = $this->keepsPublication() ? StorageSitePackRun::PHASE_PUBLICATIONS : StorageSitePackRun::PHASE_FINALIZE;
            $cursor = ['part' => 1, 'line' => 0];
        }
        if ($phase === StorageSitePackRun::PHASE_PUBLICATIONS) {
            $counts = $this->publications($source, $cursor, $counts);
            $phase = StorageSitePackRun::PHASE_FINALIZE;
        }
        if ($phase !== StorageSitePackRun::PHASE_FINALIZE) {
            throw new StorageRejected('storage_sitepack_run_corrupt');
        }
        $this->finalize($counts, $done);
    }

    private function merges(): bool
    {
        return ($this->import['merge'] ?? false) === true;
    }

    /** The schema version the records are written under: the new structure's first, or the adopted one's current. */
    private function schemaVersion(): int
    {
        return $this->merges() ? (int) ($this->import['schema_version'] ?? 0) : 1;
    }

    /** A merge: the adopted structure is still the one the plan read (its schema version, not importing). */
    private function assertMergeTarget(): void
    {
        $head = $this->database->table('larena_storage_workbench_structures')
            ->where('scope_ref', $this->scopeRef)
            ->where('structure_id', (string) $this->import['structure_id'])
            ->first();
        if (!$head instanceof stdClass || ($head->adopted_schema_id ?? null) !== $this->import['schema_id']
            || ($head->import_run_ref ?? null) !== null || (int) $head->current_schema_version !== $this->schemaVersion()) {
            throw new StorageRejected('storage_sitepack_plan_stale');
        }
    }

    private function structure(): void
    {
        if ($this->merges()) {
            $this->assertMergeTarget();

            return;
        }
        $structureId = (string) $this->import['structure_id'];
        $head = $this->database->table('larena_storage_workbench_structures')
            ->where('scope_ref', $this->scopeRef)
            ->where('structure_id', $structureId)
            ->first();
        if ($head instanceof stdClass) {
            // Created by this run before an interruption: resumed. Anything else took the id since the plan.
            if (($head->import_run_ref ?? null) !== $this->runRef || (string) $head->storage_schema_id !== $this->import['schema_id']) {
                throw new StorageRejected('storage_sitepack_plan_stale');
            }

            return;
        }
        /** @var array<string, mixed> $descriptor */
        $descriptor = $this->import['descriptor'];
        if (is_array($this->import['rules'] ?? null)) {
            // The pack's write rules: the structure has them before its first record, so the records are held to them.
            $descriptor['rules'] = $this->import['rules'];
        }
        $created = $this->workbench->createImportingStructure(
            $this->scopeRef,
            $descriptor,
            is_int($this->import['history_keep'] ?? null) ? $this->import['history_keep'] : null,
            $this->runRef,
            $this->actor,
            $this->correlationId,
        );
        if ($created->schema->schemaId !== $this->import['schema_id'] || $created->schema->version !== 1) {
            throw new StorageRejected('storage_sitepack_plan_stale');
        }
    }

    /**
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private function files(StorageSitePackSource $source, int $line, array $counts): array
    {
        $pending = 0;
        foreach ($source->assets($line) as $number => $asset) {
            $descriptor = $asset['descriptor'];
            $logicalRef = (string) $descriptor['logical_ref'];
            $row = $this->runs->idsFor($this->runRef, StorageSitePackRuns::ID_KIND_FILE, [$logicalRef])[$logicalRef] ?? null;
            if (!$row instanceof stdClass) {
                throw new StorageRejected('storage_sitepack_plan_stale');
            }
            $action = (string) $row->action;
            if ($action === 'reuse') {
                $counts['files_reused'] = ($counts['files_reused'] ?? 0) + 1;
            } else {
                $target = (string) $row->target_ref;
                if ($action === 'remap') {
                    $descriptor['logical_ref'] = $target;
                    $descriptor['public_id'] = StorageSitePackPlanner::uuid();
                }
                StorageSitePackExporter::directory($this->staging);
                $copy = $this->staging . '/blob-' . bin2hex(random_bytes(8));
                $source->copyBlob($asset['blob'], $copy);
                try {
                    $file = new StorageSitePackFile($descriptor, static fn (): mixed => @fopen($copy, 'rb'));
                    $created = $this->fileImports->import($this->siteRef, $file);
                } finally {
                    @unlink($copy);
                }
                if ($created !== $target) {
                    throw new StorageRejected('storage_sitepack_file_import_mismatch');
                }
                $counts['files_created'] = ($counts['files_created'] ?? 0) + 1;
                $counts['file_bytes'] = ($counts['file_bytes'] ?? 0) + (int) $descriptor['size_bytes'];
            }
            if (++$pending >= $this->fileChunk) {
                ($this->save)(['cursor' => self::json(['line' => $number]), 'counts_json' => self::json($counts)]);
                ($this->tick)();
                $pending = 0;
            }
        }
        ($this->save)([
            'phase' => StorageSitePackRun::PHASE_RECORDS,
            'cursor' => self::json(['part' => 1, 'line' => 0, 'depths' => []]),
            'counts_json' => self::json($counts),
        ]);
        ($this->tick)();

        return $counts;
    }

    /**
     * @param array<string, mixed> $cursor
     * @param array<string, int> $counts
     * @return array{0: array<string, int>, 1: int, 2: list<int>}
     */
    private function records(StorageSitePackSource $source, array $cursor, array $counts, int $done): array
    {
        $depths = [];
        foreach (is_array($cursor['depths'] ?? null) ? $cursor['depths'] : [] as $depth) {
            $depths[(int) $depth] = true;
        }
        $schema = new StorageSchemaVersionRef((string) $this->import['schema_id'], $this->schemaVersion());
        if ($this->merges()) {
            $this->assertMergeTarget();
            $counts = $this->replace($schema, $counts);
        }
        $part = (int) ($cursor['part'] ?? 1);
        $line = (int) ($cursor['line'] ?? 0);
        foreach (StorageSitePackSource::chunks($source->records($part, $line), $this->chunk) as $batch) {
            $lookup = $this->lookups(array_column($batch, 'record'));
            $this->database->transaction(function () use ($batch, &$counts, &$done, &$depths, $schema, $lookup): void {
                $last = ['part' => 1, 'line' => 0];
                foreach ($batch as $item) {
                    $this->record($item['record'], $schema, $lookup, $counts);
                    foreach ($item['record']['relations'] as $relation) {
                        $depths[(int) $relation['depth']] = true;
                    }
                    $done++;
                    $last = ['part' => $item['part'], 'line' => $item['line']];
                }
                $list = array_keys($depths);
                sort($list);
                ($this->save)([
                    'cursor' => self::json($last + ['depths' => $list]),
                    'done' => $done,
                    'counts_json' => self::json($counts),
                ]);
            });
            ($this->tick)();
        }
        $list = array_keys($depths);
        sort($list);
        ($this->save)([
            'phase' => StorageSitePackRun::PHASE_RELATIONS,
            'cursor' => self::json(['depths' => $list, 'index' => 0, 'part' => 1, 'line' => 0]),
        ]);

        return [$counts, $done, $list];
    }

    /**
     * A merge: removes the records the plan replaces (the starter Home page), each only while it is as the plan saw
     * it; one removed before an interruption is gone already.
     *
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private function replace(StorageSchemaVersionRef $schema, array $counts): array
    {
        $after = null;
        do {
            $rows = $this->runs->idsAfter($this->runRef, StorageSitePackRuns::ID_KIND_REPLACED, 'replaced', $after, 100);
            foreach ($rows as $row) {
                $after = (string) $row->source_ref;
                if (!$this->database->table(self::RECORDS)->where('schema_id', $schema->schemaId)->where('record_id', $after)->exists()) {
                    continue;
                }
                if (!StorageSitePackPlanner::untouchedStarterPage($this->database, $schema->schemaId, $after)) {
                    throw new StorageRejected('storage_sitepack_plan_stale');
                }
                $this->storage->purge([new StorageRecordVersionRef($schema->schemaId, $after, 1)], $this->actor, $this->correlationId);
                $counts['records_replaced'] = ($counts['records_replaced'] ?? 0) + 1;
                ($this->save)(['counts_json' => self::json($counts)]);
            }
        } while (count($rows) === 100);

        return $counts;
    }

    /**
     * The owner ref of a record a merge writes: the structure's prefix and its owner field's value, else the pack's
     * owner ref when it has the prefix, else the prefix and a random part; never one another record of the storage holds.
     *
     * @param array<string, mixed> $values the record's current values, rewritten
     */
    private function ownerRef(string $schemaId, array $values, mixed $packOwnerRef): string
    {
        $prefix = (string) ($this->import['owner_prefix'] ?? '');
        $field = is_string($this->import['owner_field'] ?? null) ? $this->import['owner_field'] : null;
        $candidates = [
            DatabaseStorageWorkbench::fieldOwnerRef($prefix, $field, $values),
            is_string($packOwnerRef) && str_starts_with($packOwnerRef, $prefix) && strlen($packOwnerRef) > strlen($prefix) ? $packOwnerRef : null,
        ];
        foreach ($candidates as $candidate) {
            if ($candidate !== null && !$this->database->table(self::RECORDS)->where('schema_id', $schemaId)->where('owner_ref', $candidate)->exists()) {
                return $candidate;
            }
        }

        return $prefix . bin2hex(random_bytes(16));
    }

    /**
     * @param array<string, mixed> $record
     * @param array{record: Closure(string, bool): ?string, user: Closure(string): bool, file: Closure(string): ?string, ids: array<string, string>, skipped: array<string, true>} $lookup
     * @param array<string, int> $counts
     */
    private function record(array $record, StorageSchemaVersionRef $schema, array $lookup, array &$counts): void
    {
        $recordId = $lookup['ids'][(string) $record['id']] ?? throw new StorageRejected('storage_sitepack_plan_stale');
        if (isset($lookup['skipped'][(string) $record['id']])) {
            // addMissing: the site has this page already; it stays as the person has it.
            if (!$this->database->table(self::RECORDS)->where('schema_id', $schema->schemaId)->where('record_id', $recordId)->exists()) {
                throw new StorageRejected('storage_sitepack_plan_stale');
            }
            $counts['records_skipped'] = ($counts['records_skipped'] ?? 0) + 1;

            return;
        }
        $versions = [];
        $translations = [];
        $last = count($record['versions']) - 1;
        foreach ($record['versions'] as $index => $version) {
            $rewritten = $this->values->rewrite($version['values'], $lookup['record'], $lookup['user'], $lookup['file'], $this->actor);
            $this->assertWritable($rewritten['issues']);
            $versions[] = $rewritten['values'] + [
                'larena_scope_ref' => $this->scopeRef,
                'larena_record_state' => $index === $last ? (string) $record['state'] : 'active',
            ];
            foreach ($version['localized'] as $locale => $values) {
                if ($this->leftOut((string) $locale)) {
                    continue;
                }
                $translated = $this->values->rewrite($values, $lookup['record'], $lookup['user'], $lookup['file'], $this->actor);
                $this->assertWritable($translated['issues']);
                if ($translated['values'] !== []) {
                    $translations[] = [$index + 1, (string) $locale, $translated['values']];
                }
            }
        }
        $this->storage->importRecord(
            $this->merges()
                ? $this->ownerRef($schema->schemaId, $versions[count($versions) - 1], $record['owner_ref'] ?? null)
                : 'workbench.record:' . bin2hex(random_bytes(16)),
            $schema,
            $recordId,
            $versions,
            $record['state'] === 'archived',
            $this->actor,
            $this->correlationId,
        );
        foreach ($translations as [$revision, $locale, $values]) {
            if ($this->localized === null) {
                throw new StorageRejected('storage_sitepack_localized_unavailable');
            }
            // The revisions this import has just written take their translations, an archived record's last one too.
            $this->localized instanceof DatabaseLocalizedValues
                ? $this->localized->writeImported($schema->schemaId, $recordId, $revision, $locale, $values, $this->localizedKeys, $this->actor, $this->correlationId)
                : $this->localized->write($schema->schemaId, $recordId, $revision, $locale, $values, $this->localizedKeys, $this->actor, [], false, $this->correlationId);
            $counts['localized_values'] = ($counts['localized_values'] ?? 0) + count($values);
        }
        if ($record['moved'] !== [] && $this->import['structure_id'] === SitePagesStorage::STRUCTURE_ID) {
            foreach ($record['versions'] as $index => $version) {
                $localized = array_filter($version['localized'], fn (string $locale): bool => !$this->leftOut($locale), ARRAY_FILTER_USE_KEY);
                $this->pageContent?->carried($schema->schemaId, $recordId, $index + 1, ['localized' => $localized] + $version, $record['moved'], $this->actor);
            }
        }
        $counts['records'] = ($counts['records'] ?? 0) + 1;
        $counts['versions'] = ($counts['versions'] ?? 0) + count($versions);
        if ($record['state'] === 'archived') {
            $counts['archived_records'] = ($counts['archived_records'] ?? 0) + 1;
        }
    }

    /** @param list<string> $issues */
    private function assertWritable(array $issues): void
    {
        foreach ($issues as $issue) {
            if (StorageSitePackValues::isError($issue)) {
                throw new StorageRejected('storage_sitepack_plan_stale');
            }
        }
    }

    /**
     * The id map for one chunk of records.
     *
     * @param list<array<string, mixed>> $records
     * @return array{record: Closure(string, bool): ?string, user: Closure(string): bool, file: Closure(string): ?string, ids: array<string, string>, skipped: array<string, true>}
     */
    private function lookups(array $records): array
    {
        $internal = [];
        $external = [];
        $users = [];
        $files = [];
        foreach ($records as $record) {
            $internal[(string) $record['id']] = true;
            foreach ($record['versions'] as $version) {
                foreach (array_merge([$version['values']], array_values($version['localized'])) as $set) {
                    $refs = $this->values->refs($set);
                    foreach ($refs['internal'] as $id) {
                        $internal[$id] = true;
                    }
                    foreach ($refs['external'] as $id) {
                        $external[$id] = true;
                    }
                    foreach ($refs['users'] as $user) {
                        $users[$user] = true;
                    }
                    foreach ($refs['files'] as $file) {
                        $files[$file] = true;
                    }
                }
            }
            foreach ($record['relations'] as $relation) {
                $internal[(string) $relation['to']] = true;
                $external[(string) $relation['to']] = true;
            }
        }
        $maps = StorageSitePackIdMap::lookup($this->runs, $this->runRef, array_keys($internal), array_keys($external));
        $kept = StorageSitePackIdMap::users($this->runs, $this->runRef, array_keys($users));
        $targets = StorageSitePackIdMap::files($this->runs, $this->runRef, array_keys($files));

        return [
            'record' => static fn (string $id, bool $inPack): ?string => $inPack
                ? ($maps['internal'][$id] ?? null)
                : ($maps['external'][$id] ?? $maps['internal'][$id] ?? null),
            'user' => static fn (string $user): bool => $kept[$user] ?? false,
            'file' => static fn (string $logicalRef): ?string => $targets[$logicalRef] ?? null,
            'ids' => $maps['internal'],
            'skipped' => $maps['skipped'],
        ];
    }

    /**
     * @param array<string, mixed> $cursor
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private function relations(StorageSitePackSource $source, array $cursor, array $counts): array
    {
        $depths = array_values(array_map('intval', is_array($cursor['depths'] ?? null) ? $cursor['depths'] : []));
        $schemaId = (string) $this->import['schema_id'];
        for ($index = (int) ($cursor['index'] ?? 0); $index < count($depths); $index++) {
            $depth = $depths[$index];
            $start = $index === (int) ($cursor['index'] ?? 0)
                ? ['part' => (int) ($cursor['part'] ?? 1), 'line' => (int) ($cursor['line'] ?? 0)]
                : ['part' => 1, 'line' => 0];
            foreach (StorageSitePackSource::chunks($this->withRelations($source->records($start['part'], $start['line'])), $this->chunk) as $batch) {
                $lookup = $this->lookups(array_column($batch, 'record'));
                $this->database->transaction(function () use ($batch, &$counts, $depth, $depths, $index, $schemaId, $lookup): void {
                    $last = ['part' => 1, 'line' => 0];
                    foreach ($batch as $item) {
                        foreach ($item['record']['relations'] as $relation) {
                            if ((int) $relation['depth'] === $depth) {
                                $counts = $this->relation($schemaId, $lookup, (string) $item['record']['id'], $relation, $counts);
                            }
                        }
                        $last = ['part' => $item['part'], 'line' => $item['line']];
                    }
                    ($this->save)([
                        'cursor' => self::json(['depths' => $depths, 'index' => $index] + $last),
                        'counts_json' => self::json($counts),
                    ]);
                });
                ($this->tick)();
            }
            ($this->save)(['cursor' => self::json(['depths' => $depths, 'index' => $index + 1, 'part' => 1, 'line' => 0])]);
        }
        ($this->save)([
            'phase' => $this->keepsPublication() ? StorageSitePackRun::PHASE_PUBLICATIONS : StorageSitePackRun::PHASE_FINALIZE,
            'cursor' => self::json(['part' => 1, 'line' => 0]),
            'counts_json' => self::json($counts),
        ]);

        return $counts;
    }

    /**
     * The records that have relations.
     *
     * @param iterable<int, array{part: int, line: int, record: array<string, mixed>}> $records
     * @return \Generator<int, array{part: int, line: int, record: array<string, mixed>}>
     */
    private function withRelations(iterable $records): \Generator
    {
        foreach ($records as $item) {
            if ($item['record']['relations'] !== []) {
                yield $item;
            }
        }
    }

    /**
     * One relation of a record, its ends through the id map; one whose target is not here is dropped.
     *
     * @param array{record: Closure(string, bool): ?string, user: Closure(string): bool, file: Closure(string): ?string, ids: array<string, string>, skipped: array<string, true>} $lookup
     * @param array<string, mixed> $relation
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private function relation(string $schemaId, array $lookup, string $sourceId, array $relation, array $counts): array
    {
        $from = $lookup['ids'][$sourceId] ?? throw new StorageRejected('storage_sitepack_plan_stale');
        if (isset($lookup['skipped'][$sourceId])) {
            // A page the site keeps as it is: its place in the tree is the person's.
            return $counts;
        }
        $to = ($lookup['record'])((string) $relation['to'], false);
        if ($to === null || $to === $from) {
            $counts['relations_dropped'] = ($counts['relations_dropped'] ?? 0) + 1;

            return $counts;
        }
        $key = (string) $relation['relation_key'];
        $kind = (string) $relation['kind'];
        $policy = (RelationDeletePolicy::tryFrom((string) ($relation['delete_policy'] ?? '')) ?? RelationDeletePolicy::Restrict)->value;
        $path = null;
        $depth = (int) $relation['depth'];
        $child = null;
        if (RelationKind::tryFrom($kind)?->isTree() === true) {
            $parent = $this->database->table(self::RELATIONS)
                ->where('relation_key', $key)
                ->where('tree_child_key', $to)
                ->first(['path']);
            $parentPath = $parent instanceof stdClass && is_string($parent->path) && $parent->path !== ''
                ? RelationPath::parse($parent->path)
                : RelationPath::root($to);
            if ($parentPath->contains($from)) {
                $counts['relations_dropped'] = ($counts['relations_dropped'] ?? 0) + 1;

                return $counts;
            }
            // A page is not put under a page of an archived space (larena-specs: an archived scope takes no write), as
            // the tree itself refuses it. The edge is written here because DatabaseRecordRelations::define() cannot
            // write it as an import must: with the pack's own order, without failing on an edge a resumed run has
            // written already, and without the tree's listeners. The run fails with the reason and leaves nothing.
            $this->rules?->assertWritable($schemaId, $from, $to);
            $childPath = $parentPath->child($from);
            $path = $childPath->toString();
            $depth = $childPath->depth();
            $child = $from;
        }
        $now = gmdate('Y-m-d H:i:s');
        $inserted = $this->database->table(self::RELATIONS)->insertOrIgnore([
            'relation_id' => $key . '|' . $from . '|' . $to,
            'relation_key' => $key,
            'schema_id' => $schemaId,
            'from_record_id' => $from,
            'to_record_id' => $to,
            'kind' => $kind,
            'tree_child_key' => $child,
            'path' => $path,
            'depth' => $depth,
            'order_index' => (int) $relation['order_index'],
            'delete_policy' => $policy,
            'status' => 'active',
            'created_by' => $this->actor,
            'correlation_id' => $this->correlationId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $counts[$inserted === 1 ? 'relations' : 'relations_dropped'] = ($counts[$inserted === 1 ? 'relations' : 'relations_dropped'] ?? 0) + 1;

        return $counts;
    }

    /**
     * @param array<string, mixed> $cursor
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private function publications(StorageSitePackSource $source, array $cursor, array $counts): array
    {
        if ($this->publication === null) {
            throw new StorageRejected('storage_sitepack_publication_unavailable');
        }
        // The site finds the storage by its roles, and a key is unique only once the structure is bound.
        $counts = $this->bindRoles($counts);
        $schemaId = (string) $this->import['schema_id'];
        foreach (StorageSitePackSource::chunks($source->records((int) ($cursor['part'] ?? 1), (int) ($cursor['line'] ?? 0)), $this->chunk) as $batch) {
            $counts = $this->publishBatch($batch, $schemaId, $counts);
        }
        ($this->save)(['phase' => StorageSitePackRun::PHASE_FINALIZE, 'cursor' => null, 'counts_json' => self::json($counts)]);

        return $counts;
    }

    /**
     * Each transition is the lifecycle's own transaction: a chunk replayed after an interruption publishes the same
     * revision again, which changes nothing a reader sees.
     *
     * @param list<array{part: int, line: int, record: array<string, mixed>}> $batch
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private function publishBatch(array $batch, string $schemaId, array $counts): array
    {
        if ($this->publication === null) {
            return $counts;
        }
        $ids = [];
        $skipped = [];
        foreach ($this->runs->idsFor($this->runRef, StorageSitePackRuns::ID_KIND_RECORD, array_map(static fn (array $item): string => (string) $item['record']['id'], $batch)) as $source => $row) {
            $ids[$source] = (string) $row->target_ref;
            if ($row->action === StorageSitePackIdMap::SKIP) {
                $skipped[$source] = true;
            }
        }
        $last = null;
        foreach ($batch as $item) {
            $record = $item['record'];
            $recordId = $ids[(string) $record['id']] ?? throw new StorageRejected('storage_sitepack_plan_stale');
            if (isset($skipped[(string) $record['id']])) {
                // Never published over: the page is the person's.
                $last = ['part' => $item['part'], 'line' => $item['line']];
                continue;
            }
            $revisions = StorageSitePackSource::revisions($record);
            foreach ($record['publication'] as $state) {
                $locale = (string) $state['locale'];
                if ($state['state'] === 'published' && is_int($state['revision'] ?? null) && isset($revisions[$state['revision']])) {
                    try {
                        $this->publication->publish($schemaId, $recordId, $this->siteRef, $locale, $revisions[$state['revision']], $this->actor, $this->correlationId);
                        $counts['publications'] = ($counts['publications'] ?? 0) + 1;
                    } catch (PublicationRejected $exception) {
                        $key = in_array($exception->reasonCode, ['key_conflict', \Larena\Storage\SitePage\SitePageRules::ADDRESS_TAKEN], true) ? 'publication_key_conflicts' : 'publications_skipped';
                        $counts[$key] = ($counts[$key] ?? 0) + 1;
                    }
                }
                if (is_int($state['scheduled_revision'] ?? null) && isset($revisions[$state['scheduled_revision']]) && is_string($state['scheduled_at'] ?? null)) {
                    try {
                        $this->publication->schedule($schemaId, $recordId, $this->siteRef, $locale, $revisions[$state['scheduled_revision']], self::moment($state['scheduled_at']), $this->actor, $this->correlationId);
                        $counts['schedules'] = ($counts['schedules'] ?? 0) + 1;
                    } catch (PublicationRejected) {
                        $counts['publications_skipped'] = ($counts['publications_skipped'] ?? 0) + 1;
                    }
                }
            }
            $last = ['part' => $item['part'], 'line' => $item['line']];
        }
        ($this->save)(['cursor' => self::json($last ?? ['part' => 1, 'line' => 0]), 'counts_json' => self::json($counts)]);
        ($this->tick)();

        return $counts;
    }

    /**
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private function bindRoles(array $counts): array
    {
        if (($counts['roles_done'] ?? 0) === 1) {
            return $counts;
        }
        $schemaId = (string) $this->import['schema_id'];
        $fields = $this->storage->schemaVersion(new StorageSchemaVersionRef($schemaId, $this->schemaVersion()))->fields;
        foreach ($this->plan->roles as $role) {
            if ($role['action'] !== 'bind' || $this->roles === null) {
                continue;
            }
            $bound = $this->database->getSchemaBuilder()->hasTable(self::BINDINGS) && $this->database->table(self::BINDINGS)
                ->where('role_ref', $role['role_ref'])->where('schema_id', $schemaId)->where('scope_ref', $this->siteRef)
                ->where('status', 'active')->exists();
            if ($bound) {
                continue;
            }
            try {
                // The source structure was bound to this role, so it declared the role's relations and lifecycle:
                // the binding carries them again, or the role (and the key uniqueness it guards) would silently not bind.
                $definition = $this->roles->read($role['role_ref']);
                if ($definition === null) {
                    throw new StorageRejected('storage_sitepack_role_unknown');
                }
                $this->roles->bindStructure($role['role_ref'], $schemaId, $this->siteRef, $fields, $this->actor,
                    array_map(static fn (array $relation): string => $relation['relation_key'], $definition->requiredRelations),
                    $definition->lifecycle->value, $this->correlationId);
                $counts['roles_bound'] = ($counts['roles_bound'] ?? 0) + 1;
            } catch (Throwable $failure) {
                StorageTransaction::assertStands($this->database, $failure);
                $counts['roles_skipped'] = ($counts['roles_skipped'] ?? 0) + 1;
            }
        }
        $counts['roles_done'] = 1;
        ($this->save)(['counts_json' => self::json($counts)]);

        return $counts;
    }

    /**
     * The domains the plan said it adds, with the import's last transaction: a domain taken since the plan fails the
     * whole import, and nothing of it stays.
     *
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private function addDomains(array $counts): array
    {
        $entries = $this->import['site_bindings'] ?? null;
        if (!is_array($entries) || $entries === []) {
            return $counts;
        }
        $site = ScopeRef::tryParse($this->siteRef);
        if ($this->siteBindings === null || $site === null) {
            throw new StorageRejected('storage_sitepack_plan_stale');
        }
        try {
            $this->siteBindings->add($site, array_values($entries), $this->actor);
        } catch (SiteBindingRejected) {
            throw new StorageRejected('storage_sitepack_site_domains_refused');
        }
        $counts['domains_added'] = count($entries);

        return $counts;
    }

    /** @param array<string, int> $counts */
    private function finalize(array $counts, int $done): void
    {
        $this->database->transaction(function () use ($counts, $done): void {
            $total = (int) ($this->plan->records['total'] ?? -1);
            if ($done !== $total || (int) ($counts['records'] ?? 0) + (int) ($counts['records_skipped'] ?? 0) !== $total
                || (int) ($counts['records_skipped'] ?? 0) !== (int) ($this->plan->records['skip'] ?? 0)
                || (int) ($counts['files_created'] ?? 0) !== (int) ($this->plan->files['create'] ?? 0) + (int) ($this->plan->files['remap'] ?? 0)) {
                throw new StorageRejected('storage_sitepack_import_count_mismatch');
            }
            $counts = $this->bindRoles($counts);
            unset($counts['roles_done']);
            $counts = $this->addDomains($counts);
            if ($this->merges()) {
                $this->assertMergeTarget();
            } elseif (!$this->workbench->finishImportingStructure($this->scopeRef, (string) $this->import['structure_id'], $this->runRef)) {
                throw new StorageRejected('storage_sitepack_plan_stale');
            }
            $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
            ($this->save)([
                'state' => StorageSitePackRun::STATE_DONE,
                'phase' => StorageSitePackRun::PHASE_DONE,
                'cursor' => null,
                'counts_json' => self::json($counts),
                'lease_ref' => null,
                'reason' => null,
                'finished_at' => $now,
            ]);
            $row = $this->runs->row($this->runRef);
            ($this->emit)(\Larena\Storage\Audit\StorageSitePackAuditEventCatalog::IMPORTED, $counts + [
                'plan_digest' => $row === null ? '' : (string) $row->plan_digest,
                'target_structure_id' => (string) $this->import['structure_id'],
                'schema_id' => (string) $this->import['schema_id'],
            ] + (($this->plan->options['add_missing'] ?? false) === true ? ['add_missing' => true] : []));
        });
    }

    /** An addMissing import leaves out its translations into a language the site does not declare (the plan's warning). */
    private function leftOut(string $locale): bool
    {
        $declared = $this->plan->options['declared_locales'] ?? null;

        return ($this->plan->options['add_missing'] ?? false) === true && is_array($declared) && !in_array($locale, $declared, true);
    }

        private function keepsPublication(): bool
    {
        return ($this->plan->publication['mode'] ?? 'draft') === 'keep';
    }

    /**
     * Removes everything an import wrote to the site (records, versions, translations, publication states, relations,
     * the structure and its schema and витрины), while its structure is still importing. Files it created stay; the
     * run reports them. Idempotent; in chunks, each its own transaction.
     */
    public static function discard(Connection $database, DatabaseStorageWorkbench $workbench, string $runRef, string $scopeRef, ?string $structureId, ?string $schemaId): void
    {
        if ($structureId === null || $schemaId === null) {
            return;
        }
        $head = $database->table('larena_storage_workbench_structures')
            ->where('scope_ref', $scopeRef)
            ->where('structure_id', $structureId)
            ->first(['import_run_ref', 'storage_schema_id']);
        if (!$head instanceof stdClass || ($head->import_run_ref ?? null) !== $runRef || (string) $head->storage_schema_id !== $schemaId) {
            return;
        }
        $schema = $database->getSchemaBuilder();
        $tables = [];
        // The records' keys (RecordWriteRules) go with them, like their other rows.
        foreach (['larena_storage_localized_values', 'larena_storage_publication_states', 'larena_storage_publication_log', 'larena_storage_published_keys', RecordWriteRules::KEYS, DatabaseDocumentPortStore::RECEIPTS_TABLE] as $table) {
            if ($schema->hasTable($table)) {
                $tables[] = $table;
            }
        }
        $relations = $schema->hasTable(self::RELATIONS);
        do {
            /** @var list<string> $ids */
            $ids = array_map('strval', $database->table(self::RECORDS)->where('schema_id', $schemaId)->orderBy('record_id')->limit(500)->pluck('record_id')->all());
            if ($ids === []) {
                break;
            }
            $database->transaction(static function () use ($database, $ids, $schemaId, $tables, $relations): void {
                if ($relations) {
                    $database->table(self::RELATIONS)
                        ->where(static function ($query) use ($ids): void {
                            $query->whereIn('from_record_id', $ids)->orWhereIn('to_record_id', $ids);
                        })
                        ->delete();
                }
                foreach ($tables as $table) {
                    $database->table($table)->where('schema_id', $schemaId)->whereIn('record_id', $ids)->delete();
                }
                (new PublishedSiteViewRegistry($database, 0.0))->deleteRecords($schemaId, $ids);
                $database->table('larena_storage_record_versions')->where('schema_id', $schemaId)->whereIn('record_id', $ids)->delete();
                $database->table(self::RECORDS)->where('schema_id', $schemaId)->whereIn('record_id', $ids)->delete();
            });
        } while (true);
        if ($relations) {
            $database->table(self::RELATIONS)->where('schema_id', $schemaId)->delete();
        }
        if ($schema->hasTable('larena_storage_published_key_sets')) {
            $database->table('larena_storage_published_key_sets')->where('schema_id', $schemaId)->delete();
        }
        $workbench->discardImportingStructure($scopeRef, $structureId, $runRef);
    }

    /**
     * Removes the records a merge run wrote into the adopted structure (the targets of its id map whose first
     * version the run wrote, under its correlation id), with their versions, translations, publication states and
     * relations; the structure, its schema and every other record stay. The page it replaced is not brought back: the site is left without pages, and a new plan finds it empty.
     * Idempotent; in chunks, each its own transaction.
     */
    public static function discardMerged(Connection $database, StorageSitePackRuns $runs, string $runRef, ?string $schemaId, string $correlationId): void
    {
        if ($schemaId === null || $correlationId === '') {
            return;
        }
        $schema = $database->getSchemaBuilder();
        $tables = [];
        // The records' keys (RecordWriteRules) go with them, like their other rows.
        foreach (['larena_storage_localized_values', 'larena_storage_publication_states', 'larena_storage_publication_log', 'larena_storage_published_keys', RecordWriteRules::KEYS, DatabaseDocumentPortStore::RECEIPTS_TABLE] as $table) {
            if ($schema->hasTable($table)) {
                $tables[] = $table;
            }
        }
        $relations = $schema->hasTable(self::RELATIONS);
        $after = null;
        do {
            $rows = $runs->idsAfter($runRef, StorageSitePackRuns::ID_KIND_RECORD, null, $after, 500);
            $targets = [];
            foreach ($rows as $row) {
                $after = (string) $row->source_ref;
                if (is_string($row->target_ref) && $row->target_ref !== '') {
                    $targets[] = $row->target_ref;
                }
            }
            /** @var list<string> $ids */
            $ids = $targets === [] ? [] : array_map('strval', $database->table('larena_storage_record_versions')->where('schema_id', $schemaId)
                ->whereIn('record_id', $targets)->where('revision', 1)->where('correlation_id', \Larena\Storage\Runtime\VersionedStorage::recordCorrelationId($correlationId))->pluck('record_id')->all());
            if ($ids !== []) {
                $database->transaction(static function () use ($database, $ids, $schemaId, $tables, $relations): void {
                    if ($relations) {
                        $database->table(self::RELATIONS)
                            ->where(static function ($query) use ($ids): void {
                                $query->whereIn('from_record_id', $ids)->orWhereIn('to_record_id', $ids);
                            })
                            ->delete();
                    }
                    foreach ($tables as $table) {
                        $database->table($table)->where('schema_id', $schemaId)->whereIn('record_id', $ids)->delete();
                    }
                    (new PublishedSiteViewRegistry($database, 0.0))->deleteRecords($schemaId, $ids);
                    $database->table('larena_storage_record_versions')->where('schema_id', $schemaId)->whereIn('record_id', $ids)->delete();
                    $database->table(self::RECORDS)->where('schema_id', $schemaId)->whereIn('record_id', $ids)->delete();
                });
            }
        } while (count($rows) === 500);
    }

    /** A pack's ISO time (`…T…Z`) as the stored UTC form. */
    private static function moment(string $value): string
    {
        try {
            return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            throw new StorageRejected('storage_sitepack_record_invalid');
        }
    }

    private static function json(mixed $value): string
    {
        return json_encode($value === [] ? new stdClass() : $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
