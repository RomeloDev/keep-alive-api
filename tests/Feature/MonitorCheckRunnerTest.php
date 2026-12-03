<?php

use App\Exceptions\UnsafeMonitorDestination;
use App\Models\Monitor;
use App\Models\User;
use App\Services\DnsLookup;
use App\Services\MonitorCheckRunner;
use App\Services\PinnedHttpTransport;
use App\Services\PublicIpv4Resolver;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['keepalive.outbound_enabled' => true]);

    $this->monitor = User::factory()->create()->monitors()->create([
        'name' => 'Fixture monitor',
        'url' => 'HTTPS://Monitor.Example.TEST:443/Health',
        'timeout_seconds' => 17,
    ])->refresh();
    $this->dns = $this->mock(DnsLookup::class);
    $this->transport = $this->mock(PinnedHttpTransport::class);
});

it('uses the stored URL and timeout and persists a successful secure check', function () {
    $time = $this->freezeSecond();
    $this->dns->shouldNotReceive('lookup');
    $this->mock(PublicIpv4Resolver::class)->shouldReceive('resolve')->once()
        ->with('monitor.example.test')->andReturn('1.1.1.1');

    $this->transport->shouldReceive('get')->once()
        ->with('https://monitor.example.test/Health', '1.1.1.1', 17)
        ->andReturn(new Response(new PsrResponse(204)));

    $check = app(MonitorCheckRunner::class)->check($this->monitor);
    $monitor = $this->monitor->fresh();

    expect($check->is($monitor->healthChecks()->sole()))->toBeTrue()
        ->and($check->status_code)->toBe(204)
        ->and($check->status)->toBe('up')
        ->and($monitor->status)->toBe('up')
        ->and($monitor->last_checked_at->toIso8601String())->toBe($time->toIso8601String());
});

it('persists an up result when mocked DNS provides a valid public address through the real resolver', function () {
    $this->dns->shouldReceive('lookup')->once()->with('monitor.example.test')
        ->andReturn([['type' => 'A', 'ip' => '1.1.1.1']]);

    $this->transport->shouldReceive('get')->once()
        ->with('https://monitor.example.test/Health', '1.1.1.1', 17)
        ->andReturn(new Response(new PsrResponse(204)));

    $check = app(MonitorCheckRunner::class)->check($this->monitor);

    expect($check->status)->toBe('up')
        ->and($this->monitor->fresh()->status)->toBe('up');
});

it('uses the latest stored URL and timeout when the supplied monitor is stale', function () {
    Monitor::query()->whereKey($this->monitor->id)->update([
        'url' => 'HTTPS://Latest.Example.TEST:443/NewHealth',
        'timeout_seconds' => 8,
    ]);

    $this->dns->shouldReceive('lookup')->once()->with('latest.example.test')
        ->andReturn([['type' => 'A', 'ip' => '1.1.1.1']]);
    $this->transport->shouldReceive('get')->once()
        ->with('https://latest.example.test/NewHealth', '1.1.1.1', 8)
        ->andReturn(new Response(new PsrResponse(204)));

    $check = app(MonitorCheckRunner::class)->check($this->monitor);

    expect($check->is($this->monitor->healthChecks()->sole()))->toBeTrue()
        ->and($check->status_code)->toBe(204);
    $this->assertDatabaseHas('monitors', [
        'id' => $this->monitor->id,
        'url' => 'HTTPS://Latest.Example.TEST:443/NewHealth',
        'timeout_seconds' => 8,
    ]);
});

it('preserves the generic connection failure contract', function (string $failureSource) {
    if ($failureSource === 'DNS') {
        $this->dns->shouldReceive('lookup')->once()->with('monitor.example.test')->andReturn(false);
        $this->transport->shouldNotReceive('get');
    } else {
        $this->dns->shouldNotReceive('lookup');
        $this->mock(PublicIpv4Resolver::class)->shouldReceive('resolve')->once()->andReturn('1.1.1.1');
        $this->transport->shouldReceive('get')->once()
            ->andThrow(new ConnectionException('Synthetic internal transfer details'));
    }

    $check = app(MonitorCheckRunner::class)->check($this->monitor);

    expect($check->is($this->monitor->healthChecks()->sole()))->toBeTrue()
        ->and($check->status)->toBe('down')
        ->and($check->status_code)->toBeNull()
        ->and($check->response_time_ms)->toBeNull()
        ->and($check->error_message)->toBe('Connection failed')
        ->and($this->monitor->fresh()->status)->toBe('down');
})->with(['DNS', 'transport']);

