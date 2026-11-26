<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\SimpleCache\CacheInterface;
use Restruct\Silverstripe\VideoConsentGate\Control\PosterController;
use Restruct\Silverstripe\VideoConsentGate\Net\HostResolver;
use Restruct\Silverstripe\VideoConsentGate\Poster\PosterFetcher;
use Restruct\Silverstripe\VideoConsentGate\Tests\Support\FakeResolver;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\FunctionalTest;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

/**
 * The poster endpoint is the one place this module makes server-side requests, so it is SSRF-sensitive:
 * these tests pin down that only well-formed ids reach upstream, only fixed hosts are contacted, redirects
 * are never followed, non-images and oversized bodies are refused, and hosts resolving to private
 * addresses are never connected to. The HTTP client and the DNS resolver are both doubles: no network.
 */
class PosterControllerTest extends FunctionalTest
{
    # FunctionalTest::setUp() logs out, which session-manager turns into a query: keep it off the real DB
    protected $usesDatabase = true;

    private const YT_ID = 'dQw4w9WgXcQ';

    private MockHandler $mock;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface, options: array}> */
    private array $history = [];

    private FakeResolver $resolver;

    private CacheInterface $cache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock = new MockHandler();
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        Injector::inst()->registerService(new Client(['handler' => $stack]), ClientInterface::class . '.VideoConsentGate');

        $this->resolver = new FakeResolver();
        Injector::inst()->registerService($this->resolver, HostResolver::class);

        $this->cache = new Psr16Cache(new ArrayAdapter());
        Injector::inst()->registerService($this->cache, CacheInterface::class . '.VideoConsentGatePoster');

        # The fetcher holds the client and resolver: make sure each test gets one built from the doubles above
        Injector::inst()->unregisterNamedObject(PosterFetcher::class);
    }

    /**
     * A real (1x1) PNG, so the server-side image sniffing has something genuine to recognise.
     */
    private static function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    }

    private static function placeholder(): string
    {
        return file_get_contents(dirname(__DIR__) . '/client/dist/images/poster-placeholder.png');
    }

    /** @return string[] */
    private function requestedUrls(): array
    {
        return array_map(fn ($entry) => (string) $entry['request']->getUri(), $this->history);
    }

    public function testUnknownProviderIs404(): void
    {
        $this->assertSame(404, $this->get('videoposter/dailymotion/' . self::YT_ID)->getStatusCode());
        $this->assertSame([], $this->history);
    }

    public function testMalformedIdsAre404WithoutAnyUpstreamRequest(): void
    {
        $bad = [
            'videoposter/youtube/short',
            'videoposter/youtube/dQw4w9WgXcQX',
            'videoposter/youtube/dQw4w9WgX%2F',
            'videoposter/youtube/' . rawurlencode('dQw4w9W@cQ.'),
            'videoposter/vimeo/abc',
            'videoposter/vimeo/1234567890123',
            'videoposter/vimeo/76979871?h=' . rawurlencode('../evil'),
            'videoposter/vimeo/76979871?h=' . str_repeat('a', 33),
        ];
        foreach ($bad as $url) {
            $this->assertSame(404, $this->get($url)->getStatusCode(), $url);
        }
        $this->assertSame([], $this->history);
        $this->assertSame([], $this->resolver->asked);
    }

    public function testYouTubePosterIsFetchedFromTheFixedHostAndServedWithLongCache(): void
    {
        $this->mock->append(new Response(200, ['Content-Type' => 'image/png'], self::png()));

        $response = $this->get('videoposter/youtube/' . self::YT_ID);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::png(), $response->getBody());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertStringContainsString('max-age=' . Config::inst()->get(PosterController::class, 'max_age'), $response->getHeader('Cache-Control'));
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame(['https://i.ytimg.com/vi/' . self::YT_ID . '/maxresdefault.jpg'], $this->requestedUrls());
    }

    public function testRequestIsPinnedToTheCheckedAddressAndRefusesRedirects(): void
    {
        $this->mock->append(new Response(200, ['Content-Type' => 'image/png'], self::png()));
        $this->get('videoposter/youtube/' . self::YT_ID);

        $options = $this->history[0]['options'];
        $this->assertFalse($options['allow_redirects']);
        $this->assertGreaterThan(0, $options['connect_timeout']);
        $this->assertGreaterThan(0, $options['timeout']);
        # DNS rebinding: curl must connect to the address that passed the check, not resolve again
        $this->assertSame(['i.ytimg.com:443:93.184.215.14'], $options['curl'][CURLOPT_RESOLVE]);
    }

    public function testMissingMaxresFallsBackToHqdefault(): void
    {
        $this->mock->append(
            new Response(404, ['Content-Type' => 'text/html'], 'not found'),
            new Response(200, ['Content-Type' => 'image/png'], self::png())
        );

        $response = $this->get('videoposter/youtube/' . self::YT_ID);

        $this->assertSame(self::png(), $response->getBody());
        $this->assertSame([
            'https://i.ytimg.com/vi/' . self::YT_ID . '/maxresdefault.jpg',
            'https://i.ytimg.com/vi/' . self::YT_ID . '/hqdefault.jpg',
        ], $this->requestedUrls());
    }

    public function testSecondViewIsServedFromCacheWithoutUpstreamRequest(): void
    {
        $this->mock->append(new Response(200, ['Content-Type' => 'image/png'], self::png()));
        $this->get('videoposter/youtube/' . self::YT_ID);
        $this->assertCount(1, $this->history);

        # Nothing queued: any upstream call would now fail and turn into the placeholder
        $response = $this->get('videoposter/youtube/' . self::YT_ID);

        $this->assertSame(self::png(), $response->getBody());
        $this->assertCount(1, $this->history);
    }

    public function testNonImageUpstreamServesThePlaceholderWithShortCache(): void
    {
        # Both qualities answer HTML, one with an honest type, one claiming to be an image
        $this->mock->append(
            new Response(200, ['Content-Type' => 'text/html'], '<html>login</html>'),
            new Response(200, ['Content-Type' => 'image/jpeg'], '<html>not a jpeg</html>')
        );

        $response = $this->get('videoposter/youtube/' . self::YT_ID);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::placeholder(), $response->getBody());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertStringContainsString('max-age=' . Config::inst()->get(PosterController::class, 'failure_max_age'), $response->getHeader('Cache-Control'));
    }

    public function testSvgIsNotAnAcceptedPosterType(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $this->mock->append(
            new Response(200, ['Content-Type' => 'image/svg+xml'], $svg),
            new Response(200, ['Content-Type' => 'image/svg+xml'], $svg)
        );

        $this->assertSame(self::placeholder(), $this->get('videoposter/youtube/' . self::YT_ID)->getBody());
    }

    public function testOversizedUpstreamServesThePlaceholder(): void
    {
        Config::modify()->set(PosterFetcher::class, 'max_bytes', 100);
        $big = self::png() . str_repeat("\0", 200);
        $this->mock->append(
            new Response(200, ['Content-Type' => 'image/png'], $big),
            new Response(200, ['Content-Type' => 'image/png'], $big)
        );

        $this->assertSame(self::placeholder(), $this->get('videoposter/youtube/' . self::YT_ID)->getBody());
    }

    public function testRedirectIsNotFollowed(): void
    {
        $this->mock->append(
            new Response(302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
            new Response(301, ['Location' => 'https://attacker.example/poster.png'])
        );

        $response = $this->get('videoposter/youtube/' . self::YT_ID);

        $this->assertSame(self::placeholder(), $response->getBody());
        foreach ($this->requestedUrls() as $url) {
            $this->assertStringStartsWith('https://i.ytimg.com/', $url);
        }
        $this->assertCount(2, $this->history);
    }

    public function testHostResolvingToAPrivateAddressIsNeverContacted(): void
    {
        foreach (['10.0.0.7', '127.0.0.1', '169.254.169.254', '::1', 'fd00::1', '100.64.0.1'] as $ip) {
            $this->history = [];
            $this->cache->clear();
            # A mix of a public and a private answer is refused too: the client may pick either
            $this->resolver = new FakeResolver(['i.ytimg.com' => ['93.184.215.14', $ip]]);
            Injector::inst()->registerService($this->resolver, HostResolver::class);
            Injector::inst()->unregisterNamedObject(PosterFetcher::class);

            $response = $this->get('videoposter/youtube/' . self::YT_ID);

            $this->assertSame(self::placeholder(), $response->getBody(), $ip);
            $this->assertSame([], $this->history, $ip);
        }
    }

    public function testFailureIsCachedBrieflySoADeadIdDoesNotHammerUpstream(): void
    {
        $this->mock->append(
            new Response(404, [], ''),
            new Response(404, [], '')
        );

        $this->get('videoposter/youtube/' . self::YT_ID);
        $this->get('videoposter/youtube/' . self::YT_ID);

        $this->assertCount(2, $this->history);
    }

    public function testVimeoUnlistedUsesOembedWithHashThenTheCdnThumbnail(): void
    {
        $this->mock->append(
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'thumbnail_url' => 'https://i.vimeocdn.com/video/123456-abc-d_1280',
            ])),
            new Response(200, ['Content-Type' => 'image/png'], self::png())
        );

        $response = $this->get('videoposter/vimeo/76979871?h=ab12cd34ef');

        $this->assertSame(self::png(), $response->getBody());
        $urls = $this->requestedUrls();
        $this->assertSame('vimeo.com', parse_url($urls[0], PHP_URL_HOST));
        $this->assertSame('/api/oembed.json', parse_url($urls[0], PHP_URL_PATH));
        parse_str((string) parse_url($urls[0], PHP_URL_QUERY), $query);
        $this->assertSame('https://vimeo.com/76979871/ab12cd34ef', $query['url']);
        $this->assertSame('https://i.vimeocdn.com/video/123456-abc-d_1280', $urls[1]);
    }

    public function testVimeoThumbnailOffTheCdnIsNotFetched(): void
    {
        foreach ([
            'https://evil.example/x.jpg',
            'http://i.vimeocdn.com/video/1.jpg',
            'https://i.vimeocdn.com.evil.example/video/1.jpg',
            'https://user@i.vimeocdn.com/video/1.jpg',
            'https://i.vimeocdn.com:8443/video/1.jpg',
        ] as $i => $thumb) {
            $this->history = [];
            $this->mock->append(new Response(200, ['Content-Type' => 'application/json'], json_encode(['thumbnail_url' => $thumb])));

            $response = $this->get('videoposter/vimeo/' . (1000 + $i));

            $this->assertSame(self::placeholder(), $response->getBody(), $thumb);
            $this->assertCount(1, $this->history, $thumb);
        }
    }

    public function testRouteSegmentIsConfigurable(): void
    {
        Config::modify()->set(PosterController::class, 'url_segment', 'media/poster');

        $this->assertSame('/media/poster/youtube/' . self::YT_ID, PosterController::posterLink('youtube', self::YT_ID));
        $this->assertSame('/media/poster/vimeo/42?h=ab12', PosterController::posterLink('vimeo', '42', 'ab12'));
    }
}
