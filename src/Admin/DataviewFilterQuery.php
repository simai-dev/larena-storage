<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Illuminate\Contracts\Translation\Translator;

/**
 * The data view's filter shape (simai.dataview-port: a field's filter is either a list of chosen
 * values or an {operator, value|values} object) translated into Storage record query filters,
 * and the applied filters echoed back in the shape the person chose. Shared by every records
 * list port (the Storage section and the Larena CMS). Operators are validated per field type
 * and relative date ranges resolved by {@see DataviewListPreferences::queryFilters()}.
 */
final class DataviewFilterQuery
{
    /** Relative date conditions of date and datetime fields, resolved when the list is read. */
    public const RELATIVE_DATE_OPERATORS = DataviewDateFilter::OPERATORS;
    /** Those of them that stand without a value. */
    private const EARLIER_DATES = ['today' => true, 'week' => true, 'month' => true];

    /**
     * The operators each field type offers in the list toolbar: Storage's own, and for dates the
     * relative ones; for files, their kinds.
     *
     * @param array<string,list<string>> $storageOperators
     * @return array<string,list<string>>
     */
    public static function operators(array $storageOperators): array
    {
        foreach (['date', 'datetime'] as $type) {
            if (isset($storageOperators[$type])) {
                $storageOperators[$type] = [...$storageOperators[$type], ...self::RELATIVE_DATE_OPERATORS];
            }
        }

        if (isset($storageOperators['file'])) {
            $storageOperators['file'] = [...$storageOperators['file'], FileKindFilter::OPERATOR];
        }

        return $storageOperators;
    }

    /**
     * Filters of known fields in Storage's shape: a list of values means «any of» (in).
     * Unknown fields and filters that are none are rejected, unknown fields first. A condition with nothing chosen in it
     * (no values, an empty value) is a field without one: it narrows nothing and is left out, named in `unset`.
     *
     * @param array<array-key,mixed> $chosen
     * @param list<string> $known the field keys the list may filter by
     * @return array{filters:array<string,array<string,mixed>>,rejected:list<array-key>,unset:list<array-key>}
     */
    public static function fromDataview(array $chosen, array $known): array
    {
        $rejected = array_values(array_diff(array_keys($chosen), $known));
        $filters = [];
        $unset = [];
        foreach (array_diff_key($chosen, array_flip($rejected)) as $key => $value) {
            if (! is_array($value)) {
                $rejected[] = $key;
                continue;
            }
            $filter = self::filter($value);
            if ($value === [] || self::nothingChosen($filter)) {
                $unset[] = $key;
                continue;
            }
            $filters[(string) $key] = $filter;
        }

        return ['filters' => $filters, 'rejected' => $rejected, 'unset' => $unset];
    }

    /** @param array<string,mixed> $filter in Storage's shape */
    private static function nothingChosen(array $filter): bool
    {
        if (array_key_exists('values', $filter)) {
            return $filter['values'] === [] || (($filter['operator'] ?? null) === 'between' && is_array($filter['values'])
                && array_filter($filter['values'], static fn (mixed $end): bool => $end !== '' && $end !== null) === []);
        }

        return array_key_exists('value', $filter) && in_array($filter['value'], ['', null], true)
            && ! in_array($filter['operator'] ?? null, ['empty', 'not_empty', ...array_keys(self::EARLIER_DATES)], true);
    }

    /**
     * The applied filters as the list shows them: a filter chosen as a list of values is echoed as
     * that list; any other filter is echoed as applied (a relative date range as its dates).
     *
     * @param array<array-key,mixed> $chosen @param array<string,mixed> $applied
     * @return array<string,mixed>
     */
    public static function echo(array $chosen, array $applied): array
    {
        $echo = [];
        foreach ($applied as $key => $filter) {
            $echo[$key] = is_array($chosen[$key] ?? null) && array_is_list($chosen[$key])
                && is_array($filter) && ($filter['operator'] ?? null) === 'in' ? $filter['values'] : $filter;
        }

        return $echo;
    }

    /**
     * The conditions an answer echoes. A list with saved filters names the fields it shows (`filters_chosen`, a list,
     * a field without a condition among them): it gets them back, and the conditions as they were chosen, so «today»
     * stays «today» and the open set is not read as changed. Any other list gets both shapes as before. No condition is
     * an object, `{}`: the list keeps its marks by them, and `[]` read as other conditions dropped the marks.
     *
     * @param array<array-key,mixed> $asked the query @param array<array-key,mixed> $chosen @param array<string,mixed> $applied
     * @param list<string> $known the fields of the list
     * @return array{filters_chosen:array<array-key,mixed>,filters:array<string,mixed>|object}
     */
    public static function echoed(array $asked, array $chosen, array $applied, array $known): array
    {
        $fields = $asked['filters_chosen'] ?? null;
        if (! array_key_exists('saved_filter', $asked) || ! is_array($fields) || ! array_is_list($fields)) {
            return ['filters_chosen' => $chosen, 'filters' => self::echo($chosen, $applied) ?: (object) []];
        }

        return ['filters_chosen' => array_values(array_unique(array_intersect(array_filter($fields, 'is_string'), $known))),
            'filters' => (object) $chosen];
    }

