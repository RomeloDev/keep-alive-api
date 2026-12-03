<?php

use App\Models\Monitor;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__).'/mysql-monitor-worker.php';

function startMysqlMonitorWorker(int $id, string $mode = ''): array
{
    $input = new InputStream;
    $worker = new Process([PHP_BINARY, base_path('tests/mysql-monitor-worker.php'), (string) $id, $mode], base_path(), [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => ':memory:',
        'DB_URL' => '',
        'CACHE_STORE' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'KEEPALIVE_OUTBOUND_ENABLED' => 'false',
    ], $input, 12);
    $worker->start();

    return [$worker, $input];
}

function waitForMysqlMockTransport(Process $worker): void
{
    $output = '';
    $entered = $worker->waitUntil(static function (string $type, string $chunk) use (&$output): bool {
        if ($type === Process::OUT) {
            $output .= $chunk;
        }

        return str_contains($output, "transport\n");
    });

    expect($entered)->toBeTrue($worker->getErrorOutput());
}

function finishMysqlMonitorWorker(Process $worker): array
{
    expect($worker->wait())->toBe(0, $worker->getErrorOutput());
    $lines = preg_split('/\R/', trim($worker->getOutput()), -1, PREG_SPLIT_NO_EMPTY);
    $result = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
    $result['transfers'] = count(array_keys($lines, 'transport', true));

    return $result;
}

beforeEach(function () {
    $this->workers = [];
    if (getenv('KEEPALIVE_MYSQL_TEST_DATABASE') === false) {
        $this->markTestSkipped('Set KEEPALIVE_MYSQL_TEST_DATABASE to opt into a disposable MySQL instance.');
    }

    connectToMonitorTestMysql();
    expect(Artisan::call('migrate', ['--no-interaction' => true]))->toBe(0);
    $engine = DB::scalar("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'monitors'");
    expect($engine)->toBe('InnoDB');

    $this->owner = User::factory()->create();
    $this->monitor = $this->owner->monitors()->create([
        'name' => 'MySQL claim fixture',
        'url' => 'https://monitor.example.test/health',
        'interval_minutes' => 5,
        'timeout_seconds' => 10,
    ]);
    $this->monitor->next_check_at = now('UTC')->subMinute();
    $this->monitor->save();
    $this->startWorker = function (string $mode = ''): array {
        [$worker, $input] = startMysqlMonitorWorker($this->monitor->id, $mode);
        $this->workers[] = $worker;

        return [$worker, $input];
    };
});

afterEach(function () {
    foreach ($this->workers as $worker) {
        $worker->stop(0);
    }
});

it('waits on a row lock held by a separate MySQL connection before reaching HTTP', function () {
    $parentId = (int) DB::scalar('SELECT CONNECTION_ID()');
    DB::transaction(function () use ($parentId): void {
        Monitor::query()->lockForUpdate()->findOrFail($this->monitor->id);
        [$worker] = ($this->startWorker)();
        $result = finishMysqlMonitorWorker($worker);

        expect($result['connection_id'])->not->toBe($parentId)
            ->and($result['outcome'])->toBe('query_failed')
            ->and($result['code'])->toBe(1205)
            ->and($result['transfers'])->toBe(0);
    });

    expect($this->monitor->fresh()->check_attempt_token)->toBeNull();
});

it('allows only the claimed MySQL worker to start HTTP and advance the schedule', function () {
    [$first, $input] = ($this->startWorker)();
    waitForMysqlMockTransport($first);
    [$second] = ($this->startWorker)();
    $loser = finishMysqlMonitorWorker($second);

    expect($loser['outcome'])->toBe('skipped')->and($loser['transfers'])->toBe(0);
    expect($this->monitor->healthChecks()->exists())->toBeFalse();

    $input->write("complete\n");
    $winner = finishMysqlMonitorWorker($first);
    expect($winner['outcome'])->toBe('saved')
        ->and($winner['connection_id'])->not->toBe($loser['connection_id'])
        ->and($winner['transfers'])->toBe(1);

    $monitor = $this->monitor->fresh();
    $check = $monitor->healthChecks()->sole();
    expect($monitor->status)->toBe('up')
        ->and($monitor->next_check_at->equalTo($check->checked_at->copy()->addMinutes(5)))->toBeTrue()
        ->and($monitor->check_attempt_token)->toBeNull()
        ->and($monitor->check_attempt_expires_at)->toBeNull();
});

it('rejects an expired MySQL attempt and preserves its replacement claim', function () {
    [$first, $firstInput] = ($this->startWorker)();
    waitForMysqlMockTransport($first);
    $oldToken = $this->monitor->fresh()->check_attempt_token;

    Monitor::query()->whereKey($this->monitor->id)->where('check_attempt_token', $oldToken)
        ->update(['check_attempt_expires_at' => now('UTC')->subSecond()]);

    [$second, $secondInput] = ($this->startWorker)();
    waitForMysqlMockTransport($second);
    $replacementToken = $this->monitor->fresh()->check_attempt_token;
    expect($replacementToken)->not->toBeNull()->not->toBe($oldToken);

    $firstInput->write("complete\n");
    expect(finishMysqlMonitorWorker($first)['outcome'])->toBe('stale')
        ->and($this->monitor->fresh()->check_attempt_token)->toBe($replacementToken)
        ->and($this->monitor->healthChecks()->exists())->toBeFalse();

    $secondInput->write("complete\n");
    expect(finishMysqlMonitorWorker($second)['outcome'])->toBe('saved')
        ->and($this->monitor->healthChecks()->count())->toBe(1);
});

it('discards a MySQL result after pause and resume on another connection', function () {
    [$worker, $input] = ($this->startWorker)();
    waitForMysqlMockTransport($worker);

    Sanctum::actingAs($this->owner);
    $path = '/api/v1/monitors/'.$this->monitor->id;
    $this->patchJson($path.'/pause')->assertOk();
    $this->patchJson($path.'/resume')->assertOk();
    $newSchedule = $this->monitor->fresh()->getRawOriginal('next_check_at');

    $input->write("complete\n");
    expect(finishMysqlMonitorWorker($worker)['outcome'])->toBe('changed');
    $monitor = $this->monitor->fresh();
    expect($monitor->getRawOriginal('next_check_at'))->toBe($newSchedule)
        ->and($monitor->schedule_version)->toBe(2)
        ->and($monitor->status)->toBe('pending')
        ->and($monitor->check_attempt_token)->toBeNull()
        ->and($monitor->healthChecks()->exists())->toBeFalse();
});

it('rolls back MySQL history and observed state when saving fails', function () {
    [$worker, $input] = ($this->startWorker)('fail-save');
    waitForMysqlMockTransport($worker);
    $input->write("complete\n");

    expect(finishMysqlMonitorWorker($worker)['outcome'])->toBe('save_failed');
    $monitor = $this->monitor->fresh();
    expect($monitor->status)->toBe('pending')
        ->and($monitor->last_checked_at)->toBeNull()
        ->and($monitor->check_attempt_token)->toBeNull()
        ->and($monitor->healthChecks()->exists())->toBeFalse();
});
