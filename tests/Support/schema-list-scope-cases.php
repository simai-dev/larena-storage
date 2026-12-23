<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Core\Enums\ScopeKind;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Setting\Persistence\DatabaseSettingValueRepository;
use Larena\Setting\Persistence\DatabaseViewSettingsStore;
use Larena\Setting\Runtime\PersistentSettingRuntime;
use Larena\Setting\ViewConfig\ViewConfigStore;
use Larena\Storage\Admin\DataviewListPreferences;
use Larena\Storage\Admin\StorageReferenceLabelResolver;
use Larena\Storage\Admin\StorageSchemaDataviewPort;
use Larena\Storage\Admin\StorageSchemaRecords;
use Larena\Storage\Admin\StorageSchemaScreens;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Sites\SchemaSites;
use Larena\Storage\Sites\WorkingSites;
use Larena\Storage\View\StorageViewDdl;

require_once __DIR__ . '/storage-view-fixture.php';

/**
 * The scope a page names to the list of a schema a package declares, over core's own registry of scopes: the views, the
 * columns and the view state of a site are read and written under that site's exact name, by a person who works in it.
 * Run by StorageSchemaListScopeTest (SQLite) and StorageSchemaListScopeMySqlTest.
 *
 * @return array<string, int> each name, and how many lists' views the database itself finds under it
 */
