<?php

use App\Models\Monitor;
use App\Models\User;
use App\Services\DnsLookup;
use App\Services\HealthCheckService;
use App\Services\PinnedHttpTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['keepalive.outbound_enabled' => false]);
    Http::preventStrayRequests();
    $this->mock(DnsLookup::class)->shouldNotReceive('lookup');
    $this->mock(PinnedHttpTransport::class)->shouldNotReceive('get');

    $this->now = $this->freezeSecond();
    $this->owner = User::factory()->create();
    $this->monitor = $this->owner->monitors()->make([
        'name' => 'Schedule fixture',
        'url' => 'https://monitor.example.test/health',
        'interval_minutes' => 5,
        'timeout_seconds' => 10,
    ]);
    $this->monitor->next_check_at = $this->now->copy()->addMinutes(5);
    $this->monitor->save();
    $this->monitor->refresh();
    $this->monitorPath = '/api/v1/monitors/'.$this->monitor->id;
});

it('migrates a scheduling version with a database default and integer model cast', function () {
    $column = collect(Schema::getColumns('monitors'))->sole('name', 'schedule_version');

    expect($column['nullable'])->toBeFalse()
        ->and($this->monitor->getCasts()['schedule_version'])->toBe('integer')
        ->and($this->monitor->schedule_version)->toBe(0);
    $this->assertDatabaseHas('monitors', ['id' => $this->monitor->id, 'schedule_version' => 0]);
});

it('increments the version for interval changes and schedules only active monitors', function (bool $active) {
    Sanctum::actingAs($this->owner);

    if (! $active) {
        $this->patchJson($this->monitorPath.'/pause')->assertOk();
    }

    $previousVersion = $this->monitor->fresh()->schedule_version;
    $this->patchJson($this->monitorPath, ['interval_minutes' => 15])->assertOk();

    $monitor = $this->monitor->fresh();
    expect($monitor->interval_minutes)->toBe(15)
        ->and($monitor->schedule_version)->toBe($previousVersion + 1)
        ->and($monitor->is_active)->toBe($active)
        ->and($monitor->next_check_at?->toIso8601String())->toBe(
            $active ? $this->now->copy()->addMinutes(15)->toIso8601String() : null,
        );
})->with(['active' => [true], 'paused' => [false]]);

it('does not change the schedule or version when interval and timeout are unchanged', function () {
    Sanctum::actingAs($this->owner);
    $previousSchedule = $this->monitor->next_check_at->toIso8601String();
    $this->travel(2)->minutes();

    $this->patchJson($this->monitorPath, ['interval_minutes' => '5', 'timeout_seconds' => '10'])->assertOk();

    $monitor = $this->monitor->fresh();
    expect($monitor->schedule_version)->toBe(0)
        ->and($monitor->next_check_at->toIso8601String())->toBe($previousSchedule);
});

it('increments the version after a timeout change and preserves the existing schedule', function () {
    Sanctum::actingAs($this->owner);
    $previousSchedule = $this->monitor->next_check_at->toIso8601String();
    $this->travel(2)->minutes();

    $this->patchJson($this->monitorPath, ['timeout_seconds' => 20])->assertOk();

    $monitor = $this->monitor->fresh();
    expect($monitor->timeout_seconds)->toBe(20)
        ->and($monitor->schedule_version)->toBe(1)
        ->and($monitor->next_check_at->toIso8601String())->toBe($previousSchedule);
});

it('preserves the schedule and version on a name-only edit', function (string $state) {
    Sanctum::actingAs($this->owner);

    if ($state === 'paused') {
        $this->patchJson($this->monitorPath.'/pause')->assertOk();
    } elseif ($state === 'legacy paused') {
        // Reproduce an inconsistent schedule left by the pre-version pause and interval race.
        Monitor::query()->whereKey($this->monitor->id)->update(['is_active' => false]);
    }

    $fields = ['is_active', 'next_check_at', 'interval_minutes', 'timeout_seconds', 'schedule_version'];
    $before = $this->monitor->fresh()->getRawOriginal();

    $this->patchJson($this->monitorPath, ['name' => 'Renamed fixture'])->assertOk();

    $after = $this->monitor->fresh();
    expect($after->name)->toBe('Renamed fixture');
    expect(array_intersect_key($after->getRawOriginal(), array_flip($fields)))
        ->toBe(array_intersect_key($before, array_flip($fields)));
})->with(['active', 'paused', 'legacy paused']);

