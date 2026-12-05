<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Larena\Storage\FirstRun\SitePagesStorage;

/**
 * A node of the site's «Структура» and its kind (site model, agreed 2026-12-04, §3 and §6): a static node answers its
 * exact address only; a dynamic one gives out the records of its storage (`records_storage`) under its address by the
 * template of the address's tail, `{раздел?}/{новость?}`.
 *
 * The template is a list of parameters, one per segment of the tail. The last one is the record itself, by its slug;
 * every one before it names a field of the storage (by its key or by its label, letter case aside), and its segment is
 * the record's value of that field. So with `{раздел?}/{новость?}` and a field «Раздел» a record stands at
 * `/news/<раздел>/<slug>`, and `/news/<раздел>` answers too, while a record stands there: the node, with the parameter.
 * A `?` is allowed and changes nothing: the node's own address always answers, and a shorter tail answers while a
 * record stands below it. A record whose value of a parameter is not an address segment has no address.
 *
 * A dynamic node without a template gives out its records directly under it, as `{slug}` (what a page that gives out
 * records did before nodes had kinds). A node without a stored kind is dynamic when it names a storage.
 */
final class SiteNodeTemplate
{
    public const KIND_FIELD = SitePagesStorage::KIND_FIELD;

    public const TEMPLATE_FIELD = SitePagesStorage::TEMPLATE_FIELD;

    public const STATIC = SitePagesStorage::KIND_STATIC;

    public const DYNAMIC = SitePagesStorage::KIND_DYNAMIC;

    /** The record's own parameter when a dynamic node has no template. */
    public const DEFAULT_RECORD = 'slug';

    public const MAX_PARAMETERS = 8;

    public const TEMPLATE_INVALID = 'site_page_template_invalid';

    public const TEMPLATE_FIELD_UNKNOWN = 'site_page_template_field_unknown';

    /** A dynamic node names no storage, or a static one names one or has a template. */
    public const KIND_CONFLICT = 'site_page_kind_conflict';

    private const PARAMETER = '/\A\{([\p{L}\p{N}_-]{1,60})(\?)?\}\z/uD';

    /**
     * A node's kind by its values: the stored one, else dynamic when it names a storage.
     *
     * @param array<string, mixed> $values
     */
    public static function kind(array $values): string
    {
        $kind = $values[self::KIND_FIELD] ?? null;
        if ($kind === self::STATIC || $kind === self::DYNAMIC) {
            return $kind;
        }

        return self::storage($values) === null ? self::STATIC : self::DYNAMIC;
    }

    /** @param array<string, mixed> $values */
    public static function storage(array $values): ?string
    {
        $storage = $values[SitePagesStorage::RECORDS_FIELD] ?? null;

        return is_string($storage) && $storage !== '' ? $storage : null;
    }

    /**
     * The parameters of a template, in order; the last is the record. A dynamic node with no template has one, the
     * record's. Null when the template is not one.
     *
     * @return list<string>|null
     */
    public static function parameters(mixed $template): ?array
    {
        if ($template === null || (is_string($template) && trim($template) === '')) {
            return [self::DEFAULT_RECORD];
        }
        if (!is_string($template)) {
            return null;
        }
        $parameters = [];
        foreach (explode('/', trim(trim($template), '/')) as $segment) {
            if (preg_match(self::PARAMETER, trim($segment), $match) !== 1 || in_array($match[1], $parameters, true)) {
                return null;
            }
            $parameters[] = $match[1];
        }

        return count($parameters) > self::MAX_PARAMETERS ? null : $parameters;
    }

    /**
     * Why a node's values do not make a node: a kind that contradicts its storage, a template that is not one. The
     * fields a template names are SiteRecordAddresses' to check, against the storage.
     *
     * @param array<string, mixed> $values
     */
    public static function whyNot(array $values): ?string
    {
        $template = $values[self::TEMPLATE_FIELD] ?? null;
        $hasTemplate = is_string($template) && trim($template) !== '';
        $kind = self::kind($values);
        if ($kind === self::DYNAMIC && self::storage($values) === null) {
            return self::KIND_CONFLICT;
        }
        if ($kind === self::STATIC && (self::storage($values) !== null || $hasTemplate)) {
            return self::KIND_CONFLICT;
        }

        return $hasTemplate && self::parameters($template) === null ? self::TEMPLATE_INVALID : null;
    }

    /**
     * The field of the storage each parameter before the record names: parameter => field key; null when one names none.
     *
     * @param list<string> $parameters
     * @param list<array<string, mixed>> $fields the storage's field descriptors
     * @return array<string, string>|null
     */
    public static function fieldsOf(array $parameters, array $fields): ?array
    {
        $named = [];
        foreach (array_slice($parameters, 0, -1) as $parameter) {
            $found = null;
            foreach ($fields as $field) {
                $key = $field['key'] ?? null;
                $label = $field['label'] ?? null;
                if ($key === $parameter || (is_string($label) && mb_strtolower(trim($label)) === mb_strtolower($parameter))) {
                    $found = is_string($key) ? $key : null;
                    break;
                }
            }
            if ($found === null) {
                return null;
            }
            $named[$parameter] = $found;
        }

        return $named;
    }
}
