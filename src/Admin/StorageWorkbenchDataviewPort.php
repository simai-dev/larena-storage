<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Larena\Storage\Admin\Contracts\StorageWorkbenchGateway;
use Larena\Admin\Dataview\AdminDataviewColumnSettings;
use Larena\Admin\Runtime\AdminDataviewCells;
use Larena\Property\Contracts\PropertyFieldDefinition;
use Larena\Property\Contracts\PropertyReferenceLabelResolver;
use Larena\Property\Contracts\PropertyRenderContext;
use Larena\Property\Runtime\PropertyDisplayProjector;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Board\StorageBoardDescription;
use Larena\Storage\Board\StorageBoardWindow;
use Larena\Storage\Contracts\StorageWorkbenchBoard;
use Larena\Storage\Contracts\StorageWorkbenchRecord;
use Larena\Storage\Contracts\StorageWorkbenchRecordQuery;
use Larena\Storage\Runtime\StorageTransaction;
use Larena\Ui\Frontend\FrameworkPortEdition;
use Larena\Storage\Contracts\StorageWorkbench;
use Larena\Storage\Contracts\StorageWorkbenchStructure;
use Larena\Storage\Exceptions\StorageRejected;
use Throwable;

/**
 * The Storage workbench owns this port; registered document lists have another source.
 *
 * Column settings (personal and for everyone) and saved views live in
 * {@see DataviewListPreferences}, per scope and structure: the same layers and views the
 * Larena CMS list of that structure reads. Saved views are simai.view-config/1 documents of the levels
 * system (shipped with a package, written by nobody here), shared and personal (port 1.16.0); the person's own
 * view state of the list (rows per page, the view zone, the view opened last) comes with every answer as
 * `data.preferences` and is written by `preferences.save`. A query whose `window` names `lanes` asks a board (contract §3).
 */
