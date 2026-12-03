<?php

namespace App\Services {
    use RuntimeException;

    final class PinnedTransportCurlFixture
    {
        public static ?self $current = null;

        public array $calls = [];

        public bool $configure = true;

        public bool $complete = true;

        public string $connectedIp = '1.1.1.1';

        public int $status = 503;

        public static function active(): self
        {
            return self::$current ?? throw new RuntimeException('Unexpected native cURL call in the test suite.');
        }
    }

    // Intercept all unqualified native calls made by PinnedHttpTransport in this test process.
    function curl_init(): object
    {
        PinnedTransportCurlFixture::active()->calls[] = 'init';

        return new \stdClass;
    }

    function curl_setopt_array(object $handle, array $options): bool
    {
        $fixture = PinnedTransportCurlFixture::active();
        $fixture->calls[] = 'configure';

        return $fixture->configure;
    }

    function curl_exec(object $handle): bool
    {
        $fixture = PinnedTransportCurlFixture::active();
        $fixture->calls[] = 'execute';

        return $fixture->complete;
    }

    function curl_getinfo(object $handle, int $option): int|string
    {
        $fixture = PinnedTransportCurlFixture::active();

        return match ($option) {
            CURLINFO_PRIMARY_IP => $fixture->connectedIp,
            CURLINFO_RESPONSE_CODE => $fixture->status,
            default => throw new RuntimeException('Unexpected curl_getinfo option.'),
        };
    }
}

namespace {
    use App\Exceptions\UnsafeMonitorDestination;
    use App\Services\MonitorUrlPolicy;
    use App\Services\PinnedHttpTransport;
    use App\Services\PinnedTransportCurlFixture;
    use Illuminate\Http\Client\ConnectionException;
    use Tests\TestCase;

    uses(TestCase::class);

    beforeEach(function () {
        config(['keepalive.outbound_enabled' => true]);
        PinnedTransportCurlFixture::$current = new PinnedTransportCurlFixture;
        $this->curlFixture = PinnedTransportCurlFixture::$current;
        $this->transport = new class(new MonitorUrlPolicy) extends PinnedHttpTransport
        {
            public function optionsFor(string $url, string $ip, int $timeout): array
            {
                return $this->buildOptions((new MonitorUrlPolicy)->validate($url), $ip, $timeout);
            }
        };
    });

    afterEach(function () {
        PinnedTransportCurlFixture::$current = null;
    });

