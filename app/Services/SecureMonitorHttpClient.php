<?php

namespace App\Services;

use App\Exceptions\UnsafeMonitorDestination;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use RuntimeException;

class SecureMonitorHttpClient
{
    /**
     * Create a new class instance.
     */
    public function __construct(
        private MonitorUrlPolicy $urlPolicy,
        private PublicIpv4Resolver $resolver,
        private PinnedHttpTransport $transport
    ) {}

    public function get(
        string $url,
        int $timeoutSeconds,
        ?int $deadline = null,
    ): Response {
        if (config('keepalive.outbound_enabled') !== true) {
            throw new RuntimeException(
                'Outbound monitoring is disabled.'
            );
        }

        if ($timeoutSeconds < 1 || $timeoutSeconds > 30) {
            throw new RuntimeException(
                'Invalid monitoring timeout.'
            );
        }

        try {
            $destination = $this->urlPolicy->validate($url);
        } catch (InvalidArgumentException) {
            throw new UnsafeMonitorDestination(
                'The monitor URL violates the destination policy.'
            );
        }

        $this->ensureTimeRemains($deadline);
        $ip = $this->resolver->resolve(
            $destination['host']
        );
        $this->ensureTimeRemains($deadline);

        return $this->transport->get(
            $destination['url'],
            $ip,
            $timeoutSeconds
        );
    }

    private function ensureTimeRemains(?int $deadline): void
    {
        if ($deadline !== null && hrtime(true) >= $deadline) {
            throw new RuntimeException('The monitor check exceeded its deadline.');
        }
    }
}
