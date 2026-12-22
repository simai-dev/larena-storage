<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../Support/published-site-view-fixture.php';

use Illuminate\Container\Container;
use Illuminate\Contracts\Filesystem\Factory as Filesystems;
use Illuminate\Contracts\Filesystem\Filesystem as Disk;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Facade;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\ValueObjects\AdminArea;
use Larena\Access\ValueObjects\AdminAreaRoot;
use Larena\Admin\Runtime\AdminSfElement;
use Larena\Core\Contracts\ScopeRefResolver;
use Larena\Core\Contracts\ScopeResourceBindings;
use Larena\Core\Contracts\ScopeRecord;
use Larena\Core\Enums\ScopeKind;
use Larena\Core\Enums\ScopeStatus;
use Larena\Core\Scope\ScopeRef;
use Larena\Filesystem\Persistence\DatabaseLogicalFileRepository;
use Larena\Filesystem\Runtime\UnrecordedPersistentFileAuditTrail;
use Larena\Filesystem\Services\SafeFileService;
use Larena\Storage\Admin\Contracts\StorageWorkbenchGateway;
use Larena\Storage\Admin\Http\Controllers\StorageDocumentEditorController;
use Larena\Admin\Record\AdminRecordLayoutStore;
use Larena\Setting\Runtime\ViewSettings;
use Larena\Storage\Admin\DocumentMediaLimits;
use Larena\Storage\Admin\StorageDocumentEditor;
use Larena\Storage\Admin\StoragePropertyViewFileStore;
use Larena\Storage\Admin\StoragePropertyViewPort;
use Larena\Storage\SitePage\SitePageSpaces;
use Larena\Storage\DocumentPort\DatabaseDocumentPorts;
use Larena\Storage\DocumentPort\DocumentPortBinding;
use Larena\Storage\DocumentPort\DocumentPortRights;
use Larena\Storage\View\SqliteStorageViewDdl;
use Larena\Ui\Frontend\FrontendRuntimeLock;
use Larena\Ui\Frontend\SourceBackedComponentRegistry;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

// The page editor's routes over a real Storage on SQLite and the real safe file service (document port, block 2):
// load, save, a conflict from a stale revision, a save refused for a reader without the right, an ended session,
// a picture kept through the safe file service (an allowed kind and a refused one) and its address; the page with the
// pinned Framework (no sf-editor yet: it says so), the editor element with the port's addresses on it once the Framework
// carries sf-editor, and a read-only page for a reader without the right to change the record.

// The package's test install has neither Laravel's validation nor its translator: the safe file service's refusals are
// thrown as they are in the product through this one class, and the words are read from the files the page is served from.
if (!class_exists(\Illuminate\Validation\ValidationException::class)) {
    eval('namespace Illuminate\\Validation; class ValidationException extends \\Exception { public array $errors = [];'
        . ' public static function withMessages(array $messages): static { $e = new static("The given data was invalid."); $e->errors = $messages; return $e; } }');
}
if (!function_exists('route')) {
    function route(string $name, array $parameters = [], bool $absolute = true): string
    {
        return \Illuminate\Container\Container::getInstance()->make('url')->route($name, $parameters, $absolute);
    }
}
if (!function_exists('__')) {
    function __(string $key, array $replace = []): string
    {
        return $key;
    }
}

final class DocumentEditorConfig implements \Illuminate\Contracts\Config\Repository
{
    /** @param array<string, mixed> $items */
    public function __construct(private array $items = []) {}
    public function has($key) { return $this->get($key) !== null; }
    public function get($key, $default = null)
    {
        $value = $this->items;
        foreach (explode('.', (string) $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }

        return $value;
    }
    public function all() { return $this->items; }
    public function set($key, $value = null) {}
    public function prepend($key, $value) {}
    public function push($key, $value) {}
}

final class DocumentEditorWords implements \Illuminate\Contracts\Translation\Translator
{
    /** @param array<string, mixed> $words */
    public function __construct(private array $words) {}
    public function get($key, array $replace = [], $locale = null)
    {
        $value = (new DocumentEditorConfig($this->words))->get(substr((string) $key, strlen('larena-storage::admin.')));
        $text = is_string($value) ? $value : (string) $key;
        foreach ($replace as $name => $with) {
            $text = str_replace(':' . $name, (string) $with, $text);
        }

        return $text;
    }
    public function choice($key, $number, array $replace = [], $locale = null) { return $this->get($key, $replace); }
    public function getLocale() { return 'ru'; }
    public function setLocale($locale) {}
}

/** The rule the two ways of a file are given: it remembers what it was asked and answers as its space is. */
final class DocumentEditorSpaceRule
{
    public bool $archived = false;

    /** @var list<array{0: string, 1: list<string>}> */
    public array $asked = [];

    public function why(string $schemaId, string ...$recordIds): ?string
    {
        $this->asked[] = [$schemaId, array_values($recordIds)];

        return $this->archived ? SitePageSpaces::ARCHIVED : null;
    }

