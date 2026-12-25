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
    public function __construct(private SafeUrl $safeUrl) {}

    /**
     * Laravel's HTTP client builds a new handler stack, and so calls this, for each
     * request it sends, retries included. Redirects of that request reuse the
     * returned closure, so they share one start time.
     */
    public function __invoke(callable $handler): Closure
    {
        $startedAt = null;

        return function (RequestInterface $request, array $options) use ($handler, &$startedAt) {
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
            $startedAt ??= microtime(true);
            $options['timeout'] = $this->remainingTime($request, $options['timeout'], $startedAt);

            return $handler($request, $options);
        };
    }

    private function remainingTime(RequestInterface $request, int|float $timeout, float $startedAt): float
    {
        $remaining = $timeout - (microtime(true) - $startedAt);

        // Guzzle reads 0 as "no timeout".
        if ($remaining <= 0) {
            throw new ConnectException("Operation timed out after {$timeout} seconds", $request);
        }

        return $remaining;
    }
}