    it('pins the exact destination authority and applies the safe cURL options', function (
        string $url,
        string $scheme,
        int $port,
        int $timeout,
        int $connectTimeout,
    ) {
        $options = $this->transport->optionsFor($url, '1.1.1.1', $timeout);
        $authority = parse_url($options[CURLOPT_URL]);
        $effectivePort = $authority['port'] ?? ($authority['scheme'] === 'https' ? 443 : 80);

        expect($options[CURLOPT_URL])->toBe($scheme.'://monitor.example.test/Health')
            ->and($authority['host'])->toBe('monitor.example.test')
            ->and($effectivePort)->toBe($port)
            ->and($options[CURLOPT_RESOLVE])->toBe([$authority['host'].':'.$effectivePort.':1.1.1.1'])
            ->and($options[CURLOPT_HTTPGET])->toBeTrue()
            ->and($options[CURLOPT_IPRESOLVE])->toBe(CURL_IPRESOLVE_V4)
            ->and($options[CURLOPT_FOLLOWLOCATION])->toBeFalse()
            ->and($options[CURLOPT_MAXREDIRS])->toBe(0)
            ->and($options[CURLOPT_PROXY])->toBe('')
            ->and($options[CURLOPT_NOPROXY])->toBe('*')
            ->and($options[CURLOPT_SSL_VERIFYPEER])->toBeTrue()
            ->and($options[CURLOPT_SSL_VERIFYHOST])->toBe(2)
            ->and($options[CURLOPT_FRESH_CONNECT])->toBeTrue()
            ->and($options[CURLOPT_FORBID_REUSE])->toBeTrue()
            ->and($options[CURLOPT_CONNECTTIMEOUT])->toBe($connectTimeout)
            ->and($options[CURLOPT_TIMEOUT])->toBe($timeout)
            ->and($options[CURLOPT_FAILONERROR])->toBeFalse();

        if (defined('CURLOPT_PROTOCOLS_STR')) {
            expect($options[CURLOPT_PROTOCOLS_STR])->toBe('HTTP,HTTPS');
        } else {
            expect($options[CURLOPT_PROTOCOLS])->toBe(CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }

        // Exercise option compatibility on a native handle without executing it.
        $handle = \curl_init();
        expect($handle)->toBeInstanceOf(CurlHandle::class);
        expect(\curl_setopt_array($handle, $options))->toBeTrue();
    })->with([
        'HTTP with a short timeout' => ['HTTP://Monitor.Example.TEST:80/Health', 'http', 80, 1, 1],
        'HTTPS with a longer timeout' => ['HTTPS://Monitor.Example.TEST/Health', 'https', 443, 30, 5],
    ]);

    it('accepts exactly the configured byte limit and rejects cumulative overflow', function (int $option, int $limit) {
        $options = $this->transport->optionsFor('https://monitor.example.test/Health', '1.1.1.1', 5);
        $callback = $options[$option];
        $handle = \curl_init();

        expect($callback($handle, str_repeat('a', $limit - 1)))->toBe($limit - 1)
            ->and($callback($handle, 'b'))->toBe(1)
            ->and($callback($handle, 'c'))->toBe(0);

        $newOptions = $this->transport->optionsFor('https://monitor.example.test/Health', '1.1.1.1', 5);
        expect($newOptions[$option]($handle, str_repeat('a', $limit + 1)))->toBe(0);
    })->with([
        'body' => [CURLOPT_WRITEFUNCTION, 1_048_576],
        'headers' => [CURLOPT_HEADERFUNCTION, 32_768],
    ]);

    it('aborts a failed cURL configuration before execution', function () {
        $this->curlFixture->configure = false;

        expect(fn () => $this->transport->get('https://monitor.example.test/', '1.1.1.1', 5))
            ->toThrow(RuntimeException::class, 'Unable to configure the HTTP transport.');

        expect($this->curlFixture->calls)->toBe(['init', 'configure']);
    });

    it('rejects a reported peer that differs from the approved IPv4', function (string $peer) {
        $this->curlFixture->connectedIp = $peer;

        expect(fn () => $this->transport->get('https://monitor.example.test/', '1.1.1.1', 5))
            ->toThrow(UnsafeMonitorDestination::class);
        expect($this->curlFixture->calls)->toBe(['init', 'configure', 'execute']);
    })->with(['8.8.4.4', '2606:4700::1111']);

    it('returns HTTP error responses through the Laravel response contract', function () {
        $response = $this->transport->get('https://monitor.example.test/', '1.1.1.1', 5);

        expect($response->status())->toBe(503)
            ->and($response->successful())->toBeFalse()
            ->and($this->curlFixture->calls)->toBe(['init', 'configure', 'execute']);
    });

    it('maps a cURL transfer failure to a generic connection exception', function () {
        $this->curlFixture->complete = false;

        expect(fn () => $this->transport->get('https://monitor.example.test/', '1.1.1.1', 5))
            ->toThrow(ConnectionException::class, 'HTTP transfer failed.');
    });

    it('refuses unsafe direct calls before initializing cURL', function (
        bool $enabled,
        string $ip,
        int $timeout,
        string $exception,
        string $message,
    ) {
        config(['keepalive.outbound_enabled' => $enabled]);

        expect(fn () => $this->transport->get('https://monitor.example.test/', $ip, $timeout))
            ->toThrow($exception, $message);
        expect($this->curlFixture->calls)->toBe([]);
    })->with([
        'disabled' => [false, '1.1.1.1', 5, RuntimeException::class, 'Outbound monitoring is disabled.'],
        'prohibited IP' => [true, '10.20.30.40', 5, UnsafeMonitorDestination::class, 'The destination address is prohibited.'],
        'invalid timeout' => [true, '1.1.1.1', 31, RuntimeException::class, 'Invalid monitoring timeout.'],
    ]);
}