    public function forget(): void
    {
        $this->asked = [];
    }
}

function documentEditorExpect(bool $condition, string $message, mixed $context = null): void
{
    if (!$condition) {
        throw new RuntimeException($message . ($context === null ? '' : ': ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
    }
}

$editor = 'user:admin_identity:1';
$reader = 'user:admin_identity:2';
$stranger = 'user:admin_identity:3';
$scope = 'scope:site-main';
$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$connection = $capsule->getConnection();

// The application the safe file service reaches through Laravel's helpers: the database, words and the public address.
$container = new Container();
Container::setInstance($container);
// Run with an application's vendor (Laravel's validation there), the safe file service's refusals need its validator.
// The classes are named as strings: the package's own install has neither, and its analysis must not ask for them.
$validation = 'Illuminate\\Validation\\Factory';
$translation = 'Illuminate\\Translation\\Translator';
$loader = 'Illuminate\\Translation\\ArrayLoader';
if (class_exists($validation) && class_exists($translation) && class_exists($loader)) {
    $container->instance('translator', new $translation(new $loader(), 'en'));
    $container->singleton('validator', static fn (Container $app): object => new $validation($app->make('translator'), $app));
}
// The facades of the safe file service (DB) read this container.
(new ReflectionMethod(Facade::class, 'setFacadeApplication'))->invoke(null, $container);
$container->instance('db', $capsule->getDatabaseManager());
$container->instance('db.schema', $connection->getSchemaBuilder());
// Filesystem's migrations write to the log (2026_12_02_000001 counts the public files); here it goes nowhere.
$container->instance('log', new \Psr\Log\NullLogger());
$routes = new RouteCollection();
$routes->add((new Route(['GET'], '/media/{file}/{name}', []))->name('larena.filesystem.public'));
$routes->refreshNameLookups();
$container->instance('url', new UrlGenerator($routes, Request::create('https://larena.test/admin')));

publishedSiteViewInstall($connection);
(require __DIR__ . '/../../database/migrations/platform/2026_11_20_000002_create_larena_storage_document_port_receipts_table.php')->up();
foreach (glob(__DIR__ . '/../../vendor/larena/filesystem/database/migrations/*.php') ?: [] as $migration) {
    (require $migration)->up();
}
// The reader is a person of the scope who may read its records (the fixture's readers); the stranger is not.
$runtime = storageViewRuntime($connection, new SqliteStorageViewDdl($connection), $editor, $scope, readers: [$reader]);
$workbench = $runtime['workbench'];
$publication = new Larena\Storage\Runtime\DatabasePublicationLifecycle($connection, static fn (string $schemaId, string $recordId, int $revision): bool
    => $connection->table('larena_storage_record_versions')->where('schema_id', $schemaId)->where('record_id', $recordId)->where('revision', $revision)->exists());
$workbench->createStructure($scope, ['structure_id' => 'workbench.pages', 'label' => 'Pages', 'fields' => [
    publishedSiteViewField('title', 10, 'string', 'public', ['max_length' => 200], false, true),
    publishedSiteViewField('body', 20, 'composition', 'public'),
]], $editor);
$document = static fn (string $text): array => ['schema' => 'simai.composition.document', 'schema_version' => 1, 'id' => 'page',
    'profile' => 'ui-layout', 'locale' => 'ru', 'root' => ['id' => 'root', 'type' => 'layout.page', 'slots' => ['default' => [
        ['id' => 'main-1', 'type' => 'content.paragraph', 'data' => ['content' => [['text' => $text]]]],
    ]]]];
$record = $workbench->createRecord($scope, 'workbench.pages', ['title' => 'О компании', 'body' => ['ru' => $document('Первый текст')]], $editor);

/** The section's gateway as the editor needs it: the reader's scope, a stranger is not let in. */
$gateway = new class ($scope, $stranger) implements StorageWorkbenchGateway {
    public function __construct(private string $scope, private string $stranger) {}

    public function snapshot(string $actor, ?string $requestedScope, array $query = []): array
    {
        return $actor === $this->stranger ? ['status' => 'denied'] : ['status' => 'ok', 'scope_ref' => $this->scope,
            'selected_structure' => ['structure_id' => $query['structure_id'] ?? null, 'label' => 'Pages', 'archived' => false]];
    }

    public function dispatch(string $actor, ?string $requestedScope, string $action, array $payload): array
    {
        return ['status' => 'unavailable'];
    }
};
/** Access as the port reads it: the editor saves, the reader only reads, the stranger reads nothing. */
$rights = new class ($editor, $reader) implements DocumentPortRights {
    public function __construct(private string $editor, private string $reader) {}

    public function rights(DocumentPortBinding $binding, string $actor): ?array
    {
        return match ($actor) {
            $this->editor => ['save' => true, 'publish' => false],
            $this->reader => ['save' => false, 'publish' => false],
            default => null,
        };
    }
};
$authorizer = new class ($editor) implements ActorOperationAuthorizer {
    public function __construct(private string $editor) {}

    public function assertAllowed(string $actor, string $operation): void
    {
        if ($actor !== $this->editor || $operation !== 'filesystem.file.attach') {
            throw new RuntimeException('denied');
        }
    }
};
$site = new ScopeRecord(ScopeRef::parse('site:main'), ScopeKind::Site, null, 'Main', ScopeStatus::Active, 'test', null, $scope);
$scopes = new class ($site) implements ScopeRefResolver {
    public function __construct(private ScopeRecord $site) {}

    public function resolve(string $reference): ?ScopeRecord
    {
        return in_array($reference, [(string) $this->site->ref, $this->site->legacyRef], true) ? $this->site : null;
    }

    public function exists(string $reference): bool
    {
        return $this->resolve($reference) !== null;
    }
};
$resources = new class implements ScopeResourceBindings {
    /** @var array<string, string> */
    public array $bound = [];

    public function bind(string $resourceType, string $resourceRef, ScopeRef $scope): void
    {
        $this->bound[$resourceType . ':' . $resourceRef] = (string) $scope;
    }

    public function scopeOf(string $resourceType, string $resourceRef): ?ScopeRecord
    {
        return null;
    }

    public function belongsTo(string $resourceType, string $resourceRef, ScopeRef $scope): bool
    {
        return ($this->bound[$resourceType . ':' . $resourceRef] ?? null) === (string) $scope;
    }

    public function listRefs(ScopeRef $scope, string $resourceType, ?string $cursor = null, int $limit = 50): array
    {
        return ['items' => [], 'next_cursor' => null];
    }
};
$blobs = new class implements Filesystems {
    public ?Disk $disk = null;

    public function disk($name = null): Disk
    {
        return $this->disk;
    }
};
$blobs->disk = new class implements Disk {
    /** @var array<string, string> */
    public array $files = [];

    public function path($path) { return $path; }
    public function exists($path) { return isset($this->files[$path]); }
    public function get($path) { return $this->files[$path] ?? null; }
    public function readStream($path) { return null; }
    public function put($path, $contents, $options = []) { $this->files[$path] = is_resource($contents) ? (string) stream_get_contents($contents) : (string) $contents; return true; }
    public function putFile($path, $file = null, $options = []) { return false; }
    public function putFileAs($path, $file, $name = null, $options = []) { return false; }
    public function writeStream($path, $resource, array $options = []) { return false; }
    public function getVisibility($path) { return 'private'; }
    public function setVisibility($path, $visibility) { return true; }
    public function prepend($path, $data) { return true; }
    public function append($path, $data) { return true; }
    public function delete($paths) { foreach ((array) $paths as $path) { unset($this->files[$path]); } return true; }
    public function copy($from, $to) { return true; }
    public function move($from, $to) { return true; }
    public function size($path) { return strlen($this->files[$path] ?? ''); }
    public function lastModified($path) { return 0; }
    public function files($directory = null, $recursive = false) { return []; }
    public function allFiles($directory = null) { return []; }
    public function directories($directory = null, $recursive = false) { return []; }
    public function allDirectories($directory = null) { return []; }
    public function makeDirectory($path) { return true; }
    public function deleteDirectory($directory) { return true; }
};
$config = new DocumentEditorConfig(['larena-filesystem' => ['disk' => 'local', 'root' => 'larena/media/blobs', 'max_bytes' => 1048576,
    'allowed_types' => ['image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png'], 'image/webp' => ['webp'], 'application/pdf' => ['pdf'], 'text/plain' => ['txt']]]]);
$files = new SafeFileService($config, $blobs, new DatabaseLogicalFileRepository(), new UnrecordedPersistentFileAuditTrail());

$editorService = new StorageDocumentEditor($gateway, $workbench, new DatabaseDocumentPorts($connection, $workbench, $publication, $rights), $rights,
    null, null, ['ru', 'en'], $files, $authorizer, $scopes, $resources);
$words = new DocumentEditorWords(require __DIR__ . '/../../resources/lang/ru/admin.php');
$pages = new class implements ViewFactory {
    /** @var array<string, mixed> */
    public array $data = [];
    public function exists($view) { return true; }
    public function file($path, $data = [], $mergeData = []) { return $this->make($path, $data); }
    public function make($view, $data = [], $mergeData = []): View
    {
        $this->data = ['view' => $view] + $data;

        return new class ($view) implements View {
            public function __construct(private string $view) {}
            public function name() { return $this->view; }
            public function with($key, $value = null) { return $this; }
            public function getData() { return []; }
            public function render() { return ''; }
        };
    }
    public function share($key, $value = null) { return $value; }
    public function composer($views, $callback) { return []; }
    public function creator($views, $callback) { return []; }
    public function addNamespace($namespace, $hints) { return $this; }
    public function replaceNamespace($namespace, $hints) { return $this; }
};
$controller = new StorageDocumentEditorController($editorService, new DocumentEditorConfig(), $words, $pages);
$base = '/admin/storage/workbench.pages/' . $record->recordId . '/document/body';
$send = static function (?string $actor, string $intent, array|object $payload = []) use ($controller, $record): array {
    $request = Request::create('https://larena.test/admin/x/port', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'],
        (string) json_encode(['intent' => $intent, 'payload' => (object) $payload], JSON_UNESCAPED_UNICODE));
    if ($actor !== null) {
        $request->attributes->set('larena_access_actor', $actor);
    }
    $response = $controller->port($request, 'workbench.pages', $record->recordId, 'body');
    documentEditorExpect($response->getStatusCode() === 200 && $response->headers->get('Cache-Control') === 'no-store, private', 'a port answer is HTTP 200, never stored', $response->headers->all());

    return json_decode((string) $response->getContent(), true);
};

// 1. load: the record's page document, its revision, rights and limits; the element is a page of that record.
$loaded = $send($editor, 'document.load');
documentEditorExpect($loaded['answer'] === 'applied' && $loaded['data']['languages'] === ['ru', 'en']
    && $loaded['data']['values']['ru']['root']['slots']['default'][0]['data']['content'][0]['text'] === 'Первый текст'
    && $loaded['data']['rights'] === ['save' => true, 'publish' => false]
    && $loaded['data']['target'] === ['level' => 'page', 'ref' => 'record:workbench.pages/' . $record->recordId . '/body', 'title' => 'О компании'], 'load', $loaded);
$first = $loaded['data']['revision'];

// 2. save: a new draft revision, kept.
$saved = $send($editor, 'document.save', ['expected_revision' => $first, 'values' => ['ru' => $document('Второй текст')]]);
documentEditorExpect($saved['answer'] === 'applied' && $saved['data']['revision'] !== $first, 'save', $saved);
$kept = $workbench->readRecord($scope, 'workbench.pages', $record->recordId, $editor)->values['body']['ru']['root']['slots']['default'][0]['data']['content'][0]['text'];
documentEditorExpect($kept === 'Второй текст', 'the save is kept in the record', $kept);

// 3. conflict: a second tab saves against the revision it loaded, after the first tab saved.
$stale = $send($editor, 'document.save', ['expected_revision' => $first, 'values' => ['ru' => $document('Из второй вкладки')]]);
documentEditorExpect($stale['answer'] === 'conflict' && $stale['reason'] === 'stale-revision' && $stale['current_revision'] === $saved['data']['revision']
    && $stale['current']['values']['ru']['root']['slots']['default'][0]['data']['content'][0]['text'] === 'Второй текст', 'a stale save is a conflict carrying the stored page', $stale);

// 4. A reader without the right to change the record: load says so, a save is refused access-denied and nothing moves.
$read = $send($reader, 'document.load');
documentEditorExpect($read['answer'] === 'applied' && $read['data']['rights']['save'] === false, 'a reader loads read-only', $read);
$refused = $send($reader, 'document.save', ['expected_revision' => $saved['data']['revision'], 'values' => ['ru' => $document('Чужая правка')]]);
documentEditorExpect($refused['answer'] === 'refused' && $refused['reason'] === 'access-denied', 'a save without the right is refused', $refused);
$denied = $send($stranger, 'document.load');
documentEditorExpect($denied['answer'] === 'refused' && $denied['reason'] === 'access-denied', 'a stranger is denied', $denied);
documentEditorExpect($workbench->readRecord($scope, 'workbench.pages', $record->recordId, $editor)->revision === 2, 'a refused save writes nothing');

// 5. An ended session: no reader is session-expired, as a JSON answer, never a redirect.
documentEditorExpect($send(null, 'document.save', ['expected_revision' => '1', 'values' => []])['reason'] === 'session-expired', 'no session is session-expired');
documentEditorExpect($send($editor, 'document.unknown')['reason'] === 'unknown-intent', 'an unknown intent');
// Another record's field, a field that is not a page document, a record that is not there: not-found.
documentEditorExpect($controller->port(tap(Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"intent":"document.load"}'),
    static fn (Request $request) => $request->attributes->set('larena_access_actor', $editor)), 'workbench.pages', $record->recordId, 'title')->getContent()
    === '{"answer":"refused","reason":"not-found","message":"refused: not-found"}', 'a field that is not a page document is not-found');
// An empty object the port could not keep is refused would-lose, as the JSON layer says.
$lost = $send($editor, 'document.save', ['expected_revision' => $saved['data']['revision'], 'values' => ['ru' => ['schema' => 'simai.composition.document', 'schema_version' => 1, 'id' => 'page',
    'profile' => 'ui-layout', 'locale' => 'ru', 'root' => ['id' => 'root', 'type' => 'layout.page', 'data' => ['unknown' => ['deep' => new stdClass()]], 'slots' => ['default' => []]]]]]);
documentEditorExpect($lost['answer'] === 'refused' && $lost['reason'] === 'would-lose', 'an empty object inside unknown data is would-lose', $lost);

// 6. Pictures through the safe file service: an allowed kind is kept as a public file of the site and named media:<id>.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
// Real uploaded files: the service reads the kind from the content, as it does in the product.
$file = static function (string $name, string $content): UploadedFile {
    $path = (string) tempnam(sys_get_temp_dir(), 'larena-document-editor-');
    file_put_contents($path, $content);
    register_shutdown_function(static fn () => is_file($path) && unlink($path));

    return new UploadedFile($path, $name, null, null, true);
};
$upload = static function (?string $actor, UploadedFile $file) use ($controller, $record): array {
    $request = Request::create('https://larena.test/admin/x/media', 'POST', [], [], ['file' => $file]);
    if ($actor !== null) {
        $request->attributes->set('larena_access_actor', $actor);
    }

    return json_decode((string) $controller->media($request, 'workbench.pages', $record->recordId, 'body')->getContent(), true);
};
$picture = $upload($editor, $file('hero.png', (string) $png));
documentEditorExpect($picture['answer'] === 'applied' && preg_match('/\Amedia:[0-9a-f-]{36}\z/', $picture['data']['ref']) === 1
    && str_starts_with($picture['data']['url'], 'https://larena.test/media/') && $picture['data']['mime'] === 'image/png', 'an image is kept', $picture);
$id = substr($picture['data']['ref'], 6);
documentEditorExpect($connection->table('larena_files')->where('logical_ref', $id)->value('visibility') === 'public'
    && $resources->bound['filesystem.logical_file:' . $id] === 'site:main', 'the picture is a public file of the site');
// A kind the service refuses (a page, a script) is refused invalid and nothing is kept.
$before = $connection->table('larena_files')->count();
$html = $upload($editor, $file('page.html', '<p>x</p>'));
documentEditorExpect($html['answer'] === 'refused' && $html['reason'] === 'invalid' && $html['data']['diagnostics'][0]['code'] === 'file-kind-refused', 'html is refused', $html);
$text = $upload($editor, $file('photo.png', 'not a picture'));
documentEditorExpect($text['answer'] === 'refused' && $text['reason'] === 'invalid', 'a file whose content is not its kind is refused', $text);
documentEditorExpect($connection->table('larena_files')->count() === $before, 'a refused file is not kept');
// A reader without the right to change the page, or without a session, adds nothing.
documentEditorExpect($upload($reader, $file('hero.png', (string) $png))['reason'] === 'access-denied', 'a reader uploads nothing');
documentEditorExpect($upload(null, $file('hero.png', (string) $png))['reason'] === 'session-expired', 'no session uploads nothing');
// The address of a picture on the page; another name is not-found.
$address = static function (string $actor, mixed $ref) use ($controller, $record): array {
    $request = Request::create('https://larena.test/admin/x/media', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['ref' => $ref]));
    $request->attributes->set('larena_access_actor', $actor);

