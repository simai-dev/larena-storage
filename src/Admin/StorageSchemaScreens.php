<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use InvalidArgumentException;

/**
 * The schemas packages declare for the admin's lists and record cards (D-1 of larena-server-registration#22): a package
 * registers its schema with VersionedStorage and declares it here, and the Storage ports answer its table
 * ({@see StorageSchemaDataviewPort}) and its record card ({@see StorageSchemaPropertyViewPort}) with the workbench's own
 * saved views, column settings, bulk actions and record panel. The package writes no port of its own.
 *
 * A declaration, as a package's provider gives it (after resolving this registry):
 *
 *     $screens->register([
 *         'schema_id' => 'registration.client',          // a schema registered with VersionedStorage
 *         'label' => 'larena-registration::admin.clients.title', // a lang key or the words themselves
 *         'fields' => ['name' => 'larena-registration::admin.clients.name', 'email' => '…'], // shown, in order
 *         'search' => ['name', 'email'],                 // the search box looks here (string and text fields)
 *         'sort' => ['name', '_created_at'],             // a person sorts by these
 *         'owner_prefix' => 'client:',                   // the card creates records under this owner ref prefix
 *         'related' => [['schema_id' => 'registration.legal_entity', 'field' => 'client', // lists in the card
 *             'sort' => 'name:asc',                      // the list's order unless the person sorts (field:asc|desc)
 *             'create' => true,                          // «Добавить»: a new record of the list, tied to the open one
 *             'actions' => ['edit', 'make_primary']]],   // what a row offers beside «Открыть»
 *         'primary' => ['field' => 'main', 'group' => 'client'], // «Сделать основным»: a temporary alias of the schema's
 *                                                        // own `primary`, which wins (StorageSchemaRecords::primary())
 *         'page' => 'admin/registration/clients',        // where a record of the schema opens
 *         'readonly' => true,                            // the list and the card only read (T-040)
 *         'layout' => ['sections' => […], 'groups' => […], 'fields' => […]], // the card's arrangement
 *     ]);
 *
 * Only `schema_id` and `label` are needed. Without `fields` every field of the schema is shown, under its key; without
 * `search` the shown string and text fields that are not encrypted (at most 8); without `sort` every shown field a list
 * sorts by, and the time of creation. Without `owner_prefix` the card creates nothing; without `page` a record opens
 * nowhere but in the card it was opened from. Rights are Storage's own operations (storage.record.*).
 *
 * `readonly` (T-040): the schema's records are only read through the admin. The list offers no edit, archive or «Сделать
 * основным», the card neither edit, archive nor create, and both refuse such a write (`schema_readonly`); the record API
 * and the registry operations (`storage.record.create`, `.update`, `.archive`, `.unarchive`) refuse with
 * `storage_schema_readonly` (RecordOperationHandlers). Nothing of Access changes: a person still needs storage.record.list
 * and .read to read. The package writes its records itself, through VersionedStorage.
 *
 * `related[].sort` (T-040): the order of that related list in the card (and of its «Показать все» list) while the
 * person sorts nothing, `<field>:asc` or `<field>:desc` (`_created_at` too); ties go by the record id. The field must
 * be one of the related schema's: a list asked under a sort that is not is refused
 * (`storage_schema_screen_related_sort_invalid`). Without it the newest come first.
 *
 * `related[].create` and `related[].actions` (Z-056): what a person may do in that list without leaving the card. Without
 * them its rows only open, as before. Both are offered only to a person who holds the right on the related schema
 * (storage.record.create, storage.record.update) and only while the record whose card is open is not archived; the
 * ports ask all of it again as they write. `create` needs the related schema's `owner_prefix` and `page`: its page opens
 * the create card (`record_mode=create`), the pointing field is filled with the open record and closed for the person.
 * `edit` needs the `page` (`record_mode=edit`), `make_primary` the related schema's main record.
 *
 * `layout` (T-040): the card's arrangement in the admin's own record layout format (AdminRecordLayoutStore, as «Настроить»
 * of a card saves it): `sections`, `groups`, `fields`, optionally `schema_version: 1`. It is the card's package
 * default, laid over the admin's default one; the layout for everyone and each person's own still lie over it. A
 * related list is a group whose key is `related-<12 hex>` (StorageSchemaPropertyViewPort::relatedGroupKey()). Section
 * and group labels may be lang keys.
 *
 * Whether every change of a record needs a reason is the schema's own (`reason_required` of its definition,
 * VersionedStorage); the card and the list here answer that refusal as `reason_required` in the person's words.
 */
