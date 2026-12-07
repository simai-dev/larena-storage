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
 *         'related' => [['schema_id' => 'registration.legal_entity', 'field' => 'client']], // lists in the card
 *         'primary' => ['field' => 'main', 'group' => 'client'], // «Сделать основным» (VersionedStorage::switchPrimary)
 *         'page' => 'admin/registration/clients',        // where a record of the schema opens
 *         'reason_required' => true,                     // every change of a record needs a reason
 *     ]);
 *
 * Only `schema_id` and `label` are needed. Without `fields` every field of the schema is shown, under its key; without
 * `search` the shown string and text fields that are not encrypted (at most 8); without `sort` every shown field a list
 * sorts by, and the time of creation. Without `owner_prefix` the card creates nothing; without `page` a record opens
 * nowhere but in the card it was opened from. Rights are Storage's own operations (storage.record.*).
 *
 * With `reason_required` (false when absent) VersionedStorage refuses an update, an archive, a restore, a «make main»
 * and an import of the schema's records without a non-empty reason (storage_record_reason_required), on every path
 * that writes: the card and the list here, the storage.record.update operation, an import. Creating a record needs
 * none.
 */
final class StorageSchemaScreens
{
    public const SCHEMA_ID = '/^[a-z][a-z0-9_.:-]{1,119}$/';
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
        $unknown = array_diff(array_keys($declaration), ['schema_id', 'label', 'fields', 'search', 'sort', 'owner_prefix', 'related', 'primary', 'page', 'reason_required']);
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
            if (!is_array($entry) || array_diff(array_keys($entry), ['schema_id', 'field', 'label']) !== []
                || !is_string($entry['schema_id'] ?? null) || preg_match(self::SCHEMA_ID, $entry['schema_id']) !== 1
                || !is_string($entry['field'] ?? null) || preg_match(self::FIELD, $entry['field']) !== 1
                || (isset($entry['label']) && (!is_string($entry['label']) || trim($entry['label']) === ''))) {
                throw new InvalidArgumentException('storage_schema_screen_related_invalid');
            }
            $related[] = ['schema_id' => $entry['schema_id'], 'field' => $entry['field']] + (isset($entry['label']) ? ['label' => $entry['label']] : []);
        }
        $primary = $declaration['primary'] ?? null;
        if ($primary !== null && (!is_array($primary) || array_diff(array_keys($primary), ['field', 'group']) !== []
            || !is_string($primary['field'] ?? null) || preg_match(self::FIELD, $primary['field']) !== 1
            || (isset($primary['group']) && (!is_string($primary['group']) || preg_match(self::FIELD, $primary['group']) !== 1)))) {
            throw new InvalidArgumentException('storage_schema_screen_primary_invalid');
        }
        $reasonRequired = $declaration['reason_required'] ?? false;
        if (!is_bool($reasonRequired)) {
            throw new InvalidArgumentException('storage_schema_screen_reason_required_invalid');
        }
        $page = $declaration['page'] ?? null;
        if ($page !== null && (!is_string($page) || preg_match('#^/?[a-z0-9][a-z0-9/_-]{0,190}$#', $page) !== 1)) {
            throw new InvalidArgumentException('storage_schema_screen_page_invalid');
        }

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
            'reason_required' => $reasonRequired,
        ];
    }

    /** Whether every change of a record of the schema needs a reason (its declaration's `reason_required`). */
    public function reasonRequired(string $schemaId): bool
    {
        return ($this->screens[$schemaId]['reason_required'] ?? false) === true;
    }

    public function declared(string $schemaId): bool
    {
        return isset($this->screens[$schemaId]);
    }

    /**
     * The declaration as registered: schema_id, label, fields (null: all), search and sort (null: by the fields),
     * owner_prefix, related, primary {field, group}, page, reason_required.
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
