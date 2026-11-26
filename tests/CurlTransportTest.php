<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests;

use Psr\SimpleCache\CacheInterface;
use Restruct\Silverstripe\VideoConsentGate\Model\VideoRef;
use Restruct\Silverstripe\VideoConsentGate\Net\CurlTransport;
use Restruct\Silverstripe\VideoConsentGate\Net\HostResolver;
use Restruct\Silverstripe\VideoConsentGate\Net\HttpTransport;
use Restruct\Silverstripe\VideoConsentGate\Poster\PosterFetcher;
use Restruct\Silverstripe\VideoConsentGate\Tests\Support\FakeResolver;
use Restruct\Silverstripe\VideoConsentGate\Tests\Support\LocalAddressPosterFetcher;
use Restruct\Silverstripe\VideoConsentGate\Tests\Support\PlainHttpCurlTransport;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;

/**
 * The real transport (raw curl) against a local `php -S 127.0.0.2:<port>` upstream. The URL host is a public
 * name (i.ytimg.com) and the connection is pinned to 127.0.0.2, so a request reaching the local server proves
 * the pin is what decided where the connection went. Skipped when the server cannot be started.
 */
class CurlTransportTest extends SapphireTest
{
    /** @var resource|null */
    private static $server = null;

    private static int $port = 0;

    private static string $hitLog = '';

    private const LIMITS = ['connect_timeout' => 2.0, 'timeout' => 1.0, 'max_bytes' => 1000, 'accept' => ['image/png']];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!function_exists('curl_init') || !function_exists('proc_open')) {
            return;
        }
        self::$hitLog = tempnam(sys_get_temp_dir(), 'vcg-hits');
        $router = __DIR__ . '/fixtures/upstream-router.php';
        for ($try = 0; $try < 5 && !self::$server; $try++) {
            $port = random_int(20000, 40000);
            # Several workers: the dripping response must not block the requests of the tests after it
            $env = array_merge(getenv(), ['VCG_HIT_LOG' => self::$hitLog, 'PHP_CLI_SERVER_WORKERS' => '4']);
            $proc = proc_open(
                [PHP_BINARY, '-S', "127.0.0.2:$port", $router],
                [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
                null,
                $env
            );
            if (!is_resource($proc)) {
                continue;
            }
            for ($i = 0; $i < 50; $i++) {
                $sock = @fsockopen('127.0.0.2', $port, $errno, $errstr, 0.1);
                if ($sock) {
                    fclose($sock);
                    self::$server = $proc;
                    self::$port = $port;
                    break;
                }
                usleep(50000);
            }
            if (!self::$server) {
                proc_terminate($proc);
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server) {
            proc_terminate(self::$server);
            self::$server = null;
        }
        if (self::$hitLog && is_file(self::$hitLog)) {
            unlink(self::$hitLog);
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$server) {
            $this->markTestSkipped('Cannot start php -S on 127.0.0.2 (or ext-curl missing)');
        }
        file_put_contents(self::$hitLog, '');
    }

    private function transport(): PlainHttpCurlTransport
    {
        return new PlainHttpCurlTransport(self::$port);
    }

    /** @return string[] */
    private static function hits(): array
    {
        return array_values(array_filter(explode("\n", (string) file_get_contents(self::$hitLog))));
    }

    public function testPinnedConnectionGoesToTheCheckedAddress(): void
    {
        $response = $this->transport()->get('https://i.ytimg.com/vi/x/maxresdefault.jpg', '127.0.0.2', self::LIMITS);

        $this->assertNotNull($response);
        $this->assertSame(200, $response->status);
        $this->assertSame('image/png', $response->contentType);
        # The Host header still names the public host: only the address was pinned
        $this->assertSame(['i.ytimg.com:' . self::$port . ' /vi/x/maxresdefault.jpg'], self::hits());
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
        $response = (new CurlTransport())->get('http://i.ytimg.com:' . self::$port . '/vi/x/hqdefault.jpg', '127.0.0.2', self::LIMITS);

        $this->assertNull($response);
        $this->assertSame([], self::hits());
    }

    public function testFetcherOnlyConnectsWhenTheAddressPolicyAllows(): void
    {
        Injector::inst()->registerService($this->transport(), HttpTransport::class);
        Injector::inst()->registerService(new FakeResolver(['i.ytimg.com' => ['127.0.0.2']]), HostResolver::class);

        # Production policy: 127.0.0.2 is loopback, so nothing is sent
        $this->assertNull(PosterFetcher::create()->fetch(VideoRef::youtube('dQw4w9WgXcQ')));
        $this->assertSame([], self::hits());

        # Test policy that allows the local server: the poster arrives through the pinned connection
        $image = LocalAddressPosterFetcher::create()->fetch(VideoRef::youtube('dQw4w9WgXcQ'));
        $this->assertSame('image/png', $image?->mime);
        $this->assertSame(['i.ytimg.com:' . self::$port . ' /vi/dQw4w9WgXcQ/maxresdefault.jpg'], self::hits());
    }
}
