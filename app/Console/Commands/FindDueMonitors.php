<?php

namespace App\Console\Commands;

use App\Models\Monitor;
use Illuminate\Console\Command;

class FindDueMonitors extends Command
{
    protected $signature = 'monitors:due';

    protected $description = 'Preview monitors that are due for checking';

    public function handle(): int
    {
        $now = now('UTC');

        $monitors = Monitor::query()
            ->dueForCheck($now)
            ->orderBy('next_check_at')
            ->orderBy('id')
            ->limit(100)
            ->get([
                'id',
                'interval_minutes',
                'next_check_at',
            ]);

        if ($monitors->isEmpty()) {
            $this->info('No monitors are due for checking.');

            return self::SUCCESS;
        }

        $this->info(
            "Due monitors in this batch: {$monitors->count()}"
        );

        $this->table(
            ['ID', 'Interval (minutes)', 'Next check (UTC)'],
            $monitors->map(fn (Monitor $monitor) => [
                $monitor->id,
                $monitor->interval_minutes,
                $monitor->getRawOriginal('next_check_at'),
            ])->all()
        );

        return self::SUCCESS;
    }
}