    return json_decode((string) $controller->media($request, 'workbench.pages', $record->recordId, 'body')->getContent(), true);
};
documentEditorExpect($address($reader, $picture['data']['ref']) === ['answer' => 'applied', 'data' => ['ref' => $picture['data']['ref'], 'url' => $picture['data']['url']]], 'a reader gets the address');
documentEditorExpect($address($editor, 'media:00000000-0000-4000-8000-000000000000')['reason'] === 'not-found', 'an unknown picture is not-found');
documentEditorExpect($address($editor, 'https://elsewhere.example/x.png')['reason'] === 'not-found', 'only media: names are answered');

// 7. The page: the pinned Framework carries sf-editor (the Editor set beside Pro), so the page draws it, hidden until
// form-state.js hands it the port; the «not connected» notice is gone.
$page = static function (string $actor) use ($controller, $pages, $record): array {
    $request = Request::create('https://larena.test' . '/admin/storage/workbench.pages/' . $record->recordId . '/document/body');
    $request->attributes->set('larena_access_actor', $actor);
    $controller->page($request, 'workbench.pages', $record->recordId, 'body');

    return $pages->data;
};
$shown = $page($editor);
$html = (string) $shown['content'];
documentEditorExpect($shown['view'] === 'larena-storage::admin.document-editor' && $shown['heading'] === 'О компании — Body'
    && !str_contains($html, 'Редактор страницы ещё не подключён') && str_contains($html, '<sf-editor')
    && str_contains($html, 'data-larena-document-port="') && str_contains($html, 'hidden')
    && $shown['recordPath'] === '/admin/storage/workbench.pages?record_id=' . $record->recordId . '&record_mode=view&record_page=1', 'the page draws the pinned editor', ['html' => $html]);
