<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Audit\Contracts\AuditEvent;
use Larena\Audit\Contracts\AuditEventDescriptor;
use Larena\Audit\Contracts\AuditSink;
use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Runtime\VersionedStorage;

/**
 * A versioned storage on a SQLite file for the record write tests (change reason, «one main», history): the
 * version tables, an authorizer that allows a set of operations (all when null) and an Audit sink that records,
 * or refuses the event types it is given.
 */
final class VersionedStorageFixtureAuthorizer implements ActorOperationAuthorizer
{
    /** @var list<string> */
    public array $asked = [];

    /** @param list<string>|null $allowed */
    public function __construct(public ?array $allowed = null)
    {
    }

    public function assertAllowed(string $actor, string $operation): void
    {
        $this->asked[] = $operation;
        if ($this->allowed !== null && !in_array($operation, $this->allowed, true)) {
            throw new AccessMutationRejected('access_actor_forbidden');
        }
    }
}

final class VersionedStorageFixtureAuditSink implements AuditSink
{
    /** @var list<AuditEvent> */
    public array $events = [];

    private int $writes = 0;

    /**
     * @param list<string> $refused event types whose write fails
     * @param int $refusedWrite the write that fails, counted from 1 (0: none)
     */
    public function __construct(public array $refused = [], private int $refusedWrite = 0)
    {
    }

    public function accepts(AuditEventDescriptor $descriptor): bool
    {
        return true;
    }

    public function write(AuditEvent $event): void
    {
        if (in_array($event->type, $this->refused, true) || ++$this->writes === $this->refusedWrite) {
            throw new RuntimeException('forced_storage_audit_failure');
        }
        $this->events[] = $event;
    }

    /** @return list<AuditEvent> */
    public function ofType(string $type): array
    {
        return array_values(array_filter($this->events, static fn (AuditEvent $event): bool => $event->type === $type));
    }
}

function versionedStorageFixtureExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function versionedStorageFixtureConnection(string $path): Connection
{
    if (!is_file($path) && file_put_contents($path, '') === false) {
        throw new RuntimeException('storage_test_database_create_failed');
    }
    $container = new Container();
    $capsule = new Capsule($container);
    $capsule->addConnection([
        'driver' => 'sqlite',
        'database' => $path,
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);
    $capsule->setAsGlobal();
    $connection = $capsule->getConnection();
    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.connection', $connection);
    $container->instance('db.schema', $connection->getSchemaBuilder());
    Facade::clearResolvedInstances();
    Schema::swap($connection->getSchemaBuilder());

    return $connection;
}

function versionedStorageFixtureMigrate(): void
{
    (require __DIR__ . '/../../database/migrations/2026_07_13_000001_create_larena_storage_version_tables.php')->up();
}

function versionedStorageFixtureStorage(
    Connection $connection,
    ?VersionedStorageFixtureAuthorizer $authorizer = null,
    ?VersionedStorageFixtureAuditSink $audit = null,
): VersionedStorage {
    return new VersionedStorage(
        $connection,
        PropertyTypeRegistry::builtIns(),
        $authorizer ?? new VersionedStorageFixtureAuthorizer(),
        new AuditEventPipeline(new DefaultAuditRedactor(), [$audit ?? new VersionedStorageFixtureAuditSink()]),
    );
}

function versionedStorageFixtureTempPath(string $prefix): string
{
    $path = tempnam(sys_get_temp_dir(), $prefix);
    if (!is_string($path)) {
        throw new RuntimeException('storage_test_tempfile_failed');
    }

    return $path;
}
