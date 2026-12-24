<?php

namespace App\Support;

class DnsResolver
{
    /**
     * Look up every IPv4 and IPv6 address of a host name.
     *
     * @return array<int, string> Empty when the name cannot be resolved.
     */
    public function addresses(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(
            array_map(fn (array $record) => $record['ip'] ?? $record['ipv6'] ?? null, $records),
        ));
    }
}
