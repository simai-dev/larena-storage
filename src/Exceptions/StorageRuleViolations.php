<?php

declare(strict_types=1);

namespace Larena\Storage\Exceptions;

/**
 * A write rule (a unique key, one main record) that the records of a schema break, so it is not switched on and the
 * migration that would carry it is refused (owner decision В-5, 2026-12-10: only over clean data; the refusal says where
 * it is broken). It names the rule, its fields, how many keys and records break it and the first of those records,
 * never a value.
 */
final class StorageRuleViolations extends StorageRejected
{
    public const REASON = 'storage_schema_rule_violated';

    /**
     * @param non-empty-list<array{rule: string, kind: string, fields: list<string>, keys: int, records: int, sample: list<string>}> $violations
     */
    public function __construct(public readonly array $violations)
    {
        parent::__construct(self::REASON);
    }
}