it('leaves monitor state and history untouched on a security rejection', function (string $rejection) {
    if ($rejection === 'URL') {
        $this->monitor->url = 'https://monitor.example.test/health?mode=ready';
        $this->monitor->save();
        $this->dns->shouldNotReceive('lookup');
        $this->transport->shouldNotReceive('get');
    } elseif ($rejection === 'DNS') {
        $this->dns->shouldReceive('lookup')->once()->with('monitor.example.test')
            ->andReturn([['type' => 'A', 'ip' => '10.20.30.40']]);
        $this->transport->shouldNotReceive('get');
    } else {
        $this->dns->shouldNotReceive('lookup');
        $this->mock(PublicIpv4Resolver::class)->shouldReceive('resolve')->once()->andReturn('1.1.1.1');
        $this->transport->shouldReceive('get')->once()
            ->andThrow(new UnsafeMonitorDestination('Synthetic pinned address mismatch'));
    }

    $before = $this->monitor->fresh()->getAttributes();

    expect(fn () => app(MonitorCheckRunner::class)->check($this->monitor))
        ->toThrow(UnsafeMonitorDestination::class);

    expect($this->monitor->fresh()->getAttributes())->toBe($before);
    $this->assertDatabaseCount('health_checks', 0);
})->with(['URL', 'DNS', 'transport']);

it('rejects a paused monitor before DNS or transport', function () {
    $this->monitor->is_active = false;
    $this->monitor->save();
    $this->dns->shouldNotReceive('lookup');
    $this->transport->shouldNotReceive('get');

    expect(fn () => app(MonitorCheckRunner::class)->check($this->monitor))
        ->toThrow(RuntimeException::class, 'The monitor is paused.');

    $this->assertDatabaseCount('health_checks', 0);
});

it('cannot start a check using a stale active model after the stored monitor is paused', function () {
    Monitor::query()->whereKey($this->monitor->id)->update(['is_active' => false]);
    $lookups = 0;
    $this->dns->shouldReceive('lookup')->with('monitor.example.test')->andReturnUsing(function () use (&$lookups): false {
        $lookups++;

        return false;
    });
    $this->transport->shouldNotReceive('get');

    $failure = null;

    try {
        app(MonitorCheckRunner::class)->check($this->monitor);
    } catch (RuntimeException $exception) {
        $failure = $exception;
    }

    expect([
        'DNS lookups' => $lookups,
        'history rows' => $this->monitor->healthChecks()->count(),
        'status' => $this->monitor->fresh()->status,
    ])->toBe(['DNS lookups' => 0, 'history rows' => 0, 'status' => 'pending']);
    expect($failure)->toBeInstanceOf(RuntimeException::class);
});

it('does not write a check result when the monitor is paused in flight', function () {
    $this->monitor->next_check_at = now('UTC')->addMinutes(15);
    $this->monitor->save();
    $this->dns->shouldNotReceive('lookup');
    $this->mock(PublicIpv4Resolver::class)->shouldReceive('resolve')->once()->andReturn('1.1.1.1');
    $this->transport->shouldReceive('get')->once()->andReturnUsing(function (): Response {
        Monitor::query()->whereKey($this->monitor->id)->update([
            'is_active' => false,
            'next_check_at' => null,
        ]);

        return new Response(new PsrResponse(204));
    });

    try {
        app(MonitorCheckRunner::class)->check($this->monitor);
    } catch (RuntimeException) {
        // A runner may report the changed monitor by throwing.
    }

    $monitor = $this->monitor->fresh();
    expect([
        'active' => $monitor->is_active,
        'status' => $monitor->status,
        'last_checked_at' => $monitor->last_checked_at?->toIso8601String(),
        'next_check_at' => $monitor->next_check_at?->toIso8601String(),
        'history rows' => $monitor->healthChecks()->count(),
    ])->toBe([
        'active' => false,
        'status' => 'pending',
        'last_checked_at' => null,
        'next_check_at' => null,
        'history rows' => 0,
    ]);
});

it('rejects a monitor deleted before the check without starting DNS or HTTP', function () {
    Monitor::query()->whereKey($this->monitor->id)->delete();
    $this->dns->shouldNotReceive('lookup');
    $this->transport->shouldNotReceive('get');

    expect(fn () => app(MonitorCheckRunner::class)->check($this->monitor))
        ->toThrow(ModelNotFoundException::class);

    $this->assertDatabaseCount('health_checks', 0);
});

it('does not persist a result if the monitor is deleted during the request', function () {
    $this->dns->shouldReceive('lookup')->once()->with('monitor.example.test')
        ->andReturn([['type' => 'A', 'ip' => '1.1.1.1']]);
    $this->transport->shouldReceive('get')->once()->andReturnUsing(function (): Response {
        Monitor::query()->whereKey($this->monitor->id)->delete();

        return new Response(new PsrResponse(204));
    });

    expect(fn () => app(MonitorCheckRunner::class)->check($this->monitor))
        ->toThrow(ModelNotFoundException::class);

    $this->assertDatabaseMissing('monitors', ['id' => $this->monitor->id]);
    $this->assertDatabaseCount('health_checks', 0);
});
