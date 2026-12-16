<?php

declare(strict_types=1);

namespace Larena\Storage\Exceptions;

/**
 * A record's values the schema refuses, with the fields it refuses them for. It is the StorageRejected it always was —
 * the reason code is the first refused field's, as when the check stopped there — and names every refused field
 * beside it, so a caller that shows a form or answers an API can point at them.
 *
 * It names the field and the rule, never the value: a value may be a secret.
 */
final class StorageValuesRejected extends StorageRejected
{
    public const UNKNOWN_FIELD = 'unknown_field';

    public const REQUIRED_FIELD_MISSING = 'required_field_missing';

    public const FIELD_INVALID = 'field_invalid';
    /** A page document with a block bound to a data source its writer may not choose (CompositionWriteCheck). */
    public const SOURCE_NOT_ALLOWED = 'source_not_allowed';

    /**
     * @param non-empty-list<array{field: string, rule: string, detail: ?string}> $violations in the order they were
     *     found: `rule` is one of the constants above; `detail` is the Property type's own error code for a value its
     *     type refuses (`property_email_invalid`, `property_string_max_length`), null when there is none
     */
    public function __construct(public readonly array $violations)
    {
        parent::__construct('storage_record_' . $violations[0]['rule']);
    }
}
