<?php

use App\Models\HealthCheck;
use App\Models\Monitor;
use App\Models\User;
use App\Services\HealthCheckService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();

    $this->monitor = User::factory()->create()->monitors()->create([
        'name' => 'Fixture monitor',
        'url' => 'https://monitor.example.test/health',
    ]);
    $this->service = app(HealthCheckService::class);
});

it('persists a completed HTTP response', function (int $statusCode, string $expectedStatus) {
    Http::fake([$this->monitor->url => Http::response(status: $statusCode)]);

    $this->service->check($this->monitor, fn () => Http::get($this->monitor->url));

    $stored = $this->monitor->healthChecks()->sole();

    expect($stored->status)->toBe($expectedStatus)
        ->and($stored->status_code)->toBe($statusCode)
        ->and($stored->response_time_ms)->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($stored->error_message)->toBeNull();

    Http::assertSentCount(1);
})->with([
    'successful response' => [204, 'up'],
    'unsuccessful response' => [503, 'down'],
]);

it('persists a connection failure with null status code and response time', function () {
    Http::fake([$this->monitor->url => Http::failedConnection('Simulated transport details')]);

    $this->service->check($this->monitor, fn () => Http::get($this->monitor->url));

    $this->assertDatabaseHas('health_checks', [
        'monitor_id' => $this->monitor->getKey(),
        'status' => 'down',
        'status_code' => null,
        'response_time_ms' => null,
        'error_message' => 'Connection failed',
    ]);
});

it('associates the check with the supplied monitor even if another owner monitors the same URL', function () {
    $otherMonitor = User::factory()->create()->monitors()->create([
        'name' => 'Another owner monitor',
        'url' => $this->monitor->url,
    ]);
    Http::fake([$this->monitor->url => Http::response(status: 204)]);

    $this->service->check($this->monitor, fn () => Http::get($this->monitor->url));

    $stored = HealthCheck::query()->sole();

    expect($stored->monitor->is($this->monitor))->toBeTrue()
        ->and($otherMonitor->healthChecks()->exists())->toBeFalse();
});

it('creates a separate history row for each check', function () {
    Http::fake([
        $this->monitor->url => Http::sequence()->pushStatus(204)->pushStatus(503),
    ]);

    $this->service->check($this->monitor, fn () => Http::get($this->monitor->url));
    $this->service->check($this->monitor, fn () => Http::get($this->monitor->url));

    expect($this->monitor->healthChecks()->orderBy('id')->pluck('status_code')->all())
        ->toBe([204, 503]);
    Http::assertSentCount(2);
});

it('persists the checked at timestamp in UTC', function () {
    $this->travelTo(Carbon::parse('2026-12-02 09:30:00', 'Asia/Manila'));
    Http::fake([$this->monitor->url => Http::response(status: 204)]);

    $this->service->check($this->monitor, fn () => Http::get($this->monitor->url));

    $this->assertDatabaseHas('health_checks', [
        'monitor_id' => $this->monitor->getKey(),
        'checked_at' => '2026-12-02 01:30:00',
    ]);

    expect($this->monitor->healthChecks()->sole()->checked_at->toIso8601String())
        ->toBe('2026-12-02T01:30:00+00:00');
});

it('returns the persisted health check model', function () {
    Http::fake([$this->monitor->url => Http::response(status: 204)]);

    $result = $this->service->check($this->monitor, fn () => Http::get($this->monitor->url));

    expect($result)->toBeInstanceOf(HealthCheck::class)
        ->and($result->exists)->toBeTrue()
        ->and($result->is($this->monitor->healthChecks()->sole()))->toBeTrue();
});

it('saves monitor state from the persisted health check', function (?int $statusCode, string $expectedStatus) {
    $checkedAt = $this->freezeSecond();
    $this->monitor->status = $expectedStatus === 'up' ? 'down' : 'up';
    $this->monitor->last_checked_at = $checkedAt->copy()->subHour();
    $this->monitor->save();

    Http::fake([
        $this->monitor->url => $statusCode === null
            ? Http::failedConnection()
            : Http::response(status: $statusCode),
    ]);

    $check = $this->service->check($this->monitor, fn () => Http::get($this->monitor->url));
    $monitor = $this->monitor->fresh();

    expect($check->exists)->toBeTrue()
        ->and($check->status)->toBe($expectedStatus)
        ->and($monitor->status)->toBe($check->status)
        ->and($monitor->last_checked_at?->toIso8601String())->toBe($check->checked_at->toIso8601String());
})->with([
    'successful response' => [204, 'up'],
    'unsuccessful response' => [503, 'down'],
    'connection failure' => [null, 'down'],
]);

it('preserves downtime history across repeated failures and recovery', function () {
    Http::fake([
        $this->monitor->url => Http::sequence()->pushStatus(503)->pushStatus(503)->pushStatus(204),
    ]);

    foreach (['down', 'down', 'up'] as $status) {
        $this->service->check($this->monitor, fn () => Http::get($this->monitor->url));

        expect($this->monitor->fresh()->status)->toBe($status);
    }

    $history = $this->monitor->healthChecks()->orderBy('id')->get();

    expect($history->pluck('status')->all())->toBe(['down', 'down', 'up'])
        ->and($history->pluck('status_code')->all())->toBe([503, 503, 204]);
    Http::assertSentCount(3);
});

