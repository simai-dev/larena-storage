<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\Runtime\ShownRight;
use Larena\Dataview\Enums\DataviewViewType;
use Larena\Dataview\Runtime\DataviewRoleBinder;
use Larena\Setting\Contracts\SettingKey;
use Larena\Setting\Contracts\SettingRuntime;
use Larena\Setting\Contracts\SettingSchemaField;
use Larena\Setting\Contracts\SettingSchemaPack;
use Larena\Setting\Contracts\SettingValue;
use Larena\Setting\Enums\SettingScopeType;
use Larena\Setting\Enums\SettingValueKind;
use Larena\Setting\Exceptions\SettingRevisionConflict;
use Larena\Setting\Persistence\DatabaseSettingValueRepository;
use Larena\Setting\ViewConfig\ViewConfigDocument;
use Larena\Setting\ViewConfig\ViewConfigLevel;
use Larena\Setting\ViewConfig\ViewConfigRefused;
use Larena\Setting\ViewConfig\ViewConfigStore;
use Larena\Storage\Board\StorageBoardDescription;
use Larena\Storage\Contracts\StorageWorkbench;
use Larena\Storage\Contracts\StorageWorkbenchStructure;
use Throwable;

/**
 * Column settings and saved views of a records list of one Storage structure, whichever admin
 * screen shows that list. Column settings resolve in layers (the package default, what an
 * administrator set for everyone, the person's own choice), each with its own revision; saved
 * views are whole objects (query, field roles, column layout, settings) with a revision each, kept
 * either as the person's own or, by an administrator, for everyone in the scope. A view keeps its id
 * for life, so it can be renamed.
 *
 * Both are kept per scope and structure, not per screen: the Storage section and the Larena CMS
 * list of the same structure share one layout and one list of saved views.
 */