final class StorageSchemaScreens
{
    public const SCHEMA_ID = '/^[a-z][a-z0-9_.:-]{1,119}$/';
    /** The refusal of a write to a record of a `readonly` screen's schema. */
    public const READONLY = 'storage_schema_readonly';
    /** A related list's order: a field of the related schema (or the time of creation) and a direction. */
    public const RELATED_SORT = '/^([a-z][a-z0-9_]{0,63}|_created_at):(asc|desc)$/';
    /** The scope a package's own page names for its lists: no site's. The one name a list takes that core does not know. */
    public const PAGE_SCOPE = 'scope:site';
    /** A scope's name as it is kept: a kind and an identifier, in small letters, with one colon and nothing around them. */
    public const SCOPE_NAME = '/\A[a-z][a-z0-9_-]{0,31}:[a-z0-9][a-z0-9_-]{0,119}\z/D';
    /** What a row of a related list may offer beside opening (`related[].actions`). */
    public const RELATED_ACTIONS = ['edit', 'make_primary'];
    private const FIELD = '/^[a-z][a-z0-9_]{0,63}$/';

    /** @var array<string, array<string, mixed>> */
    private array $screens = [];

    /**
     * Declares a schema's list and card; declaring it again replaces the declaration.
     *
     * @param array<string, mixed> $declaration
     */
    public function register(array $declaration): void
    {
        $unknown = array_diff(array_keys($declaration), ['schema_id', 'label', 'fields', 'search', 'sort', 'owner_prefix', 'related', 'primary', 'page', 'readonly', 'layout']);
        $schemaId = $declaration['schema_id'] ?? null;
        // A workbench storage has its own lists: its id is never a package's.
        if ($unknown !== [] || !is_string($schemaId) || preg_match(self::SCHEMA_ID, $schemaId) !== 1 || str_starts_with($schemaId, 'workbench.')) {
            throw new InvalidArgumentException('storage_schema_screen_invalid');
        }
        $label = $declaration['label'] ?? null;
        if (!is_string($label) || trim($label) === '' || mb_strlen($label) > 200) {
            throw new InvalidArgumentException('storage_schema_screen_label_invalid');
        }
        $fields = $declaration['fields'] ?? null;
        if ($fields !== null && (!is_array($fields) || $fields === [] || array_is_list($fields) || count($fields) > 100)) {
            throw new InvalidArgumentException('storage_schema_screen_fields_invalid');
        }
        foreach ($fields ?? [] as $key => $fieldLabel) {
            if (!is_string($key) || preg_match(self::FIELD, $key) !== 1 || !is_string($fieldLabel) || trim($fieldLabel) === '' || mb_strlen($fieldLabel) > 200) {
                throw new InvalidArgumentException('storage_schema_screen_fields_invalid');
            }
        }
        $search = self::keys($declaration['search'] ?? null, 8, 'storage_schema_screen_search_invalid', false);
        $sort = self::keys($declaration['sort'] ?? null, 100, 'storage_schema_screen_sort_invalid', true);
        $owner = $declaration['owner_prefix'] ?? null;
        if ($owner !== null && (!is_string($owner) || preg_match('/^[a-z][a-z0-9_.-]{0,62}:$/', $owner) !== 1)) {
            throw new InvalidArgumentException('storage_schema_screen_owner_prefix_invalid');
        }
        $related = [];
        $listed = $declaration['related'] ?? [];
        if (!is_array($listed) || !array_is_list($listed) || count($listed) > 6) {
            throw new InvalidArgumentException('storage_schema_screen_related_invalid');
        }
        foreach ($listed as $entry) {
            if (!is_array($entry) || array_diff(array_keys($entry), ['schema_id', 'field', 'label', 'sort', 'create', 'actions']) !== []
                || !is_string($entry['schema_id'] ?? null) || preg_match(self::SCHEMA_ID, $entry['schema_id']) !== 1
                || !is_string($entry['field'] ?? null) || preg_match(self::FIELD, $entry['field']) !== 1
                || (isset($entry['label']) && (!is_string($entry['label']) || trim($entry['label']) === ''))) {
                throw new InvalidArgumentException('storage_schema_screen_related_invalid');
            }
            if (isset($entry['sort']) && (!is_string($entry['sort']) || preg_match(self::RELATED_SORT, $entry['sort']) !== 1)) {
                throw new InvalidArgumentException('storage_schema_screen_related_sort_invalid');
            }
            $actions = $entry['actions'] ?? [];
            if (!is_bool($entry['create'] ?? false) || !is_array($actions) || !array_is_list($actions)
                || array_filter($actions, static fn (mixed $action): bool => !in_array($action, self::RELATED_ACTIONS, true)) !== []) {
                throw new InvalidArgumentException('storage_schema_screen_related_actions_invalid');
            }
            $related[] = ['schema_id' => $entry['schema_id'], 'field' => $entry['field']] + (isset($entry['label']) ? ['label' => $entry['label']] : [])
                + (isset($entry['sort']) ? ['sort' => $entry['sort']] : []) + (($entry['create'] ?? false) === true ? ['create' => true] : [])
                + ($actions !== [] ? ['actions' => array_values(array_unique($actions))] : []);
        }
        $primary = $declaration['primary'] ?? null;
        if ($primary !== null && (!is_array($primary) || array_diff(array_keys($primary), ['field', 'group']) !== []
            || !is_string($primary['field'] ?? null) || preg_match(self::FIELD, $primary['field']) !== 1
            || (isset($primary['group']) && (!is_string($primary['group']) || preg_match(self::FIELD, $primary['group']) !== 1)))) {
            throw new InvalidArgumentException('storage_schema_screen_primary_invalid');
        }
        $page = $declaration['page'] ?? null;
        if ($page !== null && (!is_string($page) || preg_match('#^/?[a-z0-9][a-z0-9/_-]{0,190}$#', $page) !== 1)) {
            throw new InvalidArgumentException('storage_schema_screen_page_invalid');
        }
        $readonly = $declaration['readonly'] ?? false;
        if (!is_bool($readonly)) {
            throw new InvalidArgumentException('storage_schema_screen_readonly_invalid');
        }
        $layout = self::layout($declaration['layout'] ?? null);

        $this->screens[$schemaId] = [
            'schema_id' => $schemaId,
            'label' => $label,
            'fields' => $fields,
            'search' => $search,
            'sort' => $sort,
            'owner_prefix' => $owner,
            'related' => $related,
            'primary' => $primary === null ? null : ['field' => $primary['field'], 'group' => $primary['group'] ?? null],
            'page' => $page === null ? null : '/'.ltrim($page, '/'),
            'readonly' => $readonly,
            'layout' => $layout,
        ];
    }

