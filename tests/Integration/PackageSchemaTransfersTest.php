<?php

declare(strict_types=1);

use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Events\Dispatcher;
use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\PackageSchemas\PackageSchemaTransfers;
use Larena\Storage\Providers\StorageServiceProvider;
use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\Runtime\VersionedStorage;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\EventDispatcher\EventDispatcher;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * The command a package transfers its records into its schema by (PackageSchemaTransfers), through a console application
 * with Laravel's command events:
 * 1. The declaration: the same again changes nothing; another command or package for the schema, a people's storage, a
 *    worker or the scheduler, and a name that is not full are refused.
 * 2. An import of a record without its `required_on_create` value is written while the named command is the outermost one
 *    (by a shortened name too: the full one is what counts), into the package's own schema. It is refused from another
 *    command, from the named one called inside another, outside the console, outside any command and after the command
 *    ended, also by an exception.
 */
$expect = versionedStorageFixtureExpect(...);
$path = versionedStorageFixtureTempPath('larena-storage-package-transfers-');
try {
    // 1. The declaration.
    $transfers = new PackageSchemaTransfers();
    $transfers->declare('larena/example', 'example.client', 'example:clients:transfer');
    $transfers->declare('larena/example', 'example.client', 'example:clients:transfer');
    foreach ([
        ['larena/example', 'example.client', 'example:clients:other'], ['larena/other', 'example.client', 'example:clients:transfer'],
        ['larena/storage', 'example.own', 'example:clients:transfer'], ['larena/example', 'workbench.people', 'example:clients:transfer'],
        ['example', 'example.own', 'example:clients:transfer'], ['larena/example', 'Example', 'example:clients:transfer'],
        ...array_map(static fn (string $command): array => ['larena/example', 'example.own', $command], ['queue:work', 'queue:listen', 'schedule:run', 'schedule:work', 'horizon',
            'horizon:work', 'octane:start', 'larena:queue-work', 'larena:scheduler-tick', 'transfer', '', 'example:clients:transfer --all', "example:clients:transfer\n", 'example:*']),
    ] as $declaration) {
        try {
            $transfers->declare(...$declaration);
        } catch (InvalidArgumentException|StorageRejected) {
            continue;
        }
        throw new RuntimeException('a declaration was taken: ' . json_encode($declaration));
    }

    // 2. The writes.
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    $process = new class {
        public bool $console = true;
    };
    $container = new Container();
    $container->instance(PackageSchemaTransfers::class, $transfers);
    $app = versionedStorageTransfersApplication($container, $process);
    $rules = StorageServiceProvider::recordWriteRules($app);
    // The provider's own answer; the places of a site's spaces are not what this test is about.
    $storage = new VersionedStorage($connection, PropertyTypeRegistry::builtIns(), new VersionedStorageFixtureAuthorizer(),
        new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]), rules: new RecordWriteRules(null, $rules->transfers(...)));
    $schemas = [];
    foreach (['example.client' => 'larena/example', 'example.unnamed' => 'larena/example', 'other.client' => 'larena/other'] as $schemaId => $owner) {
        $schemas[$schemaId] = $storage->registerSchemaVersion(['schema_id' => $schemaId, 'owner_package' => $owner, 'fields' => [
            ['key' => 'name', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => []],
            ['key' => 'email', 'type' => 'email', 'type_version' => 1, 'required' => false, 'visibility' => 'admin', 'constraints' => [], 'required_on_create' => true],
        ]], null, 'user:1')->ref;
    }
    // Named by a package that does not own it: the declaration holds for nothing.
    $transfers->declare('larena/example', 'other.client', 'example:clients:transfer');
    $number = 0;
    $import = static function (string $schemaId = 'example.client') use ($storage, $schemas, &$number): bool {
        try {
            $storage->importRecord('client:' . ++$number, $schemas[$schemaId], null, [['name' => 'No mail']], false, 'system:console');
        } catch (StorageValuesRejected $refused) {
            versionedStorageFixtureExpect(array_column($refused->violations, 'rule', 'field') === ['email' => RecordWriteRules::REQUIRED_ON_CREATE], 'refused by the rule');

            return false;
        }

        return true;
    };

    // Laravel's console, its Symfony events sent on as the framework's kernel sends them.
    $events = new Dispatcher($container);
    $transfers->watch($events);
    $symfony = new EventDispatcher();
    $symfony->addListener(ConsoleEvents::COMMAND, static function (ConsoleCommandEvent $event) use ($events): void {
        $events->dispatch(new CommandStarting($event->getCommand()?->getName() ?? '', $event->getInput(), $event->getOutput()));
    });
    $symfony->addListener(ConsoleEvents::TERMINATE, static function (ConsoleTerminateEvent $event) use ($events): void {
        $events->dispatch(new CommandFinished($event->getCommand()?->getName() ?? '', $event->getInput(), $event->getOutput(), $event->getExitCode()));
    });
    $artisan = new Artisan($container, $events, 'test');
    $artisan->setDispatcher($symfony);
    $does = static fn (): bool => $import();
    /** @var ArrayObject<int, bool> $said whether each import of the last command was written */
    $said = new ArrayObject();
    foreach (['example:clients:transfer', 'example:clients:other'] as $name) {
        $artisan->addCommand((new Command($name))->setCode(static function () use (&$does, $said): int {
            $said->append($does());

            return 0;
        }));
    }
    foreach (['queue:work', 'schedule:run', 'example:nightly'] as $name) {
        $artisan->addCommand((new Command($name))->setCode(static fn (): int => $artisan->call('example:clients:transfer')));
    }
    /** @return list<bool> */
    $run = static function (string $command) use ($artisan, $said): array {
        $said->exchangeArray([]);
        $artisan->run(new StringInput($command), new BufferedOutput());

        return $said->getArrayCopy();
    };

    $expect($import() === false, 'no command runs');
    $expect($run('example:clients:transfer') === [true], 'the named command transfers');
    $expect($import() === false, 'after the command nothing is a transfer');
    $expect($run('example:clients:other') === [false], 'another command of the package does not');
    // Symfony finds a command by a shortened name; the event has the full one.
    $expect($run('example:clients:t') === [true], 'the named command by a shortened name is the named command');
    $expect($run('queue:w') === [false], 'a worker by a shortened name is a worker');
    foreach (['queue:work', 'schedule:run', 'example:nightly'] as $outer) {
        $expect($run($outer) === [false], 'the named command inside ' . $outer . ' does not');
    }
    foreach (['example.unnamed', 'other.client'] as $schemaId) {
        $does = static fn (): bool => $import($schemaId);
        $expect($run('example:clients:transfer') === [false], 'a schema the command is not named for by its owner: ' . $schemaId);
    }
    $does = static function () use ($artisan, $import): bool {
        $artisan->call('list');

        return $import();
    };
    $expect($run('example:clients:transfer') === [true], 'a command the transfer calls does not end it');
    $does = static fn (): bool => $import();
    $process->console = false;
    $expect($run('example:clients:transfer') === [false], 'the command called by a request does not');
    $process->console = true;
    $does = static fn (): bool => throw new LogicException('stopped');
    try {
        $run('example:clients:transfer');
        throw new RuntimeException('the command did not stop');
    } catch (LogicException) {
    }
    $expect($import() === false, 'a command that stopped by an exception ended too');

    echo "Package schema transfers ok\n";
} finally {
    @unlink($path);
}

