<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * The short public address of the logistics on the site, fambach.net/log (Stefan 21.12.2026): whether a link of a menu points
 * there. Asked by path on the site's own host, so a menu item may hold the address with or without the host, slash or query.
 */
final class HostAddress
{
    public const PATH = 'log';

    public static function isLogistics(string $url, string $home): bool
    {
        $link = parse_url(trim($url));
        $site = parse_url(trim($home));

        if (! is_array($link) || ! is_array($site)) {
            return false;
        }

        $host = strtolower((string) ($link['host'] ?? ''));

        if ($host !== '' && self::bareHost($host) !== self::bareHost(strtolower((string) ($site['host'] ?? '')))) {
            return false;
        }

        $base = trim((string) ($site['path'] ?? ''), '/');
        $path = trim((string) ($link['path'] ?? ''), '/');

        return $path === ($base === '' ? self::PATH : $base . '/' . self::PATH);
    }

    /** www.fambach.net and fambach.net are one site. */
    private static function bareHost(string $host): string
    {
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
