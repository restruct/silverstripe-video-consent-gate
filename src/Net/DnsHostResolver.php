<?php

namespace Restruct\Silverstripe\VideoConsentGate\Net;

/**
 * System DNS lookup (IPv4 via the system resolver, AAAA via DNS); IPv4 addresses first.
 */
class DnsHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        # A literal address needs no lookup (and dns_get_record would not answer for it)
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        # IPv4 through the system resolver (as curl would see it, /etc/hosts included), IPv6 from DNS. Whatever
        # the answer, the transport connects only to an address from this list, so it cannot diverge.
        $ips = @gethostbynamel($host) ?: [];
        $records = @dns_get_record($host, DNS_AAAA);
        foreach ($records ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }
}
