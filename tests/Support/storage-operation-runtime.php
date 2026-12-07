<?php

declare(strict_types=1);

use Illuminate\Database\ConnectionInterface;
use Larena\Core\Contracts\OperationAccessGate;
use Larena\Core\Contracts\OperationApproval;
use Larena\Core\Contracts\OperationAuditRecorder;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDecision;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Contracts\OperationHandler;
use Larena\Core\Contracts\OperationResult;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Core\Registry\CoreOperationProvider;
use Larena\Core\Registry\DeclaredOperationRegistry;
use Larena\Core\Runtime\CatalogOperationHandler;
use Larena\Core\Runtime\ConnectionOperationTransactionBoundary;
use Larena\Core\Runtime\OperationHandlerCatalog;
use Larena\Core\Runtime\RegistryOperationRuntime;
use Larena\Core\Runtime\SyncOperationRuntime;
use Larena\Core\Runtime\UndeclaredCapabilityGate;
use Larena\Storage\Registry\StorageOperationProvider;

/**
 * Storage's operations run the way the application runs them: the declared registry (core and storage) names the
 * handler, core's catalog serves it, the sync runtime asks the access gate for the declared code and wraps a
 * transactional operation in the connection's transaction, and an operation that needs confirmation runs only
 * against an approved proposal. The gate records the codes it was asked and refuses the actors it is told to.
 */
final class StorageOperationTestGate implements OperationAccessGate
{
    /** @var list<string> */
    public array $asked = [];

    /** @param list<string> $deniedActors */
    public function __construct(private readonly array $deniedActors = [])
    {
    }

    public function decideAccess(OperationDescriptor $descriptor, OperationContext $context): OperationDecision
    {
        $this->asked[] = (string) $descriptor->accessScope;

        return in_array($context->actorId, $this->deniedActors, true)
            ? OperationDecision::denied('storage_operation_test_denied')
            : OperationDecision::allowed(OperationExecutionMode::Sync);
    }

    /**
     * The codes asked since the last call, and starts listening afresh.
     *
     * @return list<string>
     */
    public function take(): array
    {
        $asked = $this->asked;
        $this->asked = [];

        return $asked;
    }
}

final class StorageOperationTestAudit implements OperationAuditRecorder
{
    public function recordDecision(OperationDescriptor $descriptor, OperationContext $context, OperationDecision $decision, string $phase): array
    {
        return ['phase' => $phase];
    }

    public function recordResult(OperationDescriptor $descriptor, OperationContext $context, OperationResult $result, string $phase): array
    {
        return ['phase' => $phase];
    }
}

final readonly class StorageOperationTestRuntime
{
    public function __construct(public RegistryOperationRuntime $runtime, public StorageOperationTestGate $gate, public string $actor)
    {
    }

    /** @param array<string, mixed> $input */
    public function run(string $operation, array $input, ?string $actor = null): OperationResult
    {
        return $this->runtime->execute($operation, self::context($actor ?? $this->actor, $input));
    }

    /**
     * Proposes the change, approves the proposal and runs it, as a person confirming it does.
     *
     * @param array<string, mixed> $input
     */
    public function confirmed(string $operation, array $input, ?string $actor = null): OperationResult
    {
        $context = self::context($actor ?? $this->actor, $input);
        $proposal = $this->runtime->propose($operation, $context);
        if (!$proposal->successful()) {
            return $proposal;
        }
        $digest = $proposal->payload['receipt']['proposal_digest'] ?? null;
        if (!is_string($digest)) {
            throw new RuntimeException('the proposal carries no digest');
        }

        return $this->runtime->execute($operation, $context, new OperationApproval($operation, $digest, 'actor:approver'));
    }

    /** @param array<string, mixed> $input */
    public static function context(string $actor, array $input): OperationContext
    {
        return new OperationContext($actor, 'correlation-' . bin2hex(random_bytes(4)), metadata: $input);
    }
}

/**
 * @param array<string, Closure(): OperationHandler> $handlers handler ref => factory
 * @param list<string> $deniedActors
 * @param string $actor who runs an operation when no one else is named
 */
function larena_storage_operation_runtime(array $handlers, ?ConnectionInterface $connection = null, array $deniedActors = [], string $actor = 'actor:admin'): StorageOperationTestRuntime
{
    $registry = DeclaredOperationRegistry::fromProviders([new CoreOperationProvider(), new StorageOperationProvider()]);
    $catalog = new OperationHandlerCatalog();
    foreach ($handlers as $ref => $factory) {
        $catalog->register($ref, $factory);
    }
    $handler = new CatalogOperationHandler($registry, $catalog);
    $gate = new StorageOperationTestGate($deniedActors);
    $runtime = new RegistryOperationRuntime(
        $registry,
        new SyncOperationRuntime(
            $gate,
            new UndeclaredCapabilityGate(),
            new StorageOperationTestAudit(),
            $handler,
            $connection === null ? null : new ConnectionOperationTransactionBoundary($connection),
        ),
        $handler,
    );

    return new StorageOperationTestRuntime($runtime, $gate, $actor);
}

function larena_storage_operation_expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** A result's payload, or a failure that says why the operation did not run. */
function larena_storage_operation_payload(OperationResult $result, string $what): array
{
    if (!$result->successful() || !is_array($result->payload)) {
        throw new RuntimeException($what . ' did not run: ' . json_encode($result->runtimeTrace + ['error' => $result->normalizedError]));
    }

    return $result->payload;
}
