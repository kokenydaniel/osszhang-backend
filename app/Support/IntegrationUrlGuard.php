<?php

namespace App\Support;

/**
 * SSRF guard for user-controlled integration URLs (webshop imports).
 *
 * Shopify is allowlist-only (*.myshopify.com). Other shop URLs must be
 * http(s) URLs whose host is not localhost, a private/reserved IP literal,
 * or a hostname resolving to a private/reserved address.
 */
class IntegrationUrlGuard
{
    /**
     * Normalize a user-entered Shopify shop address to its bare host, e.g.
     * "https://Bolt-Nev.myshopify.com/admin" -> "bolt-nev.myshopify.com".
     * Returns null for anything that is not a *.myshopify.com host.
     */
    public static function normalizeShopifyHost(?string $value): ?string
    {
        $host = self::extractHost($value);

        if ($host === null) {
            return null;
        }

        if (! preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?\.myshopify\.com$/', $host)) {
            return null;
        }

        return $host;
    }

    /**
     * Whether a user-entered shop URL (e.g. WooCommerce) is safe to call
     * server-side later: http(s) scheme, public host only.
     */
    public static function isPublicHttpUrl(?string $value): bool
    {
        $value = trim((string) $value);
        if ($value === '') {
            return false;
        }

        $parts = parse_url($value);
        if ($parts === false || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return false;
        }

        $host = self::extractHost($value);

        return $host !== null && ! self::isNonPublicHost($host);
    }

    /**
     * True when the host is localhost / *.local / *.internal, a
     * private/reserved IP literal, or resolves (A/AAAA) to one.
     * Unresolvable hostnames are not blocked here; the HTTP call itself
     * will fail, and this keeps offline/test environments working.
     */
    public static function isNonPublicHost(string $host): bool
    {
        $host = strtolower(rtrim(trim($host, '[]'), '.'));

        if ($host === 'localhost' || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return ! self::isPublicIp($host);
        }

        foreach (self::resolveIps($host) as $ip) {
            if (! self::isPublicIp($ip)) {
                return true;
            }
        }

        return false;
    }

    private static function isPublicIp(string $ip): bool
    {
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        $flags |= str_contains($ip, ':') ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;

        return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false;
    }

    /** @return string[] */
    private static function resolveIps(string $host): array
    {
        $ips = [];

        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }

        $records = @dns_get_record($host, DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (! empty($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        return $ips;
    }

    private static function extractHost(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        // Accept bare hosts ("bolt.myshopify.com") as well as full URLs.
        $candidate = preg_match('#^[a-z][a-z0-9+.-]*://#i', $value) ? $value : 'https://'.$value;
        $host = parse_url($candidate, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return null;
        }

        return strtolower(rtrim($host, '.'));
    }
}
