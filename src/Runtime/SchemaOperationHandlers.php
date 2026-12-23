<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Contracts\OperationProposalHandler;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Core\Enums\OperationRiskClass;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Contracts\StorageSchemaCompatibilityReport;
use Larena\Storage\Contracts\StorageSchemaEvolution;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Contracts\VersionedStorage;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\SchemaEvolution\SchemaDefinitionNormalizer;
use Larena\Storage\Sites\OperationSites;

/**
 * Schema registration, its check and the comparison of a schema with a changed definition as registry operations
 * under the names of the TZ (the TZ-against-code slice 2026-12-06: the action was in the code under another name).
 *
 * - `storage.schema.register` is VersionedStorage::registerSchemaVersion() of a new schema (`storage.schema.create`,
 *   audit `storage.schema.created`). A schema version cannot be taken back, so it is not reversible and asks for
 *   confirmation.
 * - `storage.schema.validate` runs the normalizer registerSchemaVersion() runs first, writing nothing, and answers
 *   whether the definition would be accepted and, if not, the reason code.
 * - `storage.schema.diff` and `storage.schema_migration.dry_run` are StorageSchemaEvolution::analyze() of the current
 *   version against a candidate definition (`storage.schema_migration.diff`): whether a migration is possible, of what
 *   class, how many records it touches and why it is refused. Neither writes a plan; the analysis is audited by
 *   analyze() itself.
 */
final readonly class SchemaOperationHandlers implements OperationProposalHandler
{
    public const REGISTER = 'storage.schema.register';
    public const VALIDATE = 'storage.schema.validate';
    public const DIFF = 'storage.schema.diff';
    public const DRY_RUN = 'storage.schema_migration.dry_run';

    private SchemaDefinitionNormalizer $normalizer;

    public function __construct(
        private VersionedStorage $storage,
        private StorageSchemaEvolution $evolution,
        PropertyTypeRegistry $propertyTypes,
        // A person who works in one site: the operation's targets are of that site.
        private OperationSites $sites = new OperationSites(),
    ) {
        $this->normalizer = new SchemaDefinitionNormalizer($propertyTypes);
    }

    /**
     * @return array<string, OperationDescriptor>
     */
    public static function descriptors(): array
    {
        $descriptors = [
            self::REGISTER => new OperationDescriptor(
                name: self::REGISTER,
                executionMode: OperationExecutionMode::Sync,
                accessScope: 'storage.schema.create',
                auditEvent: 'storage.schema.created',
                idempotencyKey: 'definition',
                transactional: true,
                riskClass: OperationRiskClass::Change,
                reversible: false,
            ),
        ];
        foreach ([
            self::VALIDATE => 'storage.schema.create',
            self::DIFF => 'storage.schema_migration.diff',
            self::DRY_RUN => 'storage.schema_migration.diff',
        ] as $name => $scope) {
            $descriptors[$name] = new OperationDescriptor(
                name: $name,
                executionMode: OperationExecutionMode::Sync,
                accessScope: $scope,
                riskClass: OperationRiskClass::Read,
                reversible: true,
            );
        }

        return $descriptors;
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(OperationDescriptor $descriptor, OperationContext $context): array
    {
        $this->sites->assert($descriptor, $context);

        return match ($descriptor->name) {
            self::REGISTER => $this->register($context),
            self::VALIDATE => $this->validate($context),
            self::DIFF, self::DRY_RUN => self::report($this->evolution->analyze(
                new StorageSchemaVersionRef($this->string($context, 'schema_id'), $this->positive($context, 'schema_version')),
                $this->definition($context),
                $context->actorId,
                $context->correlationId,
            )),
            default => throw new StorageRejected('unknown_operation'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function propose(OperationDescriptor $descriptor, OperationContext $context): array
    {
        if ($descriptor->name !== self::REGISTER) {
            throw new StorageRejected('proposal_unsupported');
        }
        $this->sites->assert($descriptor, $context);
        $normalized = $this->normalizer->normalize($this->definition($context));

        return [
            'kind' => 'register_schema',
            'schema_id' => $normalized['schema_id'],
            'owner_package' => $normalized['owner_package'],
            'field_count' => count($normalized['fields']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function register(OperationContext $context): array
    {
        $schema = $this->storage->registerSchemaVersion($this->definition($context), null, $context->actorId, $context->correlationId);

        return ['schema' => [
            'schema_id' => $schema->ref->schemaId,
            'schema_version' => $schema->ref->version,
            'owner_package' => $schema->ownerPackage,
            'field_count' => count($schema->fields),
            'definition_hash' => $schema->definitionHash,
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private function validate(OperationContext $context): array
    {
        try {
            $normalized = $this->normalizer->normalize($this->definition($context));
        } catch (StorageRejected $rejected) {
            return ['valid' => false, 'reason_code' => $rejected->reasonCode, 'schema_id' => null, 'field_count' => 0];
        }

        return [
            'valid' => true,
            'reason_code' => null,
            'schema_id' => $normalized['schema_id'],
            'field_count' => count($normalized['fields']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function report(StorageSchemaCompatibilityReport $report): array
    {
        return [
            'schema_id' => $report->source->schemaId,
            'source_version' => $report->source->version,
            'target_version' => $report->target->version,
            'compatible' => $report->compatible,
            'compatibility_class' => $report->compatibilityClass,
            'added_optional_field_count' => $report->addedOptionalFieldCount,
            'record_count' => $report->recordCount,
            'reason_codes' => $report->reasonCodes,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function definition(OperationContext $context): array
    {
        $definition = $context->metadata['definition'] ?? null;
        if (!is_array($definition) || $definition === [] || array_is_list($definition)) {
            throw new StorageRejected('invalid_input');
        }

        /** @var array<string, mixed> $definition */
        return $definition;
    }

    private function string(OperationContext $context, string $key): string
    {
        $value = $context->metadata[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new StorageRejected('invalid_input');
        }

        return $value;
    }

    private function positive(OperationContext $context, string $key): int
    {
        $value = $context->metadata[$key] ?? null;
        if (!is_int($value) || $value < 1) {
            throw new StorageRejected('invalid_input');
        }

        return $value;
    }
}
