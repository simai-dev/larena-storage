<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Closure;
use JsonException;
use Larena\Property\Contracts\PropertyTypeRegistry;
use Larena\Storage\Contracts\StorageWorkbenchStructure;
use Larena\Storage\Enums\PublicationStateValue;
use Larena\Storage\Exceptions\ReadContractRejected;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\DatabasePublicationLifecycle;
use Larena\Storage\Runtime\DatabaseReadContracts;
use Larena\Storage\Runtime\DatabaseStorageWorkbench;
use Throwable;

/**
 * The dynamic nodes of a site's structure (feature `storage.site_dynamic_nodes`, the site model's prototype): a page whose
 * address is the start of a longer one, the rest read by its tail template. In the order of addresses (P-10, larena-specs
 * docs/architecture/2026-11-10-site-addresses.md §10.11) it comes after the exact ones: a page or a record at the very
 * address wins, so a static `/news/archive` is shown instead of the section `archive`.
 *
 * resolve() takes the longest node address that starts the path. A tail that does not fit the template is no answer of
 * the node's (`none`: the chain goes on as before); a tail that fits names records by their slugs, each in its storage
 * (`from`) and, with `within`, among the records that point at the record of an earlier parameter (the storage's record
 * field aimed at that parameter's storage). A record that is not there, not published in the language or not visible to
 * the reader makes the node answer «not found» (`missing`). Otherwise the answer is the node's NodeContext.
 *
 * checkedValues() is a page write's check: the template, the sources (storages of the pages' own scope) and each
 * state's layout, a content@1 value checked by the same validator as a page's blocks. addressesOf() gives a record's
 * addresses under the nodes, for the redirect when its slug changes (SitePageAddressChanges).
 */
