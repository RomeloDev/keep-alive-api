<?php

use App\Services\HealthCheckProbe;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;

it('gets a healthy response from the fake monitor endpoint', function () {
    $url = 'https://monitor.example.test/health';

    Http::preventStrayRequests();
    Http::fake([
        $url => Http::response(status: 204),
    ]);

    $response = Http::withoutRedirecting()
        ->connectTimeout(2)
        ->timeout(5)
        ->get($url);

    expect($response->successful())->toBeTrue();
    expect($response->status())->toBe(204);

    Http::assertSentCount(1);
});

it('classifies a completed HTTP response', function (int $statusCode, string $status) {
    $url = 'https://monitor.example.test/health';

    Http::preventStrayRequests();
    Http::fake([$url => Http::response(status: $statusCode)]);

    $result = (new HealthCheckProbe)->check(fn () => Http::get($url));

    expect($result)->toMatchArray([
        'status' => $status,
        'status_code' => $statusCode,
        'error_message' => null,
    ]);
    expect($result['response_time_ms'])->toBeInt()->toBeGreaterThanOrEqual(0);

    Http::assertSentCount(1);
})->with([
    'successful empty response' => [204, 'up'],
    'redirect response' => [301, 'down'],
    'server error' => [503, 'down'],
]);

it('measures the time spent waiting for a completed response in milliseconds', function () {
    $url = 'https://monitor.example.test/health';
    $fakeDelayMs = 0;

    Http::preventStrayRequests();
    Http::fake([
        $url => function () use (&$fakeDelayMs) {
            $delayStartedAt = hrtime(true);
            usleep(30_000);
            $fakeDelayMs = intdiv(hrtime(true) - $delayStartedAt, 1_000_000);

            return Http::response(status: 503);
        },
    ]);

    $checkStartedAt = hrtime(true);
    $result = (new HealthCheckProbe)->check(fn () => Http::get($url));
    $checkElapsedMs = intdiv(hrtime(true) - $checkStartedAt, 1_000_000);

    expect($fakeDelayMs)->toBeGreaterThan(0);
    expect($result['response_time_ms'])
        ->toBeInt()
        ->toBeGreaterThanOrEqual($fakeDelayMs)
        ->toBeLessThanOrEqual($checkElapsedMs);
});

it('reports a connection failure without leaking exception details', function () {
    $url = 'https://monitor.example.test/health';

    Http::preventStrayRequests();
    Http::fake([$url => Http::failedConnection('Simulated transport details')]);

    $result = (new HealthCheckProbe)->check(fn () => Http::get($url));

    expect($result)->toMatchArray([
        'status' => 'down',
        'status_code' => null,
        'error_message' => 'Connection failed',
        'response_time_ms' => null,
    ]);
});

it('lets an unmatched fake fail the test instead of recording it as downtime', function () {
    Http::preventStrayRequests();
    Http::fake(['https://monitor.example.test/health' => Http::response(status: 204)]);

    expect(fn () => (new HealthCheckProbe)->check(
        fn () => Http::get('https://monitor.example.test/unmatched'),
    ))->toThrow(StrayRequestException::class);
});
