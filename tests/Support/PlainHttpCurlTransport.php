<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests\Support;

use Restruct\Silverstripe\VideoConsentGate\Net\CurlTransport;
use SilverStripe\Dev\TestOnly;

/**
 * The real curl transport, allowed to speak plain http to the local test server (php -S has no TLS) and with
 * https URLs mapped to that server's port. Everything else (pinning, timeouts, size cap, no redirects, no
 * proxy) is the production code path.
 *
 * The host gets ".localhost" appended (i.ytimg.com -> i.ytimg.com.localhost): curl 7.85+ resolves every
 * *.localhost name to loopback itself, so even if pinning broke, a test request could never leave the machine.
 * The pin still decides the address (127.0.0.2, where the test server listens; plain localhost is 127.0.0.1).
 */
class PlainHttpCurlTransport extends CurlTransport implements TestOnly
{
    public function __construct(private int $port)
    {
    }

    protected function allowedProtocols(): int
    {
        return CURLPROTO_HTTP;
    }

    protected function prepareUrl(string $url): string
    {
        $parts = parse_url($url);

        return 'http://' . $parts['host'] . '.localhost:' . $this->port . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }
}
