<?php

namespace TheRealEdatta\Rustrak\Support;

final class Receiver
{
    public static function endpoint(): ?string
    {
        $setting = config('rustrak.browser_dsn');
        if (in_array($setting, [false, null, ''], true)) {
            return null;
        }

        $endpoint = self::fromDsn($setting === true ? config('rustrak.dsn') : $setting);
        if (! $endpoint) {
            Warning::InvalidDsn->log();
        }

        return $endpoint;
    }

    private static function fromDsn(mixed $dsn): ?string
    {
        // FILTER_VALIDATE_URL rejects underscores in hosts, which Docker service names often contain.
        if (! is_string($dsn) || ! filter_var(str_replace('_', '-', $dsn), FILTER_VALIDATE_URL)) {
            return null;
        }

        $parts = parse_url($dsn);
        if (! isset($parts['host'], $parts['user'], $parts['path'])
            || ! in_array($parts['scheme'], ['http', 'https'], true)
            || ! preg_match('/^[a-zA-Z0-9_-]+$/D', $parts['user'])
            || ! preg_match('#^/([1-9][0-9]*)/?$#D', $parts['path'], $matches)
            || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $origin = $parts['scheme'].'://'.$parts['host'].$port;

        return $origin.'/api/'.$matches[1].'/envelope/?sentry_version=7&sentry_key='.$parts['user'];
    }
}
