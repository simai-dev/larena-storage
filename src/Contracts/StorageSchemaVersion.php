<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

final readonly class StorageSchemaVersion
{
    /**
     * @param list<array<string, mixed>> $fields
     * @param array{uniques?: list<array{key: string, fields: list<string>, archived?: string}>, primary?: array{field: string, group?: list<string>}} $rules
     *     the definition's write rules over several fields (a field's own — create_only, required_on_create, unique,
     *     target_same — are in $fields); empty when it declares none
     */
    public function __construct(
        public StorageSchemaVersionRef $ref,
        public string $ownerPackage,
        public array $fields,
        public string $definitionHash,
        public string $createdBy,
        public ?string $correlationId,
        public string $createdAt,
        // Every change of a record of the schema needs a reason (the definition's `reason_required`).
        public bool $reasonRequired = false,
        public array $rules = [],
    ) {
    }

    /**
     * The write rules of a normalized definition (SchemaDefinitionNormalizer::normalize()), as $rules holds them.
     *
     * @param array<string, mixed> $definition
     * @return array{uniques?: list<array{key: string, fields: list<string>, archived?: string}>, primary?: array{field: string, group?: list<string>}}
     */
    public static function rulesOf(array $definition): array
    {
        /** @var array{uniques?: list<array{key: string, fields: list<string>, archived?: string}>, primary?: array{field: string, group?: list<string>}} */
        return array_intersect_key($definition, ['uniques' => true, 'primary' => true]);
    }
}