// «История» opens the record's card at its versions (coordinator 09.12), the way back to the record does not.
documentEditorExpect(str_contains($html, 'record_page=1&amp;focus=history') || str_contains($html, 'record_page=1\\u0026focus=history') || str_contains($html, 'record_page=1&focus=history'),
    'the editor\'s history opens the card at its versions', ['html' => $html]);
// A reader without the right to change the record sees that the page is read only.
documentEditorExpect(str_contains((string) $page($reader)['notices'], 'Только просмотр'), 'a reader is told the page is read only');
try {
    $page($stranger);
    documentEditorExpect(false, 'a stranger opened the page');
} catch (AccessDeniedHttpException) {
}

// Once the pinned Framework carries sf-editor, the page draws it hidden, with the port's addresses, edition, capabilities and rights.
$lock = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/vendor/larena/ui/resources/sf/runtime-lock.json'), true);
// The editor's set and files are the pinned lock's own (the set `editor`; a lock no longer has the set `pro`): only what the node needs is fixed here.
$lock['components']['sf-editor'] = ['requires' => [], 'attributes' => ['heading', 'caption', 'label', 'preferences-key', 'screen']]
    + $lock['components']['sf-editor'];
$withEditor = new StorageDocumentEditorController($editorService, new DocumentEditorConfig(), $words, $pages,
    new SourceBackedComponentRegistry(FrontendRuntimeLock::fromArray($lock)));
$bound = $editorService->bind($editor, 'workbench.pages', $record->recordId, 'body');
documentEditorExpect(is_array($bound), 'the element is bound');
$node = $withEditor->editorNode($bound, ['save' => true, 'publish' => false], $base);
documentEditorExpect($node instanceof AdminSfElement && $node->tag === 'sf-editor' && $node->props['heading'] === 'О компании'
    && $node->host === ['hidden' => '', 'data-larena-document-port' => $base . '/port', 'data-larena-document-media' => $base . '/media',
        'data-larena-document-port-edition' => '1.0.1', 'data-larena-document-capabilities' => '["history"]',
        'data-larena-document-rights' => '{"save":true,"publish":false}'], 'the editor carries its port', $node);

// The blocks' data sources (simai.composition.source-port) are named beside the port only where the application has
// their route, and only for a person who may save the page.
$router = new Illuminate\Routing\Router(new Illuminate\Events\Dispatcher());
$router->post($base . '/sources', static fn () => null)->name(StorageDocumentEditorController::SOURCES_ROUTE);
$router->getRoutes()->refreshNameLookups();
$withSources = new StorageDocumentEditorController($editorService, new DocumentEditorConfig(), $words, $pages,
    new SourceBackedComponentRegistry(FrontendRuntimeLock::fromArray($lock)), $router);
$sourced = $withSources->editorNode($bound, ['save' => true, 'publish' => false], $base);
documentEditorExpect($sourced instanceof AdminSfElement && ($sourced->host['data-larena-source-port'] ?? null) === $base . '/sources', 'an author gets the sources address', $sourced);
$reading = $withSources->editorNode($bound, ['save' => false, 'publish' => false], $base);
documentEditorExpect($reading instanceof AdminSfElement && !array_key_exists('data-larena-source-port', $reading->host), 'a reader who may not save gets none', $reading);
$noRoute = new StorageDocumentEditorController($editorService, new DocumentEditorConfig(), $words, $pages,
    new SourceBackedComponentRegistry(FrontendRuntimeLock::fromArray($lock)), new Illuminate\Routing\Router(new Illuminate\Events\Dispatcher()));
$plain = $noRoute->editorNode($bound, ['save' => true, 'publish' => false], $base);
documentEditorExpect($plain instanceof AdminSfElement && !array_key_exists('data-larena-source-port', $plain->host), 'without the application\'s route none', $plain);

