<?php

namespace App\Services;

use App\Exceptions\UnsafeMonitorDestination;
use Illuminate\Http\Client\ConnectionException;
use Symfony\Component\HttpFoundation\IpUtils;

class PublicIpv4Resolver
{
    /**
     * Create a new class instance.
     */
    public function __construct(
        private DnsLookup $dns
    ) {}

    public function resolve(string $host): string
    {
        $records = $this->dns->lookup($host);

        if ($records === false || $records === []) {
             throw new ConnectionException('DNS resolution failed.');
        }

        $addresses = [];

        foreach ($records as $record) {
            if (($record['type'] ?? null) !== 'A') {
                continue;
            }

            $ip = $record['ip'] ?? null;

            if (!is_string($ip) || !self::isPublic($ip)) {
                throw new UnsafeMonitorDestination(
                    'The domain resolves to a prohibited address.'
                );
            }

            $addresses[] = $ip;
        }

        if ($addresses === []) {
            throw new ConnectionException(
                'No supported IPv4 address was found.'
            );
        }

        return $addresses[0];
    }

    public static function isPublic(string $ip): bool
    {
        $valid = filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE
        );

        if ($valid === false) {
            return false;
        }

        return !IpUtils::checkIp($ip, [
            '0.0.0.0/8',
            '10.0.0.0/8',
            '100.64.0.0/10',
            '127.0.0.0/8',
            '169.254.0.0/16',
            '172.16.0.0/12',
            '192.0.0.0/24',
            '192.0.2.0/24',
            '192.88.99.0/24',
            '192.168.0.0/16',
            '198.18.0.0/15',
            '198.51.100.0/24',
            '203.0.113.0/24',
            '224.0.0.0/4',
            '240.0.0.0/4',
        ]);
    }
}