final readonly class DataviewListPreferences
{
    public const NAMESPACE = 'larena_dataview';

    /**
     * Column settings and saved views for everyone need this right. A person's own saved views need
     * only the right to read the structure they belong to.
     */
    public const SHARED_RIGHT = 'storage.workbench.structure.update';

    /**
     * A view a person or an administrator saved (`saved-view-` and 24 hex), or any view id of simai.view-config/1
     * (a package's system view, a view another host wrote): a digit may come first (`2026-q4`).
     */
    public const SAVED_VIEW_ID = '/^(?:saved-view-[a-f0-9]{24}|[a-z0-9][a-z0-9_-]{0,63})$/';

    /** A view's name: 1–120 characters (simai.view-config/1 §2). */
    public const NAME_MAX = 120;

    /** The id this list gives a view it saves. */
    public const NEW_SAVED_VIEW_ID = '/^saved-view-[a-f0-9]{24}$/';

    public const SAVED_VIEW_LIMIT = 20;

    /** The per-page sizes a saved view may keep. */
    public const PER_PAGE = [10, 20, 50, 100];

    /** A list's id as a stored view names it: a workbench storage, or a schema a package declares (StorageSchemaScreens). */
    private const LIST_ID = '/^[a-z][a-z0-9_.:-]{1,119}$/';

    private const DATAVIEW_ID = '/^[a-z][a-z0-9_.:-]{1,119}\.(?:table|cards|calendar|kanban|gantt|tree)$/';

    public const COLUMN_OPTIONS = ['visible', 'order', 'width', 'min_width', 'priority', 'sticky', 'pinned'];

    private const LEGACY_SAVED_VIEWS_KEY = 'saved_views';

    public function __construct(
        private ActorOperationAuthorizer $authorizer,
        private StorageWorkbench $storage,
        private SettingRuntime $settings,
        private DatabaseSettingValueRepository $values,
        private ViewConfigStore $views,
        // The schemas packages declare for the admin's lists (StorageSchemaScreens): their views and columns live here
        // too, under the schema id; without it only workbench storages have lists.
        private ?StorageSchemaRecords $schemas = null,
        // A storage with publication lists one column more than its fields ({@see StorageSectionPublication::COLUMN}).
        private ?StorageSectionPublication $publication = null,
    ) {
        $this->settings->registerSchemaPack(new SettingSchemaPack(self::NAMESPACE, 'larena/storage', [
            new SettingSchemaField(
                SettingKey::make(self::NAMESPACE, self::LEGACY_SAVED_VIEWS_KEY),
                SettingValueKind::Array,
                SettingScopeType::User,
                'larena.dataview.saved_views',
                'property.array.readonly',
                new SettingValue(SettingValueKind::Array, []),
            ),
        ]));
    }

    /** Whether the list offers views for everyone: {@see maySaveShared()} without a record of a refusal. */
    public function offersShared(string $actor): bool
    {
        return ShownRight::held($this->authorizer, $actor, self::SHARED_RIGHT);
    }

    public function maySaveShared(string $actor): bool
    {
        try {
            $this->authorizer->assertAllowed($actor, self::SHARED_RIGHT);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The column settings the list opens with. An open saved view carries its own layout; it takes
     * the place of the person's own columns, and a change is saved into that view.
     *
     * @param  array<string,mixed>|null  $savedView
     * @return array{revision:int,columns:array<string,array<string,mixed>>,personal:array{revision:int,columns:array<string,mixed>},shared:array{revision:int,columns:array<string,mixed>},target:array<string,mixed>}
     */
    public function columns(string $actor, string $scope, StorageWorkbenchStructure $structure, ?array $savedView = null): array
    {
        $key = $this->columnsKey($scope, $structure->structureId);
        $shared = $this->values->revisionedValue(self::NAMESPACE, $key, 'system', $scope);
        $stored = $this->values->revisionedValue(self::NAMESPACE, $key, 'user', $actor);
        $sharedColumns = $this->knownColumns(is_array($shared->value) ? $shared->value : [], $structure);
        $savedView = ($savedView['structure_id'] ?? null) === $structure->structureId ? $savedView : null;
        $personalColumns = $this->knownColumns($savedView !== null
            ? $savedView['layout']['columns']
            : (is_array($stored->value) ? $stored->value : []), $structure);
        $columns = $personalColumns;
        // The person's own values win over the shared layer, pinning included (data view port 1.4.0):
        // the shared layer only supplies defaults for what the person has not set.
        foreach ($sharedColumns as $field => $options) {
            $columns[$field] = is_array($columns[$field] ?? null) ? $columns[$field] + $options : $options;
        }
        if (count($structure->fields) > 9) {
            // A wide collection opens with a readable set: long text, files and links hidden and at
            // most nine columns shown; the rest stay in settings. A column keeps this default until the
            // person shows or hides it, so saving an order or a width does not reveal every column.
            $untouched = $columns === [];
            $fields = $structure->fields;
            usort($fields, static fn (array $left, array $right): int => ($left['position'] ?? 0) <=> ($right['position'] ?? 0));
            $shown = 0;
            foreach ($fields as $field) {
                $visible = ! in_array($field['type'] ?? null, ['text', 'file', 'relation'], true) && $shown < 9;
                $shown += $visible ? 1 : 0;
                $fieldKey = (string) $field['key'];
                if (! array_key_exists('visible', is_array($columns[$fieldKey] ?? null) ? $columns[$fieldKey] : [])) {
                    $columns[$fieldKey] = ['visible' => $visible] + (is_array($columns[$fieldKey] ?? null) ? $columns[$fieldKey] : []);
                }
            }
            // The leading name column opens the record, so it gets room for a readable name.
            $lead = (new DataviewRoleBinder)->bind(DataviewViewType::Table, array_map('strval', array_column($structure->fields, 'type', 'key')), ['title' => 'title'])['bindings']['title'] ?? null;
            if ($untouched && $lead !== null && ($columns[$lead]['visible'] ?? false) === true) {
                $columns[$lead]['width'] = '200px';
            }
        }

        return [
            'revision' => $stored->revision,
            'columns' => $columns,
            'personal' => ['revision' => $stored->revision, 'columns' => $personalColumns],
            'shared' => ['revision' => $shared->revision, 'columns' => $sharedColumns],
            // Where a column change is saved: into the open saved view, or into the person's own layer.
            'target' => $savedView === null
                ? ['kind' => 'personal', 'revision' => $stored->revision]
                : ['kind' => 'saved_view', 'saved_view_id' => $savedView['saved_view_id'], 'revision' => $savedView['revision']],
        ];
    }

    /**
     * Save the person's columns, or the columns for everyone, against the revision of that layer.
     * Empty columns reset the layer; a reset is a write like any other, never a deletion.
     */
    public function saveColumns(string $actor, string $scope, string $structureId, mixed $baseRevision, mixed $columns, bool $shared = false): void
    {
        // Reading the real structure enforces its access boundary.
        $structure = $this->structure($scope, $this->structureId($structureId), $actor);
        // The list settings form posts the revision as text; the port sends a number.
        if (is_string($baseRevision) && preg_match('/\A(0|[1-9][0-9]{0,9})\z/', $baseRevision) === 1) {
            $baseRevision = (int) $baseRevision;
        }
        if (! is_int($baseRevision) || $baseRevision < 0) {
            throw new InvalidArgumentException('dataview_list_columns_invalid');
        }
        $columns = self::withoutResetWidths($columns);
        $this->assertColumns($structure, $columns);
        if ($shared) {
            // Settings for everyone are a different operation with a different permission; the subject
            // of a personal setting is the session actor and is never taken from the request.
            $this->authorizer->assertAllowed($actor, self::SHARED_RIGHT);
        }
        $this->values->compareAndSet(
            self::NAMESPACE,
            $this->columnsKey($scope, $structure->structureId),
            $shared ? 'system' : 'user',
            $shared ? $scope : $actor,
            $columns,
            $baseRevision,
        );
    }

    /**
     * A column edge reset with a double click or Enter sends {width: null}: no stored width, the column's own
     * again. The null is dropped before the settings are checked and kept.
     */
    private static function withoutResetWidths(mixed $columns): mixed
    {
        if (! is_array($columns)) {
            return $columns;
        }
        foreach ($columns as $key => $options) {
            if (is_array($options)) {
                foreach (['width', 'min_width'] as $option) {
                    if (array_key_exists($option, $options) && $options[$option] === null) {
                        unset($options[$option]);
                    }
                }
                $columns[$key] = $options;
            }
        }

        return $columns;
    }

    /** @phpstan-assert array<string, array<string, mixed>> $columns */
    public function assertColumns(StorageWorkbenchStructure $structure, mixed $columns): void
    {
        $known = is_array($columns) ? $this->columnKeys($structure, $columns) : [];
        if (! is_array($columns) || ($columns !== [] && array_is_list($columns)) || count($columns) > count($known)) {
            throw new InvalidArgumentException('dataview_list_columns_invalid');
        }
        foreach ($columns as $key => $options) {
            if (! in_array($key, $known, true) || ! is_array($options)
                || array_diff(array_keys($options), self::COLUMN_OPTIONS) !== []) {
                throw new InvalidArgumentException('dataview_list_column_invalid');
            }
            if ((array_key_exists('visible', $options) && ! is_bool($options['visible']))
                // The order is relative: a column moved before the first one gets a negative order.
                || (array_key_exists('order', $options)
                    && (! is_int($options['order']) || $options['order'] < -10000 || $options['order'] > 10000))
                || (array_key_exists('width', $options)
                    && (! is_string($options['width']) || preg_match('/^[1-9][0-9]{1,3}px$/', $options['width']) !== 1))
                || (array_key_exists('min_width', $options)
                    && (! is_string($options['min_width']) || preg_match('/^[1-9][0-9]{1,3}px$/', $options['min_width']) !== 1))
                || (array_key_exists('priority', $options) && (! is_int($options['priority']) || $options['priority'] < 0))
                || (array_key_exists('sticky', $options) && ! in_array($options['sticky'], ['none', 'start', 'end'], true))
                || (array_key_exists('pinned', $options) && ! is_bool($options['pinned']))) {
                throw new InvalidArgumentException('dataview_list_column_option_invalid');
            }
        }
    }

    /**
     * The address of a Storage list in the view settings store: its views and each person's view state of it.
     */
    public static function listOf(string $scope, string $structureId): string
    {
        return self::scopePrefix($scope).$structureId;
    }

    /**
     * The person's saved views of every structure in the scope. Each view has its own revision (the list's
     * `revision` stays 0: views are written one by one against their own).
     *
     * @return array{revision:int, views:list<array<string, mixed>>}
     */
    public function savedViews(string $actor, string $scope): array
    {
        return ['revision' => 0, 'views' => $this->levelViews(ViewConfigLevel::Personal, $scope, $actor)];
    }

    /**
     * The saved views an administrator kept for everyone in the scope.
     *
     * @return array{revision:int, views:list<array<string, mixed>>}
     */
    public function sharedViews(string $scope): array
    {
        return ['revision' => 0, 'views' => $this->levelViews(ViewConfigLevel::Shared, $scope, null)];
    }

    /**
     * Every saved view of one structure the person may open: the system ones (shipped with a package, written by
     * nobody here), the shared ones, then their own, each with its level ("system", "shared" or "personal").
     *
     * @return list<array<string, mixed>>
     */
    public function structureViews(string $actor, string $scope, string $structureId): array
    {
        $views = [];
        foreach ($this->views->views(self::listOf($scope, $structureId), $actor) as $entry) {
            $views[] = StorageViewConfigCodec::view($entry['document'], $structureId) + ['level' => $entry['level']->value];
        }

        return $views;
    }

    /**
     * A saved view as the person opens it (simai.view-config/1 §4): one per id, the person's own copy laid over the one
     * everyone has and that over the package's, in the shape the lists read, with the level it comes from (`level`, its
     * highest) and the level of the copy the person reads (`copy_level`: their own when they have one, else the level
     * above). The revision and the columns are that copy's, so a column change goes to it against its revision. Null
     * when the list holds no view of that id.
     *
     * @return array<string, mixed>|null
     */
    public function resolvedView(string $actor, string $scope, string $structureId, ?string $savedViewId): ?array
    {
        if ($savedViewId === null) {
            return null;
        }
        foreach ($this->views->resolved(self::listOf($scope, $structureId), $actor) as $entry) {
            if ((string) ($entry['document']['id'] ?? '') === $savedViewId) {
                $copy = $entry['over'] !== [] ? $entry['over'][array_key_last($entry['over'])] : $entry['level'];

                return StorageViewConfigCodec::view($entry['document'], $structureId)
                    + ['level' => $entry['level']->value, 'copy_level' => $copy->value];
            }
        }

        return null;
    }

    /**
     * The person's own view state of the structure's list (simai.dataview-port 1.16.0 `preferences`): its revision,
     * and the rows per page, whether the view zone is open and the view opened last, when they were ever set.
     *
     * @return array{revision: int, page_size?: int, view?: string, view_zone?: string}
     */
    public function preferences(string $actor, string $scope, string $structureId): array
    {
        return $this->views->preferences(self::listOf($scope, $structureId), $actor);
    }

    /**
     * Saves the fields of the person's view state that changed, against its revision; null removes a field.
     *
     * @param  array<array-key, mixed>  $changes
     * @return array{revision: int, page_size?: int, view?: string, view_zone?: string}
     */
    public function savePreferences(string $actor, string $scope, string $structureId, array $changes, int $baseRevision): array
    {
        // Reading the real structure enforces its access boundary.
        $this->structure($scope, $this->structureId($structureId), $actor);

        return $this->views->savePreferences(self::listOf($scope, $structureId), $actor, $changes, $baseRevision);
    }

    /**
     * What describe() reports so the list can tell the person before a save fails (simai.view-config/1 §5).
     *
     * @return array<string, mixed>
     */
    public function limits(): array
    {
        return ViewConfigDocument::limits();
    }

    /**
     * The views of one level in every list of the scope.
     *
     * @return list<array<string, mixed>>
     */
    private function levelViews(ViewConfigLevel $level, string $scope, ?string $person): array
    {
        $prefix = self::scopePrefix($scope);
        $views = [];
        foreach ($this->views->lists($prefix, $level, $person) as $list) {
            foreach ($this->views->views($list, $level === ViewConfigLevel::Personal ? $person : null) as $entry) {
                if ($entry['level'] === $level) {
                    $views[] = StorageViewConfigCodec::view($entry['document'], substr($list, strlen($prefix)));
                }
            }
        }

        return $views;
    }

    private static function scopePrefix(string $scope): string
    {
        return 'storage/'.$scope.'/';
    }

    /**
     * @param  list<array<string, mixed>>  $views
     * @return array<string, mixed>|null
     */
    public function savedView(array $views, ?string $savedViewId): ?array
    {
        foreach ($savedViewId === null ? [] : $views as $view) {
            if (hash_equals((string) $view['saved_view_id'], $savedViewId)) {
                return $view;
            }
        }

        return null;
    }

    /**
     * Store the current query as a saved view, or write a stored one against its revision. A view
     * named by its id is that view, renamed when the name changed; without an id, saving under a
     * name the list already holds writes that view, and a new name makes a new view with an id of
     * its own. The person's own views need only the right to read the structure; views for
     * everyone need {@see self::SHARED_RIGHT}.
     *
     * @param  array<string, mixed>  $payload  structure_id, name, query and optionally saved_view_id,
     *                                         level ("personal" or "shared"), loaded_saved_view_id, base_revision, roles, layout, settings
     * @param  bool  $stored  the write is meant for a stored view: one deleted meanwhile is refused,
     *                        not created again
     */
    public function saveView(string $actor, string $scope, array $payload, bool $stored = false): string
    {
        return $this->storeView($actor, $scope, $payload, $stored)['saved_view_id'];
    }

    /**
     * {@see self::saveView()} with the revision the write left on the view.
     *
     * @param  array<string, mixed>  $payload
     * @return array{saved_view_id: string, revision: int}
     */
    public function storeView(string $actor, string $scope, array $payload, bool $stored = false): array
    {
        $level = $payload['level'] ?? 'personal';
        if (! in_array($level, ['personal', 'shared'], true)) {
            throw new InvalidArgumentException('dataview_list_saved_view_level_invalid');
        }
        if ($level === 'shared') {
            $this->authorizer->assertAllowed($actor, self::SHARED_RIGHT);
        }
        $structureId = $this->structureId($payload['structure_id'] ?? null);
        // Reading the real structure enforces its access boundary.
        $structure = $this->structure($scope, $structureId, $actor);
        $name = $this->nullableQueryString($payload['name'] ?? null, self::NAME_MAX);
        if ($name === null || trim($name) === '') {
            throw new InvalidArgumentException('dataview_list_saved_view_name_invalid');
        }
        $name = trim($name);
        $query = $this->savedViewQuery($structure, is_array($payload['query'] ?? null) ? $payload['query'] : []);
        $views = array_values(array_filter($this->structureViews($actor, $scope, $structureId),
            static fn (array $view): bool => $view['level'] === $level));
        $named = null;
        foreach ($views as $view) {
            if ($view['structure_id'] === $structureId && mb_strtolower($view['name']) === mb_strtolower($name)) {
                $named = $view;
            }
        }
        $savedViewId = $this->nullableId($payload['saved_view_id'] ?? null, self::SAVED_VIEW_ID);
        if ($savedViewId !== null) {
            $existing = $this->savedView($views, $savedViewId);
            if ($existing === null || $existing['structure_id'] !== $structureId) {
                throw new InvalidArgumentException('dataview_list_saved_view_unknown');
            }
            // A rename may not take the name of another view of the list.
            if ($named !== null && $named['saved_view_id'] !== $savedViewId) {
                throw new InvalidArgumentException('dataview_list_saved_view_name_taken');
            }
        } else {
            $existing = $named;
            if ($existing === null && $stored) {
                throw new InvalidArgumentException('dataview_list_saved_view_unknown');
            }
            $savedViewId = $existing['saved_view_id'] ?? 'saved-view-'.bin2hex(random_bytes(12));
        }
        if ($existing !== null) {
            $baseRevision = $payload['base_revision'] ?? null;
            if (! is_int($baseRevision) || $baseRevision < 1) {
                throw new InvalidArgumentException('dataview_list_saved_view_revision_invalid');
            }
            if ($existing['revision'] !== $baseRevision) {
                throw new SettingRevisionConflict($baseRevision, $existing['revision']);
            }
        }
        // The layout is saved with the view: what the person sees now is what the view reopens with.
        $open = $this->columns($actor, $scope, $structure, $this->savedView(
            $this->structureViews($actor, $scope, $structureId),
            $this->nullableId($payload['loaded_saved_view_id'] ?? null, self::SAVED_VIEW_ID),
        ));
        $roles = array_key_exists('roles', $payload) ? $payload['roles'] : ($existing['roles'] ?? []);
        if (! is_array($roles) || ($roles !== [] && array_is_list($roles))
            || count(array_filter($roles, static fn (mixed $field, mixed $role): bool => ! is_string($role) || ! is_string($field), ARRAY_FILTER_USE_BOTH)) > 0
            || (new DataviewRoleBinder)->problems(DataviewViewType::Table,
                array_map('strval', array_column($structure->fields, 'type', 'key')), $roles) !== []) {
            throw new InvalidArgumentException('dataview_list_saved_view_roles_invalid');
        }
        $layout = array_key_exists('layout', $payload) ? $payload['layout']
            : (($existing !== null && ! isset($payload['loaded_saved_view_id']))
                ? $existing['layout'] : ['columns' => $open['personal']['columns']]);
        if (! is_array($layout) || array_keys($layout) !== ['columns'] || ! is_array($layout['columns'])) {
            throw new InvalidArgumentException('dataview_list_saved_view_layout_invalid');
        }
        $layout['columns'] = self::withoutResetWidths($layout['columns']);
        $this->assertColumns($structure, $layout['columns']);
        $settings = array_key_exists('settings', $payload) ? $payload['settings'] : ($existing['settings'] ?? []);
        if (! is_array($settings) || ($settings !== [] && array_is_list($settings))
            || strlen(json_encode($settings, JSON_THROW_ON_ERROR)) > 8192) {
            throw new InvalidArgumentException('dataview_list_saved_view_settings_invalid');
        }
        $revision = $this->writeView($level, $actor, $scope, [
            'saved_view_id' => $savedViewId,
            'structure_id' => $structureId,
            'name' => $name,
            'query' => $query,
            'revision' => ($existing['revision'] ?? 0) + 1,
            'roles' => $roles,
            'layout' => $layout,
            'settings' => $settings,
            // A board view's own options (lane field, limits, moves) are not the page's to send: they stay.
        ] + (isset($existing['board']) ? ['board' => $existing['board']] : []), $existing['revision'] ?? 0);

        return ['saved_view_id' => $savedViewId, 'revision' => $revision];
    }

    /**
     * Column changes made while a saved view is open belong to the person's own copy of it (simai.view-config/1 §4, as
     * the lane limits of a board do). The request names the revision of the copy it read: the person's own, or, while
     * they have none, the view everyone has; a copy changed meanwhile rejects the write. A change of a view everyone has
     * makes the person's own copy with the new columns and leaves the view for everyone as it is: that one changes only
     * through its explicit shared save (view.save with target "shared", {@see self::SHARED_RIGHT}). A system view is
     * changed by nobody, and nobody gets a copy of it.
     *
     * @return array{structure_id:string,saved_view_id:string}
     */
    public function saveViewLayout(string $actor, string $scope, mixed $savedViewId, mixed $baseRevision, mixed $columns): array
    {
        $savedViewId = $this->nullableId($savedViewId, self::SAVED_VIEW_ID);
        if ($savedViewId === null || ! is_int($baseRevision) || $baseRevision < 1) {
            throw new InvalidArgumentException('dataview_list_saved_view_layout_invalid');
        }
        $own = $this->savedView($this->savedViews($actor, $scope)['views'], $savedViewId);
        $view = $own ?? $this->savedView($this->sharedViews($scope)['views'], $savedViewId);
        if ($view === null) {
            if ($this->savedView($this->levelViews(ViewConfigLevel::System, $scope, null), $savedViewId) !== null) {
                throw new ViewConfigRefused('system_readonly');
            }
            throw new InvalidArgumentException('dataview_list_saved_view_unknown');
        }
        if ($view['revision'] !== $baseRevision) {
            throw new SettingRevisionConflict($baseRevision, $view['revision']);
        }
        $structure = $this->structure($scope, (string) $view['structure_id'], $actor);
        // A copy of a system view is not made (the store would lay it over the package's view, which is read-only).
        if ($own === null && $this->views->view(self::listOf($scope, $structure->structureId), ViewConfigLevel::System, $savedViewId) !== null) {
            throw new ViewConfigRefused('system_readonly');
        }
        $columns = self::withoutResetWidths($columns);
        $this->assertColumns($structure, $columns);
        // The person's own copy: written against its revision, or made (revision 0) from the view everyone has.
        $ownRevision = $own !== null ? $baseRevision : 0;
        $this->writeView('personal', $actor, $scope, ['layout' => ['columns' => $columns], 'revision' => $ownRevision + 1] + $view, $ownRevision);

        return ['structure_id' => (string) $view['structure_id'], 'saved_view_id' => $savedViewId];
    }

    /**
     * The lane limits of a board view (simai.view-config/1 §3, `layouts.board.limits`), written against the revision of
     * the level's own copy. `limits` is the whole set by lane value: a number 1–100 000, or null / "" for none; the
     * lanes left out have none. The level is the one written: the person's own (`personal`, the default; on a view
     * everyone has it makes the person's own copy, which views.reset drops again) or everyone's
     * (`shared`, {@see self::SHARED_RIGHT}). A system view is changed by nobody (`system_readonly`). The lane field is
     * the board's own; a view without board options takes `lane_field` from the request. The other board options and
     * the view's columns stay as they are. Answers the view as the lists read it, with its level.
     *
     * @return array<string, mixed>
     */
    public function saveBoardLimits(string $actor, string $scope, string $structureId, mixed $savedViewId, mixed $baseRevision,
        mixed $limits, mixed $level = null, mixed $laneField = null): array
    {
        $savedViewId = $this->nullableId($savedViewId, self::SAVED_VIEW_ID);
        if ($savedViewId === null) {
            throw new InvalidArgumentException('dataview_list_saved_view_unknown');
        }
        if (! is_int($baseRevision) || $baseRevision < 0 || ! is_array($limits) || ($limits !== [] && array_is_list($limits))
            || ($level !== null && $level !== 'personal' && $level !== 'shared') || ($laneField !== null && ! is_string($laneField))) {
            throw new InvalidArgumentException('dataview_list_board_limits_invalid');
        }
        // Reading the real structure enforces its access boundary.
        $structure = $this->structure($scope, $this->structureId($structureId), $actor);
        $list = self::listOf($scope, $structure->structureId);
        $personal = $this->views->view($list, ViewConfigLevel::Personal, $savedViewId, $actor);
        $shared = $this->views->view($list, ViewConfigLevel::Shared, $savedViewId);
        $system = $this->views->view($list, ViewConfigLevel::System, $savedViewId);
        $level ??= 'personal';
        if ($level === 'shared') {
            if ($shared === null) {
                throw $system !== null ? new ViewConfigRefused('system_readonly') : new InvalidArgumentException('dataview_list_saved_view_unknown');
            }
            $this->authorizer->assertAllowed($actor, self::SHARED_RIGHT);
        }
        $own = $level === 'shared' ? $shared : $personal;
        // A system view is read-only on every level: its limits are the package's (port 1.16.0 `system_readonly`).
        if ($own === null && $system !== null && $shared === null) {
            throw new ViewConfigRefused('system_readonly');
        }
        $source = $own ?? $shared;
        if ($source === null) {
            throw new InvalidArgumentException('dataview_list_saved_view_unknown');
        }
        $ownRevision = (int) ($own['revision'] ?? 0);
        if ($ownRevision !== $baseRevision) {
            throw new SettingRevisionConflict($baseRevision, $ownRevision);
        }
        $view = StorageViewConfigCodec::view($source['document'], $structure->structureId);
        if (! is_string($view['query']['dataview_id'] ?? null) || ! str_ends_with($view['query']['dataview_id'], '.'.DataviewViewType::Kanban->value)) {
            throw new InvalidArgumentException('dataview_list_saved_view_not_board');
        }
        $board = is_array($view['board'] ?? null) ? $view['board'] : [];
        if (isset($board['lane_field'], $laneField) && $board['lane_field'] !== $laneField) {
            throw new InvalidArgumentException('dataview_list_board_lane_field_mismatch');
        }
        $board = ['lane_field' => $board['lane_field'] ?? $laneField] + $board;
        $kept = [];
        foreach ($limits as $lane => $limit) {
            if ($limit === null || $limit === '') {
                continue;
            }
            // A form sends digits; anything else than a whole number is refused, never rounded.
            if (is_string($limit) && preg_match('/\A[1-9][0-9]{0,5}\z/D', $limit) === 1) {
                $limit = (int) $limit;
            }
            $kept[(string) $lane] = $limit;
        }
        unset($board['limits']);
        if ($kept !== []) {
            $board['limits'] = $kept;
        }
        // The description checks the lane field and every limit against the storage's fields.
        StorageBoardDescription::fromArray($board, $structure->fields);
        $this->writeView($level, $actor, $scope, ['revision' => $ownRevision + 1, 'board' => $board] + array_diff_key($view, ['level' => true]),
            $ownRevision);

        return ['board' => $board, 'revision' => $ownRevision + 1, 'level' => $level] + $view;
    }

    /**
     * Dropping a saved view names the view it removes and refuses an unknown one instead of silently doing
     * nothing; the other views are untouched. A system view or a required one stays.
     */
    public function deleteView(string $actor, string $scope, mixed $savedViewId): void
    {
        $savedViewId = $this->nullableId($savedViewId, self::SAVED_VIEW_ID);
        if ($savedViewId === null) {
            throw new InvalidArgumentException('dataview_list_saved_view_unknown');
        }
        [$level, $view] = $this->viewHolding($actor, $scope, $savedViewId);
        // Reading the structure keeps a person who lost access to it from changing its views.
        $this->structure($scope, (string) $view['structure_id'], $actor);
        $this->views->remove(self::listOf($scope, (string) $view['structure_id']), ViewConfigLevel::named($level), $savedViewId,
            $level === 'personal' ? $actor : null);
    }

    /**
     * views.reset(id, level) (simai.view-config/1 §6): drops the level's own copy of a view a higher level keeps, so
     * the view opens as the level above gives it again; the level above is never touched. The person's level needs
     * only the right to read the structure, the level for everyone {@see self::SHARED_RIGHT}; a system view is reset
     * by nobody. Answers the view as it now resolves, in the shape the lists read, with its level.
     *
     * @return array<string, mixed>
     */
    public function resetView(string $actor, string $scope, string $structureId, mixed $savedViewId, mixed $level, ?int $baseRevision = null): array
    {
        $savedViewId = $this->nullableId($savedViewId, self::SAVED_VIEW_ID);
        if ($savedViewId === null) {
            throw new InvalidArgumentException('dataview_list_saved_view_unknown');
        }
        $level = ViewConfigLevel::named($level);
        // Reading the real structure enforces its access boundary.
        $structureId = $this->structure($scope, $this->structureId($structureId), $actor)->structureId;
        if ($level === ViewConfigLevel::Shared) {
            $this->authorizer->assertAllowed($actor, self::SHARED_RIGHT);
        }
        $resolved = $this->views->reset(self::listOf($scope, $structureId), $level, $savedViewId,
            $level === ViewConfigLevel::Personal ? $actor : null, $baseRevision);

        return StorageViewConfigCodec::view($resolved['document'], $structureId) + ['level' => $resolved['level']->value];
    }

    /**
     * Which level holds a saved view: the person's own, or the one for everyone, which only an administrator
     * changes. A system view is changed by nobody here.
     *
     * @return array{0:string, 1:array<string, mixed>}
     */
    private function viewHolding(string $actor, string $scope, string $savedViewId): array
    {
        $personal = $this->savedView($this->savedViews($actor, $scope)['views'], $savedViewId);
        if ($personal !== null) {
            return ['personal', $personal];
        }
        $shared = $this->savedView($this->sharedViews($scope)['views'], $savedViewId);
        if ($shared === null) {
            if ($this->savedView($this->levelViews(ViewConfigLevel::System, $scope, null), $savedViewId) !== null) {
                throw new ViewConfigRefused('system_readonly');
            }
            throw new InvalidArgumentException('dataview_list_saved_view_unknown');
        }
        $this->authorizer->assertAllowed($actor, self::SHARED_RIGHT);

        return ['shared', $shared];
    }

    /**
     * The filter operators each field type offers in the list toolbar: Storage's own, and for dates
     * the relative ranges resolved when the list is read.
     *
     * @return array<string, list<string>>
     */
    public function filterOperators(): array
    {
        return DataviewFilterQuery::operators($this->storage->filterOperators());
    }

    /**
     * The fields a person may filter this list by now: those {@see queryFilters()} takes that the list shows them. A
     * hidden field and an encrypted one are nobody's filter.
     *
     * @return list<string>
     */
    public function filterFields(StorageWorkbenchStructure $structure): array
    {
        $operators = $this->filterOperators();
        $fields = [];
        foreach ($structure->fields as $field) {
            if (is_string($field['key'] ?? null) && ($field['hidden'] ?? false) !== true && ($field['encrypted'] ?? false) !== true
                && ($operators[$field['type'] ?? ''] ?? []) !== []) {
                $fields[] = $field['key'];
            }
        }

        return $fields;
    }

    /** The site's time zone, in which «сегодня», «неделя» and «месяц» begin; UTC when the admin cannot say. */
    private function siteTimeZone(): string
    {
        try {
            return Container::getInstance()->make(\Larena\Admin\Settings\AdminSiteSettings::class)->timezone();
        } catch (Throwable) {
            return 'UTC';
        }
    }

    /**
     * Filters from the list toolbar: up to 8 fields, each with one operator. The operators follow the
     * field type; relative dates and the days of a date-time are resolved here ({@see DataviewDateFilter}), and every
     * value is validated again by Storage.
     *
     * @param mixed $context the request's {timeZone, weekStart}, when it sent them
     * @return array<string,array{operator:string,value?:string,values?:list<string|bool|null>}>
     */
    public function queryFilters(StorageWorkbenchStructure $structure, mixed $filters, mixed $context = null): array
    {
        if ($filters === null || $filters === []) {
            return [];
        }
        if (! is_array($filters) || array_is_list($filters) || count($filters) > 8) {
            throw new InvalidArgumentException('dataview_list_filter_invalid');
        }
        $types = array_column($structure->fields, 'type', 'key');
        $operators = $this->filterOperators();
        $normalized = [];
        $dates = null;
        foreach ($filters as $field => $filter) {
            $type = is_string($field) ? ($types[$field] ?? null) : null;
            $operator = is_array($filter) ? ($filter['operator'] ?? null) : null;
            if ($type === null || ! is_string($operator) || ! in_array($operator, $operators[$type] ?? [], true)) {
                throw new InvalidArgumentException('dataview_list_filter_invalid');
            }
            if (DataviewDateFilter::reads($type, $filter)) {
                $normalized[$field] = ($dates ??= DataviewDateFilter::of($context, $this->siteTimeZone()))->condition($type, $filter);

                continue;
            }
            if ($type === 'file' && $operator === FileKindFilter::OPERATOR) {
                if (! FileKindFilter::names($filter['values'] ?? null)) {
                    throw new InvalidArgumentException('dataview_list_filter_invalid');
                }
                $normalized[$field] = ['operator' => 'in',
                    'values' => (new FileKindFilter(DB::connection()))->refs(array_values(array_map('strval', $filter['values'])))];

                continue;
            }
            if ($type === 'boolean' && $operator === 'in') {
                $normalized[$field] = ['operator' => 'in', 'values' => self::booleans($filter['values'] ?? null)];

                continue;
            }
            if (in_array($operator, ['in', 'between'], true)) {
                $values = $filter['values'] ?? null;
                if (! is_array($values) || ! array_is_list($values) || $values === [] || count($values) > 100
                    || ($operator === 'between' && count($values) !== 2)) {
                    throw new InvalidArgumentException('dataview_list_filter_invalid');
                }
                $normalized[$field] = ['operator' => $operator, 'values' => array_map(fn (mixed $value): string => $this->filterValue($value), $values)];

                continue;
            }
            $normalized[$field] = ['operator' => $operator, 'value' => $this->filterValue($filter['value'] ?? null)];
        }

        return $normalized;
    }

    /** @return list<bool|null> what a «Да / Нет» field is asked for; null: not set */
    private static function booleans(mixed $values): array
    {
        if (! is_array($values) || $values === []) {
            throw new InvalidArgumentException('dataview_list_filter_invalid');
        }
        $read = [];
        foreach ($values as $value) {
            $read[] = match ($value) {
                true, 'true' => true,
                false, 'false' => false,
                null, 'null' => null,
                default => throw new InvalidArgumentException('dataview_list_filter_invalid'),
            };
        }

        return $read;
    }

    private function columnsKey(string $scope, string $structureId): string
    {
        return 'columns.'.hash('sha256', $scope."\0".$structureId);
    }

    /**
     * The columns the list has: the storage's fields and, in a storage with publication, the publication the list adds.
     * The binding is read only when the columns name that column, so other lists ask nothing more.
     *
     * @param  array<mixed>  $columns
     * @return list<string>
     */
    private function columnKeys(StorageWorkbenchStructure $structure, array $columns): array
    {
        $keys = array_map('strval', array_column($structure->fields, 'key'));

        return array_key_exists(StorageSectionPublication::COLUMN, $columns)
            && $this->publication?->siteOf($structure->schema->schemaId) !== null
            ? [...$keys, StorageSectionPublication::COLUMN] : $keys;
    }

    /**
     * A removed field must not make an existing collection inaccessible.
     *
     * @param  array<mixed>  $stored
     * @return array<string, mixed>
     */
    private function knownColumns(array $stored, StorageWorkbenchStructure $structure): array
    {
        $known = $this->columnKeys($structure, $stored);

        return array_filter($stored, static fn (mixed $key): bool => in_array($key, $known, true), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Writes one saved view as a simai.view-config/1 document against its revision (0: a new one). The store
     * refuses a view over the limits (20 per list per level, 8 KB) with the limit's name. Answers the revision written.
     *
     * @param  array<string, mixed>  $view
     */
    private function writeView(string $level, string $actor, string $scope, array $view, int $baseRevision): int
    {
        unset($view['level']);
        // A view the list could not read back would make the list unreadable.
        if (! $this->validSavedViewObject($view)) {
            throw new InvalidArgumentException('dataview_list_saved_view_invalid');
        }

        return $this->views->save(self::listOf($scope, (string) $view['structure_id']), ViewConfigLevel::named($level),
            StorageViewConfigCodec::document($view), $baseRevision, $level === 'personal' ? $actor : null, $actor)['revision'];
    }

    private function validSavedViewObject(mixed $view): bool
    {
        if (! is_array($view) || array_is_list($view)) {
            return false;
        }
        $keys = array_keys(array_diff_key($view, ['board' => true]));
        sort($keys);
        if ($keys !== ['layout', 'name', 'query', 'revision', 'roles', 'saved_view_id', 'settings', 'structure_id']
            || (array_key_exists('board', $view) && (! is_array($view['board']) || StorageViewConfigCodec::boardOptions($view['board']) !== $view['board']))
            || ! is_int($view['revision']) || $view['revision'] < 1
            || ! is_array($view['roles']) || ! is_array($view['settings'])
            || ! is_array($view['layout']) || array_keys($view['layout']) !== ['columns'] || ! is_array($view['layout']['columns'])) {
            return false;
        }

        return $this->validSavedView(array_intersect_key($view, array_flip(['name', 'query', 'saved_view_id', 'structure_id'])));
    }

    private function validSavedView(mixed $view): bool
    {
        if (! is_array($view) || array_is_list($view)) {
            return false;
        }
        $keys = array_keys($view);
        sort($keys);
        if ($keys !== ['name', 'query', 'saved_view_id', 'structure_id']) {
            return false;
        }
        $query = $view['query'] ?? null;
        if (! is_array($query) || array_is_list($query)) {
            return false;
        }
        $queryKeys = array_keys($query);
        sort($queryKeys);
        // Views saved before toolbar filters have no "filters" key and stay valid.
        if (array_values(array_diff($queryKeys, ['filters'])) !== ['dataview_id', 'filter_field', 'filter_value', 'include_deleted', 'per_page', 'search', 'sort_direction', 'sort_field']
            || (array_key_exists('filters', $query) && (! is_array($query['filters']) || count($query['filters']) > 8
                || ($query['filters'] !== [] && array_is_list($query['filters']))))) {
            return false;
        }
        $sortField = $query['sort_field'];
        $sortDirection = $query['sort_direction'];

        return is_string($view['saved_view_id']) && preg_match(self::SAVED_VIEW_ID, $view['saved_view_id']) === 1
            && is_string($view['structure_id']) && preg_match(self::LIST_ID, $view['structure_id']) === 1
            && is_string($view['name']) && trim($view['name']) !== '' && mb_strlen($view['name']) <= self::NAME_MAX
            && ($query['dataview_id'] === null || (is_string($query['dataview_id']) && preg_match(self::DATAVIEW_ID, $query['dataview_id']) === 1))
            && ($query['search'] === null || (is_string($query['search']) && strlen($query['search']) <= 100))
            && ($query['filter_field'] === null || (is_string($query['filter_field']) && preg_match('/^[a-z][a-z0-9_.-]{0,119}$/', $query['filter_field']) === 1))
            && ($query['filter_value'] === null || (is_string($query['filter_value']) && strlen($query['filter_value']) <= 1000))
            && (($sortField === null && $sortDirection === null)
                || (is_string($sortField) && preg_match('/^(?:_[a-z][a-z0-9_]{0,30}|[a-z][a-z0-9_.-]{0,119})$/', $sortField) === 1
                    && in_array($sortDirection, ['asc', 'desc'], true)))
            && is_int($query['per_page']) && in_array($query['per_page'], self::PER_PAGE, true)
            && is_bool($query['include_deleted']);
    }

    /**
     * The query a saved view keeps, in the shape the lists read back.
     *
     * @param  array<mixed>  $query
     * @return array<string, mixed>
     */
    private function savedViewQuery(StorageWorkbenchStructure $structure, array $query): array
    {
        if (array_diff(array_keys($query), [
            'dataview_id', 'search', 'filters', 'filter_field', 'filter_value',
            'sort_field', 'sort_direction', 'per_page', 'include_deleted',
        ]) !== []) {
            throw new InvalidArgumentException('dataview_list_saved_view_query_keys_invalid');
        }
        $fieldKeys = array_fill_keys(array_map(static fn (array $field): string => (string) $field['key'], $structure->fields), true);
        $filterField = $this->nullableId($query['filter_field'] ?? null, '/^[a-z][a-z0-9_.-]{0,119}$/');
        if ($filterField !== null && ! isset($fieldKeys[$filterField])) {
            throw new InvalidArgumentException('dataview_list_saved_view_filter_invalid');
        }
        $sortField = $this->nullableId($query['sort_field'] ?? null, '/^(?:_[a-z][a-z0-9_]{0,30}|[a-z][a-z0-9_.-]{0,119})$/');
        $sortDirection = $this->nullableQueryString($query['sort_direction'] ?? null, 4);
        if (($sortField === null) !== ($sortDirection === null)
            || ($sortField !== null && ! isset($fieldKeys[$sortField]) && ! StorageListOrder::isSystem($sortField))
            || ($sortDirection !== null && ! in_array($sortDirection, ['asc', 'desc'], true))) {
            throw new InvalidArgumentException('dataview_list_saved_view_sort_invalid');
        }
        $dataviewId = $this->nullableId($query['dataview_id'] ?? null, self::DATAVIEW_ID);
        if ($dataviewId !== null && ! str_starts_with($dataviewId, $structure->structureId.'.')) {
            throw new InvalidArgumentException('dataview_list_saved_view_dataview_invalid');
        }
        $perPage = filter_var($query['per_page'] ?? 20, FILTER_VALIDATE_INT);
        if (! in_array($perPage, self::PER_PAGE, true)) {
            throw new InvalidArgumentException('dataview_list_saved_view_per_page_invalid');
        }

        // Toolbar filters are kept as chosen (a relative date stays relative) once they validate.
        $filters = $query['filters'] ?? null;
        if (is_string($filters)) {
            try {
                $filters = $filters === '' ? [] : (strlen($filters) <= 8192 ? json_decode($filters, true, 6, JSON_THROW_ON_ERROR) : null);
            } catch (\JsonException) {
                $filters = null;
            }
        }
        $this->queryFilters($structure, $filters);
        $savedFilters = [];
        foreach (is_array($filters) ? $filters : [] as $key => $filter) {
            $savedFilters[(string) $key] = array_intersect_key($filter, array_flip(['operator', 'value', 'values']));
        }
        ksort($savedFilters, SORT_STRING);

        return [
            'dataview_id' => $dataviewId,
            'search' => $this->nullableQueryString($query['search'] ?? null, 100),
            'filters' => $savedFilters,
            'filter_field' => $filterField,
            'filter_value' => $this->nullableQueryString($query['filter_value'] ?? null, 1000),
            'sort_field' => $sortField,
            'sort_direction' => $sortDirection,
            'per_page' => $perPage,
            'include_deleted' => filter_var($query['include_deleted'] ?? false, FILTER_VALIDATE_BOOL),
        ];
    }

    private function filterValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ((! is_string($value) && ! is_int($value)) || mb_strlen((string) $value) > 1000 || trim((string) $value) === '') {
            throw new InvalidArgumentException('dataview_list_filter_invalid');
        }

        return (string) $value;
    }

    private function structureId(mixed $value): string
    {
        if (is_string($value) && $this->schemas?->declared($value) === true) {
            return $value;
        }

        return $this->nullableId($value, '/^workbench\.[a-z][a-z0-9_.:-]{0,109}$/')
            ?? throw new InvalidArgumentException('dataview_list_identity_invalid');
    }

    /**
     * The list's structure, read as the person may read it: a workbench storage within the scope, or a schema a
     * package declares (its fields as the list shows them). Reading it enforces the access boundary.
     */
    private function structure(string $scope, string $structureId, string $actor): StorageWorkbenchStructure
    {
        if ($this->schemas !== null && $this->schemas->declared($structureId)) {
            return $this->schemas->structure($scope, $structureId, $actor);
        }

        return $this->storage->readStructure($scope, $structureId, $actor);
    }

    private function nullableId(mixed $value, string $pattern): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || preg_match($pattern, $value) !== 1) {
            throw new InvalidArgumentException('dataview_list_identity_invalid');
        }

        return $value;
    }

    private function nullableQueryString(mixed $value, int $maxLength): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || mb_strlen($value) > $maxLength || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException('dataview_list_query_value_invalid');
        }

        return $value;
    }
}
