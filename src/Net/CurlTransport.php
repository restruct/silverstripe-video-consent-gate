<?php

namespace Restruct\Silverstripe\VideoConsentGate\Net;

/**
 * GET over raw ext-curl, so every guard is under this module's control and none depends on which handler an
 * HTTP client library picks (Guzzle uses its stream handler when allow_url_fopen is on, which ignores
 * CURLOPT_RESOLVE and the timeouts):
 *
 * - the connection goes to the given address (CURLOPT_RESOLVE), so a DNS answer that changes after the check
 *   (rebinding) cannot move it; the URL's host still goes into Host and TLS SNI/verification;
 * - https only (CURLOPT_PROTOCOLS), redirects returned but never followed;
 * - proxies from the environment are ignored (CURLOPT_PROXY ''), so the request cannot be routed elsewhere;
 * - connect and total timeouts;
 * - the size cap is enforced twice: CURLOPT_MAXFILESIZE for a declared length, and the write callback aborts
 *   the transfer as soon as more than max_bytes arrived.
 *
 * Fails closed: without ext-curl every request returns null.
 */
class CurlTransport implements HttpTransport
{
    public function get(string $url, string $ip, array $limits): ?TransportResponse
    {
        if (!function_exists('curl_init') || !filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }
        $url = $this->prepareUrl($url);
        $parts = parse_url($url);
        if (!$parts || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        $port = (int) ($parts['port'] ?? ($scheme === 'http' ? 80 : 443));
        $maxBytes = max(1, (int) ($limits['max_bytes'] ?? 2097152));

        $body = '';
        $tooBig = false;
        $headers = [];
        $handle = curl_init();
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_HTTPGET => true,
            CURLOPT_PROTOCOLS => $this->allowedProtocols(),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            # IPv6 addresses go in brackets in a resolve entry
            CURLOPT_RESOLVE => [$parts['host'] . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_CONNECTTIMEOUT_MS => (int) round(1000 * (float) ($limits['connect_timeout'] ?? 3)),
            CURLOPT_TIMEOUT_MS => (int) round(1000 * (float) ($limits['timeout'] ?? 5)),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_MAXFILESIZE => $maxBytes,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: ' . implode(', ', (array) ($limits['accept'] ?? ['*/*']))],
            CURLOPT_USERAGENT => 'silverstripe-video-consent-gate',
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headers): int {
                # A new status line (e.g. after "100 Continue") starts a new header block
                if (preg_match('#^HTTP/\S+\s+\d{3}#', $line)) {
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$body, &$tooBig, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooBig = true;

                    # Returning less than the chunk length makes curl abort the transfer
                    return 0;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ];
        if (!curl_setopt_array($handle, $options)) {
            curl_close($handle);

            return null;
        }

        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $connectedTo = (string) curl_getinfo($handle, CURLINFO_PRIMARY_IP);
        curl_close($handle);

        # Belt and braces: the connection must have gone to the pinned address
        if ($ok === false || $tooBig || $status === 0 || ($connectedTo !== '' && inet_pton($connectedTo) !== inet_pton($ip))) {
            return null;
        }
        $type = strtolower(trim(explode(';', $headers['content-type'] ?? '')[0]));

        return new TransportResponse($status, $type, $body);
    }

    /**
     * Protocols curl may use. https only; the test suite's local server needs plain http.
     */
    protected function allowedProtocols(): int
    {
        return CURLPROTO_HTTPS;
    }

    /**
     * Hook for the test suite to point https URLs at its local server; production uses the URL as given
     */
    protected function prepareUrl(string $url): string
    {
        return $url;
    }
}
