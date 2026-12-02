<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->create();

    foreach ([['Zulu', 15, 2], ['Alpha', 5, 1], ['Bravo', 5, 3]] as [$name, $interval, $daysAgo]) {
        $monitor = $this->owner->monitors()->make([
            'name' => $name,
            'url' => 'https://example.com',
            'interval_minutes' => $interval,
        ]);
        $monitor->created_at = now()->subDays($daysAgo);
        $monitor->save();
    }
});

it('orders the monitor list', function (string $query, array $expectedNames) {
    Sanctum::actingAs($this->owner);

    $this->getJson('/api/v1/monitors'.$query)
        ->assertOk()
        ->assertJsonPath('data.*.name', $expectedNames);
})->with([
    'default newest ID first' => ['', ['Bravo', 'Alpha', 'Zulu']],
    'direction applies to default ID order' => ['?sort_direction=asc', ['Zulu', 'Alpha', 'Bravo']],
    'name ascending' => ['?sort_by=name&sort_direction=asc', ['Alpha', 'Bravo', 'Zulu']],
    'name descending' => ['?sort_by=name&sort_direction=desc', ['Zulu', 'Bravo', 'Alpha']],
    'creation time descending by default' => ['?sort_by=created_at', ['Alpha', 'Zulu', 'Bravo']],
]);

it('keeps tied rows in a predictable order across pages', function () {
    Sanctum::actingAs($this->owner);

    $firstPage = $this->getJson('/api/v1/monitors?sort_by=interval_minutes&sort_direction=asc&per_page=1')
        ->assertOk()
        ->assertJsonPath('data.*.name', ['Bravo']);

    $secondPage = $this->getJson($firstPage->json('links.next'))
        ->assertOk()
        ->assertJsonPath('data.*.name', ['Alpha']);

    $this->getJson($secondPage->json('links.next'))
        ->assertOk()
        ->assertJsonPath('data.*.name', ['Zulu'])
        ->assertJsonPath('links.next', null);
});

it('preserves ownership and filters when sorting', function () {
    User::factory()->create()->monitors()->create([
        'name' => 'Another account site',
        'url' => 'https://example.com',
    ]);
    $this->owner->monitors()->create([
        'name' => 'Paused site',
        'url' => 'https://example.com',
        'is_active' => false,
    ]);
    Sanctum::actingAs($this->owner);

    $this->getJson('/api/v1/monitors?search=example.com&is_active=1&sort_by=name&sort_direction=asc')
        ->assertOk()
        ->assertJsonPath('data.*.name', ['Alpha', 'Bravo', 'Zulu']);
});

it('rejects invalid sort parameters', function (string $query, string $field) {
    Sanctum::actingAs($this->owner);

    $this->getJson('/api/v1/monitors'.$query)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'unsupported column' => ['?sort_by=user_id', 'sort_by'],
    'empty column' => ['?sort_by=', 'sort_by'],
    'unsupported direction' => ['?sort_direction=sideways', 'sort_direction'],
    'empty direction' => ['?sort_direction=', 'sort_direction'],
]);

it('requires authentication for a sorted list', function () {
    $this->getJson('/api/v1/monitors?sort_by=name')->assertUnauthorized();
});
