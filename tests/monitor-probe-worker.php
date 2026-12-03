<?php

use App\Services\DnsLookup;
use App\Services\HealthCheckProbe;
use App\Services\MonitorCheckProcess;
use App\Services\PinnedHttpTransport;
use App\Services\SecureMonitorHttpClient;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! app()->environment('testing') || app()->configurationIsCached()) {
    exit(1);
}

Http::preventStrayRequests();
[$script, $mode, $marker] = $argv;
$lock = fopen($marker.'.lock', 'c+');
if (! $lock || ! flock($lock, LOCK_EX)) {
    exit(1);
}

$dns = Mockery::mock(DnsLookup::class);
$dns->shouldReceive('lookup')->with('monitor.example.test')->andReturnUsing(function () use ($mode, $marker): array {
    file_put_contents($marker, "dns\n", FILE_APPEND);

    if ($mode === 'slow-dns') {
        sleep(8);
        file_put_contents($marker, "dns finished\n", FILE_APPEND);
    } elseif ($mode === 'slow-http') {
        usleep(1_000_000);
    }

    if ($mode === 'policy-failure') {
        return [['type' => 'A', 'ip' => '127.0.0.1']];
    }

    return [['type' => 'A', 'ip' => '1.1.1.1']];
});
$app->instance(DnsLookup::class, $dns);

$transport = Mockery::mock(PinnedHttpTransport::class);
$transport->shouldReceive('get')->with('https://monitor.example.test/health', '1.1.1.1', 10)
    ->andReturnUsing(function () use ($mode, $marker): Response {
        file_put_contents($marker, "http\n", FILE_APPEND);

        if ($mode === 'slow-http') {
            sleep(8);
            file_put_contents($marker, "http finished\n", FILE_APPEND);
        }

        if ($mode === 'connection-failure') {
            throw new ConnectionException('Synthetic failure');
        }

        return new Response(new PsrResponse($mode === 'http-error' ? 503 : 204));
    });
$app->instance(PinnedHttpTransport::class, $transport);

config(['keepalive.outbound_enabled' => true]);
exit(MonitorCheckProcess::probe($app->make(SecureMonitorHttpClient::class), $app->make(HealthCheckProbe::class)));
