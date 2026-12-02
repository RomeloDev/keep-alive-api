<?php

namespace App\Services;

use App\Exceptions\UnsafeMonitorDestination;
use App\Models\Monitor;
use Closure;
use CurlHandle;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use RuntimeException;

class PinnedHttpTransport
{
    private const MAX_BODY_BYTES = 1_048_576;

    private const MAX_HEADER_BYTES = 32_768;

    public function __construct(
        private MonitorUrlPolicy $urlPolicy,
    ) {}

    public function get(
        string $url,
        string $ip,
        int $timeoutSeconds,
    ): Response {
        if (config('keepalive.outbound_enabled') !== true) {
            throw new RuntimeException(
                'Outbound monitoring is disabled.'
            );
        }

        $destination = $this->urlPolicy->validate($url);

        if (!PublicIpv4Resolver::isPublic($ip)) {
            throw new UnsafeMonitorDestination(
                'The destination address is prohibited.'
            );
        }

        if ($timeoutSeconds < 1 || $timeoutSeconds > 30) {
            throw new RuntimeException(
                'Invalid monitoring timeout.'
            );
        }

        if (!extension_loaded('curl')) {
            throw new RuntimeException(
                'The PHP cURL extension is required.'
            );
        }

        $handle = curl_init();

        if ($handle === false) {
            throw new RuntimeException(
                'Unable to initialize the HTTP transport.'
            );
        }

        try {
            $options = $this->buildOptions(
                $destination,
                $ip,
                $timeoutSeconds
            );

            if (!curl_setopt_array($handle, $options)) {
                throw new RuntimeException(
                    'Unable to configure the HTTP transport.'
                );
            }

            $completed = curl_exec($handle);

            if ($completed === false) {
                throw new ConnectionException(
                    'HTTP transfer failed.'
                );
            }

            $connectedIp = curl_getinfo(
                $handle,
                CURLINFO_PRIMARY_IP
            );

            if ($connectedIp !== $ip) {
                throw new UnsafeMonitorDestination(
                    'The connected address did not match the approved address.'
                );
            }

            $statusCode = (int) curl_getinfo(
                $handle,
                CURLINFO_RESPONSE_CODE
            );

            if ($statusCode < 200 || $statusCode > 599) {
                throw new RuntimeException(
                     'No valid final HTTP response was received.'
                );
            }

            return new Response(
                new PsrResponse($statusCode)
            );
        } finally {
            unset($handle);
        }
    }

    protected function buildOptions(
        array $destination,
        string $ip,
        int $timeoutSeconds,
    ): array {
        $options = [
            CURLOPT_URL => $destination['url'],
            CURLOPT_HTTPGET => true,

            CURLOPT_RESOLVE => [
                sprintf(
                    '%s:%d:%s',
                    $destination['host'],
                    $destination['port'],
                    $ip
                ),
            ],

            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,

            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,

            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',

            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,

            CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSeconds),
            CURLOPT_TIMEOUT => $timeoutSeconds,

            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,

            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_FAILONERROR => false,

            CURLOPT_USERAGENT => 'KeepAlive-Monitor/1.0',

            CURLOPT_HTTPHEADER => [
                'Accept: */*',
                'Accept-Encoding: identity',
            ],

            CURLOPT_WRITEFUNCTION => $this->boundedWriter(
                self::MAX_BODY_BYTES
            ),

            CURLOPT_HEADERFUNCTION => $this->boundedWriter(
                self::MAX_HEADER_BYTES
            ),
        ];

        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'HTTP,HTTPS';
        } else {
            $options[CURLOPT_PROTOCOLS] =
                CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        return $options;
    }

    private function boundedWriter(int $limit): Closure
    {
        $received = 0;

        return static function (
            CurlHandle $handle,
            string $chunk
        ) use (&$received, $limit): int {
            $length = strlen($chunk);

            if ($received + $length > $limit) {
                return 0;
            }

            $received += $length;

            return $length;
        };
    }
}