it('uses the stored check timestamp even when the clock advances during persistence', function () {
    $checkedAt = $this->freezeSecond();
    HealthCheck::created(fn () => $this->travel(1)->seconds());
    Http::fake([$this->monitor->url => Http::response(status: 204)]);

    $this->service->check($this->monitor, fn () => Http::get($this->monitor->url));

    $storedCheck = $this->monitor->healthChecks()->sole();

    expect(now('UTC')->getTimestamp())->toBe($checkedAt->getTimestamp() + 1)
        ->and($storedCheck->checked_at->getTimestamp())->toBe($checkedAt->getTimestamp())
        ->and($this->monitor->fresh()->last_checked_at?->getTimestamp())->toBe($checkedAt->getTimestamp());
});

it('preserves monitor settings and scheduling fields', function (bool $isActive) {
    $this->monitor->interval_minutes = 15;
    $this->monitor->timeout_seconds = 7;
    $this->monitor->is_active = $isActive;
    $this->monitor->next_check_at = $isActive ? now('UTC')->addMinutes(15)->startOfSecond() : null;
    $this->monitor->save();

    $fields = ['user_id', 'name', 'url', 'interval_minutes', 'timeout_seconds', 'is_active', 'next_check_at'];
    $expected = $this->monitor->only($fields);
    Http::fake([$this->monitor->url => Http::response(status: 204)]);

    $runCheck = fn () => $this->service->check($this->monitor, fn () => Http::get($this->monitor->url));

    if ($isActive) {
        $runCheck();
        $this->assertDatabaseCount('health_checks', 1);
    } else {
        expect($runCheck)->toThrow(RuntimeException::class, 'The monitor was paused before the check completed.');
        $this->assertDatabaseCount('health_checks', 0);
    }

    expect($this->monitor->fresh()->only($fields))->toEqual($expected);
})->with([
    'active monitor with a future check' => [true],
    'paused monitor with no scheduled check' => [false],
]);

it('rolls back both writes when saving the monitor fails after its update', function () {
    Monitor::updated(static function (): void {
        throw new RuntimeException('Simulated monitor save failure');
    });
    Http::fake([$this->monitor->url => Http::response(status: 204)]);

    expect(fn () => $this->service->check($this->monitor, fn () => Http::get($this->monitor->url)))
        ->toThrow(RuntimeException::class, 'Simulated monitor save failure');

    $monitor = $this->monitor->fresh();

    expect($monitor->healthChecks()->exists())->toBeFalse()
        ->and($monitor->status)->toBe('pending')
        ->and($monitor->last_checked_at)->toBeNull();
});

it('sends HTTP before the write transaction and reads the monitor before creating history', function () {
    $transactionLevel = DB::transactionLevel();
    $operations = [];

    Monitor::retrieved(static function () use (&$operations): void {
        $operations[] = ['read monitor', DB::transactionLevel()];
    });
    HealthCheck::creating(static function () use (&$operations): void {
        $operations[] = ['create history', DB::transactionLevel()];
    });

    Http::fake([
        $this->monitor->url => static function () use (&$operations) {
            $operations[] = ['send HTTP', DB::transactionLevel()];

            return Http::response(status: 204);
        },
    ]);

    $this->service->check($this->monitor, fn () => Http::get($this->monitor->url));

    expect($operations)->toBe([
        ['send HTTP', $transactionLevel],
        ['read monitor', $transactionLevel + 1],
        ['create history', $transactionLevel + 1],
    ]);
    Http::assertSentCount(1);
});

it('rolls back the history insert when the monitor save returns false', function () {
    Monitor::updating(static fn (): bool => false);
    Http::fake([$this->monitor->url => Http::response(status: 204)]);

    expect(fn () => $this->service->check($this->monitor, fn () => Http::get($this->monitor->url)))
        ->toThrow(RuntimeException::class);

    $monitor = $this->monitor->fresh();

    expect($monitor->healthChecks()->exists())->toBeFalse()
        ->and($monitor->status)->toBe('pending')
        ->and($monitor->last_checked_at)->toBeNull();
});

it('leaves monitor state unchanged when the history insert is canceled', function () {
    HealthCheck::creating(static fn (): bool => false);
    Http::fake([$this->monitor->url => Http::response(status: 204)]);

    $failure = null;

    try {
        $this->service->check($this->monitor, fn () => Http::get($this->monitor->url));
    } catch (Throwable $exception) {
        $failure = $exception;
    }

    $monitor = $this->monitor->fresh();

    expect($monitor->healthChecks()->exists())->toBeFalse()
        ->and($monitor->status)->toBe('pending')
        ->and($monitor->last_checked_at)->toBeNull()
        ->and($failure)->toBeInstanceOf(Throwable::class);
});
