<?php

namespace App\Support;

use Closure;
use GuzzleHttp\Exception\ConnectException;
use Psr\Http\Message\RequestInterface;

/**
 * HTTP client middleware that refuses internal addresses.
 *
 * It runs for the first request and again for every redirect. It also makes the
 * timeout cover the whole chain, because Guzzle applies it to each request.
 */
class OnlyPublicHosts
{
    private ?float $startedAt = null;

    public function __construct(private SafeUrl $safeUrl) {}

    public function __invoke(callable $handler): Closure
    {
        return function (RequestInterface $request, array $options) use ($handler) {
            $uri = $request->getUri();

            if (! in_array($uri->getScheme(), ['http', 'https'], true)) {
                throw new BlockedAddressException('Only http and https URLs are allowed.');
            }

            $host = $this->safeUrl->normalize($uri->getHost());
            $addresses = $this->safeUrl->addresses($host);

            if ($addresses === []) {
                throw new ConnectException("Could not resolve host: {$host}", $request);
            }

            if (! filter_var($host, FILTER_VALIDATE_IP)) {
                $request = $request->withUri($uri->withHost($host));
                $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);

                // Connect to the addresses that were just checked. A second DNS lookup
                // could return a different, internal address (DNS rebinding).
                $options['curl'][CURLOPT_RESOLVE] = ["{$host}:{$port}:".implode(',', $addresses)];
            }

            // A proxy would do its own DNS lookup.
            $options['proxy'] = '';
            $options['timeout'] = $this->remainingTime($request, $options['timeout']);

            return $handler($request, $options);
        };
    }

    private function remainingTime(RequestInterface $request, int|float $timeout): float
    {
        $now = microtime(true);
        $this->startedAt ??= $now;
        $remaining = $timeout - ($now - $this->startedAt);

        // Guzzle reads 0 as "no timeout".
        if ($remaining <= 0) {
            throw new ConnectException("Operation timed out after {$timeout} seconds", $request);
        }

        return $remaining;
    }
}
