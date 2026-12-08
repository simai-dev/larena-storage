<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Schema;
use Larena\Core\Enums\ScopeKind;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;
use Larena\Storage\SitePage\SitePageSpaces;

require_once __DIR__ . '/../../vendor/autoload.php';

// Which space a site page is in (stage «Э1»): its nearest space root along site_tree_parent, itself included; the
// space's scope is named by its root page, `space:<record id>`, under the site; an archived space makes no space.

$root = 'record-' . str_repeat('a', 32);
$page = 'record-' . str_repeat('b', 32);
$deep = 'record-' . str_repeat('c', 32);
$outside = 'record-' . str_repeat('d', 32);
$inner = 'record-' . str_repeat('e', 32);
$innerPage = 'record-' . str_repeat('f', 32);
$parents = [$page => $root, $deep => $page, $inner => $deep, $innerPage => $inner, 'loop-a' => 'loop-b', 'loop-b' => 'loop-a'];

$asked = [];
$roots = [$root => true, $inner => true];
$isRoot = static function (string $id) use (&$asked, $roots): bool {
    $asked[] = $id;

    return $roots[$id] ?? false;
};
$spaces = SitePageSpaces::resolve($parents, [$deep, $page, $root, $outside, $innerPage, 'loop-a'], $isRoot);
assert($spaces[$root] === 'space:' . $root, 'a space root is in its own space');
assert($spaces[$page] === 'space:' . $root && $spaces[$deep] === 'space:' . $root, 'pages below are in it at any depth');
assert($spaces[$outside] === null, 'a page with no root above is in the site');
assert($spaces[$innerPage] === 'space:' . $inner, 'the nearest root wins for a space inside a space');
assert($spaces['loop-a'] === null, 'a broken cycle of edges ends without a space');
assert(count(array_keys($asked, $root, true)) === 1, 'each page is asked once for the whole batch');

// The real question goes to core's scopes: a live space scope is a root, an archived one is not.
$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$connection = $capsule->getConnection();
Schema::swap($connection->getSchemaBuilder());
$core = __DIR__ . '/../../vendor/larena/core/database/migrations/platform';
(require $core . '/2026_09_24_000001_create_larena_core_scopes_table.php')->up();
(require $core . '/2026_10_12_000004_add_legacy_ref_to_larena_core_scopes_table.php')->up();
$scopes = new DatabaseScopeRegistry($connection);
$site = ScopeRef::of(ScopeKind::Site, 'main');
$scopes->create($site, 'Main', 'actor:installer');
$scopes->create(ScopeRef::parse(SitePageSpaces::scopeRefOf($root)), 'Handbook', 'actor:installer', $site);
$scopes->create(ScopeRef::parse(SitePageSpaces::scopeRefOf($inner)), 'Archived', 'actor:installer', $site);
$scopes->archive(ScopeRef::parse(SitePageSpaces::scopeRefOf($inner)), 'actor:admin');

$tree = (new ReflectionClass(Larena\Storage\SitePage\SitePageTree::class))->newInstanceWithoutConstructor();
$reader = new SitePageSpaces($tree, $scopes);
assert($reader->isSpaceRoot($root) === true, 'a live space scope makes its page a root');
assert($reader->isSpaceRoot($inner) === false, 'an archived space scope makes no root');
// ...but it stays a boundary of the published read (security remark 2026-12-08: archiving hides its pages).
assert($reader->isReadBoundary($inner) === true && $reader->isReadBoundary($root) === true, 'a space scope, live or archived, is a read boundary');
assert($reader->isReadBoundary($outside) === false && $reader->isReadBoundary('NOT-A-RECORD') === false, 'a page with no space scope is no read boundary');
assert($reader->isSpaceRoot($outside) === false, 'a page with no space scope is no root');
assert($reader->isSpaceRoot('NOT-A-RECORD') === false, 'an id no scope can be named by is no root');

echo "SitePageSpacesTest passed.\n";
