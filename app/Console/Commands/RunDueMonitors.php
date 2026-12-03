<?php

namespace App\Console\Commands;

use App\Models\Monitor;
use App\Services\MonitorCheckRunner;
use Illuminate\Console\Command;
use Throwable;

class RunDueMonitors extends Command
{
    protected $signature = 'monitors:run-due';

    protected $description = 'Run a batch of due monitoring checks';

    public function handle(MonitorCheckRunner $runner): int
    {
        if (config('keepalive.outbound_enabled') !== true) {
            $this->warn('Outbound monitoring is disabled.');

            return self::SUCCESS;
        }

        $now = now('UTC');
        $ids = Monitor::query()
            ->useWritePdo()
            ->dueForCheck($now)
            ->withoutLiveCheckClaim($now)
            ->orderBy('next_check_at')
            ->orderBy('id')
            ->limit(100)
            ->pluck('id');

        $completed = 0;
        $failed = 0;

        foreach ($ids as $id) {
            try {
                if ($runner->checkDue($id) !== null) {
                    $completed++;
                }
            } catch (Throwable) {
                $failed++;
                $this->error("Check for monitor {$id} could not be completed.");
            }
        }

        $this->info("Completed checks: {$completed}. Failed checks: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
