<?php

namespace App\Support;

/** Blocks tenant-supplied URLs that point at this server's own network. */
final class SafeUrl
{
    public static function check(string $url, string $field = 'url'): string
    {
        $p = parse_url($url);
        $host = strtolower($p['host'] ?? '');
        if (($p['scheme'] ?? '') !== 'https' || $host === '' || isset($p['user']) || isset($p['pass'])) {
            throw Problem::invalid($field, 'Use a full https:// address without a user name or password in it.', 'unsafe_url');
        }
        if (isset($p['port']) && ! in_array($p['port'], [443, 8443], true)) {
            throw Problem::invalid($field, 'Only ports 443 and 8443 are allowed.', 'unsafe_url');
        }
        if (config('auxoraship.allow_private_urls')) {
            return $url;
        }
        $ips = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) ? [trim($host, '[]')] : self::resolve($host);
        if (! $ips) {
            throw Problem::invalid($field, "The host $host could not be found.", 'unsafe_url');
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE)) {
                throw Problem::invalid($field, 'This address points to a private network.', 'unsafe_url');
            }
        }

        return $url;
    }

    /** For servers that are not reached over https. Returns the checked address to connect to. */
    public static function host(string $host, string $field = 'host'): string
    {
        if (config('auxoraship.allow_private_urls')) {
            return $host;
        }
        self::check("https://$host/", $field);

        return self::resolve($host)[0] ?? $host;
    }

    /** Pins the checked address, so DNS cannot change between the check and the call. */
    public static function curlOptions(string $url): array
    {
        if (config('auxoraship.allow_private_urls')) {
            return [];
        }
        $host = parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT) ?: 443;
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [] : self::resolve($host);

        return $ips ? [CURLOPT_RESOLVE => ["$host:$port:".implode(',', $ips)]] : [];
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        $v4 = gethostbynamel($host) ?: [];
        $v6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');

        return [...$v4, ...$v6];
    }
}
