<?php

namespace App\Services;

use App\Exceptions\MonitorCheckProcessStillRunning;
use App\Models\HealthCheck;
use App\Models\Monitor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class MonitorCheckRunner
{
    private const CHECK_LEASE_SECONDS = 60;

    private const CHECK_DEADLINE_NANOSECONDS = 45_000_000_000;

    /**
     * Create a new class instance.
     */
    public function __construct(
        private SecureMonitorHttpClient $client,
        private HealthCheckService $healthChecks,
        private MonitorCheckProcess $checkProcess,
    ) {}

    public function check(Monitor $monitor): HealthCheck
    {
        $monitor = Monitor::query()
            ->useWritePdo()
            ->findOrFail($monitor->getKey());

        if (! $monitor->is_active) {
            throw new RuntimeException(
                'The monitor is paused.'
            );
        }

        return $this->healthChecks->check(
            $monitor,
            fn () => $this->client->get($monitor->url, (int) $monitor->timeout_seconds),
        );
    }

    public function checkDue(int $monitorId): ?HealthCheck
    {
        if (config('keepalive.outbound_enabled') !== true) {
            return null;
        }

        $claim = DB::transaction(function () use ($monitorId): ?array {
            $now = now('UTC');
            $monitor = Monitor::query()
                ->whereKey($monitorId)
                ->dueForCheck($now)
                ->withoutLiveCheckClaim($now)
                ->lockForUpdate()
                ->first();

            if ($monitor === null) {
                return null;
            }

            $deadline = hrtime(true) + self::CHECK_DEADLINE_NANOSECONDS;
            $monitor->check_attempt_expires_at = now('UTC')->addSeconds(self::CHECK_LEASE_SECONDS);
            $monitor->check_attempt_token = Str::uuid()->toString();

            if (! $monitor->save()) {
                throw new RuntimeException('Failed to claim the monitor.');
            }

            return [$monitor, $deadline];
        });

        if ($claim === null) {
            return null;
        }

        [$monitor, $deadline] = $claim;

        try {
            $result = $this->checkProcess->check($monitor->url, (int) $monitor->timeout_seconds, $deadline);

            return $this->healthChecks->completeAttempt($monitor, $result, $deadline);
        } catch (MonitorCheckProcessStillRunning $exception) {
            // Leave the claim in place while the old process might still be doing network work.
            throw $exception;
        } catch (Throwable $exception) {
            $this->releaseFailedAttempt($monitor);

            throw $exception;
        }
    }

    private function releaseFailedAttempt(Monitor $monitor): void
    {
        $now = now('UTC');
        $claim = Monitor::query()
            ->whereKey($monitor->getKey())
            ->where('check_attempt_token', $monitor->check_attempt_token);
        $release = ['check_attempt_token' => null, 'check_attempt_expires_at' => null];

        $deferred = (clone $claim)
            ->dueForCheck($now)
            ->where('schedule_version', $monitor->schedule_version)
            ->where('check_attempt_expires_at', '>', $now)
            ->update($release + ['next_check_at' => $now->copy()->addMinute()]);

        if ($deferred === 0) {
            $claim->update($release);
        }
    }
}
