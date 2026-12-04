<?php

declare(strict_types=1);

use Larena\Storage\SitePage\DynamicNodeResolver;
use Larena\Storage\SitePage\DynamicNodeRoute;
use Larena\Storage\SitePage\NodeContext;
use Larena\Storage\SitePage\SiteDynamicNodes;

require_once __DIR__ . '/../../vendor/autoload.php';

// A dynamic node's tail template (feature storage.site_dynamic_nodes, the site model's prototype).
$params = DynamicNodeRoute::parse('{раздел?}/{новость?}');
assert($params === [['name' => 'раздел', 'optional' => true], ['name' => 'новость', 'optional' => true]]);
assert(DynamicNodeRoute::states($params) === ['root', 'раздел', 'новость']);
assert(DynamicNodeRoute::match($params, []) === []);
assert(DynamicNodeRoute::match($params, ['company']) === ['раздел' => 'company']);
assert(DynamicNodeRoute::match($params, ['company', 'office']) === ['раздел' => 'company', 'новость' => 'office']);
assert(DynamicNodeRoute::match($params, ['a', 'b', 'c']) === null);

// A required parameter: no root state, and a tail must have it.
$required = DynamicNodeRoute::parse('{section}/{item?}');
assert($required !== null && DynamicNodeRoute::states($required) === ['section', 'item']);
assert(DynamicNodeRoute::match($required, []) === null);

// Not templates: a path of any length, paging, a repeated or reserved name, a required one after an optional one.
foreach (['', '{раздел*}', '{a?}/{a?}', '{root?}', '{a?}/{b}', 'news/{a}', '{a}/{b}/{c}/{d}/{e}/{f}', '{1a}', 42, null] as $invalid) {
    assert(DynamicNodeRoute::parse($invalid) === null, var_export($invalid, true));
}

// The context a node's address gives: its current record is the last parameter's.
$context = new NodeContext('record-node', 'новость', [
    'раздел' => ['structure_id' => 'workbench.sections', 'record_id' => 'record-s', 'slug' => 'company'],
    'новость' => ['structure_id' => 'workbench.news', 'record_id' => 'record-n', 'slug' => 'office'],
]);
assert($context->current() === 'record-n' && $context->recordOf('раздел') === 'record-s' && $context->recordOf('x') === null);
assert((new NodeContext('record-node', 'root'))->current() === null);
assert($context->toArray()['node_record_id'] === 'record-node');

// A state's layout, as stored (JSON) or decoded; none for a state without one.
$values = [SiteDynamicNodes::LAYOUTS_FIELD => '{"root":[{"type":"larena.text","version":1,"params":{}}]}'];
assert(DynamicNodeResolver::layout($values, 'root') === [['type' => 'larena.text', 'version' => 1, 'params' => []]]);
assert(DynamicNodeResolver::layout($values, 'новость') === null);
assert(DynamicNodeResolver::layout([], 'root') === null);

// The flag is asked each time.
$switch = new ArrayObject(['on' => false]);
$flag = new SiteDynamicNodes(static fn (): bool => $switch['on'] === true);
assert(!$flag->enabled());
$switch['on'] = true;
assert($flag->enabled());
assert(!SiteDynamicNodes::fixed(false)->enabled());

echo "Site dynamic node route tests passed.\n";
