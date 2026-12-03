<?php

namespace App\Services;

use App\Exceptions\MonitorCheckProcessStillRunning;
use App\Exceptions\UnsafeMonitorDestination;
use RuntimeException;
use Throwable;

class MonitorCheckProcess
{
    public function check(string $url, int $timeoutSeconds, int $deadline): array
    {
        $this->ensureTimeRemains($deadline);

        $input = tmpfile();
        $output = tmpfile();
        $request = json_encode([$url, $timeoutSeconds, $deadline]);
        if ($input === false || $output === false || $request === false) {
            throw new RuntimeException('The monitor check process could not be prepared.');
        }

        try {
            if (fwrite($input, $request) !== strlen($request) || ! rewind($input)) {
                throw new RuntimeException('The monitor check process could not be prepared.');
            }

            $this->ensureTimeRemains($deadline);
            $exitCode = $this->run($input, $output, $deadline);
            $response = rewind($output) ? stream_get_contents($output, 1025) : false;
        } finally {
            fclose($input);
            fclose($output);
        }

        $this->ensureTimeRemains($deadline);
        if ($exitCode === 2) {
            throw new UnsafeMonitorDestination('The monitor destination violates the security policy.');
        }

        $result = $exitCode === 0 && is_string($response) && strlen($response) <= 1024
            ? json_decode($response, true) : null;
        if (! is_array($result) || ! $this->validResult($result)) {
            throw new RuntimeException('The monitor check process failed.');
        }

        return $result;
    }

    protected function command(): array
    {
        return [PHP_BINARY, base_path('app/Console/probe-monitor.php')];
    }

    /**
     * @param  resource  $input
     * @param  resource  $output
     */
    private function run($input, $output, int $deadline): int
    {
        if (! function_exists('proc_open') || ! function_exists('proc_get_status')
            || ! function_exists('proc_terminate') || ! function_exists('proc_close')) {
            throw new RuntimeException('Process supervision is unavailable.');
        }

        // Use the direct process handle so stopping the child does not need a shell or taskkill.
        $process = @proc_open($this->command(), [
            0 => $input,
            1 => $output,
            2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
        ], $pipes, base_path(), options: ['bypass_shell' => true]);

        if ($process === false) {
            throw new RuntimeException('The monitor check process could not be started.');
        }

        try {
            while (($status = proc_get_status($process))['running']) {
                $this->ensureTimeRemains($deadline);
                usleep(10_000);
            }

            return $status['exitcode'];
        } finally {
            $this->confirmStopped($process);
            proc_close($process);
        }
    }

    /** @param resource $process */
    private function confirmStopped($process): void
    {
        if (! proc_get_status($process)['running']) {
            return;
        }

        @proc_terminate($process, 9);
        $stopDeadline = hrtime(true) + 1_000_000_000;

        while (proc_get_status($process)['running']) {
            if (hrtime(true) >= $stopDeadline) {
                throw new MonitorCheckProcessStillRunning('The monitor check process could not be stopped.');
            }

            usleep(10_000);
        }
    }

    private function ensureTimeRemains(int $deadline): void
    {
        if (hrtime(true) >= $deadline) {
            throw new RuntimeException('The monitor check exceeded its deadline.');
        }
    }

    private function validResult(array $result): bool
    {
        if (array_keys($result) !== ['status', 'status_code', 'error_message', 'response_time_ms']) {
            return false;
        }

        $code = $result['status_code'];
        $time = $result['response_time_ms'];

        if ($code === null) {
            return $result['status'] === 'down' && $time === null && $result['error_message'] === 'Connection failed';
        }

        return is_int($code) && $code >= 100 && $code <= 599
            && is_int($time) && $time >= 0 && $result['error_message'] === null
            && $result['status'] === ($code >= 200 && $code < 300 ? 'up' : 'down');
    }

    public static function probe(SecureMonitorHttpClient $client, HealthCheckProbe $probe): int
    {
        try {
            $input = json_decode((string) fgets(STDIN, 8192), true);

            if (! is_array($input) || array_keys($input) !== [0, 1, 2]
                || ! is_string($input[0]) || ! is_int($input[1]) || ! is_int($input[2])) {
                return 1;
            }

            [$url, $timeout, $deadline] = $input;
            $result = $probe->check(fn () => $client->get($url, $timeout, $deadline));
            fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR));

            return 0;
        } catch (UnsafeMonitorDestination) {
            return 2;
        } catch (Throwable) {
            return 1;
        }
    }
}
