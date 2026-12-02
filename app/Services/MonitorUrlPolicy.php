<?php

namespace App\Services;

use InvalidArgumentException;

class MonitorUrlPolicy
{
    public function validate(string $url): array
    {
        if (
            preg_match('/[^\x21-\x7E]/', $url) === 1
            || str_contains($url, '\\')
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            throw new InvalidArgumentException('Invalid monitor URL.');
        }

        $parts = parse_url($url);

        if ($parts === false) {
            throw new InvalidArgumentException('Invalid monitor URL.');
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException(
                'Only HTTP and HTTPS are allowed.'
            );
        }

        if (
            isset($parts['user'])
            || isset($parts['pass'])
            || array_key_exists('query', $parts)
            || array_key_exists('fragment', $parts)
        ) {
            throw new InvalidArgumentException(
                'Credentials, query strings, and fragments are not allowed.'
            );
        }

        if (
            $host === 'localhost'
            || str_ends_with($host, '.localhost')
        ) {
            throw new InvalidArgumentException(
                'Localhost destinations are not allowed.'
            );
        }

        if (
            filter_var(
                $host,
                FILTER_VALIDATE_DOMAIN,
                FILTER_FLAG_HOSTNAME
            ) === false
            || preg_match('/\.[a-z][a-z0-9-]*$/D', $host) !== 1
        ) {
            throw new InvalidArgumentException(
                'A valid domain name is required.'
            );
        }

        if (
            preg_match(
                '~\Ahttps?://[a-z0-9.-]+(?::[0-9]+)?(?=/|\z)~i',
                $url
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid URL authority or port format.'
            );
        }

        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = $parts['port'] ?? $defaultPort;

        if ($port !== $defaultPort) {
            throw new InvalidArgumentException(
                'Only standard HTTP and HTTPS ports are allowed.'
            );
        }

        $path = $parts['path'] ?? '/';

        if (preg_match('/%(?![0-9a-fA-F]{2})/', $path) === 1) {
            throw new InvalidArgumentException(
                'Invalid percent encoding in URL path.'
            );
        }

        if (preg_match(
            '#\A/[A-Za-z0-9._~!$&\'()*+,;=:@/%-]*\z#',
            $path
        ) !== 1) {
            throw new InvalidArgumentException(
                'Invalid characters in URL path.'
            );
        }

        return [
            'url' => $scheme.'://'.$host.$path,
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
        ];
    }
}
