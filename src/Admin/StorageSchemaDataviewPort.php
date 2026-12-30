<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Translation\Translator;
use InvalidArgumentException;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Admin\Dataview\AdminDataviewColumnSettings;
use Larena\Admin\Runtime\AdminDataviewCells;
use Larena\Core\Contracts\ScopeRefResolver;
use Larena\Property\Contracts\PropertyFieldDefinition;
use Larena\Property\Contracts\PropertyReferenceLabelResolver;
use Larena\Property\Contracts\PropertyRenderContext;
use Larena\Property\Runtime\PropertyDisplayProjector;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Contracts\StorageRecordSearchQuery;
use Larena\Storage\Contracts\StorageRecordVersion;
use Larena\Storage\Contracts\StorageWorkbenchStructure;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Runtime\StorageTransaction;
use Larena\Storage\Sites\SchemaSites;
use Throwable;

/**
 * The data view port (simai.dataview-port) of a schema a package declares ({@see StorageSchemaScreens}): the same list
 * a workbench storage has ({@see StorageWorkbenchDataviewPort}) over the schema's records.
 *
 * - query.change: a numbered page of StorageRecordSearch (B1): the search box in the declared search fields, the
 *   toolbar's filters as the workbench list reads them, sorting by the declared fields, archived records on request.
 * - view.*, settings.save_*, preferences.save: the workbench list's own saved views, column settings and view state
 *   ({@see DataviewListIntents}), kept under the schema id.
 * - bulk.apply_selected (action `archive`): the selected records to the archive at their revisions in one transaction,
 *   after the person confirmed exactly that batch (dataview port 1.14.0); needs storage.record.delete.
 * - A `reason` in the payload of an archive or of `make_primary` (D-4) goes to each change's Audit event.
 * - record.open / record.mutate: open, edit (storage.record.update), archive (storage.record.delete) and, where the
 *   schema declares a main record, `make_primary` («Сделать основным», VersionedStorage::switchPrimary).
 *
 * A schema whose screen only reads (`readonly`, T-040) offers none of the writes: its rows only open, and an archive,
 * an edit or «Сделать основным» is refused (`schema_readonly`) whatever the person's rights. A related list of a card
 * keeps the order its declaration gives (`related[].sort`) while the person sorts nothing.
 *
 * A list in the card of another record names that card in the payload (`related`: {collection, group, record_id}, Z-056):
 * the rows are then kept to it here, whatever filter the page sends, a filter Storage cannot take never opens the rest of
 * the schema, the rows offer only what the card's schema declares (`related[].actions`) while the card's record is not
 * archived, and an action is refused for a row that is not of that card. Refusals and conflicts come with their words.
 *
 * Rights are Storage's own operations: storage.record.list and .read to list.
 */