// The packages' program blocks join the editor's catalogue beside the Framework's: their manifests and words on the
// editor (form-state.js sets them as its `types` and `words`); none where Layout has no package block.
if (class_exists(\Larena\Layout\Blocks\BlockRegistry::class)) {
    $blockRegistry = new \Larena\Layout\Blocks\BlockRegistry();
    $blockRegistry->declare('larena/storage', dirname(__DIR__, 2) . '/blocks.yaml');
    $withBlocks = new StorageDocumentEditorController($editorService, new DocumentEditorConfig(), $words, $pages,
        new SourceBackedComponentRegistry(FrontendRuntimeLock::fromArray($lock)), null, $blockRegistry);
    $catalogued = $withBlocks->editorNode($bound, ['save' => true, 'publish' => false], $base);
    if (!$catalogued instanceof AdminSfElement) {
        throw new RuntimeException('the editor is drawn');
    }
    $types = json_decode((string) ($catalogued->host['data-larena-document-types'] ?? 'null'), true);
    $blockWords = json_decode((string) ($catalogued->host['data-larena-document-words'] ?? 'null'), true);
    documentEditorExpect(is_array($types) && array_column($types, 'type') === ['storage.menu', 'storage.records']
        && $types[0]['data_bindings']['items']['shapes'] === ['menu'] && $types[1]['data_bindings']['items']['shapes'] === ['cards'], 'the editor is given the package blocks', $catalogued);
    documentEditorExpect(($blockWords['ru']['storage.block.records'] ?? null) === 'Список записей', 'and their words', $catalogued);
    documentEditorExpect($plain instanceof AdminSfElement && !array_key_exists('data-larena-document-types', $plain->host), 'no registry: no package blocks', $plain);
}

// 8. The editor's page buttons (sf-editor page-settings, Editor set 1.7.0: the port's capabilities draw none). The page
// gives `publish` only for a page with a site to a reader the port lets publish, and `history` where the record's
// page shows it; nothing else of the page's settings (no name, address, template, theme: the editor would let the
// person change them and this page saves none).
$recordPage = '/admin/storage/workbench.pages?record_id=' . $record->recordId . '&record_mode=view&record_page=1';
$siteBinding = new DocumentPortBinding($bound['binding']->scopeRef, 'workbench.pages', $record->recordId, 'body', 'site:main',
    $bound['binding']->target, $bound['binding']->languages);
$onSite = ['binding' => $siteBinding] + $bound;
$settingsOf = static fn (mixed $node): mixed => $node instanceof AdminSfElement ? json_decode((string) json_encode($node->props['page-settings'] ?? null), true) : false;
$namedOf = static fn (mixed $node): mixed => $node instanceof AdminSfElement ? json_decode($node->host['data-larena-document-page'] ?? 'null', true) : false;
$publisher = $withEditor->editorNode($onSite, ['save' => true, 'publish' => true], $base, $recordPage);
$note = 'Черновик сохраняется сам. Посетители увидят изменения после публикации. Публикуется вся запись: будут опубликованы и изменения карточки.';
documentEditorExpect($settingsOf($publisher) === ['publish' => ['note' => $note], 'history' => []]
    && $publisher instanceof AdminSfElement && json_encode($publisher->props['page-settings']) === json_encode(['publish' => ['note' => $note], 'history' => new stdClass()]),
    'a page of a site gives its publisher publish and history', $settingsOf($publisher));
$named = $namedOf($publisher);
documentEditorExpect(is_array($named) && $named['settings'] === ['publish' => ['note' => $note], 'history' => []] && $named['history_url'] === $recordPage
    && $named['words']['status_published'] === 'Опубликована' && $named['words']['unsaved'] === 'Не опубликовано: последние изменения не сохранены.'
    && array_keys($named['words']['reasons']) === ['access-denied', 'session-expired', 'stale-revision', 'environment-changed', 'storage-unavailable']
    && !in_array('larena-storage::admin.section.document_editor.page.reasons.access-denied', $named['words']['reasons'], true)
    && array_keys($named['words']['save_reasons']) === ['access-denied', 'session-expired', 'stale-revision', 'storage-unavailable']
    && str_starts_with($named['words']['save_reasons']['stale-revision'], 'Изменения не сохранены'),
    'the page names the record\'s page and its words for the script', $named);
$author = $withEditor->editorNode($onSite, ['save' => true, 'publish' => false], $base, $recordPage);
documentEditorExpect($settingsOf($author) === ['history' => []] && $namedOf($author)['settings'] === ['history' => []],
    'a reader who may not publish gets history only', $settingsOf($author));
$siteless = $withEditor->editorNode($bound, ['save' => true, 'publish' => true], $base, $recordPage);
documentEditorExpect($settingsOf($siteless) === ['history' => []], 'a record without a site has no publish, whatever the rights say', $settingsOf($siteless));
// Without a place that shows the history there is no «История», and a page with neither button says nothing of the page.
$alone = $withEditor->editorNode($onSite, ['save' => true, 'publish' => true], $base);
documentEditorExpect($settingsOf($alone) === ['publish' => ['note' => $note]] && $namedOf($alone)['history_url'] === null, 'no history without the record\'s page', $settingsOf($alone));
documentEditorExpect($node instanceof AdminSfElement && !array_key_exists('page-settings', $node->props) && !array_key_exists('data-larena-document-page', $node->host),
    'a page with neither button gives no page settings');
foreach ([$publisher, $author, $siteless, $alone] as $one) {
    documentEditorExpect(array_diff(array_keys((array) $settingsOf($one)), ['publish', 'history']) === [], 'only publish and history are given', $settingsOf($one));
}
// The page itself: the editor's rights are the port's own, so the admin who may not publish here gets history, on the record's page.
documentEditorExpect(str_contains($html, 'data-larena-document-page="') && str_contains($html, 'data-sf-settings') && str_contains($html, '"page-settings":{"history":{}}')
    && !str_contains($html, '"publish"'), 'the page draws the editor with its page settings', ['html' => $html]);
$readOnly = $withEditor->editorNode($bound, ['save' => false, 'publish' => false], $base);
documentEditorExpect($node instanceof AdminSfElement && $readOnly instanceof AdminSfElement
    && json_decode($node->host['data-larena-document-rights'], true)['save'] === true
    && json_decode($readOnly->host['data-larena-document-rights'], true)['save'] === false, 'the editor is told when the reader may not save');

// 8. No file is taken for a record of an archived space (larena-specs: an archived scope takes no write). The rule is
// asked before the file is accepted, by both ways a file reaches a record — the editor's picture and a file field of
// the record card — so no file is kept that the record could not name; in a live space both work as before. The rule
// itself (SitePageSpaces::whyNotWritable()) is ArchivedSpaceWritesTest's; here it is what the two ways are given.
$space = new DocumentEditorSpaceRule();
$rule = new Larena\Storage\Runtime\RecordWriteRules($space->why(...));
$pagesSchema = $workbench->readStructure($scope, 'workbench.pages', $editor)->schema->schemaId;
$guarded = new StorageDocumentEditorController(new StorageDocumentEditor($gateway, $workbench, new DatabaseDocumentPorts($connection, $workbench, $publication, $rights), $rights,
    null, null, ['ru', 'en'], $files, $authorizer, $scopes, $resources, $rule), new DocumentEditorConfig(), $words, $pages);
