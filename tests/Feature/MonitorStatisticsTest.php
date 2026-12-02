<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('scopes counts to the signed-in user and excludes paused monitors from status counts', function () {
    $owner = User::factory()->create();
    $otherOwner = User::factory()->create();

    $states = [
        ['up', true],
        ['up', true],
        ['down', true],
        ['pending', true],
        ['up', false],
        ['down', false],
        ['pending', false],
    ];

    foreach ($states as [$status, $isActive]) {
        $monitor = $owner->monitors()->make([
            'name' => 'Example site',
            'url' => 'https://example.com',
            'is_active' => $isActive,
        ]);
        $monitor->status = $status;
        $monitor->save();
    }

    $otherOwner->monitors()->create([
        'name' => 'Another account site',
        'url' => 'https://example.org',
    ]);

    Sanctum::actingAs($owner);

    $this->getJson('/api/v1/monitors/statistics')->assertOk()->assertExactJson([
        'total' => 7,
        'active' => 4,
        'paused' => 3,
        'up' => 2,
        'down' => 1,
        'pending' => 1,
    ]);
});

it('returns zero counts for an account with no monitors', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/v1/monitors/statistics')->assertOk()->assertExactJson([
        'total' => 0,
        'active' => 0,
        'paused' => 0,
        'up' => 0,
        'down' => 0,
        'pending' => 0,
    ]);
});

it('requires authentication to view monitor statistics', function () {
    $this->getJson('/api/v1/monitors/statistics')->assertUnauthorized();
});
