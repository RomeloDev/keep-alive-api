<?php

use App\Exceptions\UnsafeMonitorDestination;
use App\Services\DnsLookup;
use App\Services\MonitorUrlPolicy;
use App\Services\PinnedHttpTransport;
use App\Services\PublicIpv4Resolver;
use App\Services\SecureMonitorHttpClient;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Env;

it('defaults to disabled when the outbound flag is absent', function () {
    $key = 'KEEPALIVE_OUTBOUND_ENABLED';
    $environment = Env::getRepository();
    $previous = $environment->get($key);

    try {
        $environment->clear($key);
        expect($environment->get($key))->toBeNull();

        $settings = require config_path('keepalive.php');
        expect($settings['outbound_enabled'])->toBeFalse();
    } finally {
        if ($previous !== null) {
            $environment->set($key, $previous);
        }
    }
});

it('rejects invalid or disabled requests before DNS or transport', function (
    mixed $enabled,
    string $url,
    int $timeout,
    string $exception,
    string $message,
) {
    config(['keepalive.outbound_enabled' => $enabled]);
    $dns = Mockery::mock(DnsLookup::class)->shouldNotReceive('lookup')->getMock();
    $transport = Mockery::mock(PinnedHttpTransport::class)->shouldNotReceive('get')->getMock();
    $client = new SecureMonitorHttpClient(new MonitorUrlPolicy, new PublicIpv4Resolver($dns), $transport);

    expect(fn () => $client->get($url, $timeout))->toThrow($exception, $message);
})->with([
    'disabled' => [false, 'https://monitor.example.test/', 5, RuntimeException::class, 'Outbound monitoring is disabled.'],
    'non-boolean toggle' => ['true', 'https://monitor.example.test/', 5, RuntimeException::class, 'Outbound monitoring is disabled.'],
    'timeout too short' => [true, 'https://monitor.example.test/', 0, RuntimeException::class, 'Invalid monitoring timeout.'],
    'timeout too long' => [true, 'https://monitor.example.test/', 31, RuntimeException::class, 'Invalid monitoring timeout.'],
    'invalid URL' => [true, 'https://monitor.example.test/health?mode=ready', 5, UnsafeMonitorDestination::class, 'The monitor URL violates the destination policy.'],
]);

it('rejects a prohibited DNS answer before transport', function () {
    config(['keepalive.outbound_enabled' => true]);

    $dns = Mockery::mock(DnsLookup::class);
    $dns->shouldReceive('lookup')->once()->with('monitor.example.test')->andReturn([
        ['type' => 'A', 'ip' => '1.1.1.1'],
        ['type' => 'A', 'ip' => '10.20.30.40'],
    ]);
    $transport = Mockery::mock(PinnedHttpTransport::class)->shouldNotReceive('get')->getMock();
    $client = new SecureMonitorHttpClient(new MonitorUrlPolicy, new PublicIpv4Resolver($dns), $transport);

    expect(fn () => $client->get('https://monitor.example.test/health', 5))
        ->toThrow(UnsafeMonitorDestination::class);
});

it('passes a normalized URL and a freshly selected IP to the transport for each check', function () {
    config(['keepalive.outbound_enabled' => true]);

    $resolver = Mockery::mock(PublicIpv4Resolver::class);
    $resolver->shouldReceive('resolve')->twice()->with('monitor.example.test')
        ->andReturn('1.1.1.1', '8.8.4.4');

    $transport = Mockery::mock(PinnedHttpTransport::class);
    $transport->shouldReceive('get')->once()->ordered()->with('https://monitor.example.test/Health', '1.1.1.1', 1)
        ->andReturn(new Response(new PsrResponse(204)));
    $transport->shouldReceive('get')->once()->ordered()->with('https://monitor.example.test/Health', '8.8.4.4', 30)
        ->andReturn(new Response(new PsrResponse(503)));

    $client = new SecureMonitorHttpClient(new MonitorUrlPolicy, $resolver, $transport);
    $url = 'HTTPS://Monitor.Example.TEST:443/Health';

    expect($client->get($url, 1)->status())->toBe(204)
        ->and($client->get($url, 30)->status())->toBe(503);
});
