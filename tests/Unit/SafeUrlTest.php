<?php

use App\Support\BlockedAddressException;
use App\Support\SafeUrl;

test('internal hosts are blocked', function (string $host) {
    $safeUrl = app(SafeUrl::class);

    $safeUrl->addresses($safeUrl->normalize($host));
})->throws(BlockedAddressException::class)->with([
    'loopback' => ['127.0.0.1'],
    'private 10/8' => ['10.1.2.3'],
    'private 172.16/12 (Docker)' => ['172.18.0.2'],
    'private 192.168/16' => ['192.168.1.1'],
    'cloud metadata' => ['169.254.169.254'],
    'carrier NAT' => ['100.64.0.1'],
    'unspecified' => ['0.0.0.0'],
    'multicast' => ['224.0.0.1'],
    'broadcast' => ['255.255.255.255'],
    'IPv6 loopback' => ['[::1]'],
    'IPv6 private' => ['[fd00::1]'],
    'IPv6 link-local' => ['[fe80::1]'],
    'IPv6 site-local' => ['[fec0::1]'],
    'IPv6 multicast' => ['[ff02::1]'],
    'IPv4 inside IPv6' => ['[::ffff:127.0.0.1]'],
    'IPv4 inside NAT64' => ['[64:ff9b::7f00:1]'],
    'IPv4 inside 6to4' => ['[2002:7f00:1::]'],
    'localhost' => ['localhost'],
    'localhost with a trailing dot' => ['LOCALHOST.'],
    'localhost subdomain' => ['app.localhost'],
    'decimal address' => ['2130706433'],
    'hexadecimal address' => ['0x7f000001'],
    'short address' => ['127.1'],
    'octal address' => ['0177.0.0.1'],
    'full-width digits' => ['１２７.０.０.１'],
    'percent-encoded' => ['%31%32%37.0.0.1'],
    'empty' => [''],
]);

test('public hosts are allowed', function () {
    $this->fakeDns(['example.com' => ['93.184.215.14', '2606:4700::1111']]);
    $safeUrl = app(SafeUrl::class);

    expect($safeUrl->addresses('example.com'))->toBe(['93.184.215.14', '2606:4700::1111'])
        ->and($safeUrl->addresses('8.8.8.8'))->toBe(['8.8.8.8'])
        ->and($safeUrl->normalize('Example.COM.'))->toBe('example.com')
        ->and($safeUrl->normalize('bücher.example'))->toBe('xn--bcher-kva.example');
});

test('a host is blocked when any of its addresses is internal', function () {
    $this->fakeDns(['mixed.test' => ['93.184.215.14', '127.0.0.1']]);

    app(SafeUrl::class)->addresses('mixed.test');
})->throws(BlockedAddressException::class);

test('allowed internal hosts are reachable outside production only', function (string $environment, bool $allowed) {
    app()->detectEnvironment(fn () => $environment);
    config(['gateway.local_allowed_hosts' => ['laravel.test']]);
    $this->fakeDns(['laravel.test' => ['172.18.0.2'], 'other.test' => ['172.18.0.3']]);
    $safeUrl = app(SafeUrl::class);

    if ($allowed) {
        expect($safeUrl->addresses('laravel.test'))->toBe(['172.18.0.2']);
    } else {
        expect(fn () => $safeUrl->addresses('laravel.test'))->toThrow(BlockedAddressException::class);
    }

    expect(fn () => $safeUrl->addresses('other.test'))->toThrow(BlockedAddressException::class);
})->with([
    'local' => ['local', true],
    'staging' => ['staging', true],
    'testing' => ['testing', true],
    'production' => ['production', false],
]);
