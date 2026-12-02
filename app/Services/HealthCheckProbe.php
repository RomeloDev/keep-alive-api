<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;

class HealthCheckProbe
{
    /**
     * Create a new class instance.
     */
    public function __construct()
    {
        //
    }

    public function check(callable $sendRequest): array
    {
        try {
            $startedAt = hrtime(true);

            $response = $sendRequest();

            $elapsedNanoseconds = hrtime(true) - $startedAt;
            $responseTimeMs = intdiv($elapsedNanoseconds, 1_000_000);

            $status = 'down';

            if ($response->successful()) {
                $status = 'up';
            }

            return [
                'status' => $status,
                'status_code' => $response->status(),
                'error_message' => null,
                'response_time_ms' => $responseTimeMs,
            ];
        } catch(ConnectionException) {
            return [
                'status' => 'down',
                'status_code' => null,
                'error_message' => 'Connection failed',
                'response_time_ms' => null,
            ];
        }
    }
}