function schemaListScopeCases(Connection $connection, StorageViewDdl $ddl): array
{
    $admin = 'user:admin_identity:1';
    $keeper = 'user:admin_identity:2';
    $schemaId = 'registration.client';
    storageViewInstall($connection);
    $core = dirname((string) (new ReflectionClass(DatabaseScopeRegistry::class))->getFileName(), 3) . '/database/migrations/platform';
    foreach (['/2026_09_24_000001_create_larena_core_scopes_table.php', '/2026_10_12_000004_add_legacy_ref_to_larena_core_scopes_table.php',
        '/2026_12_01_000001_add_space_reading_to_larena_core_scopes_table.php'] as $file) {
        (require $core . $file)->up();
    }
    Schema::create('larena_setting_values', static function (Blueprint $table): void {
        $table->id();
        $table->string('setting_namespace', 120);
        $table->string('setting_key', 160);
        $table->string('scope', 32);
        $table->string('scope_id', 120);
        $table->json('value');
        $table->unsignedBigInteger('revision')->default(1);
        $table->timestamps();
        $table->unique(['setting_namespace', 'setting_key', 'scope', 'scope_id'], 'larena_setting_values_identity_unique');
    });
    DatabaseViewSettingsStore::createSchema($connection->getSchemaBuilder());

    // «Main» keeps an older name beside its own, «Own» has its own alone.
    $scopes = new DatabaseScopeRegistry($connection);
    $scopes->siteForLegacyRef('scope:main', $admin, ScopeRef::parse('site:main'));
    $scopes->create(ScopeRef::parse('site:own'), 'Own', $admin);
    $scopes->create(ScopeRef::parse('organization:main'), 'Organization', $admin);

    $works = new class($admin) implements WorkingSites {
        /** @var list<string> where the keeper works */
        public array $sites = ['scope:main', 'site:own'];

        public function __construct(private string $admin)
        {
        }

        public function worksIn(string $subjectRef, string $siteRef): bool
        {
            return $subjectRef === $this->admin || in_array($siteRef, $this->sites, true);
        }

        public function worksInEverySite(string $subjectRef): bool
        {
            return $subjectRef === $this->admin;
        }
    };
    $sites = new SchemaSites(
        $connection,
        $works,
        static fn (string $scope): ?string => $scopes->resolve($scope)?->dataRef(),
        static fn (): array => array_map(static fn ($site): string => $site->dataRef(), $scopes->list(ScopeKind::Site, true)),
    );

    $access = new class implements ActorOperationAuthorizer {
        public function assertAllowed(string $actor, string $operation): void
        {
        }
    };
    $translator = new class implements Translator {
        public function get($key, array $replace = [], $locale = null)
        {
            return $key;
        }

        public function choice($key, $number, array $replace = [], $locale = null)
        {
            return $key;
        }

        public function getLocale()
        {
            return 'en';
        }

        public function setLocale($locale)
        {
        }
    };
    $exceptions = new class implements ExceptionHandler {
        /** @var list<string> */
        public array $reported = [];

        public function report(Throwable $e)
        {
            $this->reported[] = $e->getMessage();
        }

        public function shouldReport(Throwable $e)
        {
            return true;
        }

        public function render($request, Throwable $e)
        {
            throw $e;
        }

        public function renderForConsole($output, Throwable $e)
        {
        }
    };

    $runtime = storageViewRuntime($connection, $ddl, $admin, 'scope:main', readers: [$keeper]);
    $schema = $runtime['storage']->registerSchemaVersion(['schema_id' => $schemaId, 'owner_package' => 'larena/registration', 'fields' => [
        ['key' => 'name', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'admin', 'constraints' => []]]], null, $admin)->ref;
    $runtime['storage']->create('client:1', $schema, ['name' => 'Client'], $admin);
    $screens = new StorageSchemaScreens();
    $screens->register(['schema_id' => $schemaId, 'label' => 'Clients', 'fields' => ['name' => 'Name']]);
    $search = new DatabaseStorageRecordSearch($connection, PropertyTypeRegistry::builtIns(), $access, $runtime['storage'], $runtime['views']);
    $records = new StorageSchemaRecords($screens, $runtime['storage'], $search, $access, $translator);
    $values = new DatabaseSettingValueRepository($connection);
    $lists = new DataviewListPreferences($access, $runtime['workbench'], new PersistentSettingRuntime($values, $connection), $values, ViewConfigStore::on($connection), $records);
    $labels = (new ReflectionClass(StorageReferenceLabelResolver::class))->newInstanceWithoutConstructor();
    $port = new StorageSchemaDataviewPort($records, $lists, $labels, $translator, $exceptions, $sites, $scopes);
    $raise = static fn (string $who, string $scope, string $intent, array $payload): array => $port->raise($who, $scope, $schemaId, $intent, $payload);
    $kept = static fn (): string => (string) json_encode([$connection->table('larena_view_settings')->orderBy('id')->get()->all(), $connection->table('larena_setting_values')->orderBy('id')->get()->all()]);
    $query = ['sequence' => 7, 'query' => ['page' => 1, 'per_page' => 20]];
    $layout = static fn (string $width): array => ['columnSettings' => ['name' => ['width' => $width]], 'base_revision' => 0];

    // What «Main» keeps under each of its two names: a view for everyone, the keeper's own view, the columns of both, the
    // keeper's view state.
    $made = [];
    foreach (['site:main', 'scope:main'] as $name) {
        $shared = $raise($admin, $name, 'view.save_shared', ['key' => 'ours', 'label' => 'Theirs for all', 'query' => ['per_page' => 20]]);
        $personal = $raise($keeper, $name, 'view.save', ['key' => 'mine', 'label' => 'Theirs of the keeper', 'query' => ['per_page' => 20]]);
        storageViewExpect($shared['answer'] === 'applied' && $personal['answer'] === 'applied', $name . ' keeps its views: ' . json_encode([$shared, $personal, $exceptions->reported]));
        foreach ([[$admin, 'settings.save_shared', $layout('321px') + ['target' => 'shared']], [$keeper, 'settings.save_personal', $layout('322px')],
            [$keeper, 'preferences.save', ['preferences' => ['page_size' => 50], 'base_revision' => 0]]] as [$who, $intent, $payload]) {
            $said = $raise($who, $name, $intent, $payload);
            storageViewExpect($said['answer'] === 'applied', $name . ' ' . $intent . ': ' . json_encode($said));
        }
        $made[$name] = [(string) $shared['key'], (string) $personal['key']];
    }
    $works->sites = ['site:own'];
    $before = $kept();

    $asked = static fn (string $view): array => [
        'query.change' => $query,
        'view.open' => ['key' => $view],
        'view.save' => ['key' => 'new', 'label' => 'New', 'query' => ['per_page' => 20]],
        'view.save_shared' => ['key' => 'new', 'label' => 'New', 'query' => ['per_page' => 20]],
        'view.delete' => ['key' => $view],
        'view.reset' => ['key' => $view, 'level' => 'personal'],
        'settings.save_personal' => $layout('300px'),
        'settings.save_shared' => $layout('300px') + ['target' => 'shared'],
        'preferences.save' => ['preferences' => ['page_size' => 10], 'base_revision' => 0],
    ];
    // Another writing of a site's name, a name core does not know, and what is no site: nobody's, one's own site among them.
    $others = ['site:MAIN', 'Site:main', 'site:main ', ' site:main', "site:main\n", 'SITE:MAIN', 'scope:MAIN', 'Scope:main', 'scope:main ', "scope:main\n",
        'site::main', 'site:main:', 'site:mаin', 'site:OWN', 'site:own ', "site:own\n", 'scope:SITE', 'scope:site ', 'scope:nowhere', 'site:nowhere', 'main', ''];
    $refused = static function (string $who, string $name) use ($raise, $asked, $made, $kept, $before): void {
        foreach (array_merge(...array_values($made)) as $view) {
            foreach ($asked($view) as $intent => $payload) {
                $said = $raise($who, $name, $intent, $payload);
                $case = $who . ' ' . json_encode($name) . ' ' . $intent;
                storageViewExpect($said === ['answer' => 'refused', 'reason' => 'access_denied'] + ($intent === 'query.change' ? ['sequence' => 7] : []), $case . ': ' . json_encode($said));
                storageViewExpect($kept() === $before, $case . ' writes nothing');
            }
        }
    };
    foreach ($others as $name) {
        $refused($keeper, $name);
        $refused($admin, $name);
    }
    // The site by its own names, for a person who works in another, and a scope that is no site.
    foreach (['site:main', 'scope:main', 'organization:main'] as $name) {
        $refused($keeper, $name);
    }

    // One's own site, and the packages' page name: their own views, none of «Main».
    foreach (['site:own', StorageSchemaScreens::PAGE_SCOPE] as $name) {
        $first = $raise($keeper, $name, 'query.change', $query);
        storageViewExpect($first['answer'] === 'applied' && $first['data']['total'] === 1 && $first['data']['saved_views'] === [], $name . ' has no view yet: ' . json_encode($first));
        storageViewExpect(preg_match('/32[12]px/', (string) json_encode($first)) === 0, $name . ' has no column of another site');
        foreach (['view.save', 'settings.save_personal', 'preferences.save'] as $intent) {
            $said = $raise($keeper, $name, $intent, $asked('new')[$intent]);
            storageViewExpect($said['answer'] === 'applied', $name . ' ' . $intent . ': ' . json_encode($said));
        }
        storageViewExpect(array_column($raise($keeper, $name, 'query.change', $query)['data']['saved_views'], 'label') === ['New'], $name . ' lists its own view');
    }
    // One who works in every site reads what «Main» kept, unchanged.
    foreach (array_keys($made) as $name) {
        storageViewExpect(array_column($raise($admin, $name, 'query.change', $query)['data']['saved_views'], 'label') === ['Theirs for all'], $name . ' keeps its view for everyone');
    }

    $found = [];
    foreach (['site:main', ...$others] as $name) {
        $found[$name] = $connection->table('larena_view_settings')->where('placement', DataviewListPreferences::listOf($name, $schemaId))->count();
    }

    return $found;
}
