<?php

use App\Models\Monitor;
use App\Services\DnsLookup;
use App\Services\HealthCheckProbe;
use App\Services\MonitorCheckProcess;
use App\Services\MonitorCheckRunner;
use App\Services\PinnedHttpTransport;
use App\Services\SecureMonitorHttpClient;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

function connectToMonitorTestMysql(): void
{
    $database = getenv('KEEPALIVE_MYSQL_TEST_DATABASE');
    $username = getenv('KEEPALIVE_MYSQL_TEST_USERNAME');
    $password = getenv('KEEPALIVE_MYSQL_TEST_PASSWORD');
    $port = filter_var(getenv('KEEPALIVE_MYSQL_TEST_PORT'), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1024, 'max_range' => 65535],
    ]);

    if (! app()->environment('testing') || app()->configurationIsCached()
        || ! is_string($database) || ! preg_match('/\Akeepalive_test_[a-z0-9_]+\z/', $database)
        || ! is_string($username) || $username === '' || strtolower($username) === 'root'
        || ! is_string($password) || $password === '' || $port === false || $port === 3306) {
        throw new RuntimeException('Supply a disposable loopback MySQL test schema, dedicated credentials and a non-default port.');
    }

    config(['database.connections.monitor_test_mysql' => [
        'driver' => 'mysql',
        'host' => '127.0.0.1',
        'port' => $port,
        'database' => $database,
        'username' => $username,
        'password' => $password,
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'strict' => true,
        'engine' => 'InnoDB',
        'timezone' => '+00:00',
    ]]);
    DB::setDefaultConnection('monitor_test_mysql');

    if (DB::scalar('SELECT DATABASE()') !== $database) {
        throw new RuntimeException('Connected schema differs from the approved test schema.');
    }

    DB::statement('SET SESSION innodb_lock_wait_timeout = 2');
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require dirname(__DIR__).'/vendor/autoload.php';
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    try {
        connectToMonitorTestMysql();
        $connectionId = (int) DB::scalar('SELECT CONNECTION_ID()');
        Http::preventStrayRequests();

        $dns = Mockery::mock(DnsLookup::class);
        $dns->shouldReceive('lookup')->with('monitor.example.test')
            ->andReturn([['type' => 'A', 'ip' => '1.1.1.1']]);
        $app->instance(DnsLookup::class, $dns);

        $transport = Mockery::mock(PinnedHttpTransport::class);
        $transport->shouldReceive('get')->once()->with('https://monitor.example.test/health', '1.1.1.1', 10)
            ->andReturnUsing(static function (): Response {
                fwrite(STDOUT, "transport\n");
                fflush(STDOUT);

                if (trim((string) fgets(STDIN)) !== 'complete') {
                    throw new RuntimeException('The test did not release the fake transport.');
                }

                return new Response(new PsrResponse(204));
            })->byDefault();
        $app->instance(PinnedHttpTransport::class, $transport);
        $checkProcess = Mockery::mock(MonitorCheckProcess::class);
        $checkProcess->shouldReceive('check')->andReturnUsing(
            fn (string $url, int $timeout, int $deadline) => $app->make(HealthCheckProbe::class)->check(
                fn () => $app->make(SecureMonitorHttpClient::class)->get($url, $timeout, $deadline),
            ),
        );
        $app->instance(MonitorCheckProcess::class, $checkProcess);
        config(['keepalive.outbound_enabled' => true]);

        if (($argv[2] ?? '') === 'fail-save') {
            Monitor::updated(static function (Monitor $monitor): void {
                if ($monitor->isDirty('last_checked_at')) {
                    throw new RuntimeException('Synthetic completion failure.');
                }
            });
        }

        try {
            $check = $app->make(MonitorCheckRunner::class)->checkDue((int) $argv[1]);
            $result = ['outcome' => $check === null ? 'skipped' : 'saved'];
        } catch (QueryException $exception) {
            $result = ['outcome' => 'query_failed', 'code' => (int) ($exception->errorInfo[1] ?? 0)];
        } catch (RuntimeException $exception) {
            $result = ['outcome' => match ($exception->getMessage()) {
                'The check attempt is no longer current.' => 'stale',
                'The monitoring configuration changed during the check.' => 'changed',
                'Synthetic completion failure.' => 'save_failed',
                default => throw $exception,
            }];
        }

        fwrite(STDOUT, json_encode($result + ['connection_id' => $connectionId], JSON_THROW_ON_ERROR).PHP_EOL);
    } catch (Throwable $exception) {
        fwrite(STDERR, 'MySQL test worker failed: '.$exception::class.PHP_EOL);
        exit(1);
    }
}
