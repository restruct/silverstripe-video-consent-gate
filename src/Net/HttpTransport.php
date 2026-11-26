<?php

namespace Restruct\Silverstripe\VideoConsentGate\Net;

/**
 * One GET request to a URL, connected to a given (already checked) IP address. An interface so tests can
 * substitute it; the production implementation is CurlTransport.
 */
interface HttpTransport
{
    /**
     * @param string $ip Address the connection must go to; the URL's host is only used for Host/SNI
     * @param array{connect_timeout: float, timeout: float, max_bytes: int, accept: string[]} $limits
     * @return TransportResponse|null Null when the transfer failed or broke a limit
     */
    public function get(string $url, string $ip, array $limits): ?TransportResponse;
}