    /** The schema's screen only reads (`readonly`); false for a schema no screen declares. */
    public function readonly(string $schemaId): bool
    {
        return ($this->screens[$schemaId]['readonly'] ?? false) === true;
    }

    public function declared(string $schemaId): bool
    {
        return isset($this->screens[$schemaId]);
    }

    /**
     * The declaration as registered: schema_id, label, fields (null: all), search and sort (null: by the fields),
     * owner_prefix, related (each with its `sort` when declared), primary {field, group}, page, readonly, layout (null:
     * the admin's default arrangement).
     *
     * @return array<string, mixed>|null
     */
    public function screen(string $schemaId): ?array
    {
        return $this->screens[$schemaId] ?? null;
    }

    /** @return list<string> the declared schema ids */
    public function schemaIds(): array
    {
        return array_keys($this->screens);
    }

    /**
     * The card's arrangement as the admin's record layout keeps it: sections, groups and fields only, each entry as
     * AdminRecordLayoutStore takes it. Null when none is declared.
     *
     * @return array{sections:array<string,array<string,mixed>>,groups:array<string,array<string,mixed>>,fields:array<string,array<string,mixed>>}|null
     */
    private static function layout(mixed $layout): ?array
    {
        if ($layout === null) {
            return null;
        }
        if (!is_array($layout) || $layout === [] || array_is_list($layout)
            || array_diff(array_keys($layout), ['schema_version', 'sections', 'groups', 'fields']) !== []
            || (array_key_exists('schema_version', $layout) && $layout['schema_version'] !== 1)) {
            throw new InvalidArgumentException('storage_schema_screen_layout_invalid');
        }
        $parts = [];
        foreach (['sections', 'groups', 'fields'] as $part) {
            $entries = $layout[$part] ?? [];
            if (!is_array($entries) || ($entries !== [] && array_is_list($entries))) {
                throw new InvalidArgumentException('storage_schema_screen_layout_invalid');
            }
            $parts[$part] = $entries;
        }
        if (\Larena\Admin\Record\AdminRecordLayoutStore::entryErrors($parts) !== []) {
            throw new InvalidArgumentException('storage_schema_screen_layout_invalid');
        }

        return $parts;
    }

    /** @return list<string>|null */
    private static function keys(mixed $keys, int $max, string $reason, bool $created): ?array
    {
        if ($keys === null) {
            return null;
        }
        if (!is_array($keys) || !array_is_list($keys) || count($keys) > $max) {
            throw new InvalidArgumentException($reason);
        }
        foreach ($keys as $key) {
            if (!is_string($key) || (preg_match(self::FIELD, $key) !== 1 && !($created && $key === '_created_at'))) {
                throw new InvalidArgumentException($reason);
            }
        }

        return array_values(array_unique($keys));
    }
}