/** The application as StorageServiceProvider::recordWriteRules() asks it: is it the console, and the declarations. */
function versionedStorageTransfersApplication(Container $container, object $process): Application
{
    return new class ($container, $process) extends Container implements Application {
        public function __construct(Container $container, private readonly object $process)
        {
            $this->instance(PackageSchemaTransfers::class, $container->make(PackageSchemaTransfers::class));
        }

        public function runningInConsole() { return $this->process->console; }
        public function version() { return 'test'; }
        public function basePath($path = '') { return __DIR__; }
        public function bootstrapPath($path = '') { return __DIR__; }
        public function configPath($path = '') { return __DIR__; }
        public function databasePath($path = '') { return __DIR__; }
        public function langPath($path = '') { return __DIR__; }
        public function publicPath($path = '') { return __DIR__; }
        public function resourcePath($path = '') { return __DIR__; }
        public function storagePath($path = '') { return __DIR__; }
        public function environment(...$environments) { return $environments === [] ? 'testing' : in_array('testing', $environments, true); }
        public function runningUnitTests() { return true; }
        public function hasDebugModeEnabled() { return false; }
        public function maintenanceMode() { throw new LogicException('not_used'); }
        public function isDownForMaintenance() { return false; }
        public function registerConfiguredProviders() {}
        public function register($provider, $force = false) { throw new LogicException('not_used'); }
        public function registerDeferredProvider($provider, $service = null) {}
        public function resolveProvider($provider) { return new $provider($this); }
        public function boot() {}
        public function booting($callback) {}
        public function booted($callback) {}
        public function bootstrapWith(array $bootstrappers) {}
        public function getLocale() { return 'en'; }
        public function getNamespace() { return 'App\\'; }
        public function getProviders($provider) { return []; }
        public function hasBeenBootstrapped() { return true; }
        public function loadDeferredProviders() {}
        public function setLocale($locale) {}
        public function shouldSkipMiddleware() { return false; }
        public function terminating($callback) { return $this; }
        public function terminate() {}
    };
}
