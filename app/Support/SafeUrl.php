<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Decides which hosts user-supplied URLs may reach (SSRF protection).
 */
class SafeUrl
{
    /**
     * Ranges that PHP's FILTER_FLAG_GLOBAL_RANGE accepts, but a website never uses.
     */
    private const BLOCKED_RANGES = [
        '192.88.99.0/24', // 6to4 relays
        '224.0.0.0/4',    // multicast
    ];

    /**
     * The only IPv6 range with public websites. It leaves out multicast, site-local
     * and NAT64 addresses, which can contain a private IPv4 address.
     */
    private const PUBLIC_IPV6_RANGE = '2000::/3';

    public function __construct(private DnsResolver $dns) {}

    /**
     * Rewrite a host to the plain form cURL uses, so both look at the same name.
     *
     * @throws BlockedAddressException
     */
    public function normalize(string $host): string
    {
        $host = trim($host, '[]');

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $host;
        }

        $host = rtrim($host, '.');
        $ascii = $host === '' ? false : idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        $lastLabel = substr((string) strrchr('.'.$ascii, '.'), 1);

        if ($ascii === false
            || ! preg_match('/^[a-z0-9._-]+$/i', $ascii)
            // cURL reads names such as 2130706433, 0x7f.1 and 127.1 as 127.0.0.1.
            || preg_match('/^(\d+|0x[0-9a-f]*)$/i', $lastLabel)
            || strtolower($lastLabel) === 'localhost') {
            throw new BlockedAddressException('This address is not allowed.');
        }

        return strtolower($ascii);
    }

    /**
     * Get the addresses of a normalized host, after checking that all are public.
     *
     * @return array<int, string> Empty when the host cannot be resolved.
     *
     * @throws BlockedAddressException
     */
    public function addresses(string $host): array
    {
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->dns->addresses($host);

        if ($this->isAllowedLocally($host)) {
            return $addresses;
        }

        foreach ($addresses as $address) {
            if (! $this->isPublic($address)) {
                // Do not name the address: that would reveal internal DNS records.
                throw new BlockedAddressException('This address is not allowed.');
            }
        }

        return $addresses;
    }

    /**
     * Internal hosts named in gateway.local_allowed_hosts, such as the Sail container for testing deliveries by
     * hand, or the receivers of a load test. Never in production.
     */
    private function isAllowedLocally(string $host): bool
    {
        return ! app()->isProduction() && in_array($host, config('gateway.local_allowed_hosts'), true);
    }

    private function isPublic(string $address): bool
    {
        if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)
            || IpUtils::checkIp($address, self::BLOCKED_RANGES)) {
            return false;
        }

        return ! str_contains($address, ':') || IpUtils::checkIp($address, self::PUBLIC_IPV6_RANGE);
    }
}
