<?php

use App\Services\HealthCheckProbe;
use App\Services\MonitorCheckProcess;
use App\Services\SecureMonitorHttpClient;
use Illuminate\Contracts\Console\Kernel;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

try {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    exit(MonitorCheckProcess::probe($app->make(SecureMonitorHttpClient::class), $app->make(HealthCheckProbe::class)));
} catch (Throwable) {
    exit(1);
}
