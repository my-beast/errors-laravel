<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Receive;

/** A page's origin, read as the service reads one: the two lists then mean the same thing. */
final class Origin
{
    /**
     * `scheme://host[:port]` in lower case, the default port dropped - or null for anything else: a path, a query,
     * user info, another scheme, or plain http to a host that is not on this machine.
     */
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $parts = parse_url(trim($raw));

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        if (($parts['path'] ?? '') !== '' && $parts['path'] !== '/') {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        // A DNS name or an IPv4 address, or an IPv6 address in brackets.
        if (preg_match('/^(\[[0-9a-f:.]+\]|[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*)$/', $host) !== 1) {
            return null;
        }

        if ($scheme !== 'https' && ! ($scheme === 'http' && self::isLocal($host))) {
            return null;
        }

        $port = $parts['port'] ?? null;

        if (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
            $port = null;
        }

        return $scheme.'://'.$host.($port === null ? '' : ':'.$port);
    }

    /** Hosts that only exist on a developer's machine: plain http is fine there. */
    public static function isLocal(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.test');
    }
}
