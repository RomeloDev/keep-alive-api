<?php

use App\Exceptions\UnsafeMonitorDestination;
use App\Models\Monitor;
use App\Models\User;
use App\Services\DnsLookup;
use App\Services\HealthCheckProbe;
use App\Services\MonitorCheckProcess;
use App\Services\MonitorCheckRunner;
use App\Services\PinnedHttpTransport;
use App\Services\SecureMonitorHttpClient;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    config(['keepalive.outbound_enabled' => true]);

    $this->now = $this->freezeSecond();
    $this->owner = User::factory()->create();
    $this->monitor = $this->owner->monitors()->create([
        'name' => 'Due fixture',
        'url' => 'https://monitor.example.test/health',
        'interval_minutes' => 5,
    ]);
    $this->monitor->next_check_at = $this->now->copy()->subHour();
    $this->monitor->save();
    $this->dns = $this->mock(DnsLookup::class);
    $this->dns->shouldReceive('lookup')->with('monitor.example.test')
        ->andReturn([['type' => 'A', 'ip' => '1.1.1.1']])->byDefault();
    $this->transport = $this->mock(PinnedHttpTransport::class);
    $this->checkProcess = $this->mock(MonitorCheckProcess::class);
    $this->checkProcess->shouldReceive('check')->andReturnUsing(
        fn (string $url, int $timeout, int $deadline) => app(HealthCheckProbe::class)->check(
            fn () => app(SecureMonitorHttpClient::class)->get($url, $timeout, $deadline),
        ),
    )->byDefault();
    $this->runner = app(MonitorCheckRunner::class);
});

it('skips the command and runner when outbound monitoring is disabled', function () {
    config(['keepalive.outbound_enabled' => false]);
    $this->checkProcess->shouldNotReceive('check');
    $this->dns->shouldNotReceive('lookup');
    $this->transport->shouldNotReceive('get');

    $before = $this->monitor->fresh()->getRawOriginal();
    $this->artisan('monitors:run-due')->expectsOutput('Outbound monitoring is disabled.')->assertSuccessful();
    expect($this->runner->checkDue($this->monitor->id))->toBeNull()
        ->and($this->monitor->fresh()->getRawOriginal())->toBe($before);
});

it('completes a due check once and advances the schedule from the accepted timestamp', function (?int $status, string $expected) {
    $transport = $this->transport->shouldReceive('get')->once()
        ->with('https://monitor.example.test/health', '1.1.1.1', 10);
    if ($status === null) {
        $transport->andThrow(new ConnectionException('Synthetic transfer failure'));
    } else {
        $transport->andReturn(new Response(new PsrResponse($status)));
    }

    $this->artisan('monitors:run-due')->expectsOutput('Completed checks: 1. Failed checks: 0.')->assertSuccessful();
    $this->artisan('monitors:run-due')->expectsOutput('Completed checks: 0. Failed checks: 0.')->assertSuccessful();

    $monitor = $this->monitor->fresh();
    $check = $monitor->healthChecks()->sole();

    expect($check->status)->toBe($expected)
        ->and($check->status_code)->toBe($status)
        ->and($monitor->status)->toBe($expected)
        ->and($monitor->schedule_version)->toBe(0)
        ->and($monitor->last_checked_at->toIso8601String())->toBe($check->checked_at->toIso8601String())
        ->and($monitor->next_check_at->toIso8601String())->toBe($this->now->copy()->addMinutes(5)->toIso8601String())
        ->and($monitor->check_attempt_token)->toBeNull()
        ->and($monitor->check_attempt_expires_at)->toBeNull();
})->with([[204, 'up'], [503, 'down'], [null, 'down']]);

it('excludes paused, future and unscheduled monitors before DNS', function () {
    $this->dns->shouldNotReceive('lookup');
    $this->transport->shouldNotReceive('get');

    $this->monitor->is_active = false;
    $this->monitor->save();
    expect($this->runner->checkDue($this->monitor->id))->toBeNull();

    $this->monitor->is_active = true;
    $this->monitor->next_check_at = $this->now->copy()->addSecond();
    $this->monitor->save();
    expect($this->runner->checkDue($this->monitor->id))->toBeNull();

    $this->monitor->next_check_at = null;
    $this->monitor->save();
    expect($this->runner->checkDue($this->monitor->id))->toBeNull();
    $this->assertDatabaseCount('health_checks', 0);
});

it('runs at most one hundred eligible monitors in schedule order', function () {
    $this->dns->shouldNotReceive('lookup');
    $this->transport->shouldNotReceive('get');
    $runner = $this->mock(MonitorCheckRunner::class);
    $this->monitor->next_check_at = $this->now;
    $this->monitor->save();

    for ($index = 0; $index < 100; $index++) {
        $due = $this->monitor->replicate();
        $due->next_check_at = $this->now->copy()->subMinute();
        $due->save();
        $runner->shouldReceive('checkDue')->once()->ordered()->with($due->id)->andReturn(null);
    }

    $this->artisan('monitors:run-due')->expectsOutput('Completed checks: 0. Failed checks: 0.')->assertSuccessful();
});

