<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests;

use Restruct\Silverstripe\VideoConsentGate\Net\CurlTransport;
use Restruct\Silverstripe\VideoConsentGate\Tests\Support\PlainHttpCurlTransport;
use PHPUnit\Framework\TestCase;
use Restruct\Silverstripe\VideoConsentGate\Tests\Support\LocalUpstreamServer;

/**
 * The real transport (raw curl) against a local `php -S 127.0.0.2:<port>` upstream. URL hosts are the upstream
 * names with ".localhost" appended (which curl resolves to 127.0.0.1 itself), and the connection is pinned to
 * 127.0.0.2, so a request reaching the local server proves the pin decided the address, and no test request can
 * reach the internet whatever breaks. Skipped when the server cannot be started.
 *
 * A plain PHPUnit TestCase (no Silverstripe kernel, no database), so CI can run it in a network namespace
 * without any outside connectivity (unshare -rn). The fetcher-level check lives in PinnedPosterFetchTest.
 */
class CurlTransportTest extends TestCase
{
    use LocalUpstreamServer;

    private const LIMITS = ['connect_timeout' => 2.0, 'timeout' => 1.0, 'max_bytes' => 1000, 'accept' => ['image/png']];

    public function testPinnedConnectionGoesToTheCheckedAddress(): void
    {
        $response = $this->transport()->get('https://i.ytimg.com/vi/x/maxresdefault.jpg', '127.0.0.2', self::LIMITS);

        $this->assertNotNull($response);
        $this->assertSame(200, $response->status);
        $this->assertSame('image/png', $response->contentType);
        # The Host header still names the (test-suffixed) upstream host: only the address was pinned
        $this->assertSame(['i.ytimg.com.localhost:' . self::$port . ' /vi/x/maxresdefault.jpg'], self::hits());
    }

    public function testTotalTimeoutIsEnforcedOnADrippingServer(): void
    {
        $start = microtime(true);
        $response = $this->transport()->get('https://i.ytimg.com/drip.jpg', '127.0.0.2', self::LIMITS);

        $this->assertNull($response);
        $this->assertLessThan(3.0, microtime(true) - $start);
    }

    public function testSizeCapWithDeclaredLength(): void
    {
        $this->assertNull($this->transport()->get('https://i.ytimg.com/big.jpg', '127.0.0.2', self::LIMITS));

        # Control: the same response within a larger cap arrives, so the null above is the cap, not a failure
        $limits = ['max_bytes' => 400000] + self::LIMITS;
        $this->assertSame(300000, strlen((string) $this->transport()->get('https://i.ytimg.com/big.jpg', '127.0.0.2', $limits)?->body));
    }

    public function testSizeCapWhileStreaming(): void
    {
        $start = microtime(true);
        $this->assertNull($this->transport()->get('https://i.ytimg.com/bigchunked.jpg', '127.0.0.2', self::LIMITS));
        # Aborted by the cap, well before the total timeout
        $this->assertLessThan(0.9, microtime(true) - $start);

        $limits = ['max_bytes' => 400000] + self::LIMITS;
        $this->assertGreaterThan(300000, strlen((string) $this->transport()->get('https://i.ytimg.com/bigchunked.jpg', '127.0.0.2', $limits)?->body));
    }

    public function testRedirectIsReturnedNotFollowed(): void
    {
        $response = $this->transport()->get('https://i.ytimg.com/redirect.jpg', '127.0.0.2', self::LIMITS);

        $this->assertSame(302, $response?->status);
        $this->assertCount(1, self::hits());
    }

    public function testProxyEnvironmentIsIgnored(): void
    {
        # A proxy that does not exist: if curl used it, the request would fail
        putenv('http_proxy=http://127.0.0.3:9');
        putenv('HTTPS_PROXY=http://127.0.0.3:9');
        try {
            $response = $this->transport()->get('https://i.ytimg.com/vi/x/hqdefault.jpg', '127.0.0.2', self::LIMITS);
        } finally {
            putenv('http_proxy');
            putenv('HTTPS_PROXY');
        }

        $this->assertSame(200, $response?->status);
    }

    public function testProductionTransportRefusesPlainHttp(): void
    {
        # *.localhost: even a broken pin could only reach loopback
        $response = (new CurlTransport())->get('http://i.ytimg.com.localhost:' . self::$port . '/vi/x/hqdefault.jpg', '127.0.0.2', self::LIMITS);

        $this->assertNull($response);
        $this->assertSame([], self::hits());
    }
}
