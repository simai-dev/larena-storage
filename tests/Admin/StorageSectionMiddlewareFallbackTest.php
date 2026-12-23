<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;

// A site's config that leaves out the section's middleware key: every route of the section outside its group falls
// back to the same full set as the card port (auth and CSRF of the web group, the admin read right), never to none.
// The CSV export among them: without a set it would stand on its controller's checks alone. The same for the workbench
// stand's list port without `larena-admin.storage_workbench.middleware`: the stand group's full set, never none.
$container = new Container();
Container::setInstance($container);
$container->instance('config', new class {
    /** @var array<string, mixed> */
    private array $items = ['larena-admin.storage_section.enabled' => true, 'larena-admin.storage_section.uri' => 'admin/storage',
        'larena-admin.storage_section.name_prefix' => 'larena.admin.storage.', 'larena-admin.storage_workbench.enabled' => true];

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->items) ? $this->items[$key] : $default;
    }
});
$router = new Router(new Dispatcher($container), $container);
$container->instance('router', $router);
Facade::clearResolvedInstances();
Route::swap($router);
if (!function_exists('config')) {
    // The application's helper, as the routes file reads it (larena/storage needs no laravel/framework).
    function config(string $key, mixed $default = null): mixed
    {
        return Container::getInstance()->make('config')->get($key, $default);
    }
}
require __DIR__ . '/../../routes/admin/storage-section.php';
require __DIR__ . '/../../routes/admin/workbench.php';
$routes = $router->getRoutes();
$routes->refreshNameLookups();

$full = $routes->getByName('larena.storage-section.property-port')->gatherMiddleware();
assert($full === ['web', 'access:admin.frontend.read'], json_encode($full));
$export = $routes->getByName('larena.storage-section.export');
assert($export !== null && $export->uri() === 'admin/storage/{structure}/export.csv');
// The list's search and filters come in the body, out of the address and the web server's log.
assert(in_array('POST', $export->methods(), true));
assert($export->gatherMiddleware() === $full, 'the CSV export keeps the full set: ' . json_encode($export->gatherMiddleware()));
foreach (['larena.storage-section.port', 'larena.storage-section.document-port', 'larena.storage-section.document-media',
    'larena.admin.workbench.index', 'larena.storage-workbench.port'] as $name) {
    assert($routes->getByName($name)?->gatherMiddleware() === $full, $name . ': ' . json_encode($routes->getByName($name)?->gatherMiddleware()));
}

echo "StorageSectionMiddlewareFallbackTest passed.\n";
