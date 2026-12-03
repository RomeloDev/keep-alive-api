<?php

use App\Exceptions\MonitorCheckProcessStillRunning;
use App\Exceptions\UnsafeMonitorDestination;
use App\Models\Monitor;
use App\Models\User;
use App\Services\HealthCheckService;
use App\Services\MonitorCheckProcess;
use App\Services\MonitorCheckRunner;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    config(['keepalive.outbound_enabled' => true]);
    $this->now = $this->freezeSecond();
    $this->monitor = User::factory()->create()->monitors()->create([
        'name' => 'Deadline fixture',
        'url' => 'https://monitor.example.test/health',
    ]);
    $this->monitor->next_check_at = $this->now;
    $this->monitor->save();
    $this->marker = tempnam(sys_get_temp_dir(), 'keepalive-check-');
});

afterEach(function () {
    foreach ([$this->marker, $this->marker.'.lock'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
});

function useFakeMonitorCheckProcess(string $mode, string $marker): void
{
    app()->instance(MonitorCheckProcess::class, new class($mode, $marker) extends MonitorCheckProcess
    {
        public function __construct(private string $mode, private string $marker) {}

        public function check(string $url, int $timeoutSeconds, int $deadline): array
        {
            $now = hrtime(true);
            expect(($deadline - $now) / 1_000_000_000)->toBeBetween(44, 45);

            return parent::check($url, $timeoutSeconds, min($deadline, $now + 2_000_000_000));
        }

        protected function command(): array
        {
            return [PHP_BINARY, base_path('tests/monitor-probe-worker.php'), $this->mode, $this->marker];
        }
    });
}

it('terminates an overdue fake and releases its claim after the child exits', function (string $mode, string $stages) {
    useFakeMonitorCheckProcess($mode, $this->marker);

    $started = hrtime(true);
    expect(fn () => app(MonitorCheckRunner::class)->checkDue($this->monitor->id))
        ->toThrow(RuntimeException::class, 'The monitor check exceeded its deadline.');
    expect((hrtime(true) - $started) / 1_000_000_000)->toBeLessThan(5)
        ->and(file_get_contents($this->marker))->toBe($stages);

    // The child holds this lock throughout DNS and HTTP. Acquiring it proves the child released it.
    $lock = fopen($this->marker.'.lock', 'r+');
    try {
        expect(flock($lock, LOCK_EX | LOCK_NB))->toBeTrue();
    } finally {
        fclose($lock);
    }

    $monitor = $this->monitor->fresh();
    expect($monitor->status)->toBe('pending')
        ->and($monitor->last_checked_at)->toBeNull()
        ->and($monitor->check_attempt_token)->toBeNull()
        ->and($monitor->check_attempt_expires_at)->toBeNull()
        ->and($monitor->next_check_at->equalTo($this->now->copy()->addMinute()))->toBeTrue();
    $this->assertDatabaseCount('health_checks', 0);
})->with([
    'DNS exceeds the whole deadline' => ['slow-dns', "dns\n"],
    'HTTP inherits time already spent in DNS' => ['slow-http', "dns\nhttp\n"],
]);

it('persists the existing probe classification from the child', function (string $mode, ?int $code, string $status) {
    useFakeMonitorCheckProcess($mode, $this->marker);

    $check = app(MonitorCheckRunner::class)->checkDue($this->monitor->id);

    expect(file_get_contents($this->marker))->toBe("dns\nhttp\n")
        ->and($check->exists)->toBeTrue()
        ->and($check->status)->toBe($status)
        ->and($check->status_code)->toBe($code);
    if ($code === null) {
        expect($check->response_time_ms)->toBeNull()
            ->and($check->error_message)->toBe('Connection failed');
    } else {
        expect($check->response_time_ms)->toBeInt()->toBeGreaterThanOrEqual(0)
            ->and($check->error_message)->toBeNull();
    }

    expect($this->monitor->fresh()->status)->toBe($status)
        ->and($this->monitor->fresh()->check_attempt_token)->toBeNull();
    $this->assertDatabaseCount('health_checks', 1);
})->with([
    'successful' => ['success', 204, 'up'],
    'HTTP error' => ['http-error', 503, 'down'],
    'connection failure' => ['connection-failure', null, 'down'],
]);

it('preserves a destination rejection from the child without recording downtime', function () {
    useFakeMonitorCheckProcess('policy-failure', $this->marker);

    expect(fn () => app(MonitorCheckRunner::class)->checkDue($this->monitor->id))->toThrow(UnsafeMonitorDestination::class)
        ->and(file_get_contents($this->marker))->toBe("dns\n")
        ->and($this->monitor->fresh()->status)->toBe('pending');
    $this->assertDatabaseCount('health_checks', 0);
});

it('does not start a child if the budget is already exhausted', function () {
    $process = new class extends MonitorCheckProcess
    {
        protected function command(): array
        {
            throw new LogicException('The worker should not start.');
        }
    };

    expect(fn () => $process->check($this->monitor->url, 10, hrtime(true)))
        ->toThrow(RuntimeException::class, 'The monitor check exceeded its deadline.');
});

it('rejects a result when time expires during the monitor read inside the completion transaction', function () {
    $this->monitor->forceFill([
        'check_attempt_token' => 'adb37efb-e02e-4497-8740-934772b0140f',
        'check_attempt_expires_at' => $this->now->copy()->addMinute(),
    ])->save();
    $level = DB::transactionLevel();
    DB::listen(function (QueryExecuted $query) use ($level) {
        if (str_starts_with($query->sql, 'select * from "monitors"')) {
            expect(DB::transactionLevel())->toBe($level + 1);
            usleep(250_000);
        }
    });

    expect(fn () => app(HealthCheckService::class)->completeAttempt($this->monitor, [
        'status' => 'up', 'status_code' => 204, 'response_time_ms' => 10, 'error_message' => null,
    ], hrtime(true) + 200_000_000))->toThrow(RuntimeException::class, 'The monitor check exceeded its deadline.');
    $this->assertDatabaseCount('health_checks', 0);
    $this->assertDatabaseHas('monitors', ['id' => $this->monitor->id, 'status' => 'pending', 'last_checked_at' => null]);
});

it('keeps the claim when the process could not be confirmed stopped', function () {
    $this->mock(MonitorCheckProcess::class)->shouldReceive('check')->once()
        ->andThrow(new MonitorCheckProcessStillRunning('The monitor check process could not be stopped.'));

    $runner = app(MonitorCheckRunner::class);
    expect(fn () => $runner->checkDue($this->monitor->id))->toThrow(MonitorCheckProcessStillRunning::class)
        ->and($runner->checkDue($this->monitor->id))->toBeNull();

    $monitor = $this->monitor->fresh();
    expect($monitor->check_attempt_token)->not->toBeNull()
        ->and($monitor->check_attempt_expires_at->equalTo($this->now->copy()->addMinute()))->toBeTrue()
        ->and($monitor->next_check_at->equalTo($this->now))->toBeTrue();
    $this->assertDatabaseCount('health_checks', 0);
});

it('keeps a replacement claim when an overdue attempt fails', function () {
    $replacement = '5f16b31f-c10d-4290-a45f-b87c3d588f4b';
    $this->mock(MonitorCheckProcess::class)->shouldReceive('check')->once()->andReturnUsing(function () use ($replacement) {
        $this->travel(60)->seconds();
        Monitor::query()->whereKey($this->monitor->id)->update([
            'check_attempt_token' => $replacement,
            'check_attempt_expires_at' => now('UTC')->addMinute(),
        ]);

        throw new RuntimeException('The monitor check exceeded its deadline.');
    });

    expect(fn () => app(MonitorCheckRunner::class)->checkDue($this->monitor->id))
        ->toThrow(RuntimeException::class, 'The monitor check exceeded its deadline.')
        ->and($this->monitor->fresh()->check_attempt_token)->toBe($replacement);
    $this->assertDatabaseCount('health_checks', 0);
});
