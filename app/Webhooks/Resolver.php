<?php

namespace App\Webhooks;

/** Finds the addresses a host name points to. A class of its own so that tests do not need a network. */
class Resolver
{
    /**
     * @return list<string>
     */
    public function ips(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        $ips = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ips[] = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
        }

        return array_values(array_filter($ips));
    }
}
