<?php

declare(strict_types=1);

/** @param array<string, string> $overrides
 * @return array<string, string>
 */
function proxyEnvironment(array $overrides): array
{
    $inherited = getenv();

    return array_merge(is_array($inherited) ? $inherited : [], $overrides);
}

function proxyDestinationHost(string $line): string
{
    if (preg_match('/^([A-Z]+)\s+(\S+)/i', $line, $match) !== 1) {
        return 'unknown';
    }

    $target = $match[2];
    $parsed = strtoupper($match[1]) === 'CONNECT'
        ? parse_url('http://' . $target)
        : parse_url($target);

    if ($parsed === false || !is_string($parsed['host'] ?? null)) {
        return 'unknown';
    }

    $host = strtolower($parsed['host']);

    return filter_var($host, FILTER_VALIDATE_IP) !== false || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
        ? $host
        : 'unknown';
}
