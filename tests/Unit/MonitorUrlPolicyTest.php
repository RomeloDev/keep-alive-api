<?php

use App\Services\MonitorUrlPolicy;

it('validates and normalizes a domain URL', function (
    string $input,
    string $normalizedUrl,
    string $scheme,
    string $host,
    int $port,
) {
    $policy = new MonitorUrlPolicy;
    $normalized = $policy->validate($input);

    expect($normalized)->toBe([
        'url' => $normalizedUrl,
        'scheme' => $scheme,
        'host' => $host,
        'port' => $port,
    ])->and($policy->validate($normalized['url']))->toBe($normalized);
})->with([
    'HTTP domain with an implicit port' => ['http://example.test', 'http://example.test/', 'http', 'example.test', 80],
    'HTTPS domain with an implicit port' => ['https://example.test', 'https://example.test/', 'https', 'example.test', 443],
    'explicit HTTP port' => ['http://example.test:80/health', 'http://example.test/health', 'http', 'example.test', 80],
    'explicit HTTPS port' => ['https://example.test:443/health', 'https://example.test/health', 'https', 'example.test', 443],
    'scheme and host are lowercased while path case is preserved' => [
        'HTTPS://Api.Example.TEST/Health/Live',
        'https://api.example.test/Health/Live',
        'https',
        'api.example.test',
        443,
    ],
    'percent-encoded path data is preserved' => [
        'https://example.test/health/My%20Page%2Fv1',
        'https://example.test/health/My%20Page%2Fv1',
        'https',
        'example.test',
        443,
    ],
    'numeric labels within a domain are allowed' => [
        'https://01.02.example.test/health',
        'https://01.02.example.test/health',
        'https',
        '01.02.example.test',
        443,
    ],
]);

it('rejects URLs outside the domain-only HTTP policy', function (string $input) {
    expect(fn () => (new MonitorUrlPolicy)->validate($input))->toThrow(InvalidArgumentException::class);
})->with([
    'empty URL' => [''],
    'unstructured text' => ['invalid-url'],
    'missing scheme' => ['example.test/health'],
    'scheme-relative URL' => ['//example.test/health'],
    'missing host' => ['https:///health'],
    'FTP protocol' => ['ftp://example.test/health'],
    'WebSocket protocol' => ['ws://example.test/health'],
    'file protocol' => ['file:///fixture/health'],
    'localhost' => ['http://localhost/health'],
    'localhost subdomain' => ['http://api.localhost/health'],
    'single-label hostname' => ['https://monitor/health'],
    'private IPv4 literal' => ['http://10.20.30.40/health'],
    'public IPv4 literal' => ['https://1.2.3.4/health'],
    'private IPv6 literal' => ['http://[fd00::a]/health'],
    'public IPv6 literal' => ['https://[2001:4860::abcd]/health'],
    'unbracketed IPv6 literal' => ['https://2001:4860::abcd/health'],
    'IPv4-mapped IPv6 literal' => ['http://[::ffff:1.2.3.4]/health'],
    'integer-form host' => ['http://16909060/health'],
    'hexadecimal integer host' => ['http://0x01020304/health'],
    'abbreviated numeric host' => ['http://1.515/health'],
    'dotted octal host' => ['http://001.002.003.004/health'],
    'dotted hexadecimal host' => ['http://0x1.0x2.0x3.0x4/health'],
    'username and password' => ['https://fixture:placeholder@example.test/health'],
    'username only' => ['https://fixture@example.test/health'],
    'empty user information' => ['https://@example.test/health'],
    'query string' => ['https://example.test/health?mode=ready'],
    'empty query string' => ['https://example.test/health?'],
    'fragment' => ['https://example.test/health#ready'],
    'empty fragment' => ['https://example.test/health#'],
    'nonstandard HTTP port' => ['http://example.test:8080/health'],
    'nonstandard HTTPS port' => ['https://example.test:8443/health'],
    'HTTP paired with HTTPS port' => ['http://example.test:443/health'],
    'HTTPS paired with HTTP port' => ['https://example.test:80/health'],
    'empty explicit port' => ['https://example.test:/health'],
    'signed explicit port' => ['https://example.test:+443/health'],
    'port outside valid range' => ['https://example.test:65536/health'],
    'leading space' => [' https://example.test/health'],
    'trailing space' => ['https://example.test/health '],
    'space in the path' => ['https://example.test/health ready'],
    'tab in the host' => ["https://exam\tple.test/health"],
    'raw newline in the path' => ["https://example.test/health\nready"],
    'raw NUL in the path' => ["https://example.test/health\0ready"],
    'raw backslash in the authority' => ['https://example.test\\fixture/health'],
    'raw backslash in the path' => ['https://example.test/health\\ready'],
    'empty hostname label' => ['https://api..example.test/health'],
    'hostname label starting with a hyphen' => ['https://-api.example.test/health'],
    'hostname label ending with a hyphen' => ['https://api-.example.test/health'],
    'underscore in hostname' => ['https://api_v1.example.test/health'],
    'hostname label longer than sixty-three characters' => ['https://'.str_repeat('a', 64).'.test/health'],
    'percent-encoded hostname separator' => ['https://api%2eexample.test/health'],
    'truncated percent escape in the path' => ['https://example.test/health%'],
    'nonhexadecimal percent escape in the path' => ['https://example.test/health%ZZ'],
]);

it('rejects raw path punctuation and preserves its percent-encoded form', function (string $raw, string $encoded) {
    $policy = new MonitorUrlPolicy;
    $base = 'https://example.test/health/';

    expect(fn () => $policy->validate($base.$raw.'/ready'))->toThrow(InvalidArgumentException::class);

    $encodedUrl = $base.$encoded.'/ready';
    expect($policy->validate($encodedUrl)['url'])->toBe($encodedUrl);
})->with([
    'pipe' => ['|', '%7C'],
    'double quote' => ['"', '%22'],
    'opening bracket' => ['[', '%5b'],
    'closing bracket' => [']', '%5D'],
    'opening brace' => ['{', '%7B'],
    'closing brace' => ['}', '%7d'],
    'opening angle bracket' => ['<', '%3C'],
    'closing angle bracket' => ['>', '%3E'],
    'backtick' => ['`', '%60'],
    'caret' => ['^', '%5E'],
]);

it('preserves the legal characters in a URL path', function () {
    $url = 'https://example.test/AZaz09-._~/!$&\'()*+,;=:@/ready';

    expect((new MonitorUrlPolicy)->validate($url)['url'])->toBe($url);
});