$uploadTo = static function (UploadedFile $file) use ($guarded, $record, $editor): array {
    $request = Request::create('https://larena.test/admin/x/media', 'POST', [], [], ['file' => $file]);
    $request->attributes->set('larena_access_actor', $editor);

    return json_decode((string) $guarded->media($request, 'workbench.pages', $record->recordId, 'body')->getContent(), true);
};
$kept = static fn (): array => [$connection->table('larena_files')->count(), count($blobs->disk->files), count($resources->bound)];
$before = $kept();
$space->archived = true;
$refused = $uploadTo($file('hero.png', (string) $png));
documentEditorExpect($refused['answer'] === 'refused' && $refused['reason'] === 'access-denied'
    && $refused['data']['diagnostics'][0]['code'] === SitePageSpaces::ARCHIVED, 'the editor took a picture for a page of an archived space', $refused);
documentEditorExpect($kept() === $before, 'a picture refused for an archived space was kept', $kept());
documentEditorExpect($space->asked === [[$pagesSchema, [$record->recordId]]], 'the editor did not ask the rule for the record', $space->asked);
$space->archived = false;
$taken = $uploadTo($file('hero.png', (string) $png));
documentEditorExpect($taken['answer'] === 'applied' && $kept()[0] === $before[0] + 1, 'the editor takes no picture for a page of a live space', $taken);

// The record card's file field: the panel opens the record, then hands the file over.
$workbench->createStructure($scope, ['structure_id' => 'workbench.scans', 'label' => 'Scans', 'fields' => [
    publishedSiteViewField('title', 10, 'string', 'public', ['max_length' => 200]),
    publishedSiteViewField('scan', 20, 'file', 'admin'),
]], $editor);
$scan = $workbench->createRecord($scope, 'workbench.scans', ['title' => 'Scan'], $editor);
$scansSchema = $workbench->readStructure($scope, 'workbench.scans', $editor)->schema->schemaId;
$cardGateway = new class ($scope) implements StorageWorkbenchGateway {
    public function __construct(private string $scope) {}

    public function snapshot(string $actor, ?string $requestedScope, array $query = []): array
    {
        return ['status' => 'ok', 'scope_ref' => $this->scope, 'permissions' => ['record.update' => true],
            'selected_structure' => ['structure_id' => $query['structure_id'] ?? null, 'label' => 'Scans', 'archived' => false]];
    }

    public function dispatch(string $actor, ?string $requestedScope, string $action, array $payload): array
    {
        return ['status' => 'unavailable'];
    }
};
$card = new StoragePropertyViewPort($cardGateway, $workbench, new AdminRecordLayoutStore(ViewSettings::on($connection)),
    fileStore: new StoragePropertyViewFileStore($files, $capsule->getDatabaseManager(), $authorizer, $scopes, $resources), rules: $rule);
$attach = static fn (): array => $card->raise($editor, $scope, 'field.upload', ['collection' => 'workbench.scans', 'record_id' => $scan->recordId,
    'field' => 'scan', 'file' => $file('scan.png', (string) $png)]);
$before = $kept();
$space->archived = true;
$space->forget();
$refused = $attach();
documentEditorExpect($refused['answer'] !== 'applied' && !isset($refused['file']), 'the record card took a file for a record of an archived space', $refused);
documentEditorExpect($kept() === $before, 'a file refused for an archived space was kept', $kept());
// The words a person reads for the refusal, in both languages: what happened and who restores the space.
foreach (['ru' => ['Пространство в архиве', 'администратор сайта'], 'en' => ['The space is archived', 'site administrator']] as $language => $parts) {
    $said = (require __DIR__ . '/../../resources/lang/' . $language . '/admin.php')['site_pages']['refusals'][SitePageSpaces::ARCHIVED] ?? null;
    documentEditorExpect(is_string($said) && str_contains($said, $parts[0]) && str_contains($said, $parts[1]), 'the refusal of an archived space has no words in ' . $language);
}
documentEditorExpect($space->asked === [[$scansSchema, [$scan->recordId]]], 'the record card did not ask the rule for the record', $space->asked);
$space->archived = false;
$taken = $attach();
documentEditorExpect($taken['answer'] === 'applied' && is_string($taken['file']['value'] ?? null) && $kept()[0] === $before[0] + 1
    && $connection->table('larena_files')->where('logical_ref', $taken['file']['value'])->value('visibility') === 'private',
    'the record card takes no file for a record of a live space', $taken);


// «История» opens the record's page, which reads the history under storage.workbench.record.history: a reader that read
// refuses is offered no «История» (the page gives the editor no record's page for them).
documentEditorExpect($editorService->historyShown($editor, $bound['binding']) && $editorService->historyShown($reader, $bound['binding'])
    && !$editorService->historyShown($stranger, $bound['binding']), 'the history is offered to whom the record\'s page shows it');
// The record card and the record's page lead to the editor whoever may save the page, and nobody else: a reader opens the
// record without the link.
$section = (new ReflectionClass(Larena\Storage\Admin\Http\Controllers\StorageSectionController::class))->newInstanceWithoutConstructor();
$holder = new Container();
$holder->instance(StorageDocumentEditor::class, $editorService);
foreach (['container' => $holder, 'config' => new DocumentEditorConfig(), 'translator' => $words] as $name => $given) {
    (new ReflectionProperty($section, $name))->setValue($section, $given);
}
$linksFor = static function (string $actor) use ($section, $record): array {
    $request = Request::create('https://larena.test/admin/storage/workbench.pages');
    $request->attributes->set('larena_access_actor', $actor);

    return (new ReflectionMethod($section, 'documentEditorLinks'))->invoke($section, $request, 'workbench.pages', $record->recordId,
        [['key' => 'title', 'type' => 'string'], ['key' => 'body', 'type' => 'composition', 'label' => 'Body']]);
};
documentEditorExpect(array_column($linksFor($editor), 'href') === [$base], 'the editor of the page has no link to it', $linksFor($editor));
documentEditorExpect($linksFor($reader) === [] && $linksFor($stranger) === [], 'a person who may not change the page is led to its editor', $linksFor($reader));
// 9. A picture of a page of a space (T-041, the author of В1): kept for the page's innermost space, protected, never
// public; a person who may save the page and upload files (the right a space's author holds) adds it there, and only
// there — on a page in no space the same person still needs filesystem.file.attach. The editor's address answers a
// file of a space the page lies in, and not-found for a file of another space.
$uploader = new class ($editor) implements ActorOperationAuthorizer {
    public function __construct(private string $editor) {}

    public function assertAllowed(string $actor, string $operation): void
    {
        if ($actor !== $this->editor || $operation !== StorageDocumentEditor::UPLOAD) {
            throw new RuntimeException('denied');
        }
    }
};
$inSpace = 'space:' . $record->recordId;
$spacesAsked = [];
// Where the editor holds the right to upload: the spaces of the node grants whose role holds it (access's area).
$uploadsIn = static fn (string ...$spaces): Closure => static fn (string $actor): AdminArea => AdminArea::nodes($actor, $actor !== $editor ? []
    : array_map(static fn (string $space): AdminAreaRoot => new AdminAreaRoot($space, 'plane-' . $space, 'node-' . $space, '/', 'space_author', $space, '/'), $spaces));
