<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

/**
 * A dynamic node's tail template (prototype): named parameters separated by `/`, each `{name}` or `{name?}`, the optional
 * ones last. No `*`, no paging and no filters in the address: one segment is one parameter. A name is letters, digits
 * and `_`, starting with a letter (`раздел`, `news_item`); `root` is the state of no tail and is no parameter's name.
 */
final class DynamicNodeRoute
{
    public const MAX_PARAMS = 5;

    public const INVALID = 'site_page_node_route_invalid';

    private const SEGMENT = '/\A\{(\p{L}[\p{L}\p{N}_]{0,63})(\?)?\}\z/u';

    /**
     * The parameters in order, or null when the template is not one.
     *
     * @return list<array{name: string, optional: bool}>|null
     */
    public static function parse(mixed $route): ?array
    {
        if (!is_string($route) || $route === '' || strlen($route) > 191) {
            return null;
        }
        $params = [];
        $optional = false;
        foreach (explode('/', trim($route, '/')) as $segment) {
            if (preg_match(self::SEGMENT, $segment, $match) !== 1) {
                return null;
            }
            $name = $match[1];
            $isOptional = ($match[2] ?? '') === '?';
            if ($name === SiteDynamicNodes::ROOT_STATE || isset($params[$name]) || ($optional && !$isOptional)) {
                return null;
            }
            $optional = $optional || $isOptional;
            $params[$name] = ['name' => $name, 'optional' => $isOptional];
        }

        return count($params) > self::MAX_PARAMS ? null : array_values($params);
    }

    /**
     * The tail's segments by parameter name, or null when the tail does not fit: fewer segments than the required
     * parameters, or more than all of them.
     *
     * @param list<array{name: string, optional: bool}> $params
     * @param list<string> $segments
     * @return array<string, string>|null
     */
    public static function match(array $params, array $segments): ?array
    {
        $required = count(array_filter($params, static fn (array $param): bool => !$param['optional']));
        if (count($segments) < $required || count($segments) > count($params)) {
            return null;
        }
        $matched = [];
        foreach ($segments as $index => $segment) {
            $matched[$params[$index]['name']] = $segment;
        }

        return $matched;
    }

    /**
     * The states a node with these parameters has: `root` when every parameter is optional, then each parameter's.
     *
     * @param list<array{name: string, optional: bool}> $params
     * @return list<string>
     */
    public static function states(array $params): array
    {
        $states = $params !== [] && !$params[0]['optional'] ? [] : [SiteDynamicNodes::ROOT_STATE];
        foreach ($params as $index => $param) {
            // A state is reached when the tail ends at it: every parameter after it is optional.
            $rest = array_slice($params, $index + 1);
            if (array_filter($rest, static fn (array $later): bool => !$later['optional']) === []) {
                $states[] = $param['name'];
            }
        }

        return $states;
    }
}
