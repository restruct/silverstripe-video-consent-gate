<?php

namespace Restruct\Silverstripe\VideoConsentGate\Net;

/**
 * System DNS lookup (A and AAAA records).
 */
class DnsHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        # A literal address needs no lookup (and dns_get_record would not answer for it)
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $ips = [];
        # dns_get_record warns on resolver failure; a failed lookup simply means "no addresses"
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        foreach ($records ?: [] as $record) {
            if (isset($record['ip'])) {
                $ips[] = $record['ip'];
            } elseif (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }
        # Fallback for hosts that only resolve through /etc/hosts or a resolver dns_get_record cannot use
        if (!$ips) {
            $ips = @gethostbynamel($host) ?: [];
        }

        return array_values(array_unique($ips));
    }
}