$spaced = static function (array $path, ?Closure $area = null) use ($gateway, $workbench, $connection, $publication, $rights, $files, $uploader, $scopes, $resources, $words, $pages, $uploadsIn, $inSpace, &$spacesAsked): StorageDocumentEditorController {
    return new StorageDocumentEditorController(new StorageDocumentEditor($gateway, $workbench, new DatabaseDocumentPorts($connection, $workbench, $publication, $rights), $rights,
        null, null, ['ru', 'en'], $files, $uploader, $scopes, $resources, null,
        static function (string $schema, string $recordId) use ($path, &$spacesAsked): array {
            $spacesAsked[] = [$schema, $recordId];

            return $path;
        }, $area ?? $uploadsIn($inSpace)), new DocumentEditorConfig(), $words, $pages);
};
$send = static function (StorageDocumentEditorController $to, ?string $actor, UploadedFile|array $what) use ($record): array {
    $request = $what instanceof UploadedFile
        ? Request::create('https://larena.test/admin/x/media', 'POST', [], [], ['file' => $what])
        : Request::create('https://larena.test/admin/x/media', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($what));
    if ($actor !== null) {
        $request->attributes->set('larena_access_actor', $actor);
    }

    return json_decode((string) $to->media($request, 'workbench.pages', $record->recordId, 'body')->getContent(), true);
};
$before = $connection->table('larena_files')->count();
$outside = $send($spaced([]), $editor, $file('hero.png', (string) $png));
documentEditorExpect($outside['answer'] === 'refused' && $outside['reason'] === 'access-denied' && $connection->table('larena_files')->count() === $before,
    'the right to upload files added a picture to a page in no space', $outside);
documentEditorExpect($spacesAsked === [[$pagesSchema, $record->recordId]], 'the editor did not ask the page\'s spaces', $spacesAsked);
$editorOfSpace = $spaced([$inSpace, 'space:record-' . str_repeat('a', 32)]);
$inside = $send($editorOfSpace, $editor, $file('hero.png', (string) $png));
documentEditorExpect($inside['answer'] === 'applied' && preg_match('/\Amedia:[0-9a-f-]{36}\z/', $inside['data']['ref']) === 1
    && str_starts_with($inside['data']['url'], 'https://larena.test/media/'), 'a picture of a page of a space is not kept', $inside);
$kept = (array) $connection->table('larena_files')->where('logical_ref', substr($inside['data']['ref'], 6))->first(['visibility', 'access_scope_ref']);
documentEditorExpect($kept === ['visibility' => 'protected', 'access_scope_ref' => $inSpace]
    && $resources->bound['filesystem.logical_file:' . substr($inside['data']['ref'], 6)] === 'site:main', 'the picture is not kept for the page\'s innermost space', $kept);
documentEditorExpect($send($editorOfSpace, $reader, $file('hero.png', (string) $png))['reason'] === 'access-denied', 'a reader of a space uploads nothing');
// The right to upload counts in the page's space only (security review of T-041): the author of space A, who may save
// this page of space B but holds the right to upload in A alone, adds nothing to it; nor does anyone without the area.
$before = $connection->table('larena_files')->count();
$elsewhere = $send($spaced([$inSpace], $uploadsIn('space:record-' . str_repeat('c', 32))), $editor, $file('hero.png', (string) $png));
documentEditorExpect($elsewhere['answer'] === 'refused' && $elsewhere['reason'] === 'access-denied' && $connection->table('larena_files')->count() === $before,
    'the right to upload held in another space added a picture to a page of this space', $elsewhere);
$noArea = $send($spaced([$inSpace], static fn (string $actor): mixed => throw new RuntimeException('access is down')), $editor, $file('hero.png', (string) $png));
documentEditorExpect($noArea['reason'] === 'access-denied' && $connection->table('larena_files')->count() === $before,
    'a picture was taken without the area of the right to upload', $noArea);
// The area of the right as the provider reads it from access's node grants (uploadRoots()): the roots that hold the
// right are kept before the area folds them. A reader on the space's node and an author with the right on a node below
// it, or the two roles on one node: the author's node stays, and the author adds the picture.
$grantsOf = static fn (array $roots, array $holders): \Larena\Access\Contracts\NodeGrantReader => new class ($roots, $holders) implements \Larena\Access\Contracts\NodeGrantReader {
    /** @param list<AdminAreaRoot> $roots @param list<string> $holders */
    public function __construct(private array $roots, private array $holders) {}

    public function grantsForNode(string $nodeId, bool $includeArchived = false): array { return []; }

    public function roleCodesForSubject(string $subjectRef): array { return array_values(array_unique(array_map(static fn (AdminAreaRoot $root): string => $root->roleCode, $this->roots))); }

    public function allowsThroughNodeGrants(string $subjectRef, string $operation): bool { return $operation === StorageDocumentEditor::UPLOAD; }

    public function sourcesForSubject(string $subjectRef, ?string $operation = null): array
    {
        return array_values(array_map(static fn (AdminAreaRoot $root): \Larena\Access\ValueObjects\NodeGrantSource => new \Larena\Access\ValueObjects\NodeGrantSource(
            \Larena\Access\ValueObjects\NodeGrantSource::KIND_PLANE_NODE_GRANT, $root->planeId, $root->nodeId, $root->membershipPath, $root->roleCode, true, 'allow'),
            array_filter($this->roots, fn (AdminAreaRoot $root): bool => $operation === null || in_array($root->roleCode, $this->holders, true))));
    }

    public function subjectsThroughNodeGrants(string $operation, ?string $target = null, int $limit = 200): array { return []; }

    public function holdersThroughNodeGrants(string $operation, ?string $target = null, int $limit = 200): array { return ['subjects' => [], 'complete' => true]; }

    public function adminAreaRootsFor(string $subjectRef): array { return $this->roots; }
};
$grantRoot = static fn (string $path, string $role): AdminAreaRoot => new AdminAreaRoot($inSpace, 'plane-space', 'node' . str_replace('/', '-', $path), $path, $role, $inSpace, $path);
foreach ([
    'a reader on the space\'s node and an author below it' => [$grantRoot('/docs', 'reader'), $grantRoot('/docs/open', 'space_author')],
    'a reader and an author on one node' => [$grantRoot('/docs', 'reader'), $grantRoot('/docs', 'space_author')],
] as $grants => $roots) {
    $area = static fn (string $actor): AdminArea => \Larena\Storage\Providers\StorageServiceProvider::uploadRoots($actor, $grantsOf($roots, ['space_author']));
    $granted = $send($spaced([$inSpace], $area), $editor, $file('hero.png', (string) $png));
    documentEditorExpect($granted['answer'] === 'applied', 'the author with the right to upload added no picture: ' . $grants, $granted);
}
documentEditorExpect(\Larena\Storage\Providers\StorageServiceProvider::uploadRoots($editor, $grantsOf([$grantRoot('/docs', 'reader')], ['space_author']))->isEmpty(),
    'a reader\'s node counted as the right to upload');
