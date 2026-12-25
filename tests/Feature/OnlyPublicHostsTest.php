<?php

use App\Support\BlockedAddressException;
use App\Support\OnlyPublicHosts;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => Http::preventStrayRequests());

function getThroughGuard(string $url): Response
{
    return Http::timeout(5)->withMiddleware(app(OnlyPublicHosts::class))->get($url);
}

test('an internal address is never requested', function () {
    $this->fakeDns(['internal.test' => ['10.0.0.5']]);
    Http::fake();

    expect(fn () => getThroughGuard('http://internal.test'))
        ->toThrow(BlockedAddressException::class, 'This address is not allowed.');

    Http::assertNothingSent();
});

test('a scheme other than http is never requested', function () {
    Http::fake();

    expect(fn () => getThroughGuard('ftp://example.com'))
        ->toThrow(BlockedAddressException::class, 'Only http and https URLs are allowed.');

    Http::assertNothingSent();
});

test('a redirect to an internal address is not followed', function () {
    $this->fakeDns(['internal.test' => ['10.0.0.5']]);
    Http::fake(['public.test' => Http::response('', 302, ['Location' => 'http://internal.test/secret'])]);

    expect(fn () => getThroughGuard('https://public.test'))
        ->toThrow(BlockedAddressException::class, 'This address is not allowed.');

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'internal.test'));
});

test('a redirect to a public address is followed', function () {
    Http::fake([
        'public.test' => Http::response('', 301, ['Location' => 'https://www.public.test/']),
        'www.public.test/*' => Http::response(),
    ]);

    expect(getThroughGuard('https://public.test')->successful())->toBeTrue();
});

test('the connection is pinned to the checked addresses', function () {
    $this->fakeDns(['public.test' => ['93.184.215.14', '2606:4700::1111']]);
    $curl = null;
    Http::fake(function (Request $request, array $options) use (&$curl) {
        $curl = $options['curl'];

        return Http::response();
    });

    getThroughGuard('https://public.test:8443/health');

    expect($curl[CURLOPT_RESOLVE])->toBe(['public.test:8443:93.184.215.14,2606:4700::1111']);
});

test('a domain that does not resolve fails to connect', function () {
    $this->fakeDns(['nope.test' => []]);
    Http::fake();

    expect(fn () => getThroughGuard('https://nope.test'))
        ->toThrow(ConnectionException::class, 'Could not resolve host: nope.test');
});

test('the timeout covers the whole redirect chain', function () {
    $timeouts = [];
    Http::fake(function (Request $request, array $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'];
        usleep(20_000);

        return count($timeouts) === 1
            ? Http::response('', 302, ['Location' => 'https://www.public.test'])
            : Http::response();
    });

    getThroughGuard('https://public.test');

    expect($timeouts)->toHaveCount(2)
        ->and($timeouts[1])->toBeLessThanOrEqual($timeouts[0] - 0.02);
});

test('a retry gets a fresh timeout', function () {
    $sent = 0;
    Http::fake(function () use (&$sent) {
        $sent++;
        usleep(150_000);

        return $sent === 1 ? Http::response('', 500) : Http::response();
    });

    $response = Http::timeout(0.1)
        ->retry(2, 0, throw: false)
        ->withMiddleware(app(OnlyPublicHosts::class))
        ->get('https://public.test');

    expect($response->successful())->toBeTrue()
        ->and($sent)->toBe(2);
});

test('each request on the same client gets a fresh timeout', function () {
    Http::fake(function () {
        usleep(150_000);

        return Http::response();
    });
    $client = Http::timeout(0.1)->withMiddleware(app(OnlyPublicHosts::class));

    $client->get('https://public.test/one');

    expect($client->get('https://public.test/two')->successful())->toBeTrue();
});
