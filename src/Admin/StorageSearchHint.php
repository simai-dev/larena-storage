<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Illuminate\Contracts\Translation\Translator;
use Larena\Storage\View\StorageViewFieldOptions;

/**
 * The records list's search box says what it looks in (owner remark 07.12, T3): the fields Storage searches
 * ({@see StorageViewFieldOptions::$searchable}) that the list shows, the title first, in the storage's words —
 * «Название или код решения». A field turned out of the search, an encrypted one or one of a type never searched is
 * not named; with no searched field, or a hint longer than the box takes, the table keeps its own word.
 */
final readonly class StorageSearchHint
{
    public const MAX_LENGTH = 120;

    public function __construct(private Translator $translator)
    {
    }

    /** @param list<array<string, mixed>> $fields the fields the list shows */
    public function of(array $fields, ?string $titleKey): ?string
    {
        $searched = StorageViewFieldOptions::resolve($fields)->searchable;
        $labels = [];
        foreach ($fields as $field) {
            if (in_array($field['key'] ?? null, $searched, true)) {
                $label = is_string($field['label'] ?? null) && trim($field['label']) !== '' ? trim($field['label']) : (string) $field['key'];
                if ($field['key'] === $titleKey) {
                    array_unshift($labels, $label);
                } else {
                    $labels[] = $label;
                }
            }
        }
        if ($labels === []) {
            return null;
        }
        // Only the first word keeps its capital: «Название или код решения».
        $rest = array_map(static fn (string $label): string => mb_strtolower(mb_substr($label, 0, 1)).mb_substr($label, 1), array_slice($labels, 1));
        $text = match (count($labels)) {
            1 => $labels[0],
            2 => (string) $this->translator->get('larena-storage::admin.section.search_two', ['first' => $labels[0], 'second' => $rest[0]]),
            default => (string) $this->translator->get('larena-storage::admin.section.search_more', ['first' => $labels[0], 'second' => $rest[0]]),
        };

        return mb_strlen($text) <= self::MAX_LENGTH ? $text : null;
    }
}