final readonly class DynamicNodeResolver
{
    public const FOUND = 'found';

    public const MISSING = 'missing';

    public const NONE = 'none';

    public const KIND_INVALID = 'site_page_node_kind_invalid';

    public const PARAMS_INVALID = 'site_page_node_params_invalid';

    public const LAYOUTS_INVALID = 'site_page_node_layouts_invalid';

    private const STRUCTURES = 'larena_storage_workbench_structures';

    private const VERSIONS = 'larena_storage_record_versions';

    /**
     * @param Closure(): DatabaseStorageWorkbench $workbench a storage's fields, read with no person (the workbench checks pages through this class)
     */
    public function __construct(
        private SiteDynamicNodes $flag,
        private SitePageTree $tree,
        private SitePageAddresses $addresses,
        private DatabaseReadContracts $read,
        private Closure $workbench,
        private ?PropertyTypeRegistry $types = null,
    ) {
    }

    public function enabled(): bool
    {
        return $this->flag->enabled();
    }

    /**
     * A page write's node fields, checked and in their stored form: the parameters and the layouts as canonical JSON.
     * A page that is not dynamic is not checked further.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function checkedValues(string $scopeRef, array $values): array
    {
        $kind = $values[SiteDynamicNodes::KIND_FIELD] ?? null;
        if ($kind === null || $kind === '' || $kind === SiteDynamicNodes::KIND_STATIC) {
            return $values;
        }
        if ($kind !== SiteDynamicNodes::KIND_DYNAMIC) {
            throw new StorageRejected(self::KIND_INVALID);
        }
        $params = DynamicNodeRoute::parse($values[SiteDynamicNodes::ROUTE_FIELD] ?? null);
        if ($params === null) {
            throw new StorageRejected(DynamicNodeRoute::INVALID);
        }
        $sources = self::decoded($values[SiteDynamicNodes::PARAMS_FIELD] ?? null);
        if (!is_array($sources) || array_is_list($sources) && $sources !== [] || array_keys($sources) !== array_column($params, 'name')) {
            throw new StorageRejected(self::PARAMS_INVALID);
        }
        $checked = [];
        $before = [];
        foreach ($params as $param) {
            $source = $sources[$param['name']];
            if (!is_array($source) || !is_string($source['from'] ?? null) || ($source['by'] ?? null) !== SitePagePath::SLUG_FIELD
                || array_diff(array_keys($source), ['from', 'by', 'within']) !== []) {
                throw new StorageRejected(self::PARAMS_INVALID);
            }
            $structure = $this->structure($scopeRef, $source['from']);
            if ($structure === null) {
                throw new StorageRejected(self::PARAMS_INVALID);
            }
            $entry = ['from' => $source['from'], 'by' => SitePagePath::SLUG_FIELD];
            if (array_key_exists('within', $source)) {
                $within = $source['within'];
                if (!is_string($within) || !isset($before[$within]) || self::withinField($structure, $before[$within]) === null) {
                    throw new StorageRejected(self::PARAMS_INVALID);
                }
                $entry['within'] = $within;
            }
            $before[$param['name']] = $source['from'];
            $checked[$param['name']] = $entry;
        }
        $values[SiteDynamicNodes::PARAMS_FIELD] = self::json($checked);

        $layouts = self::decoded($values[SiteDynamicNodes::LAYOUTS_FIELD] ?? null) ?? [];
        if (!is_array($layouts) || array_is_list($layouts) && $layouts !== []) {
            throw new StorageRejected(self::LAYOUTS_INVALID);
        }
        $states = DynamicNodeRoute::states($params);
        $kept = [];
        foreach ($layouts as $state => $blocks) {
            if (!in_array($state, $states, true) || !is_array($blocks)) {
                throw new StorageRejected(self::LAYOUTS_INVALID);
            }
            // The same check as a page's blocks: content@1, each block's type and params by the block catalog.
            if ($this->types !== null && !$this->types->validate('content', 1, $blocks)->valid) {
                throw new StorageRejected(self::LAYOUTS_INVALID);
            }
            $kept[(string) $state] = $blocks;
        }
        $values[SiteDynamicNodes::LAYOUTS_FIELD] = $kept === [] ? null : self::json($kept);

        return $values;
    }

    /**
     * The node that answers an address no page and no record has: in the first of the languages with a node at the start
     * of it, the longest such node.
     *
     * @param list<string> $locales the request's languages in the order they are tried
     * @param Closure(string): ?callable $filter the reader's visibility filter of a storage's schema
     * @return array{state: string, context: ?NodeContext, locale: ?string, address: ?string}
     */
    public function resolve(string $site, array $locales, string $address, Closure $filter): array
    {
        $none = ['state' => self::NONE, 'context' => null, 'locale' => null, 'address' => null];
        $pagesSchema = $this->tree->schemaOf($site);
        if ($pagesSchema === null || $address === SitePagePath::HOME_ADDRESS) {
            return $none;
        }
        foreach ($locales as $locale) {
            $nodes = $this->nodes($pagesSchema, $site, $locale);
            foreach ($nodes as $nodeAddress => $node) {
                if (!str_starts_with($address, $nodeAddress . '/')) {
                    continue;
                }
                $segments = explode('/', substr($address, strlen($nodeAddress) + 1));
                $params = DynamicNodeRoute::parse($node['route']);
                $tail = $params === null ? null : DynamicNodeRoute::match($params, $segments);
                if ($tail === null || $params === null) {
                    // The longest node is the one that answers: a tail it does not take is nobody's.
                    return $none;
                }
                $context = $this->context($site, $locale, $node, $tail, $filter);

                return $context === null
                    ? ['state' => self::MISSING, 'context' => null, 'locale' => $locale, 'address' => $nodeAddress]
                    : ['state' => self::FOUND, 'context' => $context, 'locale' => $locale, 'address' => $nodeAddress];
            }
        }

        return $none;
    }

    /**
     * A page at its own address as a node in its root state, or null when the page is not a dynamic node.
     *
     * @param array<string, mixed> $values the page's values
     */
    public function rootContext(string $recordId, array $values): ?NodeContext
    {
        return ($values[SiteDynamicNodes::KIND_FIELD] ?? null) === SiteDynamicNodes::KIND_DYNAMIC
            ? new NodeContext($recordId, SiteDynamicNodes::ROOT_STATE)
            : null;
    }

    /**
     * A state's layout as stored (content@1 blocks), or null when the node has none for that state.
     *
     * @param array<string, mixed> $values the node page's values
     * @return list<mixed>|null
     */
    public static function layout(array $values, string $state): ?array
    {
        $layouts = self::decoded($values[SiteDynamicNodes::LAYOUTS_FIELD] ?? null);
        $layout = is_array($layouts) ? ($layouts[$state] ?? null) : null;

        return is_array($layout) && array_is_list($layout) ? $layout : null;
    }

    /**
     * Where a published record stands under the site's dynamic nodes in a language, read now: by node and parameter,
     * the address and whether the parameter ends the template (a record below it has none of its own). A parameter whose
     * earlier ones are not each reached by `within` from it has no one address and gives none.
     *
     * @return array<string, array{address: string, last: bool}>
     */
    public function addressesOf(string $schemaId, string $site, string $locale, string $recordId): array
    {
        $pagesSchema = $this->tree->schemaOf($site);
        if ($pagesSchema === null) {
            return [];
        }
        $scope = $this->scopeOf($pagesSchema);
        $found = [];
        foreach ($this->nodes($pagesSchema, $site, $locale) as $nodeAddress => $node) {
            $params = DynamicNodeRoute::parse($node['route']);
            if ($params === null || $scope === null) {
                continue;
            }
            foreach ($params as $index => $param) {
                $source = $node['params'][$param['name']] ?? null;
                if (!is_array($source) || $this->structureSchema($scope, $source['from']) !== $schemaId) {
                    continue;
                }
                $slugs = $this->slugChain($scope, $site, $locale, $node['params'], $params, $index, $recordId);
                if ($slugs !== null) {
                    $found[$node['record'] . "\n" . $param['name']] = [
                        'address' => $nodeAddress . '/' . implode('/', $slugs),
                        'last' => $index === count($params) - 1,
                    ];
                }
            }
        }

        return $found;
    }

    /** Whether a schema's records are a parameter of a dynamic node of the site (no read when the feature is off). */
    public function isParamSource(string $schemaId, string $site, string $locale): bool
    {
        if (!$this->enabled()) {
            return false;
        }
        $pagesSchema = $this->tree->schemaOf($site);
        $scope = $pagesSchema === null ? null : $this->scopeOf($pagesSchema);
        if ($scope === null) {
            return false;
        }
        foreach ($this->nodes($pagesSchema, $site, $locale) as $node) {
            foreach ($node['params'] as $source) {
                if (is_array($source) && is_string($source['from'] ?? null) && $this->structureSchema($scope, $source['from']) === $schemaId) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The slugs from the first parameter down to the one at $index for this record: each earlier record found by the
     * record field `within` names. Null when a link is missing or a record is not published.
     *
     * @param array<string, mixed> $sources
     * @param list<array{name: string, optional: bool}> $params
     * @return list<string>|null
     */
    private function slugChain(string $scope, string $site, string $locale, array $sources, array $params, int $index, string $recordId): ?array
    {
        $slugs = [];
        $record = $recordId;
        for ($at = $index; $at >= 0; --$at) {
            $source = $sources[$params[$at]['name']] ?? null;
            $schema = is_array($source) && is_string($source['from'] ?? null) ? $this->structureSchema($scope, $source['from']) : null;
            if ($schema === null || $record === null) {
                return null;
            }
            $revision = $this->read->publishedRevisions($schema, $site, $locale, [$record])[$record] ?? null;
            if ($revision === null) {
                return null;
            }
            $head = [['record_id' => $record, 'revision' => $revision]];
            $slug = $this->read->keyValuesAt($schema, $head, $locale, SitePagePath::SLUG_FIELD)[$record] ?? null;
            if (!SitePagePath::isSlug($slug)) {
                return null;
            }
            array_unshift($slugs, $slug);
            if ($at === 0) {
                break;
            }
            // The parameter before must be the one this record lies within.
            $within = is_string($source['within'] ?? null) ? $source['within'] : null;
            if ($within !== $params[$at - 1]['name']) {
                return null;
            }
            $field = $this->withinFieldOf($scope, (string) $source['from'], $sources[$within]['from'] ?? null);
            $record = $field === null ? null : ($this->read->keyValuesAt($schema, $head, $locale, $field)[$record] ?? null);
        }

        return $slugs;
    }

    /**
     * The records the tail names, as the reader may see them; null when one is not there.
     *
     * @param array{record: string, route: string, params: array<string, mixed>} $node
     * @param array<string, string> $tail
     * @param Closure(string): ?callable $filter
     */
    private function context(string $site, string $locale, array $node, array $tail, Closure $filter): ?NodeContext
    {
        $pagesSchema = $this->tree->schemaOf($site);
        $scope = $pagesSchema === null ? null : $this->scopeOf($pagesSchema);
        if ($scope === null) {
            return null;
        }
        $found = [];
        $state = SiteDynamicNodes::ROOT_STATE;
        foreach ($tail as $name => $slug) {
            $source = $node['params'][$name] ?? null;
            $from = is_array($source) && is_string($source['from'] ?? null) ? $source['from'] : null;
            $schema = $from === null ? null : $this->structureSchema($scope, $from);
            if ($from === null || $schema === null) {
                return null;
            }
            $within = is_string($source['within'] ?? null) ? $source['within'] : null;
            $field = null;
            if ($within !== null) {
                $field = $this->withinFieldOf($scope, $from, $found[$within]['structure_id'] ?? null);
                if ($field === null) {
                    return null;
                }
            }
            $record = $this->recordBySlug($schema, $site, $locale, $slug, $field, $within === null ? null : $found[$within]['record_id'], $filter($schema));
            if ($record === null) {
                return null;
            }
            $found[$name] = ['structure_id' => $from, 'record_id' => $record, 'slug' => $slug];
            $state = $name;
        }

        return new NodeContext($node['record'], $state, $found);
    }

    /** The published record with this slug (within the record named, by the field given), as the reader may see it. */
    private function recordBySlug(string $schema, string $site, string $locale, string $slug, ?string $field, ?string $parent, ?callable $visible): ?string
    {
        try {
            $holders = $this->read->keyHolderIds($schema, $site, $locale, SitePagePath::SLUG_FIELD, $slug);
            if ($holders === []) {
                return null;
            }
            $revisions = $this->read->publishedRevisions($schema, $site, $locale, $holders);
            foreach ($holders as $holder) {
                $revision = $revisions[$holder] ?? null;
                if ($revision === null) {
                    continue;
                }
                if ($field !== null) {
                    $points = $this->read->keyValuesAt($schema, [['record_id' => $holder, 'revision' => $revision]], $locale, $field)[$holder] ?? null;
                    if ($points !== $parent) {
                        continue;
                    }
                }
                if ($this->read->publishedRecord($schema, $site, $locale, $holder, $visible) !== null) {
                    return $holder;
                }
            }
        } catch (ReadContractRejected) {
        }

        return null;
    }

    /**
     * The dynamic nodes published in a language, longest address first: address => the node's page, template and sources.
     *
     * @return array<string, array{record: string, route: string, params: array<string, mixed>}>
     */
    private function nodes(string $pagesSchema, string $site, string $locale): array
    {
        $nodes = [];
        foreach ($this->tree->connection()->table(DatabasePublicationLifecycle::STATES_TABLE . ' as s')
            ->join(self::VERSIONS . ' as v', static function ($join): void {
                $join->on('v.schema_id', '=', 's.schema_id')->on('v.record_id', '=', 's.record_id')->on('v.revision', '=', 's.published_revision');
            })
            ->where('s.schema_id', $pagesSchema)->where('s.scope_ref', $site)->where('s.locale', $locale)
            ->where('s.state', PublicationStateValue::Published->value)
            ->where('v.values_json->' . SiteDynamicNodes::KIND_FIELD, SiteDynamicNodes::KIND_DYNAMIC)
            ->get(['s.record_id', 'v.values_json']) as $row) {
            $values = json_decode((string) $row->values_json, true);
            if (!is_array($values) || !is_string($values[SiteDynamicNodes::ROUTE_FIELD] ?? null)) {
                continue;
            }
            $address = $this->addresses->addressOf($pagesSchema, $site, $locale, (string) $row->record_id);
            $params = self::decoded($values[SiteDynamicNodes::PARAMS_FIELD] ?? null);
            if ($address === null || $address === SitePagePath::HOME_ADDRESS || !is_array($params)) {
                continue;
            }
            $nodes[$address] = ['record' => (string) $row->record_id, 'route' => $values[SiteDynamicNodes::ROUTE_FIELD], 'params' => $params];
        }
        uksort($nodes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));

        return $nodes;
    }

    /** The workbench scope the site's pages storage lives in: the scope of the storages its nodes read. */
    private function scopeOf(string $pagesSchema): ?string
    {
        $scope = $this->tree->connection()->table(self::STRUCTURES)->where('storage_schema_id', $pagesSchema)->value('scope_ref');

        return is_string($scope) ? $scope : null;
    }

    private function structureSchema(string $scope, string $structureId): ?string
    {
        $schema = $this->tree->connection()->table(self::STRUCTURES)->where('scope_ref', $scope)->where('structure_id', $structureId)
            ->whereNull('archived_at')->whereNull('import_run_ref')->value('storage_schema_id');

        return is_string($schema) ? $schema : null;
    }

    private function structure(string $scope, string $structureId): ?StorageWorkbenchStructure
    {
        if ($this->structureSchema($scope, $structureId) === null) {
            return null;
        }
        try {
            return ($this->workbench)()->structureForUpgrade($scope, $structureId);
        } catch (Throwable) {
            return null;
        }
    }

    private function withinFieldOf(string $scope, string $structureId, mixed $target): ?string
    {
        if (!is_string($target)) {
            return null;
        }
        $structure = $this->structure($scope, $structureId);

        return $structure === null ? null : self::withinField($structure, $target);
    }

    /** The record field of a storage aimed at another storage: what `within` follows. */
    private static function withinField(StorageWorkbenchStructure $structure, string $target): ?string
    {
        foreach ($structure->fields as $field) {
            if (($field['type'] ?? null) === 'record' && is_string($field['key'] ?? null)
                && is_array($field['constraints'] ?? null) && ($field['constraints']['target_structure_id'] ?? null) === $target) {
                return $field['key'];
            }
        }

        return null;
    }

    /** A JSON value as stored (a string), or the value itself when it is already decoded; null when it is not JSON. */
    private static function decoded(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }
        if ($value === '') {
            return null;
        }
        try {
            return json_decode($value, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }

    /** @param array<string, mixed> $value */
    private static function json(array $value): string
    {
        // A block's params stay an object when empty, as content@1 keeps them.
        return (string) json_encode(self::objects($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function objects(mixed $value, ?string $key = null): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if ($value === [] && $key === 'params') {
            return new \stdClass();
        }
        $out = [];
        foreach ($value as $inner => $item) {
            $out[$inner] = self::objects($item, is_string($inner) ? $inner : null);
        }

        return $out;
    }
}
