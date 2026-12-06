<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Larena\Core\Contracts\SiteLanguages;
use Larena\Storage\Enums\PublicationStateValue;
use Larena\Storage\Runtime\DatabasePublicationLifecycle;
use Larena\Storage\Runtime\DatabaseReadContracts;
use Larena\Storage\Runtime\DatabaseStructureRoleRegistry;
use Larena\Storage\Runtime\StarterStructureRoles;

/**
 * Where a site's records with addresses stand (role site_record@v1, sites plan, step 5.8): a page of the site names a
 * storage in its `records_storage` field, and each record published there has its address under that page. A record is at
 * an address in a language only while the page is reachable there. One storage is given out by one page (a second is
 * refused when written: SitePageRecordValidator), so a record has one address; a page at the same address wins.
 *
 * The page is a dynamic node (SiteNodeTemplate): the template of its address's tail places the record, `{раздел?}/{новость?}`
 * at `<page>/<the record's раздел>/<its slug>`, and each shorter tail a record stands below is a state of the node (states()).
 * Where two nodes' records would stand at one address, the node with the longest address takes it (П-10).
 */
final readonly class SiteRecordAddresses
{
    public const ROLE = StarterStructureRoles::SITE_RECORD_REF;

    public const SECTION_FIELD = 'records_storage';

    public const SLUG_TAKEN = 'site_record_slug_taken';

    public const SLUG_INVALID = 'site_record_slug_invalid';

    public const ADDRESS_TAKEN = 'site_record_address_taken';

    public const SECTION_INVALID = 'site_page_records_storage_invalid';

    public const SECTION_TAKEN = 'site_page_records_storage_taken';

    private const STRUCTURES = 'larena_storage_workbench_structures';

    private const RECORDS = 'larena_storage_records';

    private const VERSIONS = 'larena_storage_record_versions';

    private const LOCALIZED = 'larena_storage_localized_values';

    private const STATE_FIELD = 'larena_record_state';

    private const CHUNK = 1000;

    public function __construct(
        private SitePageTree $tree,
        private SitePageAddresses $addresses,
        private DatabaseReadContracts $read,
        private ?SiteLanguages $languages = null,
    ) {
    }

    /**
     * Why a node's values may not be written on this site: its kind against its storage, its template, and the fields
     * the template names, which must be the storage's (SiteNodeTemplate). Empty is none.
     *
     * @param array<string, mixed> $values
     */
    public function whyNotNode(array $values, string $site): ?string
    {
        $why = SiteNodeTemplate::whyNot($values);
        $storage = SiteNodeTemplate::storage($values);
        if ($why !== null || $storage === null || !isset($this->storages($site)[$storage])) {
            return $why;
        }

        return $this->boundTemplate($values, $site) === null ? SiteNodeTemplate::TEMPLATE_FIELD_UNKNOWN : null;
    }

    /**
     * A node's template as it is saved on this site: each parameter bound to the key of the field it names, found by key
     * or label (SiteNodeTemplate::bound()), so a field's label renamed later leaves the addresses alone. The template as
     * it is when the node gives out no storage of the site; null when a parameter names no field of its storage.
     *
     * @param array<string, mixed> $values
     */
    public function boundTemplate(array $values, string $site): mixed
    {
        $template = $values[SiteNodeTemplate::TEMPLATE_FIELD] ?? null;
        $storage = SiteNodeTemplate::storage($values);
        if ($storage === null || !isset($this->storages($site)[$storage])) {
            return $template;
        }

        return SiteNodeTemplate::bound($template, $this->fieldsOf($site, $storage));
    }

    /**
     * A node's template against its storage: its parameters, the record's last, and the field each one before it names,
     * by the field's key only (SiteNodeTemplate::fieldsOf()). Null when it is not a template or names a field the storage
     * lacks.
     *
     * @return array{parameters: list<string>, fields: array<string, string>}|null
     */
    public function templateOf(string $site, string $structureId, mixed $template): ?array
    {
        $parameters = SiteNodeTemplate::parameters($template);
        if ($parameters === null) {
            return null;
        }
        $fields = count($parameters) === 1 ? [] : SiteNodeTemplate::fieldsOf($template, $this->fieldsOf($site, $structureId));

        return $fields === null ? null : ['parameters' => $parameters, 'fields' => $fields];
    }

    /** Whether the schema's records have addresses on this site. */
    public function isRecordOf(string $schemaId, string $site): bool
    {
        return $this->tree->connection()->table(DatabaseStructureRoleRegistry::BINDINGS_TABLE)
            ->where('role_ref', self::ROLE)->where('schema_id', $schemaId)->where('scope_ref', $site)->where('status', 'active')->exists();
    }

    /** @return list<string> the sites a schema's records have addresses on */
    public function sitesOf(string $schemaId): array
    {
        return array_values(array_map('strval', $this->tree->connection()->table(DatabaseStructureRoleRegistry::BINDINGS_TABLE)
            ->where('role_ref', self::ROLE)->where('schema_id', $schemaId)->where('status', 'active')->orderBy('scope_ref')->pluck('scope_ref')->all()));
    }

    /**
     * The storages a page of the site can give out: bound to the role here and not archived.
     *
     * @return array<string, array{schema: string, label: string}> by storage id
     */
    public function storages(string $site): array
    {
        $database = $this->tree->connection();
        $schemas = $database->table(DatabaseStructureRoleRegistry::BINDINGS_TABLE)
            ->where('role_ref', self::ROLE)->where('scope_ref', $site)->where('status', 'active')->pluck('schema_id')->all();
        if ($schemas === []) {
            return [];
        }
        $storages = [];
        foreach ($database->table(self::STRUCTURES . ' as heads')
            ->join('larena_storage_workbench_structure_versions as versions', static function ($join): void {
                $join->on('versions.structure_id', '=', 'heads.structure_id')->on('versions.scope_ref', '=', 'heads.scope_ref')->on('versions.version', '=', 'heads.current_version');
            })
            ->whereIn('heads.storage_schema_id', $schemas)->whereNull('heads.archived_at')->whereNull('heads.import_run_ref')
            ->orderBy('versions.label')->orderBy('heads.structure_id')->get(['heads.structure_id', 'heads.storage_schema_id', 'versions.label']) as $row) {
            $storages[(string) $row->structure_id] = ['schema' => (string) $row->storage_schema_id, 'label' => (string) $row->label];
        }

        return $storages;
    }

    /** How many of a storage's records are out on the site, in any language: what a page that stops giving it out takes away. */
    public function publishedCount(string $site, string $structureId): int
    {
        $schemaId = $this->storages($site)[$structureId]['schema'] ?? null;

        return $schemaId === null ? 0 : (int) $this->tree->connection()->table(DatabasePublicationLifecycle::STATES_TABLE)
            ->where('schema_id', $schemaId)->where('scope_ref', $site)->where('state', PublicationStateValue::Published->value)
            ->distinct()->count('record_id');
    }

    /** Why a page may not name this storage: it must be one the site can give out, and no other page's. Empty is none. */
    public function whyNotSection(string $pagesSchema, ?string $recordId, string $site, string $structureId): ?string
    {
        if ($structureId === '') {
            return null;
        }
        if (!isset($this->storages($site)[$structureId])) {
            return self::SECTION_INVALID;
        }
        $holder = $this->tree->connection()->table(self::RECORDS . ' as r')
            ->join(self::VERSIONS . ' as v', static function ($join): void {
                $join->on('v.schema_id', '=', 'r.schema_id')->on('v.record_id', '=', 'r.record_id')->on('v.revision', '=', 'r.current_revision');
            })
            ->where('r.schema_id', $pagesSchema)->where('v.values_json->' . self::SECTION_FIELD, $structureId)
            ->when($recordId !== null, static fn ($query) => $query->where('r.record_id', '!=', $recordId))
            ->get(['v.values_json']);
        foreach ($holder as $row) {
            $values = json_decode((string) $row->values_json, true);
            if (!is_array($values) || ($values[self::STATE_FIELD] ?? null) !== 'archived') {
                return self::SECTION_TAKEN;
            }
        }

        return null;
    }

    /**
     * Every record reachable in a language: address => "schema\nrecord\nsection page\nparameters" (states()).
     *
     * @param array<string, string> $pages
     * @return array<string, string>
     */
    public function build(string $pagesSchema, string $site, string $locale, array $pages): array
    {
        return $this->states($pagesSchema, $site, $locale, $pages)['items'];
    }

    /**
     * Every record reachable in a language and every state of a dynamic node: `items`, address => "schema\nrecord\nsection
     * page\nparameters", and `states`, address => "section page\nparameters", the parameters as JSON, name => value. $pages
     * are the site's pages in that language (record => address); a page out only in the source language stands in for it,
     * as its children do there. An address two nodes would give out goes to the one with the longer address; one that a
     * node would give out twice goes to none.
     *
     * @param array<string, string> $pages
     * @return array{items: array<string, string>, states: array<string, string>}
     */
    public function states(string $pagesSchema, string $site, string $locale, array $pages): array
    {
        $nodes = $this->nodesOf($pagesSchema, $site, $locale);
        if ($nodes === []) {
            return ['items' => [], 'states' => []];
        }
        $storages = $this->storages($site);
        $sourcePages = null;
        $held = [];
        $states = [];
        foreach ($nodes as $sectionId => $node) {
            foreach ($this->placedUnder($pagesSchema, $site, $locale, $pages, $sectionId, $node, $storages, $sourcePages) as [$schemaId, $recordId, $address, $placed]) {
                $depth = strlen($address);
                $at = $address;
                $parameters = [];
                foreach ($placed as $name => $value) {
                    $at = SitePagePath::under($at, $value);
                    $parameters[$name] = $value;
                    $json = json_encode($parameters, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if (count($parameters) < count($placed)) {
                        $states[$at][$depth][$sectionId] = $sectionId . "\n" . $json;
                    } else {
                        $held[$at][$depth][] = $schemaId . "\n" . $recordId . "\n" . $sectionId . "\n" . $json;
                    }
                }
            }
        }

        return ['items' => self::longest($held), 'states' => self::longest(array_map(static fn (array $byDepth): array => array_map('array_values', $byDepth), $states))];
    }

    /**
     * Where a dynamic node's records would stand in a language, record => address, before a page or a node with a longer
     * address takes the address (SitePageAddressCache::closedOf()). Empty for a node that gives out nothing there.
     *
     * @param array<string, string> $pages the site's pages in that language, record => address
     * @return array<string, string>
     */
    public function placedOf(string $pagesSchema, string $site, string $locale, array $pages, string $sectionId): array
    {
        $node = $this->nodesOf($pagesSchema, $site, $locale)[$sectionId] ?? null;
        $placedAt = [];
        $sourcePages = null;
        foreach ($node === null ? [] : $this->placedUnder($pagesSchema, $site, $locale, $pages, $sectionId, $node, $this->storages($site), $sourcePages) as [, $recordId, $address, $placed]) {
            $at = $address;
            foreach ($placed as $value) {
                $at = SitePagePath::under($at, $value);
            }
            $placedAt[$recordId] = $at;
        }

        return $placedAt;
    }

    /**
     * A node's published records in a language with the segments its template gives them, under the node's address: a
     * page out only in the source language stands in for it, as its children do there.
     *
     * @param array<string, string> $pages
     * @param array{storage: string, template: mixed} $node
     * @param array<string, array{schema: string, label: string}> $storages the site's (storages())
     * @param array<string, string>|null $sourcePages the pages in the source language, address => record, read once when needed
     * @return \Generator<int, array{0: string, 1: string, 2: string, 3: array<string, string>}>
     */
    private function placedUnder(string $pagesSchema, string $site, string $locale, array $pages, string $sectionId, array $node, array $storages, ?array &$sourcePages): \Generator
    {
        $structureId = $node['storage'];
        $schemaId = $storages[$structureId]['schema'] ?? null;
        $address = $pages[$sectionId] ?? null;
        $source = $address === null ? $this->sourceLanguage($site, $locale) : null;
        if ($source !== null) {
            $sourcePages ??= array_flip($this->addresses->build($pagesSchema, $site, $source));
            $address = $sourcePages[$sectionId] ?? null;
        }
        $template = $schemaId === null ? null : $this->templateOf($site, $structureId, $node['template']);
        if ($schemaId === null || $address === null || $template === null) {
            return;
        }
        $after = null;
        do {
            $heads = $this->read->publishedHeadPage($schemaId, $site, $locale, self::CHUNK, $after);
            foreach ($heads === [] ? [] : $this->placed($schemaId, $heads, $locale, $template) as $recordId => $placed) {
                yield [$schemaId, (string) $recordId, $address, $placed];
            }
            $after = $heads === [] ? null : $heads[array_key_last($heads)]['record_id'];
        } while (count($heads) === self::CHUNK);
    }

    /**
     * Of the entries at each address, the one of the node with the longest address, when it is alone there.
     *
     * @param array<string, array<int, list<string>>> $held
     * @return array<string, string>
     */
    private static function longest(array $held): array
    {
        $taken = [];
        foreach ($held as $address => $byDepth) {
            krsort($byDepth);
            $entries = reset($byDepth);
            if (is_array($entries) && count($entries) === 1) {
                $taken[(string) $address] = $entries[0];
            }
        }

        return $taken;
    }

    /**
     * Each record's segments by its node's template, parameter => value, the record's slug last; a record with a value
     * that is not an address segment is left out.
     *
     * @param list<array{record_id: string, revision: int}> $heads
     * @param array{parameters: list<string>, fields: array<string, string>} $template
     * @return array<string, array<string, string>>
     */
    private function placed(string $schemaId, array $heads, string $locale, array $template): array
    {
        $values = [];
        foreach ($template['fields'] as $name => $field) {
            $values[$name] = $this->read->keyValuesAt($schemaId, $heads, $locale, $field);
        }
        $record = $template['parameters'][array_key_last($template['parameters'])];
        $values[$record] = $this->read->keyValuesAt($schemaId, $heads, $locale, SitePagePath::SLUG_FIELD);
        $placed = [];
        foreach ($heads as $head) {
            $segments = [];
            foreach ($template['parameters'] as $name) {
                $value = $values[$name][$head['record_id']] ?? null;
                if (!SitePagePath::isSlug($value)) {
                    continue 2;
                }
                $segments[$name] = (string) $value;
            }
            $placed[$head['record_id']] = $segments;
        }

        return $placed;
    }

    /**
     * The storage's fields, as its current structure has them.
     *
     * @return list<array<string, mixed>>
     */
    private function fieldsOf(string $site, string $structureId): array
    {
        $schemaId = $this->storages($site)[$structureId]['schema'] ?? null;
        if ($schemaId === null) {
            return [];
        }
        $fields = $this->tree->connection()->table(self::STRUCTURES . ' as heads')
            ->join('larena_storage_workbench_structure_versions as versions', static function ($join): void {
                $join->on('versions.structure_id', '=', 'heads.structure_id')->on('versions.scope_ref', '=', 'heads.scope_ref')->on('versions.version', '=', 'heads.current_version');
            })
            ->where('heads.structure_id', $structureId)->where('heads.storage_schema_id', $schemaId)->value('versions.fields_json');
        $decoded = is_string($fields) ? json_decode($fields, true) : null;

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
    }

    /**
     * The pages out in a language (or its source) that give out a storage: page => storage id.
     *
     * @return array<string, string>
     */
    public function sectionsOf(string $pagesSchema, string $site, string $locale): array
    {
        return array_map(static fn (array $node): string => $node['storage'], $this->nodesOf($pagesSchema, $site, $locale));
    }

    /**
     * The dynamic nodes out in a language (or its source): page => its storage id and the template of its address's tail.
     *
     * @return array<string, array{storage: string, template: mixed}>
     */
    public function nodesOf(string $pagesSchema, string $site, string $locale): array
    {
        $sections = [];
        foreach (array_unique(array_filter([$locale, $this->sourceLanguage($site, $locale)])) as $language) {
            foreach ($this->tree->connection()->table(DatabasePublicationLifecycle::STATES_TABLE . ' as s')
                ->join(self::VERSIONS . ' as v', static function ($join): void {
                    $join->on('v.schema_id', '=', 's.schema_id')->on('v.record_id', '=', 's.record_id')->on('v.revision', '=', 's.published_revision');
                })
                ->where('s.schema_id', $pagesSchema)->where('s.scope_ref', $site)->where('s.locale', $language)
                ->where('s.state', PublicationStateValue::Published->value)
                ->whereNotNull('v.values_json->' . self::SECTION_FIELD)
                ->get(['s.record_id', 'v.values_json']) as $row) {
                $values = json_decode((string) $row->values_json, true);
                $storage = is_array($values) ? ($values[self::SECTION_FIELD] ?? null) : null;
                if (is_string($storage) && $storage !== '' && SiteNodeTemplate::kind($values) === SiteNodeTemplate::DYNAMIC) {
                    $sections[(string) $row->record_id] ??= ['storage' => $storage, 'template' => $values[SiteNodeTemplate::TEMPLATE_FIELD] ?? null];
                }
            }
        }

        return $sections;
    }

    /** A published record's address in a language, read now; null when it is not reachable there. */
    public function addressOf(string $schemaId, string $site, string $locale, string $recordId): ?string
    {
        $revision = $this->read->publishedRevisions($schemaId, $site, $locale, [$recordId])[$recordId] ?? null;

        return $revision === null ? null : $this->addressAt($schemaId, $site, $locale, $recordId, $revision);
    }

    /** Where a revision of a record would stand in a language, published or not; null when its section is not reachable. */
    public function addressAt(string $schemaId, string $site, string $locale, string $recordId, int $revision): ?string
    {
        $section = $this->sectionAddress($schemaId, $site, $locale);
        if ($section === null) {
            return null;
        }
        $placed = $this->placed($schemaId, [['record_id' => $recordId, 'revision' => $revision]], $locale, $section['template'])[$recordId] ?? null;
        if ($placed === null) {
            return null;
        }
        $address = $section['address'];
        foreach ($placed as $segment) {
            $address = SitePagePath::under($address, $segment);
        }

        return $address;
    }

    /** Why this revision of a record may not become its published head in a language; a record with no section yet may. */
    public function whyNotPublish(string $schemaId, string $recordId, string $site, string $locale, int $revision): ?string
    {
        if (!$this->isRecordOf($schemaId, $site)) {
            return null;
        }
        $slug = $this->read->keyValuesAt($schemaId, [['record_id' => $recordId, 'revision' => $revision]], $locale, SitePagePath::SLUG_FIELD)[$recordId] ?? null;
        if (!SitePagePath::isSlug($slug)) {
            return self::SLUG_INVALID;
        }
        foreach ($this->read->keyHolderIds($schemaId, $site, $locale, SitePagePath::SLUG_FIELD, $slug) as $holder) {
            if ($holder !== $recordId) {
                return self::ADDRESS_TAKEN;
            }
        }
        $pagesSchema = $this->tree->schemaOf($site);
        $section = $pagesSchema === null ? null : $this->sectionOf($pagesSchema, $schemaId, $site, $locale);
        // A page beside the record only where the node gives its records out right under it; deeper, a page at the same
        // address simply wins (an exact address is stronger than a template).
        if ($pagesSchema === null || $section === null || count(SiteNodeTemplate::parameters($this->nodesOf($pagesSchema, $site, $locale)[$section]['template'] ?? null) ?? []) !== 1) {
            return null;
        }
        $revisions = $this->read->publishedRevisions($pagesSchema, $site, $locale, $this->tree->section($pagesSchema, $section));
        $heads = [];
        foreach ($revisions as $id => $pageRevision) {
            $heads[] = ['record_id' => (string) $id, 'revision' => $pageRevision];
        }

        return $heads !== [] && in_array($slug, $this->read->keyValuesAt($pagesSchema, $heads, $locale, SitePagePath::SLUG_FIELD), true) ? self::ADDRESS_TAKEN : null;
    }

    /** Whether a page with this slug under $parent would stand where a published record already does. */
    public function holdsUnder(string $pagesSchema, string $site, string $locale, ?string $parent, string $slug): bool
    {
        if ($parent === null) {
            return false;
        }
        $node = $this->nodesOf($pagesSchema, $site, $locale)[$parent] ?? null;
        // Only a node that gives out its records right under it has them beside its pages.
        if ($node === null || count(SiteNodeTemplate::parameters($node['template']) ?? []) !== 1) {
            return false;
        }
        $structureId = $node['storage'];
        $schemaId = $this->storages($site)[$structureId]['schema'] ?? null;

        return $schemaId !== null && $this->read->keyHolderIds($schemaId, $site, $locale, SitePagePath::SLUG_FIELD, $slug) !== [];
    }

    /** Why a record may not take this slug: a slug is one record's in the whole storage, in any of its languages. */
    public function whyNotSlug(string $schemaId, ?string $recordId, string $slug): ?string
    {
        if (!SitePagePath::isSlug($slug)) {
            return self::SLUG_INVALID;
        }
        $database = $this->tree->connection();
        foreach ($database->table(self::RECORDS . ' as r')
            ->join(self::VERSIONS . ' as v', static function ($join): void {
                $join->on('v.schema_id', '=', 'r.schema_id')->on('v.record_id', '=', 'r.record_id')->on('v.revision', '=', 'r.current_revision');
            })
            ->where('r.schema_id', $schemaId)->where('v.values_json->' . SitePagePath::SLUG_FIELD, $slug)
            ->when($recordId !== null, static fn ($query) => $query->where('r.record_id', '!=', $recordId))
            ->get(['v.values_json']) as $row) {
            $values = json_decode((string) $row->values_json, true);
            if (!is_array($values) || ($values[self::STATE_FIELD] ?? null) !== 'archived') {
                return self::SLUG_TAKEN;
            }
        }
        if (!$database->getSchemaBuilder()->hasTable(self::LOCALIZED)) {
            return null;
        }
        $translated = $database->table(self::LOCALIZED . ' as l')
            ->join(self::RECORDS . ' as r', static function ($join): void {
                $join->on('r.schema_id', '=', 'l.schema_id')->on('r.record_id', '=', 'l.record_id')->on('r.current_revision', '=', 'l.revision');
            })
            ->where('l.schema_id', $schemaId)->where('l.field_key', SitePagePath::SLUG_FIELD)->where('l.value_json', json_encode($slug, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
            ->when($recordId !== null, static fn ($query) => $query->where('l.record_id', '!=', $recordId))
            ->exists();

        return $translated ? self::SLUG_TAKEN : null;
    }

    /** @return array{address: string, template: array{parameters: list<string>, fields: array<string, string>}}|null */
    private function sectionAddress(string $schemaId, string $site, string $locale): ?array
    {
        $pagesSchema = $this->tree->schemaOf($site);
        $section = $pagesSchema === null ? null : $this->sectionOf($pagesSchema, $schemaId, $site, $locale);
        if ($pagesSchema === null || $section === null) {
            return null;
        }
        $node = $this->nodesOf($pagesSchema, $site, $locale)[$section];
        $template = $this->templateOf($site, $node['storage'], $node['template']);
        $address = $this->addresses->addressOf($pagesSchema, $site, $locale, $section);
        $source = $address === null ? $this->sourceLanguage($site, $locale) : null;
        $address ??= $source === null ? null : $this->addresses->addressOf($pagesSchema, $site, $source, $section);

        return $address === null || $template === null ? null : ['address' => $address, 'template' => $template];
    }

    /** The page that gives out this schema's records in a language. */
    private function sectionOf(string $pagesSchema, string $schemaId, string $site, string $locale): ?string
    {
        $storages = $this->storages($site);
        foreach ($this->sectionsOf($pagesSchema, $site, $locale) as $pageId => $structureId) {
            if (($storages[$structureId]['schema'] ?? null) === $schemaId) {
                return (string) $pageId;
            }
        }

        return null;
    }

    private function sourceLanguage(string $site, string $locale): ?string
    {
        if ($this->languages === null || $this->languages->ownStructure($site)) {
            return null;
        }
        $main = $this->languages->main($site);

        return $main === $locale ? null : $main;
    }
}