it('versions only real pause and resume transitions', function () {
    Sanctum::actingAs($this->owner);

    foreach (['pause' => 1, 'resume' => 2] as $action => $version) {
        $this->patchJson($this->monitorPath.'/'.$action)->assertOk();

        $monitor = $this->monitor->fresh();
        $schedule = $monitor->next_check_at?->toIso8601String();
        expect($monitor->schedule_version)->toBe($version)
            ->and($monitor->is_active)->toBe($action === 'resume')
            ->and($schedule)->toBe($action === 'resume' ? now('UTC')->toIso8601String() : null);

        $this->travel(2)->minutes();
        $this->patchJson($this->monitorPath.'/'.$action)->assertOk();

        $monitor->refresh();
        expect($monitor->schedule_version)->toBe($version)
            ->and($monitor->next_check_at?->toIso8601String())->toBe($schedule);
    }
});

it('versions a stale paused schedule repair once and leaves repeated pause unchanged', function () {
    Sanctum::actingAs($this->owner);
    Monitor::query()->whereKey($this->monitor->id)->update(['is_active' => false]);

    $this->patchJson($this->monitorPath.'/pause')->assertOk();

    $repaired = $this->monitor->fresh();
    expect($repaired->is_active)->toBeFalse()
        ->and($repaired->next_check_at)->toBeNull()
        ->and($repaired->schedule_version)->toBe(1);

    $this->travel(2)->minutes();
    $this->patchJson($this->monitorPath.'/pause')->assertOk();

    expect($repaired->fresh()->getRawOriginal())->toBe($repaired->getRawOriginal());
});

it('uses the current database row when the bound monitor is stale', function (string $action, bool $active, int $version) {
    Sanctum::actingAs($this->owner);

    if ($action === 'pause') {
        $this->patchJson($this->monitorPath.'/pause')->assertOk();
        $boundMonitor = $this->monitor->fresh();
        $this->patchJson($this->monitorPath.'/resume')->assertOk();
    } else {
        $boundMonitor = $this->monitor->fresh();
        $this->patchJson($this->monitorPath.'/pause')->assertOk();
    }

    Route::bind('monitor', fn () => $boundMonitor);

    if ($action === 'update') {
        $this->patchJson($this->monitorPath, ['interval_minutes' => 15])->assertOk();
    } else {
        $this->patchJson($this->monitorPath.'/'.$action)->assertOk();
    }

    $monitor = $this->monitor->fresh();
    expect($monitor->is_active)->toBe($active)
        ->and($monitor->schedule_version)->toBe($version)
        ->and($monitor->next_check_at?->toIso8601String())->toBe($active ? now('UTC')->toIso8601String() : null);
    if ($action === 'update') {
        expect($monitor->interval_minutes)->toBe(15);
    }
})->with([
    'edit an interval after another request paused the monitor' => ['update', false, 2],
    'resume after another request paused the monitor' => ['resume', true, 2],
    'pause after another request resumed the monitor' => ['pause', false, 3],
]);

it('keeps scheduling mutations restricted to the monitor owner', function (bool $authenticated, int $status) {
    if ($authenticated) {
        Sanctum::actingAs(User::factory()->create());
    }

    $before = $this->monitor->getRawOriginal();

    $this->patchJson($this->monitorPath, ['interval_minutes' => 15])->assertStatus($status);
    $this->patchJson($this->monitorPath.'/pause')->assertStatus($status);
    $this->patchJson($this->monitorPath.'/resume')->assertStatus($status);

    expect($this->monitor->fresh()->getRawOriginal())->toBe($before);
})->with(['guest' => [false, 401], 'other account' => [true, 403]]);

