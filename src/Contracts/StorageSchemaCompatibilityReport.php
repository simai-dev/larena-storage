<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

final readonly class StorageSchemaCompatibilityReport
{
    /**
     * @param list<string> $reasonCodes
     * @param list<array{rule: string, kind: string, fields: list<string>, keys: int, records: int, sample: list<string>}> $violations
     *     the write rules of the target the records break (storage_schema_rule_violated), with the first records of each
     */
    public function __construct(
        public StorageSchemaVersionRef $source,
        public string $sourceHash,
        public StorageSchemaVersionRef $target,
        public string $targetHash,
        public bool $compatible,
        public string $compatibilityClass,
        public int $addedOptionalFieldCount,
        public int $recordCount,
        public string $recordHeadsHash,
        public array $reasonCodes,
        public array $violations = [],
    ) {
    }
}