final readonly class StorageSchemaDataviewPort
{
    private PropertyDisplayProjector $projector;
    private DataviewListIntents $views;

    public function __construct(
        private StorageSchemaRecords $records,
        private DataviewListPreferences $lists,
        private StorageReferenceLabelResolver $labels,
        private Translator $translator,
        ExceptionHandler $exceptions,
        private ?SchemaSites $sites = null,
        private ?ScopeRefResolver $scopes = null,
        // The person's saved filters (port capability saved-filters), kept by the admin's helper.
        ?AdminDataviewColumnSettings $filters = null,
    ) {
        $this->projector = new PropertyDisplayProjector(PropertyTypeRegistry::builtIns());
        $this->views = new DataviewListIntents($lists, $translator, $exceptions,
            fn (string $actor, string $scope, string $schemaId): StorageWorkbenchStructure => $this->records->structure($scope, $schemaId, $actor),
            fn (string $actor, string $scope, string $schemaId, array $query): array => $this->answer($actor, $scope, $schemaId, $query, null), schemaRecords: true, filters: $filters);
    }

    /** @return array<string,bool> */
    public function capabilities(string $actor): array
    {
        $shared = $this->lists->offersShared($actor);

        return ['saved-views' => true, 'shared-saved-views' => $shared, 'shared-column-settings' => $shared,
            'bulk-under-filter' => false, 'row-actions' => true, 'personal-preferences' => StorageWorkbenchDataviewPort::preferencesOffered(),
            'saved-filters' => $this->views->keepsFilters()];
    }

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    public function raise(string $actor, string $scope, string $schemaId, string $intent, array $payload): array
    {
        if (!$this->records->declared($schemaId)) {
            return ['answer' => 'unavailable', 'reason' => 'collection_unavailable'];
        }
        if (!$this->takesScope($actor, $scope)) {
            return ['answer' => 'refused', 'reason' => 'access_denied']
                + ($intent === 'query.change' && is_int($payload['sequence'] ?? null) ? ['sequence' => $payload['sequence']] : []);
        }
        $related = null;
        if (($payload['related'] ?? null) !== null) {
            $related = $this->records->relatedTo($schemaId, $payload['related'], $actor);
            if (!isset($related['owner'])) {
                return $related + ($intent === 'query.change' && is_int($payload['sequence'] ?? null) ? ['sequence' => $payload['sequence']] : []);
            }
            if (!in_array($intent, ['query.change', 'record.open', 'record.mutate'], true)) {
                return $this->records->relatedRefusal(StorageSchemaRecords::RELATION_UNOFFERED);
            }
        }
        $sequence = $payload['sequence'] ?? null;
        if ($intent === 'query.change') {
            if (!is_int($sequence) || $sequence < 1) {
                return ['answer' => 'refused', 'reason' => 'query_invalid'];
            }
            // A list in the card of another record is that card's part: the person's filters of the whole list are not its.
            if ($related !== null || !$this->views->keepsFilters() || !is_array($payload['query'] ?? null)) {
                return $this->answer($actor, $scope, $schemaId, $payload['query'] ?? null, $sequence, $related);
            }
        }
        try {
            $structure = $this->records->structure($scope, $schemaId, $actor);
        } catch (Throwable) {
            if ($intent === 'query.change') {
                return $this->answer($actor, $scope, $schemaId, $payload['query'], $sequence);
            }

            return $this->records->undeclared($actor, 'storage.record.list', $schemaId) ?? ['answer' => 'refused', 'reason' => 'access_denied'];
        }
        if ($intent === 'query.change' && is_int($sequence)) {
            return $this->views->query($actor, $structure, $payload,
                fn (array $payload): array => $this->answer($actor, $scope, $schemaId, $payload['query'], $sequence, null, $structure));
        }
        // A `readonly` screen's records are only read here (T-040): its writes are refused before anything is looked up.
        if (in_array($intent, ['bulk.apply_selected', 'record.mutate'], true) && $this->records->readonly($schemaId)) {
            return ['answer' => 'refused', 'reason' => 'schema_readonly'];
        }

        return match ($intent) {
            'bulk.apply_selected' => $this->archiveSelected($actor, $schemaId, $payload),
            'record.open', 'record.mutate' => $related === null ? $this->record($actor, $schemaId, $intent, $payload)
                : $this->worded($this->relatedRecord($actor, $schemaId, $intent, $payload, $related)),
            'settings.save_personal', 'settings.save_shared' => $this->views->settings($actor, $scope, $schemaId, $intent, $payload),
            'view.open', 'view.save', 'view.delete' => $this->views->view($actor, $scope, $schemaId, $intent, $payload),
            'view.reset', 'views.reset' => $this->views->resetView($actor, $scope, $schemaId, $payload),
            'preferences.save' => $this->views->preferences($actor, $scope, $schemaId, $payload),
            'filter.save', 'filter.update', 'filter.rename', 'filter.default', 'filter.share',
            'filter.delete' => $this->views->filter($actor, $scope, $schemaId, $intent, $payload),
            'view.save_shared' => $this->views->view($actor, $scope, $schemaId, 'view.save', ['target' => 'shared'] + $payload),
            'view.create_record' => is_string($this->records->screen($schemaId)['owner_prefix']) && $this->records->may($actor, 'storage.record.create', $schemaId)
                ? ['answer' => 'applied']
                : $this->records->undeclared($actor, 'storage.record.create', $schemaId) ?? ['answer' => 'unavailable', 'reason' => 'record_create_unavailable'],
            default => ['answer' => 'unavailable', 'reason' => 'capability-not-provided'],
        };
    }

    /**
     * The scope a page names: a site the person works in, or the packages' own page name, which is no site's
     * ({@see StorageSchemaScreens::PAGE_SCOPE}). A name core does not know is no scope.
     */
    private function takesScope(string $actor, string $scope): bool
    {
        if (preg_match(StorageSchemaScreens::SCOPE_NAME, $scope) !== 1) {
            return false;
        }
        if ($this->scopes?->resolve($scope) === null) {
            return $scope === StorageSchemaScreens::PAGE_SCOPE;
        }

        return $this->sites === null || $this->sites->worksInScope($actor, $scope);
    }

    /**
     * One query of the list. A query that names an open saved view shows that view's column layout; its filters,
     * search and sort stay what the person asked for. In the card of another record ($related) the rows are its own.
     *
     * @param array{related:array<string,mixed>,owner:StorageRecordVersion}|null $related
     * @return array<string,mixed>
     */
    private function answer(string $actor, string $scope, string $schemaId, mixed $asked, ?int $sequence, ?array $related = null, ?StorageWorkbenchStructure $structure = null): array
    {
        $echoSequence = $sequence === null ? [] : ['sequence' => $sequence];
        if (!is_array($asked) || ($asked !== [] && array_is_list($asked))) {
            return ['answer' => 'refused', 'reason' => 'query_invalid'] + $echoSequence;
        }
        $page = $asked['page'] ?? 1;
        $perPage = $asked['per_page'] ?? 20;
        $search = $asked['search'] ?? '';
        $sort = $asked['sort'] ?? [];
        $chosen = $asked['filters'] ?? [];
        $archived = $asked['include_archived'] ?? false;
        $savedViewId = $asked['saved_view_id'] ?? null;
        if (is_string($search) && mb_strlen($search) > 100) {
            return ['answer' => 'refused', 'reason' => 'query_invalid',
                'message' => $this->translator->get('larena-storage::admin.section.search_too_long', ['max' => 100])] + $echoSequence;
        }
        if (!is_int($page) || $page < 1 || $page > 1000 || !is_int($perPage) || $perPage < 1 || $perPage > 100
            || !is_string($search) || !is_bool($archived)
            || !is_array($sort) || !array_is_list($sort) || count($sort) > 3
            || !is_array($chosen) || ($chosen !== [] && array_is_list($chosen)) || count($chosen) > 20
            || ($savedViewId !== null && (!is_string($savedViewId) || preg_match(DataviewListPreferences::SAVED_VIEW_ID, $savedViewId) !== 1))) {
            return ['answer' => 'refused', 'reason' => 'query_invalid'] + $echoSequence;
        }
        $search = trim($search);
        try {
            $structure ??= $this->records->structure($scope, $schemaId, $actor);
        } catch (Throwable) {
            return ($this->records->undeclared($actor, 'storage.record.list', $schemaId) ?? ['answer' => 'refused', 'reason' => 'access_denied']) + $echoSequence;
        }
        $fields = $structure->fields;
        // The card's own condition: the page neither sets nor lifts it.
        $kept = $related === null ? [] : [(string) $related['related']['field'] => ['operator' => 'eq', 'value' => $related['owner']->ref->recordId]];
        $chosen = array_diff_key($chosen, $kept);
        // The toolbar's filters in Storage's shape, each checked against its field's operators; one that does not fit
        // refuses the list, as on the workbench list.
        ['filters' => $translated, 'rejected' => $rejected] = DataviewFilterQuery::fromDataview($chosen, array_column($fields, 'key'));
        $filters = [];
        foreach ($translated as $key => $filter) {
            try {
                $filters += $this->lists->queryFilters($structure, [$key => $filter], $asked['context'] ?? null);
            } catch (InvalidArgumentException) {
                $rejected[] = $key;
            }
        }
        if ($rejected !== []) {
            return DataviewFilterQuery::refused($rejected, $chosen, $fields, $this->translator) + $echoSequence;
        }
        $filters = $kept + $filters;
        $sortable = $this->records->sortable($schemaId, $fields);
        $order = [];
        foreach ($sort as $entry) {
            if (!is_array($entry) || !is_string($entry['key'] ?? null) || !in_array($entry['direction'] ?? null, ['asc', 'desc'], true)
                || !in_array($entry['key'], $sortable, true)) {
                return ['answer' => 'refused', 'reason' => 'sort_invalid'] + $echoSequence;
            }
            $order[] = ['field' => $entry['key'], 'direction' => $entry['direction']];
        }
        // Unless the person sorts: the order a card's related list declares for its records (filtered by its pointing
        // field), else the newest first.
        if ($order === []) {
            try {
                $declaredOrder = $this->records->relatedOrder($schemaId, array_map('strval', array_keys($chosen + $kept)));
            } catch (StorageRejected $refused) {
                return ['answer' => 'refused', 'reason' => $refused->reasonCode] + $echoSequence;
            }
            $order = [$declaredOrder ?? ['field' => '_created_at', 'direction' => 'desc']];
        }
        $sortable = array_values(array_unique([...$sortable, '_created_at']));
        // The declared order's field is sorted by even where the person may not choose it.
        $ordered = array_values(array_unique([...$sortable, ...array_column($order, 'field')]));
        $textFields = $this->records->searchFields($schemaId, $fields);
        $read = fn (array $filters, int $page): \Larena\Storage\Contracts\StorageRecordSearchPage => $this->records->search(new StorageRecordSearchQuery(
            $schemaId, $search === '' ? null : $search, $search === '' ? [] : $textFields, $filters, $order, $ordered, $page, $perPage, $archived), $actor);
        try {
            try {
                $found = $read($filters, $page);
            } catch (StorageRejected $refused) {
                // A value Storage refuses (a malformed date): the rows without the filters are not the answer. A page past the end (the list shrank meanwhile) is an empty page.
                if ($refused->reasonCode === 'storage_record_search_invalid' && $page > 1) {
                    $found = $read($filters, 1);
                    $found = new \Larena\Storage\Contracts\StorageRecordSearchPage([], $page, $perPage, $found->total, $found->totalExact);
                } elseif ($filters !== $kept && $refused->reasonCode !== DatabaseStorageRecordSearch::NOT_READY) {
                    return DataviewFilterQuery::refused(array_keys(array_diff_key($filters, $kept)), $chosen, $fields, $this->translator) + $echoSequence;
                } else {
                    throw $refused;
                }
            }
        } catch (StorageRejected $refused) {
            return ['answer' => $refused->reasonCode === DatabaseStorageRecordSearch::NOT_READY ? 'unavailable' : 'refused',
                'reason' => $refused->reasonCode] + $echoSequence;
        } catch (AccessMutationRejected) {
            return ['answer' => 'refused', 'reason' => 'access_denied'] + $echoSequence;
        }
        $mayUpdate = $this->records->shows($actor, 'storage.record.update', $schemaId);
        $primary = $this->records->primary($schemaId);
        // In a card only what its schema declares for the list, and nothing once the card's record is archived.
        $offers = $related === null ? null
            : (StorageSchemaRecords::archived($related['owner']) ? [] : $this->records->relatedOffers($related['related'], $actor)['actions']);
        $locale = $this->translator->getLocale();
        $context = PropertyRenderContext::admin($locale !== '' ? $locale : 'en', false, $actor, $scope);
        $rows = [];
        // The labels of the page's references: the scope and the rights asked once for the answer, the records the
        // rows point at read together.
        $labels = $this->labels->page($fields, array_map(static fn (StorageRecordVersion $record): array => $record->values, $found->records), $context);
        foreach ($found->records as $record) {
            $active = !StorageSchemaRecords::archived($record);
            $actions = ['record.view'];
            if ($active && $mayUpdate) {
                if ($offers === null || in_array('edit', $offers, true)) {
                    $actions[] = 'record.edit';
                }
                if (($offers === null || in_array('make_primary', $offers, true)) && is_array($primary) && ($record->values[$primary['field']] ?? false) !== true) {
                    $actions[] = 'record.make_primary';
                }
            }
            $rows[] = ['id' => $record->ref->recordId, 'revision' => $record->ref->revision, 'actions' => $actions,
                'display_values' => $this->display($fields, $record, $context, $labels)];
        }
        $offered = array_values(array_unique(array_merge(['record.view'], ...array_column($rows, 'actions'))));
        $rowActions = [];
        foreach (['record.view' => 'larena-admin::admin.row_actions.view', 'record.edit' => 'larena-admin::admin.row_actions.edit',
            'record.make_primary' => 'larena-storage::admin.schema_screens.make_primary'] as $actionId => $key) {
            if (in_array($actionId, $offered, true)) {
                $label = $this->translator->get($key);
                $rowActions[] = ['id' => $actionId, 'label' => is_string($label) && $label !== $key ? $label : $actionId];
            }
        }
        $settings = $this->views->settingsData($actor, $scope, $structure, $fields, $savedViewId);

        return ['answer' => 'applied', ...$echoSequence, 'data' => [
            'columns' => array_map(static fn (array $column): array => ['sortable' => in_array($column['key'], $sortable, true)] + $column,
                $settings['columns']),
            'records' => $rows, 'row_actions' => $rowActions,
            'total' => $found->total,
            'total_exact' => $found->totalExact,
            'echo' => DataviewFilterQuery::echoed($asked, $chosen, array_diff_key($filters, $kept), array_map('strval', array_column($fields, 'key'))) + ['filters_rejected' => [],
                'search' => $search, 'sort' => $sort, 'page' => $page, 'per_page' => $perPage, 'include_archived' => $archived],
            ...array_diff_key($settings, ['columns' => true]),
            ...$this->views->viewState($actor, $scope, $schemaId),
            'capabilities' => $this->capabilities($actor),
        ]];
    }

    /**
     * A record's values as the list shows them; an encrypted field shows nothing (its value is sealed).
     *
     * @param list<array<string,mixed>> $fields @return array<string,mixed>
     */
    private function display(array $fields, StorageRecordVersion $record, PropertyRenderContext $context, PropertyReferenceLabelResolver $labels): array
    {
        $display = [];
        foreach ($fields as $field) {
            $key = (string) $field['key'];
            if (($field['encrypted'] ?? false) === true) {
                $display[$key] = AdminDataviewCells::value($field, $record->values[$key] ?? null, null, null);
                continue;
            }
            $projection = $this->projector->project(
                PropertyFieldDefinition::make($key, (string) $field['type'], 'lang:'.$key, $field['constraints'], $field['required'] === true),
                is_int($field['type_version']) ? $field['type_version'] : 1,
                $record->values[$key] ?? null, $context, $labels,
            );
            $display[$key] = AdminDataviewCells::value($field, $record->values[$key] ?? null, $projection->status === 'present' ? $projection->text : null, null);
        }

        return $display;
    }

    /**
     * The selected records to the archive, each at the revision the person saw. A stale row is a conflict first; a
     * selection that holds is archived only once the person confirmed exactly this batch (a digest of it).
     *
     * @param array<string,mixed> $payload @return array<string,mixed>
     */
    private function archiveSelected(string $actor, string $schemaId, array $payload): array
    {
        if (!$this->records->may($actor, 'storage.record.delete', $schemaId)) {
            return $this->records->undeclared($actor, 'storage.record.delete', $schemaId) ?? ['answer' => 'refused', 'reason' => 'bulk_archive_denied'];
        }
        $ids = $payload['record_ids'] ?? null;
        $revisions = $payload['revisions'] ?? null;
        if (($payload['action_id'] ?? null) !== 'archive'
            || !is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > 100
            || !is_array($revisions) || array_is_list($revisions) || count($revisions) !== count($ids)) {
            return ['answer' => 'refused', 'reason' => 'selection_invalid'];
        }
        $reason = DataviewListIntents::changeReason($payload);
        if ($reason === false) {
            return ['answer' => 'refused', 'reason' => 'reason_invalid'];
        }
        $versions = [];
        $expected = [];
        foreach ($ids as $id) {
            if (!is_string($id) || isset($expected[$id]) || !is_int($revisions[$id] ?? null) || $revisions[$id] < 1) {
                return ['answer' => 'refused', 'reason' => 'selection_invalid'];
            }
            $version = $this->readOrNull($schemaId, $id, $actor);
            if ($version === null) {
                return ['answer' => 'refused', 'reason' => 'record_unavailable'];
            }
            if (StorageSchemaRecords::archived($version)) {
                return ['answer' => 'refused', 'reason' => 'record_not_active'];
            }
            if ($version->ref->revision !== $revisions[$id]) {
                return ['answer' => 'conflict', 'conflicts' => [$id => $version->ref->revision]];
            }
            $versions[] = $version;
            $expected[$id] = $revisions[$id];
        }
        $digest = hash('sha256', (string) json_encode([$actor, $schemaId, 'archive', $expected]));
        $confirm = $payload['confirm'] ?? null;
        if (!is_string($confirm)) {
            return ['answer' => 'refused', 'reason' => 'confirm_required', 'data' => ['confirm' => ['digest' => $digest,
                'summary' => $this->translator->get('larena-storage::admin.section.confirm_bulk', ['count' => (string) count($ids)])]]];
        }
        if (!hash_equals($digest, $confirm)) {
            return ['answer' => 'refused', 'reason' => 'confirm_mismatch'];
        }
        // One transaction: a record refused (a stale one, a reason Storage does not take) leaves the whole batch as it was.
        return $this->write(fn () => $this->records->archiveAll($versions, $actor, $reason))
            ?? ['answer' => 'applied', 'count' => count($versions)];
    }

    /**
     * Opening, editing, archiving and «Сделать основным» of one row. Opening and editing only confirm the row is
     * readable and allowed; the page then shows the record card.
     *
     * @param array<string,mixed> $payload @return array<string,mixed>
     */
    private function record(string $actor, string $schemaId, string $intent, array $payload): array
    {
        $ids = $payload['record_ids'] ?? null;
        if (!is_array($ids) || count($ids) !== 1 || !is_string($ids[0] ?? null)) {
            return ['answer' => 'refused', 'reason' => 'record_ids_invalid'];
        }
        $id = $ids[0];
        $version = $this->readOrNull($schemaId, $id, $actor);
        if ($version === null) {
            return ['answer' => 'refused', 'reason' => 'record_unknown', 'message' => $this->translator->get('larena-storage::admin.section.record_unknown')];
        }
        $action = $intent === 'record.open' ? 'view' : ($payload['action_id'] ?? null);
        $active = !StorageSchemaRecords::archived($version);
        $allowed = match ($action) {
            'view' => true,
            'edit', 'make_primary', 'record.make_primary' => $active && $this->records->may($actor, 'storage.record.update', $schemaId),
            'delete', 'archive' => $active && $this->records->may($actor, 'storage.record.delete', $schemaId),
            default => false,
        };
        if (!$allowed) {
            $undeclared = $active ? match ($action) {
                'edit', 'make_primary', 'record.make_primary' => $this->records->undeclared($actor, 'storage.record.update', $schemaId),
                'delete', 'archive' => $this->records->undeclared($actor, 'storage.record.delete', $schemaId),
                default => null,
            } : null;

            return $undeclared ?? ['answer' => 'refused', 'reason' => 'action_denied'];
        }
        $reason = DataviewListIntents::changeReason($payload);
        if ($reason === false) {
            return ['answer' => 'refused', 'reason' => 'reason_invalid'];
        }
        $current = ['id' => $version->ref->recordId, 'revision' => $version->ref->revision];
        if ($action === 'view') {
            return ['answer' => 'applied', 'record' => $current];
        }
        if (($payload['revisions'][$id] ?? null) !== $version->ref->revision) {
            return ['answer' => 'conflict', 'current_revision' => $version->ref->revision];
        }
        if ($action === 'edit') {
            return ['answer' => 'applied', 'record' => $current];
        }
        if ($action === 'delete' || $action === 'archive') {
            return $this->write(fn () => $this->records->archive($version, $actor, $reason))
                ?? ['answer' => 'applied', 'count' => 1, 'data' => ['records' => []],
                    'effects' => [['type' => 'record-removed', 'value' => ['collection' => $schemaId, 'id' => $id]]]];
        }

        // «Сделать основным»: the row and the main one until now change together; the list reads both again.
        return $this->write(fn () => $this->records->makePrimary($version, $actor, $reason))
            ?? ['answer' => 'applied', 'count' => 1, 'effects' => [['type' => 'collection-changed', 'value' => ['collection' => $schemaId]]]];
    }

    /**
     * Opening, editing and «Сделать основным» of a row in the card of another record: the row is of that card, the card's
     * schema declares the action and its record is not archived, asked now; the write itself asks once more under a lock.
     *
     * @param array<string,mixed> $payload
     * @param array{related:array<string,mixed>,owner:StorageRecordVersion} $related
     * @return array<string,mixed>
     */
    private function relatedRecord(string $actor, string $schemaId, string $intent, array $payload, array $related): array
    {
        $ids = $payload['record_ids'] ?? null;
        $id = is_array($ids) && count($ids) === 1 && is_string($ids[0] ?? null) ? $ids[0] : null;
        $version = $id === null ? null : $this->readOrNull($schemaId, $id, $actor);
        $owner = $related['owner'];
        if ($version !== null && ($version->values[(string) $related['related']['field']] ?? null) !== $owner->ref->recordId) {
            return $this->records->relatedRefusal(StorageSchemaRecords::RELATION_FOREIGN);
        }
        $action = $intent === 'record.open' ? 'view' : preg_replace('/^record\./', '', is_string($payload['action_id'] ?? null) ? $payload['action_id'] : '');
        if ($version === null || $action === 'view') {
            return $this->record($actor, $schemaId, $intent, $payload);
        }
        if (StorageSchemaRecords::archived($owner)) {
            return $this->records->relatedRefusal(StorageSchemaRecords::OWNER_ARCHIVED);
        }
        if (!in_array($action, $this->records->relatedOffers($related['related'], $actor)['actions'], true)) {
            $this->records->may($actor, 'storage.record.update', $schemaId);

            return $this->records->relatedRefusal(StorageSchemaRecords::RELATION_UNOFFERED);
        }
        $payload['action_id'] = $action;
        if ($action !== 'make_primary') {
            return $this->record($actor, $schemaId, $intent, $payload);
        }
        // A schema whose changes need a reason: the list asks the person for it before the write (port 1.17.0).
        $asked = $this->primaryConfirmation($actor, $version, $payload);
        if ($asked !== null) {
            return $asked;
        }
        $answer = [];
        $refused = $this->write(function () use ($actor, $schemaId, $intent, $payload, $owner, &$answer): void {
            $this->records->underOwner($owner->ref->schemaId, $owner->ref->recordId, $actor, function () use ($actor, $schemaId, $intent, $payload, &$answer): void {
                $answer = $this->record($actor, $schemaId, $intent, $payload);
            });
        });

        return $refused ?? $answer + (($answer['answer'] ?? null) === 'applied'
            ? ['message' => $this->records->words('larena-storage::admin.schema_screens.related.made_primary')] : []);
    }

    /**
     * The question «Сделать основным» asks first where the schema's changes need a reason, or null: a digest of this
     * record at this revision, answered with the reason.
     *
     * @param array<string,mixed> $payload @return array<string,mixed>|null
     */
    private function primaryConfirmation(string $actor, StorageRecordVersion $version, array $payload): ?array
    {
        $id = $version->ref->recordId;
        if (!$this->records->schema($version->ref->schemaId)->reasonRequired
            || ($payload['revisions'][$id] ?? null) !== $version->ref->revision || StorageSchemaRecords::archived($version)) {
            return null;
        }
        $digest = hash('sha256', (string) json_encode([$actor, $version->ref->schemaId, 'make_primary', $id, $version->ref->revision]));
        if (is_string($payload['confirm'] ?? null) && hash_equals($digest, $payload['confirm'])) {
            return null;
        }

        return ['answer' => 'refused', 'reason' => 'confirm_required', 'data' => ['confirm' => ['digest' => $digest,
            'summary' => $this->records->words('larena-storage::admin.schema_screens.related.confirm_primary'),
            'reason' => ['offered' => true, 'required' => true, 'max_length' => 500]]]];
    }

    /**
     * A refusal or a conflict with its words, where the answer brings none.
     *
     * @param array<string,mixed> $answer @return array<string,mixed>
     */
    private function worded(array $answer): array
    {
        if (isset($answer['message']) || !in_array($answer['answer'] ?? null, ['conflict', 'refused'], true)) {
            return $answer;
        }
        $words = $this->records->relatedWords($answer['answer'] === 'conflict' ? 'revision_conflict' : (string) ($answer['reason'] ?? ''));

        return $words === null ? $answer : $answer + ['message' => $words];
    }

    private function readOrNull(string $schemaId, string $recordId, string $actor): ?StorageRecordVersion
    {
        try {
            return preg_match('/^record-[0-9a-f]{32}$/', $recordId) === 1 ? $this->records->read($schemaId, $recordId, $actor) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Runs one write and turns Storage's refusals into port answers; null when it applied.
     *
     * @return array<string,mixed>|null
     */
    private function write(callable $write): ?array
    {
        try {
            StorageTransaction::told(static fn (): mixed => $write());

            return null;
        } catch (StorageConflict $conflict) {
            return ['answer' => 'conflict', 'reason' => $conflict->reasonCode === 'storage_record_revision_conflict' ? 'revision_conflict' : $conflict->reasonCode];
        } catch (StorageRejected $rejected) {
            $this->records->assertWriteStands($rejected);
            if ($rejected->reasonCode === StorageTransaction::BUSY) {
                return $this->records->relatedRefusal(StorageTransaction::BUSY);
            }
            // A schema that needs a reason for each change (`reason_required`): the list asks the person for one.
            return $rejected->reasonCode === 'storage_record_reason_required'
                ? ['answer' => 'refused', 'reason' => 'reason_required', 'message' => $this->translator->get('larena-storage::admin.schema_screens.reason_required')]
                : ['answer' => 'refused', 'reason' => $rejected->reasonCode];
        } catch (AccessMutationRejected) {
            return ['answer' => 'refused', 'reason' => 'action_denied'];
        }
    }
}
