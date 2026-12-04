<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Closure;

/**
 * Whether the site structure has dynamic nodes (feature `storage.site_dynamic_nodes`, the site model's prototype,
 * larena-specs docs/project-management/site-architecture/site-model-agreed.md §3 and §10). Off by default: the product
 * must keep the feature (core's FeatureSet) and the installation must turn it on (LARENA_SITE_DYNAMIC_NODES). Off, a page
 * has no node fields, a write of a page checks nothing new and an address is resolved exactly as before.
 *
 * A node's fields, on a page of «Страницы сайта»:
 * - `node_kind`: `static` (no value is static too) or `dynamic`;
 * - `node_route`: the tail template, `{раздел?}/{новость?}` (DynamicNodeRoute);
 * - `node_params`: each parameter's source, `{"раздел": {"from": "<storage id>", "by": "slug"}, "новость": {..., "within": "раздел"}}`;
 * - `node_layouts`: a layout (content@1, as a page's blocks) for each state: `root` or a parameter's name.
 */
final readonly class SiteDynamicNodes
{
    public const FEATURE = 'storage.site_dynamic_nodes';

    public const ENVIRONMENT = 'LARENA_SITE_DYNAMIC_NODES';

    public const CONFIG_KEY = 'larena-storage.site_dynamic_nodes.enabled';

    public const KIND_FIELD = 'node_kind';

    public const ROUTE_FIELD = 'node_route';

    public const PARAMS_FIELD = 'node_params';

    public const LAYOUTS_FIELD = 'node_layouts';

    public const FIELDS = [self::KIND_FIELD, self::ROUTE_FIELD, self::PARAMS_FIELD, self::LAYOUTS_FIELD];

    public const KIND_STATIC = 'static';

    public const KIND_DYNAMIC = 'dynamic';

    /** The state of a node's address with no tail. */
    public const ROOT_STATE = 'root';

    /** @param Closure(): bool $enabled asked each time: a test or a command may turn it on after the container is built */
    public function __construct(private Closure $enabled)
    {
    }

    public static function fixed(bool $enabled): self
    {
        return new self(static fn (): bool => $enabled);
    }

    /** @phpstan-impure the installation may turn it on or off between two asks */
    public function enabled(): bool
    {
        return ($this->enabled)() === true;
    }
}
