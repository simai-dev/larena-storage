<?php

declare(strict_types=1);

namespace Larena\Storage\Admin\Search;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Http\Request;
use Larena\Admin\Search\AdminSearchQuery;
use Larena\Admin\Search\AdminSearchSource;
use Larena\Storage\Admin\Contracts\StorageSectionScope;
use Larena\Storage\Admin\StorageSchemaRecords;
use Larena\Storage\Contracts\StorageRecordSearchQuery;
use Larena\Storage\Contracts\StorageRecordVersion;
use Throwable;

/**
 * Records of the schemas packages declare (D-5; {@see \Larena\Storage\Admin\StorageSchemaScreens}) whose text matches:
 * the admin search's group next to the workbench storages' records ({@see StorageRecordsSearchSource}). Each declared
 * schema with a page is searched through StorageRecordSearch (B1) in its declared `search` fields (else its string and
 * text fields that are not encrypted), only for a person who may list and read its records (storage.record.list,
 * storage.record.read; B1 checks both again), archived records left out. At most PER_SCHEMA results of a schema, so one
 * large schema does not hide the others. A record opens on the schema's declared page with its card in view mode.
 */
final readonly class StorageSchemaRecordsSearchSource implements AdminSearchSource
{
    /** The most results one schema gives the group. */
    public const PER_SCHEMA = 3;

    public function __construct(
        private StorageSchemaRecords $records,
        private StorageSectionScope $scopes,
        private Config $config,
        private Translator $translator,
    ) {}

    public function search(Request $request, AdminSearchQuery $query, int $limit): ?array
    {
        $actor = $request->attributes->get((string) $this->config->get('larena-auth.admin_entry.access_actor_attribute', 'larena_access_actor'));
        if (!is_string($actor) || $actor === '' || $limit < 1
            || !$this->records->may($actor, 'storage.record.list') || !$this->records->may($actor, 'storage.record.read')) {
            return null;
        }
        try {
            $scope = $this->scopes->scopeForActor($actor);
        } catch (Throwable) {
            return null;
        }
        $items = [];
        // Only the schemas the person reaches: through another server's short token, those their packages opened.
        foreach ($this->records->schemaIdsFor($actor) as $schemaId) {
            if (count($items) >= $limit) {
                break;
            }
            foreach ($this->schemaItems($actor, $scope, $schemaId, $query, min(self::PER_SCHEMA, $limit - count($items))) as $item) {
                $items[] = $item;
            }
        }
        if ($items === []) {
            return null;
        }

        return [
            'key' => 'storage.schema_records',
            'label' => (string) $this->translator->get('larena-storage::admin.schema_screens.search_group'),
            'icon' => 'description',
            'items' => $items,
        ];
    }

    /**
     * The matches of one schema, at most $count; none when it declares no page or the search is refused.
     *
     * @return list<array{text:string,subtext:string,href:string,icon:string}>
     */
    private function schemaItems(string $actor, string $scope, string $schemaId, AdminSearchQuery $query, int $count): array
    {
        $screen = $this->records->screen($schemaId);
        $page = $screen['page'];
        if (!is_string($page)) {
            return [];
        }
        try {
            $structure = $this->records->structure($scope, $schemaId, $actor);
            $fields = $this->records->searchFields($schemaId, $structure->fields);
            // An encrypted field is neither searched nor shown: its value is never text here.
            $sealed = array_column(array_filter($structure->fields, static fn (array $field): bool => ($field['encrypted'] ?? false) === true), 'key');
            $fields = array_values(array_diff($fields, $sealed));
            if ($fields === []) {
                return [];
            }
            // The storage search takes one string; the remaining words of the query filter here, as the workbench's do.
            $found = $this->records->search(new StorageRecordSearchQuery($schemaId, $query->leadingStem(), $fields, [], [], [],
                1, $count * 4), $actor);
        } catch (Throwable) {
            return [];
        }
        $label = $structure->label;
        $items = [];
        foreach ($found->records as $record) {
            $texts = self::texts($record, $fields);
            if (count($items) >= $count || $texts === [] || !$query->matches(implode(' ', $texts).' '.$label)) {
                continue;
            }
            $items[] = [
                'text' => $texts[0],
                'subtext' => $label,
                'href' => $page.'?'.http_build_query(['record_id' => $record->ref->recordId, 'record_mode' => 'view'], '', '&', PHP_QUERY_RFC3986)
                    .'#admin-record-view',
                'icon' => 'description',
            ];
        }

        return $items;
    }

    /**
     * The record's text in the search fields, in their order.
     *
     * @param list<string> $fields
     * @return list<string>
     */
    private static function texts(StorageRecordVersion $record, array $fields): array
    {
        $texts = [];
        foreach ($fields as $field) {
            $value = $record->values[$field] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $texts[] = mb_substr(trim($value), 0, 200, 'UTF-8');
            }
        }

        return $texts;
    }
}
