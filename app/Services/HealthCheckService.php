<?php

namespace App\Services;

use App\Models\HealthCheck;
use App\Models\Monitor;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class HealthCheckService
{
    public function __construct(
        private HealthCheckProbe $probe
    ) {}

    public function check(
        Monitor $monitor,
        callable $sendRequest,
    ): HealthCheck {
        $scheduleVersion = (int) $monitor->schedule_version;

        return $this->persist($monitor, $this->probe->check($sendRequest), $scheduleVersion);
    }

    public function completeAttempt(Monitor $monitor, array $result, int $deadline): HealthCheck
    {
        return $this->persist($monitor, $result, (int) $monitor->schedule_version, $deadline);
    }

    private function persist(Monitor $monitor, array $result, int $scheduleVersion, ?int $deadline = null): HealthCheck
    {
        $attemptToken = $monitor->check_attempt_token;

        return DB::transaction(
            function () use (
                $monitor,
                $result,
                $scheduleVersion,
                $attemptToken,
                $deadline,
            ): HealthCheck {
                $lockedMonitor = Monitor::query()
                    ->lockForUpdate()
                    ->findOrFail($monitor->getKey());

                if (! $lockedMonitor->is_active) {
                    throw new RuntimeException(
                        'The monitor was paused before the check completed.'
                    );
                }

                if ($lockedMonitor->schedule_version !== $scheduleVersion) {
                    throw new RuntimeException(
                        'The monitoring configuration changed during the check.'
                    );
                }

                $checkedAt = now('UTC');

                if ($deadline !== null && (
                    $attemptToken === null
                    || $lockedMonitor->check_attempt_token !== $attemptToken
                    || $lockedMonitor->check_attempt_expires_at === null
                    || $lockedMonitor->check_attempt_expires_at->lessThanOrEqualTo($checkedAt)
                )) {
                    throw new RuntimeException('The check attempt is no longer current.');
                }

                if ($deadline !== null && hrtime(true) >= $deadline) {
                    throw new RuntimeException('The monitor check exceeded its deadline.');
                }

                $healthCheck = $lockedMonitor->healthChecks()->create([
                    'status' => $result['status'],
                    'status_code' => $result['status_code'],
                    'response_time_ms' => $result['response_time_ms'],
                    'error_message' => $result['error_message'],
                    'checked_at' => $checkedAt,
                ]);

                if (! $healthCheck->exists) {
                    throw new RuntimeException(
                        'Failed to create health check.'
                    );
                }

                $lockedMonitor->status = $healthCheck->status;
                $lockedMonitor->last_checked_at = $healthCheck->checked_at;

                if ($deadline !== null) {
                    $lockedMonitor->next_check_at = $healthCheck->checked_at
                        ->copy()->addMinutes($lockedMonitor->interval_minutes);
                    $lockedMonitor->check_attempt_token = null;
                    $lockedMonitor->check_attempt_expires_at = null;
                }

                if (! $lockedMonitor->save()) {
                    throw new RuntimeException(
                        'Failed to update monitor state.'
                    );
                }

                return $healthCheck;
            }
        );
    }
}
