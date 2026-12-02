<?php

namespace App\Services;

use App\Models\Monitor;
use App\Models\HealthCheck;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class HealthCheckService
{
    /**
     * Create a new class instance.
     */
    public function __construct(
        private HealthCheckProbe $probe
    ) {}

    public function check(
        Monitor $monitor,
        callable $sendRequest
    ): HealthCheck {
        $result = $this->probe->check($sendRequest);

        return DB::transaction(function () use ($monitor, $result): HealthCheck {
            $healthCheck = $monitor->healthChecks()->create([
                'status' => $result['status'],
                'status_code' => $result['status_code'],
                'response_time_ms' => $result['response_time_ms'],
                'error_message' => $result['error_message'],
                'checked_at' => now('UTC'),
            ]);

            if (! $healthCheck->exists) {
                throw new RuntimeException('Failed to create health check.');
            }

            $monitor->status = $healthCheck->status;
            $monitor->last_checked_at = $healthCheck->checked_at;

            if (!$monitor->save()) {
                throw new RuntimeException('Failed to update monitor state');
            }

            return $healthCheck;
        });
    }
}
