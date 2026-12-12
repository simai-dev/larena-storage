<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage\Blocks;

/**
 * A link a site block may print: the site's own path (`/…`, not `//…`) or an http(s) address, no control characters.
 * Anything else (javascript:, data:, a relative or protocol-relative address) is no link.
 */
final class SafeLink
{
    public static function of(mixed $url): ?string
    {
        if (! is_string($url) || $url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return null;
        }
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return $url;
        }

        return preg_match('#\Ahttps?://[^/?\#]+#i', $url) === 1 ? $url : null;
    }
}
