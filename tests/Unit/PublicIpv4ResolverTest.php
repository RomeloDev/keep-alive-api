<?php

use App\Exceptions\UnsafeMonitorDestination;
use App\Services\DnsLookup;
use App\Services\PublicIpv4Resolver;
use Illuminate\Http\Client\ConnectionException;

it('accepts public IPv4 addresses', function (string $ip) {
    expect(PublicIpv4Resolver::isPublic($ip))->toBeTrue();
})->with(['1.1.1.1', '8.8.4.4']);

it('rejects prohibited or malformed IP addresses', function (string $ip) {
    expect(PublicIpv4Resolver::isPublic($ip))->toBeFalse();
})->with([
    'private' => '10.20.30.40',
    'private class B' => '172.16.1.1',
    'private class C' => '192.168.1.1',
    'loopback' => '127.0.0.1',
    'link-local' => '169.254.1.1',
    'carrier-grade NAT' => '100.64.0.1',
    'documentation' => '192.0.2.1',
    'benchmark' => '198.18.0.1',
    'reserved' => '240.0.0.1',
    'multicast' => '224.0.0.1',
    'unspecified' => '0.0.0.0',
    'malformed' => '999.1.1.1',
    'abbreviated' => '1.1',
    'IPv6' => '2606:4700::1111',
    'mapped IPv6' => '::ffff:1.1.1.1',
]);

it('selects the first IPv4 from an approved DNS answer', function (array $records) {
    $dns = Mockery::mock(DnsLookup::class);
    $dns->shouldReceive('lookup')->once()->with('monitor.example.test')->andReturn($records);

    try {
        expect((new PublicIpv4Resolver($dns))->resolve('monitor.example.test'))->toBe('1.1.1.1');
    } finally {
        Mockery::close();
    }
})->with([
    'one public record' => [[['type' => 'A', 'ip' => '1.1.1.1']]],
    'multiple public records' => [[['type' => 'A', 'ip' => '1.1.1.1'], ['type' => 'A', 'ip' => '8.8.4.4']]],
    'alias with a public A record' => [[['type' => 'CNAME', 'target' => 'alias.example.test'], ['type' => 'A', 'ip' => '1.1.1.1']]],
]);

it('rejects every answer with a prohibited or malformed A record', function (array $records) {
    $dns = Mockery::mock(DnsLookup::class);
    $dns->shouldReceive('lookup')->once()->with('monitor.example.test')->andReturn($records);

    try {
        expect(fn () => (new PublicIpv4Resolver($dns))->resolve('monitor.example.test'))
            ->toThrow(UnsafeMonitorDestination::class);
    } finally {
        Mockery::close();
    }
})->with([
    'missing IP' => [[['type' => 'A']]],
    'non-string IP' => [[['type' => 'A', 'ip' => 123]]],
    'malformed IP' => [[['type' => 'A', 'ip' => '999.1.1.1']]],
    'IPv6 labeled as an A record' => [[['type' => 'A', 'ip' => '2606:4700::1111']]],
    'prohibited answer' => [[['type' => 'A', 'ip' => '10.20.30.40']]],
    'public then prohibited' => [[['type' => 'A', 'ip' => '1.1.1.1'], ['type' => 'A', 'ip' => '10.20.30.40']]],
    'prohibited then public' => [[['type' => 'A', 'ip' => '10.20.30.40'], ['type' => 'A', 'ip' => '1.1.1.1']]],
]);

it('fails closed when there is no supported DNS answer', function (array|false $records) {
    $dns = Mockery::mock(DnsLookup::class);
    $dns->shouldReceive('lookup')->once()->with('monitor.example.test')->andReturn($records);

    try {
        expect(fn () => (new PublicIpv4Resolver($dns))->resolve('monitor.example.test'))
            ->toThrow(ConnectionException::class);
    } finally {
        Mockery::close();
    }
})->with([
    'empty response' => [[]],
    'failed response' => [false],
    'CNAME only' => [[['type' => 'CNAME', 'target' => 'alias.example.test']]],
    'AAAA only' => [[['type' => 'AAAA', 'ipv6' => '2606:4700::1111']]],
    'record missing its type' => [[['ip' => '1.1.1.1']]],
    'unsupported record' => [[['type' => 'TXT', 'txt' => 'fixture']]],
]);
