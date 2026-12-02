<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->monitor = $this->owner->monitors()->make([
        'name' => 'Example site',
        'url' => 'https://example.com',
        'interval_minutes' => 5,
        'is_active' => false,
    ]);
    $this->monitor->status = 'down';
    $this->monitor->last_checked_at = now()->subHour()->startOfSecond();
    $this->monitor->save();
    $this->resumeUrl = "/api/v1/monitors/{$this->monitor->id}/resume";
});

it('makes a paused monitor due immediately and preserves its last check', function () {
    Sanctum::actingAs($this->owner);
    $resumedAt = $this->freezeSecond();
    $lastCheckedAt = $this->monitor->last_checked_at->toIso8601String();
    $otherOwner = User::factory()->create();

    $this->patchJson($this->resumeUrl, [
        'user_id' => $otherOwner->id,
        'status' => 'up',
        'next_check_at' => $resumedAt->copy()->addDay()->toIso8601String(),
    ])->assertOk()
        ->assertJsonPath('data.is_active', true);

    $this->monitor->refresh();

    expect($this->monitor->is_active)->toBeTrue()
        ->and($this->monitor->next_check_at?->toIso8601String())->toBe($resumedAt->toIso8601String())
        ->and($this->monitor->last_checked_at?->toIso8601String())->toBe($lastCheckedAt)
        ->and($this->monitor->status)->toBe('down')
        ->and($this->monitor->user_id)->toBe($this->owner->id);
});

it('preserves the schedule when resume is retried later', function () {
    Sanctum::actingAs($this->owner);
    $this->freezeSecond();

    $this->patchJson($this->resumeUrl)->assertOk();
    $scheduledAt = $this->monitor->refresh()->next_check_at->toIso8601String();

    $this->travel(2)->minutes();
    $this->patchJson($this->resumeUrl)->assertOk();

    expect($this->monitor->refresh()->next_check_at?->toIso8601String())->toBe($scheduledAt);
});

it('requires authentication to resume a monitor', function () {
    $this->patchJson($this->resumeUrl)->assertUnauthorized();
});

it('prevents another user from resuming the monitor', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->patchJson($this->resumeUrl)->assertForbidden();

    expect($this->monitor->refresh()->is_active)->toBeFalse()
        ->and($this->monitor->next_check_at)->toBeNull();
});

it('returns not found for a missing monitor', function () {
    Sanctum::actingAs($this->owner);

    $this->patchJson('/api/v1/monitors/0/resume')->assertNotFound();
});
