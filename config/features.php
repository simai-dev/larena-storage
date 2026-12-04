<?php

declare(strict_types=1);

// Storage's features (owner decision 2026-10-31): a product chooses them in config/larena-product.php (`features`).
// Without a choice every feature is on; a feature below that is also off by default says how it is turned on.
return [
    // Dynamic nodes of the site structure (larena-specs docs/project-management/site-architecture/site-model-agreed.md,
    // prototype): a page with a tail template, one layout per state. A prototype for the test stand: besides the
    // product's choice it is on only where LARENA_SITE_DYNAMIC_NODES (larena-storage.site_dynamic_nodes.enabled) is true.
    'storage.site_dynamic_nodes' => [],
];
