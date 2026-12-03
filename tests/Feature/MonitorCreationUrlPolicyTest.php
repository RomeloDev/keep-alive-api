<?php

use App\Models\User;
use App\Services\DnsLookup;
use App\Services\PinnedHttpTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->create();
    Sanctum::actingAs($this->owner);
    $this->mock(DnsLookup::class)->shouldNotReceive('lookup');
    $this->mock(PinnedHttpTransport::class)->shouldNotReceive('get');
});

it('rejects invalid monitor URLs at creation without persisting a monitor', function (mixed $url) {
    $this->postJson('/api/v1/monitors', [
        'name' => 'Sample monitor',
        'url' => $url,
        'interval_minutes' => 5,
    ])->assertUnprocessable()->assertJsonValidationErrors('url');

    $this->assertDatabaseCount('monitors', 0);
})->with([
    'unsupported scheme' => ['ftp://monitor.example.test/health'],
    'localhost namespace' => ['https://monitor.localhost/health'],
    'query' => ['https://monitor.example.test/health?mode=ready'],
    'raw invalid path character' => ['https://monitor.example.test/health|ready'],
    'non-string URL' => [[123]],
]);

it('still creates an owned monitor for a valid URL without checking it', function () {
    $url = 'https://monitor.example.test/Health%20Ready';
    $response = $this->postJson('/api/v1/monitors', [
        'name' => 'Sample monitor',
        'url' => $url,
        'interval_minutes' => 5,
        'timeout_seconds' => 12,
    ])->assertCreated()
        ->assertJsonPath('data.url', $url)
        ->assertJsonPath('data.timeout_seconds', 12)
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.is_active', true);

    $this->assertDatabaseHas('monitors', [
        'id' => $response->json('data.id'),
        'user_id' => $this->owner->id,
        'url' => $url,
        'timeout_seconds' => 12,
    ]);
    $this->assertDatabaseCount('health_checks', 0);
});
