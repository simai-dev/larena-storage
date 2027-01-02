<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Translation\Translator;
use InvalidArgumentException;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Admin\Dataview\AdminDataviewColumnSettings;
use Larena\Admin\Runtime\AdminDataviewCells;
use Larena\Admin\Runtime\RecordFilterFields;
use Larena\Dataview\Enums\DataviewViewType;
use Larena\Dataview\Runtime\DataviewRoleBinder;
use Larena\Setting\Exceptions\SettingRevisionConflict;
use Larena\Setting\ViewConfig\ViewConfigRefused;
use Larena\Setting\ViewConfig\ViewConfigStore;
use Larena\Storage\Contracts\StorageWorkbenchStructure;
use Larena\Storage\Exceptions\StorageRejected;
use Throwable;

/**
 * The intents of a storage list's data view port that keep its saved views, column settings and the person's view
 * state in {@see DataviewListPreferences}: one implementation for a workbench storage ({@see StorageWorkbenchDataviewPort})
 * and for a schema a package declares ({@see StorageSchemaDataviewPort}). A list gives how it reads its structure
 * (fields, as a StorageWorkbenchStructure) and how it answers a query, which `view.open` runs with the view's query.
 */
final readonly class DataviewListIntents
{
    /**
     * @param Closure(string, string, string): StorageWorkbenchStructure $structure (actor, scope, structure id) the list's structure
     * @param Closure(string, string, string, array<string,mixed>): array<string,mixed> $answer (actor, scope, structure id, query) one answer of the list
     * @param bool $schemaRecords a list of a package schema's records: its title is the field a record is named by everywhere
     *                            (StorageRecordReferences::titleField()), a schema need not call it `title`
     */
    /**
     * Why the person changes a record (D-4): the payload's `reason`. A string is passed on as it is and Storage checks
     * it (storage_record_reason_invalid); none, or an empty one, is no reason (null); anything else is refused (false).
     *
     * @param array<array-key, mixed> $payload
     */
    public static function changeReason(array $payload): string|false|null
    {
        $reason = $payload['reason'] ?? null;
        if ($reason === null) {
            return null;
        }
        if (!is_string($reason)) {
            return false;
        }

        return trim($reason) === '' ? null : $reason;
    }

    /** The key the admin page gives «All records», the entry every list's filter window starts with (form-state.js). */
    private const ALL_RECORDS = 'default';

    /** The entry's words on the page (the admin layout's data-larena-all-records). */
    private const ALL_RECORDS_WORDS = 'larena-admin::admin.record_list.all_records';

    public function __construct(
        private DataviewListPreferences $lists,
        private Translator $translator,
        private ExceptionHandler $exceptions,
        private Closure $structure,
        private Closure $answer,
        private bool $schemaRecords = false,
        private ?AdminDataviewColumnSettings $filters = null,
    ) {
    }

    /** Whether the list keeps each person's saved filters (port capability saved-filters): the admin's helper keeps them. */
    public function keepsFilters(): bool
    {
        return $this->filters !== null;
    }

    /**
     * The list's address among the saved filters, one per scope and structure as its views and columns are. It holds no
     * name of the storage; the store takes a short one.
     */
    public static function filterList(StorageWorkbenchStructure $structure): string
    {
        return 'storage-list-'.substr(hash('sha256', $structure->scopeRef."\0".$structure->structureId), 0, 32);
    }

    /**
     * One query of the list with the person's saved filters around it: the set it names is checked against the fields
     * the person may filter by now, a list just opened starts with their default set, and the answer lists the sets.
     * A store that cannot be read leaves the list as it is without them.
     *
     * @param array<string,mixed> $payload the intent's payload
     * @param Closure(array<string,mixed>): array<string,mixed> $answer the list's own answer to the payload it is given
     * @return array<string,mixed>
     */
    public function query(string $actor, StorageWorkbenchStructure $structure, array $payload, Closure $answer): array
    {
        if ($this->filters === null) {
            return $answer($payload);
        }
        $given = null;
        $asked = false;
        try {
            return $this->filters->query(self::filterList($structure), $actor, $this->lists->filterFields($structure), $payload,
                static function (array $payload) use ($answer, &$given, &$asked): array {
                    $asked = true;

                    return $given = $answer($payload);
                });
        } catch (Throwable $exception) {
            // The list's own failure is the list's to say; only the store of the filters is done without.
            if ($asked && $given === null) {
                throw $exception;
            }
            $this->exceptions->report($exception);

            return $given ?? $answer($payload);
        }
    }

    /**
     * The saved filters' own intents (filter.save, update, rename, default, share, delete), for a person who reads the list.
     *
     * @param array<string,mixed> $payload @return array<string,mixed>
     */
    public function filter(string $actor, string $scopeRef, string $structureId, string $intent, array $payload): array
    {
        if ($this->filters === null || !isset(AdminDataviewColumnSettings::FILTER_INTENTS[$intent])) {
            return ['answer' => 'unavailable', 'reason' => 'capability-not-provided'];
        }
        try {
            $structure = ($this->structure)($actor, $scopeRef, $structureId);
        } catch (Throwable) {
            return ['answer' => 'refused', 'reason' => 'access_denied'];
        }

        return $this->filters->filter(self::filterList($structure), $actor, $this->lists->filterFields($structure), $intent, $payload);
    }

    /**
     * Opens a view, or the list without one, over what the list shows now. A view keeps how to show and not what (owner
     * decision C414): the conditions and the saved filter the page sends along (`query`) stay, unless the view was saved
     * with conditions of its own, as views were before saved filters. A page that sends none opens the view as it is saved.
     *
     * @param array<string,mixed> $query the view's own query @return array<string,mixed>
     */
    private function open(string $actor, string $scopeRef, string $structureId, array $query, mixed $shown): array
    {
        $answer = fn (array $payload): array => ($this->answer)($actor, $scopeRef, $structureId, $payload['query']);
        if ($this->filters === null) {
            return $answer(['query' => $query]);
        }
        try {
            $structure = ($this->structure)($actor, $scopeRef, $structureId);
        } catch (Throwable) {
            return ['answer' => 'refused', 'reason' => 'access_denied'];
        }
        $alone = ['saved_filter' => null] + $query;
        if (!is_array($shown) || ($query['filters'] ?? []) !== [] || ($query['search'] ?? '') !== '') {
            return $this->query($actor, $structure, ['query' => $alone], $answer);
        }
        $shown = array_intersect_key($shown, ['filters' => true, 'filters_chosen' => true, 'saved_filter' => true, 'search' => true]);
        $opened = $this->query($actor, $structure, ['query' => $shown + $alone], $answer);

        // A filter the person may no longer use does not keep the view closed: it opens without it.
        return $opened['answer'] === 'applied' ? $opened : $this->query($actor, $structure, ['query' => $alone], $answer);
    }

    /**
     * The person's own view state and the limits of saved views: with every answer, so the first one carries them
     * (port 1.16.0 `preferences`; simai.view-config/1 §5 `limits`). A store that cannot be read leaves them out.
     *
     * @return array<string, mixed>
     */
    public function viewState(string $actor, string $scopeRef, string $structureId): array
    {
        try {
            return ['preferences' => $this->lists->preferences($actor, $scopeRef, $structureId), 'limits' => $this->lists->limits()];
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);

            return ['limits' => $this->lists->limits()];
        }
    }

    /**
     * preferences.save: the fields of the person's view state that changed (page_size of the menu 10/20/50/100,
     * view_zone open or closed, the view opened last; null removes one), against the revision of their layer.
     *
     * @param array<string,mixed> $payload @return array<string,mixed>
     */
    public function preferences(string $actor, string $scopeRef, string $structureId, array $payload): array
    {
        $changes = $payload['preferences'] ?? null;
        $revision = $payload['base_revision'] ?? null;
        if (is_string($revision) && preg_match('/\A(0|[1-9][0-9]{0,9})\z/', $revision) === 1) {
            $revision = (int) $revision;
        }
        // The port's revisions are strings or integers: a string this layer never issued is a well-formed revision
        // that is not the current one, so it is a conflict naming the current revision, and the view raises again.
        $foreign = is_string($revision) && $revision !== '' && strlen($revision) <= 64;
        if (!is_array($changes) || (!$foreign && (!is_int($revision) || $revision < 0))
            || array_diff(array_keys($payload), ['preferences', 'base_revision', 'reason']) !== []) {
            return ['answer' => 'refused', 'reason' => 'preferences_invalid'];
        }
        if ($foreign) {
            if ($changes === [] || array_is_list($changes) || array_diff(array_map('strval', array_keys($changes)), ViewConfigStore::PREFERENCES) !== []) {
                return ['answer' => 'refused', 'reason' => 'preferences_invalid'];
            }
            try {
                return ['answer' => 'conflict', 'current_revision' => $this->lists->preferences($actor, $scopeRef, $structureId)['revision']];
            } catch (Throwable) {
                return ['answer' => 'refused', 'reason' => 'access_denied'];
            }
        }
        try {
            return ['answer' => 'applied', 'data' => ['preferences' => $this->lists->savePreferences($actor, $scopeRef, $structureId, $changes, $revision)]];
        } catch (SettingRevisionConflict $conflict) {
            return ['answer' => 'conflict', 'current_revision' => $conflict->actualRevision];
        } catch (ViewConfigRefused $refused) {
            return $this->refusal($refused);
        } catch (Throwable) {
            return ['answer' => 'refused', 'reason' => 'access_denied'];
        }
    }

    /**
     * A refusal of the views store with its stable code and the pack's words (contract §5: a save over a limit is
     * refused with reason `limit` and the limit's name).
     *
     * @return array<string,mixed>
     */
    public function refusal(ViewConfigRefused $refused): array
    {
        $words = $this->translator->get($refused->wordsKey(), ['limit' => (string) ($refused->limitValue() ?? '')]);

        return $refused->answer() + (is_string($words) && $words !== $refused->wordsKey() ? ['message' => $words] : []);
    }

    /**
     * The columns with the person's layout, the column settings by layer and the person's saved views
     * of this structure. A store that cannot be read leaves the list with its plain columns.
     *
     * @param list<array<string,mixed>> $fields the fields the list shows
     * @return array{columns:list<array<string,mixed>>,column_settings?:array<string,mixed>,saved_views?:list<array<string,mixed>>}
     */
    public function settingsData(string $actor, string $scopeRef, StorageWorkbenchStructure $structure, array $fields, ?string $savedViewId): array
    {
        try {
            $views = $this->lists->structureViews($actor, $scopeRef, $structure->structureId);
            // The open view as the person reads it: their own copy over the one everyone has, over the package's.
            $open = $this->lists->resolvedView($actor, $scopeRef, $structure->structureId, $savedViewId);
            $preferences = $this->lists->columns($actor, $scopeRef, $structure, $open);
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);
            return ['columns' => $this->columns($fields, [])];
        }
        $target = $preferences['target'];
        // With a saved view open, the person's layer is that view's layout: a column change is saved
        // into the view, against the view's revision.
        $personal = $target['kind'] === 'saved_view'
            ? ['revision' => $target['revision'], 'columns' => $preferences['personal']['columns']]
            : $preferences['personal'];
        $saved = array_map(fn (array $view): array => $this->savedEntry($view), $views);

        return [
            'columns' => $this->columns($fields, $preferences['columns']),
            'column_settings' => [
                'layers' => ['package' => ['revision' => 0, 'columns' => (object) []],
                    'shared' => ['revision' => $preferences['shared']['revision'], 'columns' => (object) $preferences['shared']['columns']],
                    'personal' => ['revision' => $personal['revision'], 'columns' => (object) $personal['columns']]],
                'target' => ['kind' => $target['kind'], 'revision' => $target['revision'], 'key' => $target['saved_view_id'] ?? null],
            ],
            'saved_views' => $saved,
        ];
    }

    /**
     * As on the CMS port: every answer says which columns sort and which one names a record, and
     * carries the layout the person sees.
     *
     * @param list<array<string,mixed>> $fields @param array<string,mixed> $layout
     * @return list<array<string,mixed>>
     */
    public function columns(array $fields, array $layout): array
    {
        // An encrypted field shows a mask, so it never titles the list: the record id does.
        $open = array_values(array_filter($fields, static fn (array $field): bool => ($field['encrypted'] ?? false) !== true));
        $titleKey = $this->schemaRecords ? StorageRecordReferences::titleField($open)
            : ((new DataviewRoleBinder)->bind(DataviewViewType::Table, array_map('strval', array_column($open, 'type', 'key')), ['title' => 'title'])['bindings']['title'] ?? null);
        $columns = [];
        // On a phone the list is a list of rows (C31, lists study PX-64): the title over a line of the next two fields.
        $supporting = 0;
        foreach ($fields as $field) {
            if (is_string($field['key'] ?? null)) {
                $option = is_array($layout[$field['key']] ?? null) ? $layout[$field['key']] : [];
                $place = $field['key'] === $titleKey ? 'title'
                    : (($option['visible'] ?? true) !== false && ($field['encrypted'] ?? false) !== true && $supporting < 2 ? 'supporting' : null);
                $supporting += $place === 'supporting' ? 1 : 0;
                $columns[] = ['key' => $field['key'], 'label' => $field['label'] ?? $field['key']]
                    + ($field['key'] === $titleKey ? ['role' => 'title'] : [])
                    + ($place !== null ? ['list' => $place] : [])
                    + ['sortable' => RecordFilterFields::sortable($field),
                        'visible' => $option['visible'] ?? true]
                    + array_intersect_key($option, array_flip(['order', 'width', 'min_width', 'priority', 'sticky', 'pinned']))
                    + AdminDataviewCells::column($field);
            }
        }

        return $columns;
    }

    /**
     * Saving column settings: the person's own layer (or the open saved view's layout), or the layer
     * for everyone. Empty settings reset the layer, against its revision like any other write.
     *
     * @param array<string,mixed> $payload @return array<string,mixed>
     */
    public function settings(string $actor, string $scopeRef, string $structureId, string $intent, array $payload): array
    {
        $shared = $intent === 'settings.save_shared';
        // Settings for everyone are a capability of the person who may set them; to anyone else it is not there.
        if ($shared && !$this->lists->maySaveShared($actor)) {
            return ['answer' => 'unavailable', 'reason' => 'shared_settings_unavailable'];
        }
        $columns = $payload['columnSettings'] ?? null;
        $revision = $payload['base_revision'] ?? null;
        $savedViewId = $shared ? null : ($payload['saved_view_id'] ?? null);
        if (!is_array($columns) || ($columns !== [] && array_is_list($columns)) || !is_int($revision) || $revision < 0
            || ($shared && ($payload['target'] ?? null) !== 'shared')
            || ($savedViewId !== null && (!is_string($savedViewId) || preg_match(DataviewListPreferences::SAVED_VIEW_ID, $savedViewId) !== 1))
            || array_diff(array_keys($payload), ['columnSettings', 'base_revision', 'target', 'reason', 'saved_view_id']) !== []) {
            return ['answer' => 'refused', 'reason' => 'settings_invalid'];
        }
        // The table reports every option of a column; a layer keeps only the layout settings.
        $layout = [];
        foreach ($columns as $key => $options) {
            if (!is_string($key) || !is_array($options)) {
                return ['answer' => 'refused', 'reason' => 'settings_invalid'];
            }
            $kept = array_intersect_key($options, array_flip(DataviewListPreferences::COLUMN_OPTIONS));
            if ($kept !== []) {
                $layout[$key] = $kept;
            }
        }
        try {
            $structure = ($this->structure)($actor, $scopeRef, $structureId);
        } catch (Throwable) {
            return ['answer' => 'refused', 'reason' => 'access_denied'];
        }
        $outcome = $this->write(function () use ($actor, $scopeRef, $structureId, $savedViewId, $revision, $layout, $shared): void {
            if ($savedViewId !== null) {
                $open = $this->lists->resolvedView($actor, $scopeRef, $structureId, $savedViewId);
                if ($open === null) {
                    throw new InvalidArgumentException('saved_view_unknown');
                }
                // The change goes to the person's own copy of the view; on a view everyone has it makes that copy and
                // leaves the view for everyone as it is (it changes only through its shared save).
                $this->lists->saveViewLayout($actor, $scopeRef, $savedViewId, $revision, $layout);
                return;
            }
            $this->lists->saveColumns($actor, $scopeRef, $structureId, $revision, $layout, $shared);
        });
        if (($outcome['answer'] ?? null) === 'conflict') {
            // Another window's columns are told with their revision: the next change here is laid over them, not over the old ones.
            $now = $this->settingsData($actor, $scopeRef, $structure, $this->shownFields($structure), $savedViewId);

            return $outcome + (isset($now['column_settings']) ? ['data' => ['column_settings' => $now['column_settings']]] : []);
        }
        if ($outcome !== null) {
            return $outcome;
        }
        // The answer carries the new layers, so the next change is written against the new revision.
        $data = $this->settingsData($actor, $scopeRef, $structure, $this->shownFields($structure), $savedViewId);

        return ['answer' => 'applied', 'data' => $data];
    }

    /**
     * Saved views: opening one runs its query with its layout, saving stores the current query and
     * layout under a name, deleting removes it. Anyone who reads the list keeps their own views; an
     * administrator also keeps views for everyone (target "shared"). A view keeps its key when it is
     * renamed.
     *
     * @param array<string,mixed> $payload @return array<string,mixed>
     */
    public function view(string $actor, string $scopeRef, string $structureId, string $intent, array $payload): array
    {
        $key = $payload['key'] ?? null;
        if (!is_string($key) || $key === '' || strlen($key) > 120) {
            return ['answer' => 'refused', 'reason' => 'view_key_invalid'];
        }
        try {
            $views = $this->lists->structureViews($actor, $scopeRef, $structureId);
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);
            return ['answer' => 'unavailable', 'reason' => 'saved_views_unavailable'];
        }
        $existing = $this->lists->savedView($views, preg_match(DataviewListPreferences::SAVED_VIEW_ID, $key) === 1 ? $key : null);
        if ($intent === 'view.open') {
            // The list without a saved view, the filter window's first tab: the page's own entry, not a stored view. It
            // opens as the page opens it: no condition, no search, no order, the person's own columns and page size.
            $shown = $this->filters !== null ? ($payload['query'] ?? null) : null;
            if ($this->filters !== null) {
                unset($payload['query']);
            }
            if ($existing === null && $payload === ['key' => self::ALL_RECORDS]) {
                $answer = $this->open($actor, $scopeRef, $structureId,
                    ['page' => 1, 'per_page' => $this->viewState($actor, $scopeRef, $structureId)['preferences']['page_size'] ?? 20], $shown);

                return $answer['answer'] === 'applied' ? $answer
                    : ['answer' => 'unavailable', 'reason' => $answer['reason'] ?? 'view_unavailable'];
            }
            // The view opens as the person reads it: their own copy when they have one, else the one everyone has,
            // else the package's (simai.view-config/1 §4).
            $existing = $existing === null ? null : $this->lists->resolvedView($actor, $scopeRef, $structureId, $existing['saved_view_id']);
            if ($existing === null || array_diff(array_keys($payload), ['key']) !== []) {
                return ['answer' => 'refused', 'reason' => 'view_unknown'];
            }
            $answer = $this->open($actor, $scopeRef, $structureId,
                ['page' => 1] + $this->listQuery($existing['query']) + ['saved_view_id' => $existing['saved_view_id']], $shown);
            return $answer['answer'] === 'applied' ? $answer
                : ['answer' => 'unavailable', 'reason' => $answer['reason'] ?? 'view_unavailable'];
        }
        // A system view ships with its package and is never written through the port (port 1.16.0): the person saves
        // a change to it as a new view of their own («Сохранить как моё»), or for everyone.
        // One cause, one answer: the same `system_readonly` with the pack's words as a column change of the view.
        if ($existing !== null && $existing['level'] === 'system' && ($intent === 'view.delete' || $intent === 'view.save')) {
            return $this->refusal(new ViewConfigRefused('system_readonly'));
        }
        if ($intent === 'view.delete') {
            if ($existing === null) {
                return ['answer' => 'refused', 'reason' => 'view_unknown'];
            }
            if ($existing['level'] === 'shared' && !$this->lists->maySaveShared($actor)) {
                return ['answer' => 'refused', 'reason' => 'shared_saved_views_denied'];
            }
            return $this->write(fn () => $this->lists->deleteView($actor, $scopeRef, $existing['saved_view_id']), true)
                ?? ['answer' => 'applied', 'key' => $existing['saved_view_id']];
        }
        if (array_diff(array_keys($payload), ['key', 'label', 'revision', 'query', 'roles', 'layout', 'settings', 'target']) !== []) {
            return ['answer' => 'refused', 'reason' => 'view_fields_invalid'];
        }
        $target = $payload['target'] ?? 'personal';
        if (!in_array($target, ['personal', 'shared'], true)) {
            return ['answer' => 'refused', 'reason' => 'view_fields_invalid'];
        }
        if ($target === 'shared' && !$this->lists->maySaveShared($actor)) {
            return ['answer' => 'unavailable', 'reason' => 'shared_saved_views_unavailable'];
        }
        // A name is 1–120 characters (simai.view-config/1 §2): a longer one is refused, never cut.
        $label = is_string($payload['label'] ?? null) && trim($payload['label']) !== '' ? trim($payload['label']) : $key;
        if (mb_strlen($label) > DataviewListPreferences::NAME_MAX) {
            return ['answer' => 'refused', 'reason' => 'view_name_too_long', 'limit' => DataviewListPreferences::NAME_MAX];
        }
        // «All records» is the list without a view: what the person set there is kept under a name of its own.
        if ($existing === null && $key === self::ALL_RECORDS
            && in_array(mb_strtolower($label), [self::ALL_RECORDS, mb_strtolower((string) $this->translator->get(self::ALL_RECORDS_WORDS))], true)) {
            return ['answer' => 'refused', 'reason' => 'view_name_required',
                'message' => $this->translator->get('larena-storage::admin.section.view_name_required')];
        }
        // A view of the other level is not rewritten in place: saving a view for everyone as one's
        // own (or the other way round) makes a new view with the same contents.
        if ($existing !== null && $existing['level'] !== $target) {
            $existing = null;
            unset($payload['revision']);
        }
        // Without a known key, a view is named by its label: saving again under the same name writes that view.
        $renamed = $existing !== null;
        if ($existing === null) {
            foreach ($views as $view) {
                if ($view['level'] === $target && mb_strtolower($view['name']) === mb_strtolower($label)) {
                    $existing = $view;
                    break;
                }
            }
        }
        // A write of a stored view names its revision; a view deleted meanwhile is not written again.
        if ($existing === null && array_key_exists('revision', $payload)) {
            return ['answer' => 'refused', 'reason' => 'view_unknown'];
        }
        // A view for everyone is written over only by its own key and the revision it was read at. Found without one, or
        // by its name alone, it is another person's view: the save is refused and asks for another name, never a
        // conflict, after which the next press would write over it. A person's own views keep the rule above.
        if ($existing !== null && $target === 'shared' && (!$renamed || !array_key_exists('revision', $payload))) {
            return $this->nameTaken();
        }
        if ($existing !== null && array_key_exists('revision', $payload) && $existing['revision'] !== $payload['revision']) {
            return $this->viewMoved($existing['revision']);
        }
        $query = $this->savedQuery(is_array($payload['query'] ?? null) ? $payload['query'] : []);
        // The page's query names no view type: a board (or any view of a type of its own) stays what it is, and so do
        // its board options.
        if (is_string($existing['query']['dataview_id'] ?? null)) {
            $query['dataview_id'] = $existing['query']['dataview_id'];
        }
        // A view named by its key takes the label it is sent with: that is how it is renamed.
        $write = ['structure_id' => $structureId, 'name' => $renamed ? $label : ($existing['name'] ?? $label), 'query' => $query, 'level' => $target];
        if (array_key_exists('roles', $payload)) {
            $write['roles'] = $payload['roles'];
        }
        if (array_key_exists('settings', $payload)) {
            // The data view sends its column settings along; the layers are the host's own and the
            // layout travels separately, so only the view's own settings are kept.
            $write['settings'] = is_array($payload['settings'])
                ? array_diff_key($payload['settings'], ['layers' => true, 'target' => true]) : $payload['settings'];
        }
        if (array_key_exists('layout', $payload)) {
            $layout = $payload['layout'];
            if (!is_array($layout) || array_keys($layout) !== ['columns'] || !is_array($layout['columns'])
                || !array_is_list($layout['columns'])) {
                return ['answer' => 'refused', 'reason' => 'view_layout_invalid'];
            }
            $columns = [];
            foreach ($layout['columns'] as $column) {
                if (!is_array($column) || !is_string($column['key'] ?? null) || isset($columns[$column['key']])) {
                    return ['answer' => 'refused', 'reason' => 'view_layout_invalid'];
                }
                // The table sends its whole column description; a saved view keeps only the layout settings.
                $kept = array_intersect_key($column, array_flip(DataviewListPreferences::COLUMN_OPTIONS));
                if ($kept !== []) {
                    $columns[$column['key']] = $kept;
                }
            }
            $write['layout'] = ['columns' => $columns];
        }
        if ($existing !== null) {
            $write['saved_view_id'] = $existing['saved_view_id'];
            $write['base_revision'] = $existing['revision'];
            $write['loaded_saved_view_id'] = $existing['saved_view_id'];
        }
        $saved = null;
        $outcome = $this->write(function () use ($actor, $scopeRef, $write, $existing, &$saved): void {
            $saved = $this->lists->storeView($actor, $scopeRef, $write, $existing !== null);
        }, true);
        if ($outcome === null) {
            // The revision the write itself left: the next save goes over it without reading the list again.
            return ['answer' => 'applied', 'key' => $saved['saved_view_id'] ?? null, 'revision' => $saved['revision'] ?? null];
        }
        // The name was free when the list was read and taken by the time of the write.
        if ($existing === null && $target === 'shared' && ($outcome['reason'] ?? null) === 'dataview_list_saved_view_revision_invalid') {
            return $this->nameTaken();
        }

        // A rename that takes another view's name keeps its reason and says the same words.
        if (($outcome['reason'] ?? null) === 'dataview_list_saved_view_name_taken') {
            return $outcome + ['message' => $this->nameTaken()['message']];
        }

        return $outcome['answer'] === 'conflict' ? $this->viewMoved((int) $outcome['current_revision']) : $outcome;
    }

    /** @return array<string,mixed> */
    private function nameTaken(): array
    {
        return ['answer' => 'refused', 'reason' => 'view_name_taken', 'message' => $this->translator->get('larena-storage::admin.section.view_name_taken')];
    }

    /** @return array<string,mixed> */
    private function viewMoved(int $revision): array
    {
        return ['answer' => 'conflict', 'current_revision' => $revision, 'message' => $this->translator->get('larena-storage::admin.section.view_moved')];
    }

    /**
     * A saved view as the page lists it (`saved_views[]`), its level as the pinned port names it.
     *
     * @param array<string,mixed> $view @return array<string,mixed>
     */
    public function savedEntry(array $view): array
    {
        // A view for everyone shows «Save for all» ticked in the table's save form.
        return ['key' => $view['saved_view_id'], 'label' => $view['name'], 'level' => StorageWorkbenchDataviewPort::wireLevel((string) $view['level']),
            'data' => ['template_save_for_all' => $view['level'] === 'shared'], 'revision' => $view['revision'],
            'query' => ['filters' => (object) $this->listQuery($view['query'])['filters']] + $this->listQuery($view['query']), 'roles' => $view['roles'], 'layout' => ['columns' => array_map(
                static fn (string $key, array $options): array => ['key' => $key] + $options,
                array_keys($view['layout']['columns']), array_values($view['layout']['columns']),
            )], 'settings' => $view['settings']];
    }

    /**
     * view.save_board: `{key, revision, limits, level?, lane_field?}`. `limits` is the whole set by lane value (a number,
     * or null / "" for none); `revision` is that of the level's own copy as it was read (0 when the person has none yet:
     * the save makes it). Answers the new revision and the limits as kept; a moved copy is a conflict, a system view
     * `system_readonly`.
     *
     * @param array<string,mixed> $payload @return array<string,mixed>
     */
    public function saveBoard(string $actor, string $scopeRef, string $structureId, array $payload): array
    {
        $key = $payload['key'] ?? null;
        if (!is_string($key) || preg_match(DataviewListPreferences::SAVED_VIEW_ID, $key) !== 1 || !array_key_exists('revision', $payload)
            || !is_array($payload['limits'] ?? null) || array_diff(array_keys($payload), ['key', 'revision', 'limits', 'level', 'lane_field']) !== []) {
            return ['answer' => 'refused', 'reason' => 'view_fields_invalid'];
        }
        $view = null;
        $outcome = $this->write(function () use ($actor, $scopeRef, $structureId, $key, $payload, &$view): void {
            $view = $this->lists->saveBoardLimits($actor, $scopeRef, $structureId, $key, $payload['revision'], $payload['limits'],
                $payload['level'] ?? null, $payload['lane_field'] ?? null);
        });

        return $outcome ?? ['answer' => 'applied', 'key' => $key, 'revision' => $view['revision'], 'level' => $view['level'],
            'lane_field' => $view['board']['lane_field'], 'limits' => (object) ($view['board']['limits'] ?? [])];
    }

    /**
     * views.reset: `{key, level, revision?}`. The level is the one whose own copy goes (`personal` or `shared`; a
     * system view, `package` included, is reset by nobody); the revision, when sent, is that copy's as it was read.
     * Answers the view as it now resolves.
     *
     * @param array<string,mixed> $payload @return array<string,mixed>
     */
    public function resetView(string $actor, string $scopeRef, string $structureId, array $payload): array
    {
        $key = $payload['key'] ?? null;
        $revision = $payload['revision'] ?? null;
        if (!is_string($key) || preg_match(DataviewListPreferences::SAVED_VIEW_ID, $key) !== 1 || !is_string($payload['level'] ?? null)
            || ($revision !== null && (!is_int($revision) || $revision < 0)) || array_diff(array_keys($payload), ['key', 'level', 'revision', 'reason']) !== []) {
            return ['answer' => 'refused', 'reason' => 'view_fields_invalid'];
        }
        $view = null;
        $outcome = $this->write(function () use ($actor, $scopeRef, $structureId, $key, $payload, $revision, &$view): void {
            $view = $this->lists->resetView($actor, $scopeRef, $structureId, $key, $payload['level'], $revision);
        });

        return $outcome ?? ['answer' => 'applied', 'key' => $key, 'view' => $this->savedEntry((array) $view)];
    }

    /**
     * The data view's query as a saved view keeps it: filters, search, sort, page size and whether
     * archived records are shown. The page is not kept.
     *
     * @param array<mixed> $asked @return array<string,mixed>
     */
    public function savedQuery(array $asked): array
    {
        $query = [];
        if (is_string($asked['search'] ?? null) && trim($asked['search']) !== '') {
            $query['search'] = trim($asked['search']);
        }
        $filters = DataviewFilterQuery::forSavedView($asked['filters'] ?? null);
        if ($filters !== []) {
            $query['filters'] = $filters;
        }
        $sort = is_array($asked['sort'] ?? null) ? ($asked['sort'][0] ?? null) : null;
        if (is_array($sort) && is_string($sort['key'] ?? null) && in_array($sort['direction'] ?? null, ['asc', 'desc'], true)) {
            $query['sort_field'] = $sort['key'];
            $query['sort_direction'] = $sort['direction'];
        }
        $perPage = $asked['per_page'] ?? 20;
        $query['per_page'] = in_array($perPage, DataviewListPreferences::PER_PAGE, true) ? $perPage : 20;
        if (($asked['include_archived'] ?? false) === true) {
            $query['include_deleted'] = true;
        }

        return $query;
    }

    /**
     * A stored saved view query in the shape this list asks with.
     *
     * @param array<string,mixed> $stored @return array<string,mixed>
     */
    public function listQuery(array $stored): array
    {
        $filters = is_array($stored['filters'] ?? null) ? $stored['filters'] : [];
        // Views saved with the single filter of the old list keep it as an equality filter.
        if (is_string($stored['filter_field'] ?? null) && is_string($stored['filter_value'] ?? null) && !isset($filters[$stored['filter_field']])) {
            $filters[$stored['filter_field']] = ['operator' => 'eq', 'value' => $stored['filter_value']];
        }
        $query = ['filters' => $filters, 'search' => is_string($stored['search'] ?? null) ? $stored['search'] : '',
            'sort' => is_string($stored['sort_field'] ?? null) && is_string($stored['sort_direction'] ?? null)
                ? [['key' => $stored['sort_field'], 'direction' => $stored['sort_direction']]] : [],
            'per_page' => is_int($stored['per_page'] ?? null) ? $stored['per_page'] : 20];
        if (($stored['include_deleted'] ?? false) === true) {
            $query['include_archived'] = true;
        }

        return $query;
    }

    /**
     * Run one write to the list store and turn its refusals into port answers; null when it applied.
     *
     * @return array<string,mixed>|null
     */
    public function write(callable $write, bool $retryList = false): ?array
    {
        try {
            try {
                $write();
            } catch (SettingRevisionConflict $first) {
                if (!$retryList) {
                    throw $first;
                }
                // The person's saved views are one list: a write to another view (the data view saves
                // and deletes views side by side) moves the list's revision, not this view's. The write
                // is read again and repeated once; a changed view still answers with a conflict.
                $write();
            }

            return null;
        } catch (SettingRevisionConflict $conflict) {
            return ['answer' => 'conflict', 'current_revision' => $conflict->actualRevision];
        } catch (ViewConfigRefused $refused) {
            return $this->refusal($refused);
        } catch (AccessMutationRejected) {
            return ['answer' => 'refused', 'reason' => 'access_denied'];
        } catch (StorageRejected $rejected) {
            return ['answer' => 'refused', 'reason' => $rejected->reasonCode];
        } catch (InvalidArgumentException $invalid) {
            return ['answer' => 'refused', 'reason' => preg_match('/^[a-z][a-z0-9_]{0,80}$/', $invalid->getMessage()) === 1
                ? $invalid->getMessage() : 'settings_invalid'];
        }
    }

    /** @return list<array<string,mixed>> */
    public function shownFields(StorageWorkbenchStructure $structure): array
    {
        return array_values(array_filter($structure->fields, static fn (array $field): bool => is_string($field['key'] ?? null)
            && ($field['hidden'] ?? false) !== true));
    }
}
