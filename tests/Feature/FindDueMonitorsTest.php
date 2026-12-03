<?php

use App\Models\Monitor;
use App\Models\User;
use App\Services\DnsLookup;
use App\Services\MonitorCheckRunner;
use App\Services\PinnedHttpTransport;
use Carbon\CarbonInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function createPreviewMonitor(User $owner, ?CarbonInterface $nextCheckAt, bool $active = true): Monitor
{
    $monitor = $owner->monitors()->make([
        'name' => 'Preview fixture',
        'url' => 'https://monitor.example.test/health',
        'interval_minutes' => 5,
        'is_active' => $active,
    ]);
    $monitor->next_check_at = $nextCheckAt;
    $monitor->save();

    return $monitor;
}

beforeEach(function () {
    config(['keepalive.outbound_enabled' => false]);
    Http::preventStrayRequests();
    Http::fake([]);
    $this->mock(DnsLookup::class)->shouldNotReceive('lookup');
    $this->mock(PinnedHttpTransport::class)->shouldNotReceive('get');
    $this->mock(MonitorCheckRunner::class)->shouldNotReceive('check');
});

it('selects only active scheduled monitors due at or before the cutoff', function () {
    $now = $this->freezeSecond();
    $owner = User::factory()->create();

    $past = createPreviewMonitor($owner, $now->copy()->subSecond());
    $exact = createPreviewMonitor($owner, $now);
    createPreviewMonitor($owner, $now->copy()->addSecond());
    createPreviewMonitor($owner, $now->copy()->subMinute(), false);
    createPreviewMonitor($owner, null);

    $ids = Monitor::query()->dueForCheck($now)->orderBy('id')->pluck('id')->all();

    expect($ids)->toBe([$past->id, $exact->id]);
});

it('previews due monitors by scheduled time and then ascending ID', function () {
    $now = $this->freezeSecond();
    $owner = User::factory()->create();

    $latest = createPreviewMonitor($owner, $now);
    $first = createPreviewMonitor($owner, $now->copy()->subMinute());
    $second = createPreviewMonitor($owner, $now->copy()->subMinute());
    createPreviewMonitor($owner, $now->copy()->addSecond());

    $this->artisan('monitors:due')
        ->expectsOutput('Due monitors in this batch: 3')
        ->expectsTable(['ID', 'Interval (minutes)', 'Next check (UTC)'], [
            [$first->id, 5, $first->getRawOriginal('next_check_at')],
            [$second->id, 5, $second->getRawOriginal('next_check_at')],
            [$latest->id, 5, $latest->getRawOriginal('next_check_at')],
        ])
        ->assertSuccessful();
});

it('limits each preview to the first one hundred due monitors', function () {
    $now = $this->freezeSecond();
    $owner = User::factory()->create();
    $rows = [];

    for ($index = 0; $index < 101; $index++) {
        $monitor = createPreviewMonitor($owner, $now);
        $rows[] = [$monitor->id, 5, $monitor->getRawOriginal('next_check_at')];
    }

    $this->artisan('monitors:due')
        ->expectsOutput('Due monitors in this batch: 100')
        ->expectsTable(['ID', 'Interval (minutes)', 'Next check (UTC)'], array_slice($rows, 0, 100))
        ->assertSuccessful();
});

it('returns a successful exit code when no monitors are due', function () {
    $now = $this->freezeSecond();
    createPreviewMonitor(User::factory()->create(), $now->copy()->addMinute());

    $this->artisan('monitors:due')
        ->expectsOutput('No monitors are due for checking.')
        ->assertSuccessful();
});

it('previews without changing monitor state, saving history, or dispatching work', function () {
    $now = $this->freezeSecond();
    $monitor = createPreviewMonitor(User::factory()->create(), $now->copy()->subMinute());
    $monitor->status = 'up';
    $monitor->last_checked_at = $now->copy()->subHour();
    $monitor->save();

    $before = $monitor->fresh()->getRawOriginal();
    Bus::fake();
    Queue::fake();

    $this->artisan('monitors:due')
        ->expectsOutput('Due monitors in this batch: 1')
        ->assertSuccessful();

    expect($monitor->fresh()->getRawOriginal())->toBe($before);
    $this->assertDatabaseCount('health_checks', 0);
    $this->assertDatabaseCount('incidents', 0);
    Bus::assertNothingDispatched();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('registers the preview every minute in the local environment only', function () {
    $event = collect(app(Schedule::class)->events())
        ->sole(fn (Event $event) => str_ends_with($event->command ?? '', ' monitors:due'));

    expect($event->expression)->toBe('* * * * *')
        ->and($event->environments)->toBe(['local']);

    $this->app->instance('env', 'local');
    expect($event->isDue($this->app))->toBeTrue();

    $this->app->instance('env', 'production');
    expect($event->isDue($this->app))->toBeFalse();
});

it('has a migrated index starting with activity and scheduled time', function () {
    $indexes = Schema::getIndexes('monitors');

    expect(collect($indexes)->contains(
        fn (array $index) => array_slice($index['columns'], 0, 2) === ['is_active', 'next_check_at'],
    ))->toBeTrue();
});