it('holds the lease during HTTP without holding a write transaction', function () {
    $transactionLevel = DB::transactionLevel();
    $this->dns->shouldReceive('lookup')->once()->with('monitor.example.test')
        ->andReturn([['type' => 'A', 'ip' => '1.1.1.1']]);
    $this->transport->shouldReceive('get')->once()->andReturnUsing(function () use ($transactionLevel): Response {
        $claimed = $this->monitor->fresh();
        expect(DB::transactionLevel())->toBe($transactionLevel)
            ->and($claimed->check_attempt_token)->not->toBeNull()
            ->and($this->runner->checkDue($claimed->id))->toBeNull();

        return new Response(new PsrResponse(204));
    });

    expect($this->runner->checkDue($this->monitor->id)->exists)->toBeTrue();
    $this->assertDatabaseCount('health_checks', 1);
});

it('rejects an expired result and accepts a replacement attempt', function () {
    $this->transport->shouldReceive('get')->once()->andReturnUsing(function (): Response {
        $this->travel(60)->seconds();

        return new Response(new PsrResponse(204));
    });
    expect(fn () => $this->runner->checkDue($this->monitor->id))->toThrow(RuntimeException::class, 'The check attempt is no longer current.');
    $this->assertDatabaseCount('health_checks', 0);
    expect($this->monitor->fresh()->next_check_at->toIso8601String())->toBe($this->monitor->next_check_at->toIso8601String());

    $this->transport->shouldReceive('get')->once()->andReturn(new Response(new PsrResponse(503)));
    expect($this->runner->checkDue($this->monitor->id)->status)->toBe('down');
    $this->assertDatabaseCount('health_checks', 1);
});

it('reclaims an abandoned lease and prevents stale cleanup from clearing the replacement', function () {
    $this->transport->shouldReceive('get')->once()->andReturnUsing(function (): Response {
        $this->travel(60)->seconds();
        Monitor::query()->whereKey($this->monitor->id)->update([
            'check_attempt_token' => '61eccd94-0673-4277-b33b-6fc15598a872',
            'check_attempt_expires_at' => now('UTC')->addMinute(),
        ]);

        return new Response(new PsrResponse(204));
    });

    expect(fn () => $this->runner->checkDue($this->monitor->id))->toThrow(RuntimeException::class, 'The check attempt is no longer current.');
    expect($this->monitor->fresh()->check_attempt_token)->toBe('61eccd94-0673-4277-b33b-6fc15598a872');
    $this->assertDatabaseCount('health_checks', 0);

    $this->travel(60)->seconds();
    $this->transport->shouldReceive('get')->once()->andReturn(new Response(new PsrResponse(204)));
    expect($this->runner->checkDue($this->monitor->id)->status)->toBe('up');
    $this->assertDatabaseCount('health_checks', 1);
});

it('discards an in-flight result after pause and resume without overwriting the new schedule', function () {
    Sanctum::actingAs($this->owner);
    $this->transport->shouldReceive('get')->once()->andReturnUsing(function (): Response {
        $this->patchJson('/api/v1/monitors/'.$this->monitor->id.'/pause')->assertOk();
        $this->patchJson('/api/v1/monitors/'.$this->monitor->id.'/resume')->assertOk();

        return new Response(new PsrResponse(204));
    });

    expect(fn () => $this->runner->checkDue($this->monitor->id))->toThrow(RuntimeException::class, 'The monitoring configuration changed during the check.');
    $monitor = $this->monitor->fresh();
    expect($monitor->schedule_version)->toBe(2)
        ->and($monitor->next_check_at->toIso8601String())->toBe($this->now->toIso8601String())
        ->and($monitor->status)->toBe('pending')
        ->and($monitor->check_attempt_token)->toBeNull();
    $this->assertDatabaseCount('health_checks', 0);
});

it('defers a policy rejection without recording downtime or exposing the exception', function () {
    $this->transport->shouldReceive('get')->once()
        ->andThrow(new UnsafeMonitorDestination('Synthetic internal detail'));

    $this->artisan('monitors:run-due')
        ->expectsOutput("Check for monitor {$this->monitor->id} could not be completed.")
        ->expectsOutput('Completed checks: 0. Failed checks: 1.')
        ->doesntExpectOutputToContain('Synthetic internal detail')
        ->assertFailed();

    $monitor = $this->monitor->fresh();
    expect($monitor->status)->toBe('pending')
        ->and($monitor->last_checked_at)->toBeNull()
        ->and($monitor->next_check_at->toIso8601String())->toBe($this->now->copy()->addMinute()->toIso8601String())
        ->and($monitor->check_attempt_token)->toBeNull();
    $this->assertDatabaseCount('health_checks', 0);
});

it('rolls back the scheduled completion before releasing a failed attempt', function () {
    Monitor::updated(static function (Monitor $monitor): void {
        if ($monitor->isDirty('last_checked_at')) {
            throw new RuntimeException('Synthetic completion failure');
        }
    });
    $this->transport->shouldReceive('get')->once()->andReturn(new Response(new PsrResponse(204)));

    expect(fn () => $this->runner->checkDue($this->monitor->id))->toThrow(RuntimeException::class, 'Synthetic completion failure');
    $monitor = $this->monitor->fresh();
    expect($monitor->status)->toBe('pending')
        ->and($monitor->last_checked_at)->toBeNull()
        ->and($monitor->next_check_at->toIso8601String())->toBe($this->now->copy()->addMinute()->toIso8601String())
        ->and($monitor->check_attempt_token)->toBeNull();
    $this->assertDatabaseCount('health_checks', 0);
});