    /**
     * The answer to a query with a condition the list cannot apply: the whole query is refused, in words that name the
     * field and the condition. Rows read without the condition would look like the ones it found.
     *
     * @param list<array-key> $rejected the fields of those conditions
     * @param array<array-key,mixed> $chosen the conditions as asked
     * @param array<array-key,array<string,mixed>> $fields the list's fields
     * @return array{answer:'refused',reason:string,fields:list<string>,message:string}
     */
    public static function refused(array $rejected, array $chosen, array $fields, Translator $translator): array
    {
        $labels = array_column($fields, 'label', 'key');
        $named = [];
        foreach (array_slice(array_values(array_unique($rejected)), 0, 8) as $key) {
            $label = is_string($labels[$key] ?? null) && $labels[$key] !== '' ? $labels[$key] : (string) $key;
            $words = self::words($chosen[$key] ?? null, $translator);
            $named[] = $translator->get('larena-storage::admin.section.filter_quoted', ['condition' => $words === '' ? $label : $label.': '.$words]);
        }

        return ['answer' => 'refused', 'reason' => 'filters_invalid', 'fields' => array_map('strval', array_values(array_unique($rejected))),
            'message' => $translator->choice('larena-storage::admin.section.filter_not_applied', count($named), ['conditions' => implode(', ', $named)])];
    }

    /** A condition in words, as the filter window names it; none for one the list has never heard of. */
    private static function words(mixed $filter, Translator $translator): string
    {
        $operator = is_array($filter) ? ($filter['operator'] ?? 'in') : null;
        $value = is_array($filter) ? ($filter['value'] ?? null) : null;
        $name = $operator === 'period' ? (is_string($value) ? $value : null) : $operator;
        if (! is_string($name) || preg_match('/\A[a-z][a-z0-9_-]{0,30}\z/', $name) !== 1) {
            return '';
        }
        $key = 'larena-storage::admin.section.filter_conditions.'.$name;
        $words = in_array($operator, ['last_days', 'next_days'], true)
            ? $translator->choice($key, is_numeric($value) ? (int) $value : 0) : $translator->get($key);

        return is_string($words) && $words !== $key ? $words : '';
    }

    /**
     * The filters a saved view keeps: the non-empty filters of a filter map, in Storage's shape.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function forSavedView(mixed $filters): array
    {
        $kept = [];
        foreach (is_array($filters) && ! array_is_list($filters) ? $filters : [] as $key => $value) {
            if (is_array($value) && $value !== []) {
                $kept[(string) $key] = self::filter($value);
            }
        }

        return $kept;
    }

    /**
     * «Any of» filters from a map of chosen values (bulk actions under the current filter).
     *
     * @param array<array-key,mixed> $filters
     * @return array<string,array{operator:'in',values:array<mixed>}>
     */
    public static function anyOf(array $filters): array
    {
        $mapped = [];
        foreach ($filters as $key => $values) {
            if (is_string($key) && is_array($values) && $values !== []) {
                $mapped[$key] = ['operator' => 'in', 'values' => $values];
            }
        }

        return $mapped;
    }

    /**
     * One filter in Storage's shape. The Framework table reports a range as {operator: between,
     * value: [from, to]} and a single-select choice as a one-item `values` list; both are read
     * as Storage expects them (`values` for in/between, `value` for the other operators).
     *
     * @param array<mixed> $value @return array<string,mixed>
     */
    private static function filter(array $value): array
    {
        if (array_is_list($value)) {
            return ['operator' => 'in', 'values' => $value];
        }
        $operator = $value['operator'] ?? null;
        if (in_array($operator, ['in', 'between'], true)) {
            if (! array_key_exists('values', $value) && is_array($value['value'] ?? null) && array_is_list($value['value'])) {
                $value['values'] = $value['value'];
            }
            unset($value['value']);
        } elseif ($operator === FileKindFilter::OPERATOR) {
            unset($value['value']);
        } elseif (is_string($operator) && ! in_array($operator, self::RELATIVE_DATE_OPERATORS, true)) {
            if (! array_key_exists('value', $value) && is_array($value['values'] ?? null) && count($value['values']) === 1
                && array_is_list($value['values'])) {
                $value['value'] = $value['values'][0];
            }
            unset($value['values']);
        }

        return $value;
    }
}