// A grant on a space is a grant on its subtree: the author of the outer space adds a picture to a page of a space inside
// theirs, kept for the inner one.
$outer = 'space:record-' . str_repeat('d', 32);
$nested = $send($spaced([$inSpace, $outer], $uploadsIn($outer)), $editor, $file('hero.png', (string) $png));
documentEditorExpect($nested['answer'] === 'applied'
    && $connection->table('larena_files')->where('logical_ref', substr((string) ($nested['data']['ref'] ?? ''), 6))->value('access_scope_ref') === $inSpace,
    'the author of the outer space added no picture to a page of a space nested in theirs', $nested);
// The address: the space's own picture, the site's public one; a picture kept for another space is not-found.
documentEditorExpect($send($editorOfSpace, $reader, ['ref' => $inside['data']['ref']]) === ['answer' => 'applied', 'data' => ['ref' => $inside['data']['ref'], 'url' => $inside['data']['url']]],
    'the address of the space\'s picture is not given');
documentEditorExpect($send($editorOfSpace, $reader, ['ref' => $picture['data']['ref']])['answer'] === 'applied', 'the address of a public picture is not given');
$theirs = $upload($editor, $file('theirs.png', (string) $png));
$files->protectFor(substr($theirs['data']['ref'], 6), 'space:record-' . str_repeat('b', 32));
documentEditorExpect($send($editorOfSpace, $reader, ['ref' => $theirs['data']['ref']])['reason'] === 'not-found', 'a picture of another space is given');
documentEditorExpect($send($spaced([]), $reader, ['ref' => $inside['data']['ref']])['reason'] === 'not-found', 'a picture of a space is given on a page outside it');

// 10. How much the picture route takes (security review of T-041: an author could fill the disk). Past the person's
// uploads a minute the picture is answered unavailable with the wait, HTTP 429 storage_document_media_rate_limited; past
// the bytes a space may keep it is refused too-large, HTTP 413 storage_document_media_quota_exceeded; nothing is kept.
$limited = static function (DocumentMediaLimits $limits) use ($gateway, $workbench, $connection, $publication, $rights, $files, $uploader, $scopes, $resources, $words, $pages, $inSpace, $uploadsIn): StorageDocumentEditorController {
    return new StorageDocumentEditorController(new StorageDocumentEditor($gateway, $workbench, new DatabaseDocumentPorts($connection, $workbench, $publication, $rights), $rights,
        null, null, ['ru', 'en'], $files, $uploader, $scopes, $resources, null,
        static fn (string $schema, string $recordId): array => [$inSpace], $uploadsIn($inSpace), $limits), new DocumentEditorConfig(), $words, $pages);
};
$post = static function (StorageDocumentEditorController $to, string $actor, UploadedFile $what) use ($record): array {
    $request = Request::create('https://larena.test/admin/x/media', 'POST', [], [], ['file' => $what]);
    $request->attributes->set('larena_access_actor', $actor);
    $response = $to->media($request, 'workbench.pages', $record->recordId, 'body');

    return [$response->getStatusCode(), json_decode((string) $response->getContent(), true), $response->headers->get('Retry-After')];
};
$spaceBytes = static fn (string $space): int => (int) $connection->table('larena_files')->where('access_scope_ref', $space)->sum('size_bytes');
$limiter = new \Illuminate\Cache\RateLimiter(new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore()));
$twoAMinute = $limited(new DocumentMediaLimits($limiter, $spaceBytes, 2, 0));
$before = $connection->table('larena_files')->count();
[$firstStatus, $first] = $post($twoAMinute, $editor, $file('one.png', (string) $png));
[$secondStatus, $second] = $post($twoAMinute, $editor, $file('two.png', (string) $png));
documentEditorExpect($firstStatus === 200 && $first['answer'] === 'applied' && $secondStatus === 200 && $second['answer'] === 'applied'
    && $connection->table('larena_files')->count() === $before + 2, 'an upload within the limits was not taken', [$first, $second]);
[$thirdStatus, $third, $retry] = $post($twoAMinute, $editor, $file('three.png', (string) $png));
documentEditorExpect($thirdStatus === 429 && $third['answer'] === 'unavailable' && $third['reason'] === 'storage-unavailable'
    && is_int($third['retry_after'] ?? null) && $third['retry_after'] >= 1 && $retry === (string) $third['retry_after']
    && ($third['data']['diagnostics'][0]['code'] ?? null) === DocumentMediaLimits::RATE_LIMITED
    && $connection->table('larena_files')->count() === $before + 2, 'an upload past the uploads a minute was taken', [$thirdStatus, $third]);
// Another person is counted apart: the editor's uploads do not stop theirs.
$shared = new DocumentMediaLimits($limiter, $spaceBytes, 2, 0);
documentEditorExpect($shared->throttled($editor) !== null && $shared->throttled('user:another-person') === null,
    'one person\'s uploads limited another');
// The quota: the space keeps what it holds and one picture more, not two.
$held = $spaceBytes($inSpace);
$pngBytes = strlen((string) $png);
$quota = $limited(new DocumentMediaLimits(null, $spaceBytes, 0, $held + $pngBytes));
[$fitsStatus, $fits] = $post($quota, $editor, $file('fits.png', (string) $png));
documentEditorExpect($fitsStatus === 200 && $fits['answer'] === 'applied' && $spaceBytes($inSpace) === $held + $pngBytes,
    'a picture within the space\'s quota was not taken', $fits);
$before = $connection->table('larena_files')->count();
[$overStatus, $over] = $post($quota, $editor, $file('over.png', (string) $png));
documentEditorExpect($overStatus === 413 && $over['answer'] === 'refused' && $over['reason'] === 'too-large'
    && ($over['data']['diagnostics'][0]['code'] ?? null) === DocumentMediaLimits::QUOTA_EXCEEDED
    && $connection->table('larena_files')->count() === $before, 'a picture past the space\'s quota was taken', [$overStatus, $over]);
// A file in the trash still lies on the disk: deleting does not make room.
$files->delete(substr($fits['data']['ref'], 6));
documentEditorExpect($post($quota, $editor, $file('again.png', (string) $png))[0] === 413, 'a file in the trash made room in the space\'s quota');
// From the configuration: the defaults, and a limit of 0 off.
$defaults = DocumentMediaLimits::fromConfig(null, null, null);
documentEditorExpect($defaults->throttled($editor) === null && !$defaults->overQuota($inSpace, PHP_INT_MAX), 'limits without a limiter or the space\'s bytes stopped an upload');
documentEditorExpect((require __DIR__ . '/../../config/larena-admin-storage.php')['storage_section']['document_media']
    === ['uploads_per_minute' => DocumentMediaLimits::UPLOADS_PER_MINUTE, 'space_quota_bytes' => DocumentMediaLimits::SPACE_QUOTA_BYTES],
    'the configuration\'s limits of the picture route are not the defaults');

echo "StorageDocumentEditorTest passed: load, save, conflict, read-only, session-expired, pictures through the safe file service, the page, no file for an archived space, the editor's page buttons, pictures of a space, the picture route's limits.\n";