it('ignores client-supplied scheduling versions on creation and mutation', function () {
    Sanctum::actingAs($this->owner);

    $created = $this->postJson('/api/v1/monitors', [
        'name' => 'Client version fixture',
        'url' => 'https://monitor.example.test/health',
        'interval_minutes' => 5,
        'schedule_version' => 900,
    ])->assertCreated();

    $this->assertDatabaseHas('monitors', ['id' => $created->json('data.id'), 'schedule_version' => 0]);

    $this->patchJson($this->monitorPath, ['name' => 'Renamed fixture', 'schedule_version' => 900])->assertOk();
    expect($this->monitor->fresh()->schedule_version)->toBe(0);

    $this->patchJson($this->monitorPath, ['interval_minutes' => 15, 'schedule_version' => 900])->assertOk();
    expect($this->monitor->fresh()->schedule_version)->toBe(1);
});

it('discards check results after the real API changes the schedule during a fake request', function (
    string $change,
    int $expectedVersion,
) {
    Sanctum::actingAs($this->owner);
    $this->monitor->status = 'down';
    $this->monitor->last_checked_at = $this->now->copy()->subHour();
    $this->monitor->save();

    Http::fake([
        $this->monitor->url => function () use ($change) {
            if ($change === 'pause and resume') {
                $this->patchJson($this->monitorPath.'/pause')->assertOk();
                $this->patchJson($this->monitorPath.'/resume')->assertOk();
            } elseif ($change === 'interval') {
                $this->patchJson($this->monitorPath, ['interval_minutes' => 15])->assertOk();
            } else {
                $this->patchJson($this->monitorPath, ['timeout_seconds' => 20])->assertOk();
            }

            return Http::response(status: 204);
        },
    ]);

    expect(fn () => app(HealthCheckService::class)->check($this->monitor, fn () => Http::get($this->monitor->url)))
        ->toThrow(RuntimeException::class, 'The monitoring configuration changed during the check.');

    $monitor = $this->monitor->fresh();
    $expectedSchedule = match ($change) {
        'pause and resume' => $this->now,
        'interval' => $this->now->copy()->addMinutes(15),
        'timeout' => $this->now->copy()->addMinutes(5),
    };

    expect($monitor->schedule_version)->toBe($expectedVersion)
        ->and($monitor->is_active)->toBeTrue()
        ->and($monitor->next_check_at->toIso8601String())->toBe($expectedSchedule->toIso8601String())
        ->and($monitor->interval_minutes)->toBe($change === 'interval' ? 15 : 5)
        ->and($monitor->timeout_seconds)->toBe($change === 'timeout' ? 20 : 10)
        ->and($monitor->status)->toBe('down')
        ->and($monitor->last_checked_at->toIso8601String())->toBe($this->now->copy()->subHour()->toIso8601String());
    $this->assertDatabaseCount('health_checks', 0);
    Http::assertSentCount(1);
})->with([
    'pause and resume' => ['pause and resume', 2],
    'interval changes' => ['interval', 1],
    'timeout changes' => ['timeout', 1],
]);

it('accepts a check result when only the name changes during the fake request', function () {
    Sanctum::actingAs($this->owner);

    Http::fake([
        $this->monitor->url => function () {
            $this->patchJson($this->monitorPath, ['name' => 'Renamed during check'])->assertOk();

            return Http::response(status: 204);
        },
    ]);

    $check = app(HealthCheckService::class)->check($this->monitor, fn () => Http::get($this->monitor->url));
    $monitor = $this->monitor->fresh();

    expect($check->is($monitor->healthChecks()->sole()))->toBeTrue()
        ->and($monitor->name)->toBe('Renamed during check')
        ->and($monitor->schedule_version)->toBe(0)
        ->and($monitor->next_check_at->toIso8601String())->toBe($this->now->copy()->addMinutes(5)->toIso8601String())
        ->and($monitor->status)->toBe('up')
        ->and($monitor->last_checked_at->toIso8601String())->toBe($check->checked_at->toIso8601String());
    Http::assertSentCount(1);
});