final readonly class StorageWorkbenchDataviewPort
{
    /**
     * What a list's query asks of the gateway: the records only (the storage is read here, once) and the two actions
     * the list shows (the row's «edit», the link of the slow-sort hint). The whole list of actions and the storages of
     * the scope are for the section's page.
     */
    private const LIST_ONLY = ['only' => StorageSectionGateway::ONLY_RECORDS, 'permissions' => ['record.update', 'structure.configure'], 'display' => true];

    private PropertyDisplayProjector $projector;
    private DataviewListIntents $views;

    public function __construct(
        private StorageWorkbenchGateway $gateway,
        private StorageWorkbench $storage,
        private StorageReferenceLabelResolver $labels,
        private DataviewListPreferences $lists,
        private Translator $translator,
        private UrlGenerator $urls,
        private ExceptionHandler $exceptions,
        // The person's saved filters (port capability saved-filters), kept by the admin's helper.
        ?AdminDataviewColumnSettings $filters = null,
    ) {
        $this->projector = new PropertyDisplayProjector(PropertyTypeRegistry::builtIns());
        // Saved views, column settings and the person's view state: the same intents a package schema's list answers.
        $this->views = new DataviewListIntents($lists, $translator, $exceptions,
            fn (string $actor, string $scope, string $structureId): StorageWorkbenchStructure => $this->storage->readStructure($scope, $structureId, $actor),
            fn (string $actor, string $scope, string $structureId, array $query): array => $this->answer($actor, $scope, $structureId, $query, null), filters: $filters);
    }

    /**
     * What the list may offer this person: everyone who reads the list keeps their own saved views;
     * saved views and column settings for everyone need {@see DataviewListPreferences::SHARED_RIGHT}.
     *
     * @return array<string,bool>
     */
    public function capabilities(string $actor): array
    {
        $shared = $this->lists->offersShared($actor);

        return ['saved-views' => true, 'shared-saved-views' => $shared, 'shared-column-settings' => $shared,
            'bulk-under-filter' => true, 'row-actions' => true, 'personal-preferences' => self::preferencesOffered(),
            'saved-filters' => $this->views->keepsFilters()];
    }

    /**
     * Whether the page announces `personal-preferences`: the capability is the port's from 1.16.0, so it is announced
     * once the Framework the site pins carries that edition; until then the view keeps the state in the browser. The
     * port answers `preferences.save` and sends `data.preferences` either way.
     */
    public static function preferencesOffered(): bool
    {
        try {
            return class_exists(FrameworkPortEdition::class)
                && version_compare(FrameworkPortEdition::current('simai.dataview-port'), '1.16.0', '>=');
        } catch (Throwable) {
            // No pinned Framework to read (a package's own tests): the page keeps the state in the browser.
            return false;
        }
    }

    /**
     * The level a saved view is sent with. Port 1.16.0 names the highest level `system`; the pinned editions before it
     * know only package | shared | personal, so until the site pins 1.16.0 a system view goes out as `package`
     * (simai.view-config/1 §4: a host may name it `package` until 2027-01-01). The same switch as
     * `personal-preferences`.
     */
    public static function wireLevel(string $level): string
    {
        return $level === 'system' && !self::preferencesOffered() ? 'package' : $level;
    }

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    public function raise(string $actor, string $scope, string $structureId, string $intent, array $payload): array
    {
        if ($intent === 'query.change') {
            return $this->query($actor, $scope, $structureId, $payload);
        }

        // The one right the action needs, asked strictly: a refused attempt leaves one record. Nothing else is asked.
        $needed = match ($intent) {
            'bulk.apply_selected', 'bulk.apply_under_filter' => ['record.bulk_archive'],
            'record.mutate' => match ($payload['action_id'] ?? null) {
                'edit' => ['record.update'],
                'delete', 'archive' => ['record.archive'],
                default => [],
            },
            'view.create_record' => ['record.create'],
            default => [],
        };
        $base = $this->gateway->snapshot($actor, $scope, ['structure_id' => $structureId, 'surface' => 'storage_section', 'records' => 'skip',
            'permissions' => $needed]);
        if (($base['status'] ?? null) === 'denied') {
            return ['answer' => 'refused', 'reason' => 'access_denied'];
        }
        if (($base['status'] ?? null) !== 'ok' || ($base['selected_structure']['structure_id'] ?? null) !== $structureId) {
            return ['answer' => 'unavailable', 'reason' => 'collection_unavailable'];
        }

        return match ($intent) {
            'bulk.apply_selected' => $this->archiveSelected($actor, $scope, $structureId, $payload, $base),
            'bulk.apply_under_filter' => $this->archiveUnderFilter($actor, $scope, $structureId, $payload, $base),
            'record.open', 'record.mutate' => $this->record($actor, $scope, $structureId, $intent, $payload, $base),
            'settings.save_personal', 'settings.save_shared' => $this->views->settings($actor, (string) $base['scope_ref'], $structureId, $intent, $payload),
            'view.open', 'view.save', 'view.delete' => $this->views->view($actor, (string) $base['scope_ref'], $structureId, $intent, $payload),
            // views.reset(id, level) of simai.view-config/1 §6 (port 1.16.0): the level's own copy goes, the view above opens.
            'view.reset', 'views.reset' => $this->views->resetView($actor, (string) $base['scope_ref'], $structureId, $payload),
            // A board view's lane limits (simai.view-config/1 §3 `layouts.board.limits`), against the level's own revision.
            'view.save_board' => $this->views->saveBoard($actor, (string) $base['scope_ref'], $structureId, $payload),
            // The person's own view state of the list (port 1.16.0): only the fields that changed, against its revision.
            'preferences.save' => $this->views->preferences($actor, (string) $base['scope_ref'], $structureId, $payload),
            'filter.save', 'filter.update', 'filter.rename', 'filter.default', 'filter.share',
            'filter.delete' => $this->views->filter($actor, (string) $base['scope_ref'], $structureId, $intent, $payload),
            // The composite's own call for a view for everyone; the page sends the same as view.save with target "shared".
            'view.save_shared' => $this->views->view($actor, (string) $base['scope_ref'], $structureId, 'view.save', ['target' => 'shared'] + $payload),
            // «Create» in the toolbar: the page opens the create form when the person may create records here.
            // Creating is offered only to a person who may create; to anyone else the capability is not there.
            'view.create_record' => ($base['permissions']['record.create'] ?? false) === true
                ? ['answer' => 'applied'] : ['answer' => 'unavailable', 'reason' => 'record_create_unavailable'],
            // The whole list a capped one shows part of: this storage's own page (port 1.10.0).
            'list.open' => ['answer' => 'applied', 'href' => '/admin/storage/'.rawurlencode($structureId)],
            default => ['answer' => 'unavailable', 'reason' => 'capability-not-provided'],
        };
    }

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    private function query(string $actor, string $scope, string $structureId, array $payload): array
    {
        $sequence = $payload['sequence'] ?? null;
        if (!is_int($sequence) || $sequence < 1) {
            return ['answer' => 'refused', 'reason' => 'query_invalid'];
        }

        if (!$this->views->keepsFilters() || !is_array($payload['query'] ?? null)) {
            return $this->answer($actor, $scope, $structureId, $payload['query'] ?? null, $sequence);
        }
        try {
            $structure = $this->storage->readStructure($scope, $structureId, $actor);
        } catch (Throwable) {
            return $this->answer($actor, $scope, $structureId, $payload['query'], $sequence);
        }

        return $this->views->query($actor, $structure, $payload,
            fn (array $payload): array => $this->answer($actor, $scope, $structureId, $payload['query'], $sequence, $structure));
    }

    /**
     * Answer one query of the list. A query that names an open saved view shows that view's
     * column layout; its filters, search and sort stay what the person asked for.
     *
     * @return array<string,mixed>
     */
    private function answer(string $actor, string $scope, string $structureId, mixed $asked, ?int $sequence, ?StorageWorkbenchStructure $structure = null): array
    {
        $echoSequence = $sequence === null ? [] : ['sequence' => $sequence];
        if (!is_array($asked) || ($asked !== [] && array_is_list($asked))) {
            return ['answer' => 'refused', 'reason' => 'query_invalid'];
        }
        $page = $asked['page'] ?? 1;
        $perPage = $asked['per_page'] ?? 20;
        $search = $asked['search'] ?? '';
        $sort = $asked['sort'] ?? [];
        $chosen = $asked['filters'] ?? [];
        $archived = $asked['include_archived'] ?? false;
        $savedViewId = $asked['saved_view_id'] ?? null;
        // How the total is counted: approximately above Storage's threshold unless asked exactly;
        // a reader that only pages on (the export) skips it and stops at a short page.
        $count = $asked['count'] ?? 'auto';
        if (!in_array($count, ['auto', 'exact', 'skip'], true)) {
            return ['answer' => 'refused', 'reason' => 'query_invalid'];
        }
        // The search box takes up to 100 characters; a longer one is refused with words the list shows, so the
        // person can shorten it (characters, not bytes: a Cyrillic letter is two bytes).
        if (is_string($search) && mb_strlen($search) > 100) {
            return ['answer' => 'refused', 'reason' => 'query_invalid',
                'message' => $this->translator->get('larena-storage::admin.section.search_too_long', ['max' => 100])];
        }
        if (!is_int($page) || $page < 1 || $page > 1000 || !is_int($perPage) || $perPage < 1 || $perPage > 100
            || !is_string($search) || !is_bool($archived)
            || !is_array($sort) || !array_is_list($sort) || count($sort) > 3
            || !is_array($chosen) || ($chosen !== [] && array_is_list($chosen)) || count($chosen) > 20
            || ($savedViewId !== null && (!is_string($savedViewId) || preg_match(DataviewListPreferences::SAVED_VIEW_ID, $savedViewId) !== 1))) {
            return ['answer' => 'refused', 'reason' => 'query_invalid'];
        }
        $search = trim($search);
        // Read the schema through Storage's scoped contract, then ask the
        // gateway for the filtered snapshot once. A second full snapshot used
        // to repeat files, content, layout and permission reads for every query.
        try {
            $structure ??= $this->storage->readStructure($scope, $structureId, $actor);
            $fields = $structure->fields;
        } catch (Throwable) {
            $state = $this->gateway->snapshot($actor, $scope, ['structure_id' => $structureId, 'surface' => 'storage_section', 'records' => 'skip', 'permissions' => []]);
            return ($state['status'] ?? null) === 'denied'
                ? ['answer' => 'refused', 'reason' => 'access_denied']
                : ['answer' => 'unavailable', 'reason' => 'collection_unavailable'];
        }
        $known = [];
        // A hidden field keeps its values and stays filterable by nobody: it is
        // left out of the columns, the display and the query.
        $fields = array_values(array_filter($fields, static fn (array $field): bool => is_string($field['key'] ?? null)
            && ($field['hidden'] ?? false) !== true));
        foreach ($fields as $field) {
            $known[$field['key']] = true;
        }
        // The data view's filters in Storage's shape, each checked against its field type's operators;
        // relative dates become days. A filter that does not fit refuses the list, in words.
        ['filters' => $translated, 'rejected' => $rejected] = DataviewFilterQuery::fromDataview($chosen, array_keys($known));
        // A file field filtered by kinds of files filters by the files of those kinds.
        ['filters' => $translated, 'kinds' => $kinds] = (new FileKindFilter(DB::connection()))->translate($translated,
            array_column(array_filter($fields, static fn (array $field): bool => ($field['type'] ?? null) === 'file'), 'key'));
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
        $normalizedSort = [];
        foreach ($sort as $entry) {
            if (!is_array($entry) || !is_string($entry['key'] ?? null)
                || !in_array($entry['direction'] ?? null, ['asc', 'desc'], true)
                || (!isset($known[$entry['key']]) && !StorageListOrder::isSystem($entry['key']))) {
                return ['answer' => 'refused', 'reason' => 'sort_invalid'];
            }
            $normalizedSort[] = ['field' => $entry['key'], 'direction' => $entry['direction']];
        }
        // A board's window names its lane field; the page window of a list ({cursor, limit}) is not a board.
        $window = $asked['window'] ?? null;
        if (is_array($window) && array_key_exists('lanes', $window)) {
            return $this->board($actor, $scope, $structureId, $structure, $fields, $window, $filters, $search, $normalizedSort, $archived,
                $chosen, $sort, $echoSequence, $savedViewId);
        }
        $read = fn (array $filters): array => $this->gateway->snapshot($actor, $scope, [
            'structure_id' => $structureId, 'filters' => $filters, 'search' => $search === '' ? null : $search,
            'sort' => $normalizedSort, 'page' => $page, 'per_page' => $perPage,
            'include_archived' => $archived, 'surface' => 'storage_section',
        ] + self::LIST_ONLY + ($count === 'auto' ? [] : ['count' => $count]));
        $state = $read($filters);
        // A page past the end (the list shrank under a person's feet) is an empty page, not a failure:
        // the list ends where the first page is already short, or where Storage counts fewer records.
        if (($state['status'] ?? null) === 'rejected' && $page > 1) {
            $firstPage = $this->gateway->snapshot($actor, $scope, ['structure_id' => $structureId, 'filters' => $filters,
                'search' => $search === '' ? null : $search, 'sort' => $normalizedSort, 'page' => 1, 'per_page' => $perPage,
                'include_archived' => $archived, 'surface' => 'storage_section'] + self::LIST_ONLY);
            $firstItems = is_array($firstPage['records']['items'] ?? null) ? $firstPage['records']['items'] : [];
            if (($firstPage['status'] ?? null) === 'ok' && (count($firstItems) < $perPage
                || (($firstPage['records']['matched_count_exact'] ?? true) === true && ($firstPage['records']['matched_count'] ?? 0) <= ($page - 1) * $perPage))) {
                $firstPage['records']['items'] = [];
                $state = $firstPage;
            }
        }
        // A value Storage refuses (a malformed date, a foreign record): the rows without the filters are not the answer.
        if (($state['status'] ?? null) === 'rejected' && $filters !== []) {
            return DataviewFilterQuery::refused(array_keys($filters), $chosen, $fields, $this->translator) + $echoSequence;
        }
        if (($state['status'] ?? null) !== 'ok') {
            return ['answer' => in_array($state['status'] ?? null, ['denied', 'rejected'], true) ? 'refused' : 'unavailable',
                'reason' => $state['reason_code'] ?? 'query_unavailable'] + $echoSequence;
        }
        // The gateway answers the records only (LIST_ONLY) and leaves the storage to the read above; one that still
        // names a storage must name this one.
        $selected = is_array($state['selected_structure'] ?? null) ? $state['selected_structure'] : null;
        if (($selected !== null && ($selected['structure_id'] ?? null) !== $structureId) || !is_string($state['scope_ref'] ?? null)) {
            return ['answer' => 'unavailable', 'reason' => 'collection_unavailable'] + $echoSequence;
        }
        if ($selected === null) {
            // A storage whose field keys this surface does not show is refused, as the section's own projection refuses it.
            foreach ($structure->fields as $field) {
                if (!StorageSectionGateway::fieldKeySafe((string) ($field['key'] ?? ''))) {
                    return ['answer' => 'refused', 'reason' => 'storage_workbench_request_rejected'] + $echoSequence;
                }
            }
            $selected = ['structure_id' => $structureId, 'fields' => $structure->fields, 'archived' => $structure->isArchived()];
        }
        $settings = $this->views->settingsData($actor, $state['scope_ref'], $structure, $fields, $savedViewId);
        $rows = [];
        $locale = $this->translator->getLocale();
        $context = PropertyRenderContext::admin($locale !== '' ? $locale : 'en', false, $actor, $scope);
        // A related record opens on its structure's page of the Storage section, a person on their profile.
        $recordUrl = Route::has('larena.admin.storage.records')
            ? str_replace('__structure__', '{structure}', $this->urls->route('larena.admin.storage.records', ['structure' => '__structure__'], false))
                .'?record_id={record}&record_mode=view#admin-record-view'
            : null;
        $urls = AdminDataviewCells::referenceUrls();
        $items = array_values(array_filter(is_array($state['records']['items'] ?? null) ? $state['records']['items'] : [], 'is_array'));
        // The labels of the page's references: the scope and the rights asked once for the answer, the records the
        // rows point at read together, so the answer costs the same whatever the number of its rows.
        $labels = $this->labels->page($fields, array_map(static fn (array $record): array
            => is_array($record['values'] ?? null) ? $record['values'] : [], $items), $context, $structure);
        foreach ($items as $record) {
            $display = [];
            foreach ($fields as $field) {
                $key = $field['key'];
                $projection = $this->projector->project(
                    PropertyFieldDefinition::make($key, (string) ($field['type'] ?? ''), 'lang:'.$key,
                        is_array($field['constraints'] ?? null) ? $field['constraints'] : [], ($field['required'] ?? false) === true),
                    is_int($field['type_version'] ?? null) ? $field['type_version'] : 1,
                    $record['values'][$key] ?? null, $context, $labels,
                );
                $display[$key] = AdminDataviewCells::value($field, $record['values'][$key] ?? null,
                    $projection->status === 'present' ? $projection->text : null,
                    AdminDataviewCells::referenceHref($field, $record['values'][$key] ?? null, $recordUrl, $urls['user'], $urls['file']));
            }
            // Row actions use the data-view record intents; the developer workbench table ignores them.
            // Archiving is offered on the record card, which asks for its own confirmation,
            // not from the row menu, which could only ask through a browser dialog.
            $actions = ['record.view'];
            if (($record['state'] ?? null) === 'active' && ($state['permissions']['record.update'] ?? false) === true) {
                $actions[] = 'record.edit';
            }
            $rows[] = ['id' => $record['record_id'], 'revision' => $record['revision'],
                'actions' => $actions, 'display_values' => $display];
        }
        // The labels of the host's own action ids; which apply to a row stays that row's `actions` list.
        $offered = array_values(array_unique(array_merge(['record.view'], ...array_column($rows, 'actions'))));
        $rowActions = [];
        foreach (['record.view' => 'view', 'record.edit' => 'edit'] as $actionId => $word) {
            if (in_array($actionId, $offered, true)) {
                $label = $this->translator->get('larena-admin::admin.row_actions.'.$word);
                $rowActions[] = ['id' => $actionId, 'label' => is_string($label) ? $label : $word];
            }
        }
        return ['answer' => 'applied', ...$echoSequence, 'data' => [
            'columns' => $settings['columns'], 'records' => $rows, 'row_actions' => $rowActions,
            'total' => $state['records']['matched_count'] ?? 0,
            // False when the total is Storage's estimate of a large list («~N»); count = exact asks for the exact one.
            'total_exact' => ($state['records']['matched_count_exact'] ?? true) === true,
            // A sort by an unindexed field on a large storage is slow: the list says so and, to a person who may
            // configure the storage, links the field's «Быстрая сортировка и фильтр». Null clears the hint.
            'sort_hint' => (new StorageSortHint($this->translator))->hint(
                is_array($state['records'] ?? null) ? $state['records'] : [],
                $selected,
                ($state['permissions']['structure.configure'] ?? false) === true
                    && ($selected['archived'] ?? false) !== true,
                '/admin/storage/'.rawurlencode($structureId).'/settings',
            ),
            'echo' => self::echoed(DataviewFilterQuery::echoed($asked, $chosen, $filters, array_map('strval', array_keys($known))), $kinds) + ['filters_rejected' => [],
                'search' => $search, 'sort' => $sort, 'page' => $page, 'per_page' => $perPage,
                'include_archived' => $archived],
            ...array_diff_key($settings, ['columns' => true]),
            ...$this->views->viewState($actor, $state['scope_ref'], $structureId),
            'capabilities' => $this->capabilities($actor),
        ]];
    }


    /**
     * The echoed conditions with the kinds of files in place of the files they were read as.
     *
     * @param array{filters_chosen:array<array-key,mixed>,filters:array<string,mixed>|object} $echo @param array<string,list<string>> $kinds
     * @return array{filters_chosen:array<array-key,mixed>,filters:array<string,mixed>|object}
     */
    private static function echoed(array $echo, array $kinds): array
    {
        return is_array($echo['filters']) ? ['filters' => FileKindFilter::echoKinds($echo['filters'], $kinds, $echo['filters_chosen'])] + $echo : $echo;
    }

    /**
     * A board's window (simai.view-config/1 §3): every lane's first records and totals in one answer, or one lane
     * further from its cursor. The list's filters, search, sort and archived records cut every lane.
     *
     * @param list<array<string,mixed>> $fields @param array<string,mixed> $filters
     * @param list<array{field:string,direction:string}> $normalizedSort @param array<string,mixed> $chosen
     * @param array<mixed> $sort @param array<string,int> $echoSequence @param array<array-key,mixed> $window
     * @return array<string,mixed>
     */
    private function board(string $actor, string $scope, string $structureId, StorageWorkbenchStructure $structure, array $fields, array $window,
        array $filters, string $search, array $normalizedSort, bool $archived, array $chosen, array $sort, array $echoSequence,
        ?string $savedViewId = null): array
    {
        if (!$this->storage instanceof StorageWorkbenchBoard) {
            return ['answer' => 'unavailable', 'reason' => 'board_unavailable'] + $echoSequence;
        }
        $locale = $this->translator->getLocale();
        $context = PropertyRenderContext::admin($locale !== '' ? $locale : 'en', false, $actor, $scope);
        $list = new StorageWorkbenchRecordQuery($scope, $structureId, $filters, $search === '' ? null : $search,
            $normalizedSort === [] ? StorageListOrder::NEWEST_FIRST : $normalizedSort, StorageBoardWindow::PER_LANE_DEFAULT, null, $archived);
        try {
            // The lanes' records first, then what they show: the labels of every lane are read together.
            $values = [];
            $board = (new StorageBoardWindow($this->storage))->answer($window, $list, $actor,
                static function (StorageWorkbenchRecord $record) use (&$values): array {
                    $values[$record->recordId] = $record->values;

                    return [];
                },
                $this->boardLimits($actor, $scope, $structure, $window, $savedViewId));
            $labels = $this->labels->page($fields, array_values($values), $context, $structure);
            foreach ($board['lanes'] as $at => $lane) {
                foreach (is_array($lane['records'] ?? null) ? $lane['records'] : [] as $row => $record) {
                    $board['lanes'][$at]['records'][$row]['display_values'] = $this->display($fields, $values[$record['id']] ?? [], $context, $labels);
                }
            }
        } catch (StorageRejected $rejectedBoard) {
            $code = $rejectedBoard->reasonCode;

            return (str_starts_with($code, 'storage_board_window_limit:')
                ? ['answer' => 'refused', 'reason' => 'limit', 'limit' => substr($code, strlen('storage_board_window_limit:'))]
                : ['answer' => 'refused', 'reason' => $code]) + $echoSequence;
        }

        return ['answer' => 'applied', ...$echoSequence, 'data' => [
            'records' => [],
            'lanes' => $board['lanes'],
            'total' => array_sum(array_column($board['lanes'], 'total')),
            'columns' => $this->views->columns($fields, []),
            'echo' => ['filters_chosen' => $chosen, 'filters' => DataviewFilterQuery::echo($chosen, $filters), 'filters_rejected' => [],
                'search' => $search, 'sort' => $sort, 'include_archived' => $archived, 'window' => $window],
            ...$this->views->viewState($actor, $scope, $structure->structureId),
            'capabilities' => $this->capabilities($actor),
        ]];
    }

    /**
     * The soft limits of the lanes (simai.view-config/1 §3 `over_limit`): those of the open board view's description
     * (`layouts.board.limits`), when its lane field is the window's. No open view, no description, or one that no
     * longer fits the fields: no limits, and the board still answers.
     *
     * @param array<array-key,mixed> $window @return array<string,int>
     */
    private function boardLimits(string $actor, string $scope, StorageWorkbenchStructure $structure, array $window, ?string $savedViewId): array
    {
        if ($savedViewId === null) {
            return [];
        }
        try {
            // The view as the person opens it: their own copy laid over the one everyone has (views.reset drops it again).
            $open = $this->lists->resolvedView($actor, $scope, $structure->structureId, $savedViewId);
            $options = is_array($open['board'] ?? null) ? $open['board'] : [];
            if ($options === [] || ($options['lane_field'] ?? $window['lanes']) !== $window['lanes']) {
                return [];
            }

            return StorageBoardDescription::fromArray(['lane_field' => $window['lanes']] + $options, $structure->fields)->limits;
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);

            return [];
        }
    }

    /**
     * A record's values as the list shows them; an encrypted field shows nothing (its value is sealed).
     *
     * @param list<array<string,mixed>> $fields @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    private function display(array $fields, array $values, PropertyRenderContext $context, PropertyReferenceLabelResolver $labels): array
    {
        $display = [];
        foreach ($fields as $field) {
            $key = (string) $field['key'];
            if (($field['encrypted'] ?? false) === true) {
                $display[$key] = null;
                continue;
            }
            $projection = $this->projector->project(
                PropertyFieldDefinition::make($key, (string) ($field['type'] ?? ''), 'lang:'.$key,
                    is_array($field['constraints'] ?? null) ? $field['constraints'] : [], ($field['required'] ?? false) === true),
                is_int($field['type_version'] ?? null) ? $field['type_version'] : 1,
                $values[$key] ?? null, $context, $labels,
            );
            $display[$key] = AdminDataviewCells::value($field, $values[$key] ?? null, $projection->status === 'present' ? $projection->text : null, null);
        }

        return $display;
    }


    /**
     * «For all»: archive every active record the list's filters and search find. The count the person
     * confirmed travels along; the Storage section reads the set again and refuses a changed count as a
     * conflict. At most 1000 records at once.
     *
     * @param array<string,mixed> $payload @param array<string,mixed> $base @return array<string,mixed>
     */
    private function archiveUnderFilter(string $actor, string $scope, string $structureId, array $payload, array $base): array
    {
        if (($base['permissions']['record.bulk_archive'] ?? false) !== true) {
            return ['answer' => 'refused', 'reason' => 'bulk_archive_denied'];
        }
        $total = $payload['confirmed_total'] ?? null;
        $search = $payload['search'] ?? '';
        $chosen = $payload['filters'] ?? [];
        if (($payload['action_id'] ?? null) !== 'archive' || !is_int($total) || $total < 0
            || !is_string($search) || mb_strlen($search) > 100
            || !is_array($chosen) || ($chosen !== [] && array_is_list($chosen))) {
            return ['answer' => 'refused', 'reason' => 'selection_invalid'];
        }
        if ($total > 1000) {
            return ['answer' => 'refused', 'reason' => 'bulk_too_many'];
        }
        $reason = DataviewListIntents::changeReason($payload);
        if ($reason === false) {
            return ['answer' => 'refused', 'reason' => 'reason_invalid'];
        }
        if ($total === 0) {
            return ['answer' => 'applied', 'count' => 0];
        }
        try {
            $structure = $this->storage->readStructure($scope, $structureId, $actor);
        } catch (Throwable) {
            return ['answer' => 'refused', 'reason' => 'access_denied'];
        }
        // The same translation the list's queries use: a filter that does not fit refuses the action
        // instead of archiving a wider set than the person saw.
        $known = array_column($this->views->shownFields($structure), 'key');
        ['filters' => $translated, 'rejected' => $rejected, 'unset' => $unset] = DataviewFilterQuery::fromDataview($chosen, $known);
        ['filters' => $translated] = (new FileKindFilter(DB::connection()))->translate($translated,
            array_column(array_filter($this->views->shownFields($structure), static fn (array $field): bool => ($field['type'] ?? null) === 'file'), 'key'));
        $filters = [];
        foreach ($translated as $key => $filter) {
            try {
                $filters += $this->lists->queryFilters($structure, [$key => $filter], $payload['context'] ?? null);
            } catch (InvalidArgumentException) {
                $rejected[] = $key;
            }
        }
        // An empty condition is none for the list, but an action asks for no guess.
        if ($rejected !== [] || $unset !== []) {
            return ['answer' => 'refused', 'reason' => 'filters_invalid'];
        }
        // The number the person confirmed must still be the number under the filter; if not, the answer says how many now.
        $now = $this->answer($actor, $scope, $structureId, ['filters' => $chosen, 'search' => $search, 'page' => 1, 'per_page' => 1, 'count' => 'exact', 'context' => $payload['context'] ?? null], null);
        if (($now['answer'] ?? null) !== 'applied') {
            return ['answer' => 'refused', 'reason' => 'filters_invalid'];
        }
        if ($now['data']['total'] !== $total) {
            return ['answer' => 'conflict', 'reason' => 'count_changed', 'current_total' => $now['data']['total']];
        }
        $receipt = $this->gateway->dispatch($actor, $scope, 'record.bulk_archive_matching', [
            'structure_id' => $structureId, 'confirmed' => '1', 'expected_count' => $total,
            'filters' => $filters, 'search' => trim($search) === '' ? null : trim($search),
        ] + ($reason !== null ? ['reason' => $reason] : []));

        return match ($receipt['status'] ?? null) {
            'ok' => ['answer' => 'applied', 'count' => $total],
            'denied' => ['answer' => 'refused', 'reason' => 'bulk_archive_denied'],
            'rejected' => ($receipt['reason_code'] ?? null) === 'storage_workbench_revision_conflict'
                ? ['answer' => 'conflict', 'reason' => 'count_changed']
                : $this->rejection($receipt, 'bulk_archive_rejected'),
            default => ['answer' => 'unavailable', 'reason' => 'bulk_archive_unavailable'],
        };
    }

    /** @param array<string,mixed> $payload @param array<string,mixed> $base @return array<string,mixed> */
    private function archiveSelected(string $actor, string $scope, string $structureId, array $payload, array $base): array
    {
        if (($base['permissions']['record.bulk_archive'] ?? false) !== true) {
            return ['answer' => 'refused', 'reason' => 'bulk_archive_denied'];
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
        $expected = [];
        foreach ($ids as $id) {
            if (!is_string($id) || isset($expected[$id]) || !is_int($revisions[$id] ?? null) || $revisions[$id] < 1) {
                return ['answer' => 'refused', 'reason' => 'selection_invalid'];
            }
            try {
                $record = $this->storage->readRecord($scope, $structureId, $id, $actor);
            } catch (Throwable) {
                return ['answer' => 'refused', 'reason' => 'record_unavailable'];
            }
            if ($record->state !== 'active') {
                return ['answer' => 'refused', 'reason' => 'record_not_active'];
            }
            if ($record->revision !== $revisions[$id]) {
                return ['answer' => 'conflict', 'conflicts' => [$id => $record->revision]];
            }
            $expected[$id] = $revisions[$id];
        }
        // A stale row is a conflict first; a selection that holds is archived only once the person confirmed it.
        // The view (dataview port 1.14.0) is refused with a digest of exactly this batch and the words to show, and
        // raises it again with that digest; another batch, another person or a moved revision gives another digest.
        // `confirmed` is the Storage section's own call, made after the person confirmed on its publication bar.
        if (($payload['confirmed'] ?? false) !== true) {
            $digest = hash('sha256', (string) json_encode([$actor, $structureId, 'archive', $expected]));
            $confirm = $payload['confirm'] ?? null;
            if (!is_string($confirm)) {
                return ['answer' => 'refused', 'reason' => 'confirm_required', 'data' => ['confirm' => ['digest' => $digest,
                    'summary' => $this->translator->get('larena-storage::admin.section.confirm_bulk', ['count' => (string) count($ids)])]]];
            }
            if (!hash_equals($digest, $confirm)) {
                return ['answer' => 'refused', 'reason' => 'confirm_mismatch'];
            }
        }
        $receipt = $this->gateway->dispatch($actor, $scope, 'record.bulk_archive', [
            'structure_id' => $structureId, 'confirmed' => '1', 'expected_revisions' => $expected,
        ] + ($reason !== null ? ['reason' => $reason] : []));
        return match ($receipt['status'] ?? null) {
            'ok' => ['answer' => 'applied', 'count' => count($ids)],
            'denied' => ['answer' => 'refused', 'reason' => 'bulk_archive_denied'],
            'rejected' => ($receipt['reason_code'] ?? null) === 'storage_workbench_revision_conflict'
                ? ['answer' => 'conflict', 'reason' => 'revision_conflict']
                : $this->rejection($receipt, 'bulk_archive_rejected'),
            default => ['answer' => 'unavailable', 'reason' => 'bulk_archive_unavailable'],
        };
    }

    /**
     * Opening, editing and archiving one row. Opening and editing only confirm
     * the row is readable and allowed; the page then shows the record card.
     *
     * @param array<string,mixed> $payload @param array<string,mixed> $base @return array<string,mixed>
     */
    private function record(string $actor, string $scope, string $structureId, string $intent, array $payload, array $base): array
    {
        $ids = $payload['record_ids'] ?? null;
        if (!is_array($ids) || count($ids) !== 1 || !is_string($ids[0] ?? null)) {
            return ['answer' => 'refused', 'reason' => 'record_ids_invalid'];
        }
        $id = $ids[0];
        try {
            $record = $this->storage->readRecord($scope, $structureId, $id, $actor);
        } catch (Throwable) {
            return ['answer' => 'refused', 'reason' => 'record_unknown', 'message' => $this->translator->get('larena-storage::admin.section.record_unknown')];
        }
        $action = $intent === 'record.open' ? 'view' : ($payload['action_id'] ?? null);
        $permissions = is_array($base['permissions'] ?? null) ? $base['permissions'] : [];
        $allowed = match ($action) {
            'view' => true,
            'edit' => $record->state === 'active' && ($permissions['record.update'] ?? false) === true,
            'delete', 'archive' => $record->state === 'active' && ($permissions['record.archive'] ?? false) === true,
            default => false,
        };
        if (!$allowed) {
            return ['answer' => 'refused', 'reason' => 'action_denied'];
        }
        if ($action === 'view') {
            return ['answer' => 'applied', 'record' => ['id' => $record->recordId, 'revision' => $record->revision]];
        }
        $revision = $payload['revisions'][$id] ?? null;
        if ($revision !== $record->revision) {
            return ['answer' => 'conflict', 'current_revision' => $record->revision];
        }
        if ($action === 'edit') {
            return ['answer' => 'applied', 'record' => ['id' => $record->recordId, 'revision' => $record->revision]];
        }
        $reason = DataviewListIntents::changeReason($payload);
        if ($reason === false) {
            return ['answer' => 'refused', 'reason' => 'reason_invalid'];
        }
        $receipt = $this->gateway->dispatch($actor, $scope, 'record.archive', [
            'structure_id' => $structureId, 'record_id' => $id, 'expected_revision' => $revision, 'confirmed' => '1',
        ] + ($reason !== null ? ['reason' => $reason] : []));

        return match ($receipt['status'] ?? null) {
            // The answer carries the row as it now is: none, once archived out of the list (port 1.8.0).
            'ok' => ['answer' => 'applied', 'count' => 1, 'data' => ['records' => []],
                'effects' => [['type' => 'record-removed', 'value' => ['collection' => $structureId, 'id' => $id]]]],
            'denied' => ['answer' => 'refused', 'reason' => 'action_denied'],
            'rejected' => ($receipt['reason_code'] ?? null) === 'storage_workbench_revision_conflict'
                ? ['answer' => 'conflict', 'reason' => 'revision_conflict']
                : $this->rejection($receipt, 'record_rejected'),
            default => ['answer' => 'unavailable', 'reason' => 'record_unavailable'],
        };
    }

    /**
     * A write the section refused; one that another change held back says so.
     *
     * @param array<string,mixed> $receipt @return array<string,mixed>
     */
    private function rejection(array $receipt, string $otherwise): array
    {
        $reason = $receipt['reason_code'] ?? $otherwise;

        return ['answer' => 'refused', 'reason' => $reason]
            + ($reason === StorageTransaction::BUSY ? ['message' => $this->translator->get('larena-storage::admin.record_busy')] : []);
    }
}
