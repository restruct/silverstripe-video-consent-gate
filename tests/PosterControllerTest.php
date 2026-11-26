<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests;

use Psr\SimpleCache\CacheInterface;
use Restruct\Silverstripe\VideoConsentGate\Control\PosterController;
use Restruct\Silverstripe\VideoConsentGate\Net\HostResolver;
use Restruct\Silverstripe\VideoConsentGate\Net\HttpTransport;
use Restruct\Silverstripe\VideoConsentGate\Net\TransportResponse;
use Restruct\Silverstripe\VideoConsentGate\Poster\PosterFetcher;
use Restruct\Silverstripe\VideoConsentGate\Tests\Support\FakeResolver;
use Restruct\Silverstripe\VideoConsentGate\Tests\Support\FakeTransport;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Kernel;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Restruct\Silverstripe\VideoConsentGate\Model\VideoGateSecret;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\FunctionalTest;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

/**
 * The poster endpoint is the one place this module makes server-side requests, so it is SSRF-sensitive:
 * these tests pin down that only well-formed ids reach upstream, only fixed hosts are contacted, redirects
 * are never followed, non-images and oversized bodies are refused, and hosts resolving to private
 * addresses are never connected to. The transport and the DNS resolver are both doubles: no network. The real
 * curl transport is tested against a local server in CurlTransportTest.
 */
class PosterControllerTest extends FunctionalTest
{
    # FunctionalTest::setUp() logs out, which session-manager turns into a query: keep it off the real DB
    protected $usesDatabase = true;

    private const YT_ID = 'dQw4w9WgXcQ';

    private FakeTransport $transport;

    private FakeResolver $resolver;

    private CacheInterface $cache;

    private ArrayAdapter $cacheStore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = new FakeTransport();
        Injector::inst()->registerService($this->transport, HttpTransport::class);

        $this->resolver = new FakeResolver();
        Injector::inst()->registerService($this->resolver, HostResolver::class);

        $this->cacheStore = new ArrayAdapter();
        $this->cache = new Psr16Cache($this->cacheStore);
        Injector::inst()->registerService($this->cache, CacheInterface::class . '.VideoConsentGatePoster');

        # Each test resolves the signing secret afresh (it is memoised per process)
        PosterController::resetSigningSecret();
        Environment::setEnv('SS_VIDEO_CONSENT_GATE_SECRET', '');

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

    /**
     * Signed poster URL, as the gate markup links it (relative, for FunctionalTest::get())
     */
    private static function url(string $provider, string $id, ?string $hash = null): string
    {
        return ltrim(PosterController::posterLink($provider, $id, $hash), '/');
    }

    /** @return string[] */
    private function requestedUrls(): array
    {
        return array_column($this->transport->calls, 'url');
    }

    public function testUnknownProviderIs404(): void
    {
        $this->assertSame(404, $this->get(self::url('dailymotion', self::YT_ID))->getStatusCode());
        $this->assertSame([], $this->transport->calls);
    }

    public function testMalformedIdsAre404WithoutAnyUpstreamRequest(): void
    {
        # Signed like real links, so the 404 comes from the id check and not from the signature check
        $bad = [
            self::url('youtube', 'short'),
            self::url('youtube', 'dQw4w9WgXcQX'),
            self::url('youtube', 'dQw4w9WgX/'),
            self::url('youtube', 'dQw4w9W@cQ.'),
            self::url('vimeo', 'abc'),
            self::url('vimeo', '1234567890123'),
            self::url('vimeo', '76979871', '../evil'),
            self::url('vimeo', '76979871', str_repeat('a', 33)),
        ];
        foreach ($bad as $url) {
            $this->assertSame(404, $this->get($url)->getStatusCode(), $url);
        }
        $this->assertSame([], $this->transport->calls);
        $this->assertSame([], $this->resolver->asked);
    }

    public function testYouTubePosterIsFetchedFromTheFixedHostAndServedWithLongCache(): void
    {
        $this->transport->append(new TransportResponse(200, 'image/png', self::png()));

        $response = $this->get(self::url('youtube', self::YT_ID));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::png(), $response->getBody());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertStringContainsString('max-age=' . Config::inst()->get(PosterController::class, 'max_age'), $response->getHeader('Cache-Control'));
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame(['https://i.ytimg.com/vi/' . self::YT_ID . '/maxresdefault.jpg'], $this->requestedUrls());
    }

    public function testRequestIsPinnedToTheCheckedAddressWithLimits(): void
    {
        $this->transport->append(new TransportResponse(200, 'image/png', self::png()));
        $this->get(self::url('youtube', self::YT_ID));

        $call = $this->transport->calls[0];
        # DNS rebinding: the transport must connect to the address that passed the check
        $this->assertSame('93.184.215.14', $call['ip']);
        $this->assertGreaterThan(0, $call['limits']['connect_timeout']);
        $this->assertGreaterThan(0, $call['limits']['timeout']);
        $this->assertSame(Config::inst()->get(PosterFetcher::class, 'max_bytes'), $call['limits']['max_bytes']);
    }

    public function testMissingMaxresFallsBackToHqdefault(): void
    {
        $this->transport->append(
            new TransportResponse(404, 'text/html', 'not found'),
            new TransportResponse(200, 'image/png', self::png())
        );

        $response = $this->get(self::url('youtube', self::YT_ID));

        $this->assertSame(self::png(), $response->getBody());
        $this->assertSame([
            'https://i.ytimg.com/vi/' . self::YT_ID . '/maxresdefault.jpg',
            'https://i.ytimg.com/vi/' . self::YT_ID . '/hqdefault.jpg',
        ], $this->requestedUrls());
    }

    public function testSecondViewIsServedFromCacheWithoutUpstreamRequest(): void
    {
        $this->transport->append(new TransportResponse(200, 'image/png', self::png()));
        $this->get(self::url('youtube', self::YT_ID));
        $this->assertCount(1, $this->transport->calls);

        # Nothing queued: any upstream call would now fail and turn into the placeholder
        $response = $this->get(self::url('youtube', self::YT_ID));

        $this->assertSame(self::png(), $response->getBody());
        $this->assertCount(1, $this->transport->calls);
    }

    public function testNonImageUpstreamServesThePlaceholderWithShortCache(): void
    {
        # Both qualities answer HTML, one with an honest type, one claiming to be an image
        $this->transport->append(
            new TransportResponse(200, 'text/html', '<html>login</html>'),
            new TransportResponse(200, 'image/jpeg', '<html>not a jpeg</html>')
        );

        $response = $this->get(self::url('youtube', self::YT_ID));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::placeholder(), $response->getBody());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertStringContainsString('max-age=' . Config::inst()->get(PosterController::class, 'failure_max_age'), $response->getHeader('Cache-Control'));
    }

    public function testSvgIsNotAnAcceptedPosterType(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $this->transport->append(
            new TransportResponse(200, 'image/svg+xml', $svg),
            new TransportResponse(200, 'image/svg+xml', $svg)
        );

        $this->assertSame(self::placeholder(), $this->get(self::url('youtube', self::YT_ID))->getBody());
    }

    public function testOversizedUpstreamServesThePlaceholder(): void
    {
        Config::modify()->set(PosterFetcher::class, 'max_bytes', 100);
        $big = self::png() . str_repeat("\0", 200);
        $this->transport->append(
            new TransportResponse(200, 'image/png', $big),
            new TransportResponse(200, 'image/png', $big)
        );

        $this->assertSame(self::placeholder(), $this->get(self::url('youtube', self::YT_ID))->getBody());
    }

    public function testRedirectIsNotFollowed(): void
    {
        $this->transport->append(
            new TransportResponse(302, '', ''),
            new TransportResponse(301, '', '')
        );

        $response = $this->get(self::url('youtube', self::YT_ID));

        $this->assertSame(self::placeholder(), $response->getBody());
        foreach ($this->requestedUrls() as $url) {
            $this->assertStringStartsWith('https://i.ytimg.com/', $url);
        }
        $this->assertCount(2, $this->transport->calls);
    }

    public function testHostResolvingToAPrivateAddressIsNeverContacted(): void
    {
        foreach (['10.0.0.7', '127.0.0.1', '169.254.169.254', '::1', 'fd00::1', '100.64.0.1'] as $ip) {
            $this->transport->calls = [];
            $this->cache->clear();
            # A mix of a public and a private answer is refused too: the client may pick either
            $this->resolver = new FakeResolver(['i.ytimg.com' => ['93.184.215.14', $ip]]);
            Injector::inst()->registerService($this->resolver, HostResolver::class);
            Injector::inst()->unregisterNamedObject(PosterFetcher::class);

            $response = $this->get(self::url('youtube', self::YT_ID));

            $this->assertSame(self::placeholder(), $response->getBody(), $ip);
            $this->assertSame([], $this->transport->calls, $ip);
        }
    }

    public function testFailureIsCachedBrieflySoADeadIdDoesNotHammerUpstream(): void
    {
        $this->transport->append(
            new TransportResponse(404, '', ''),
            new TransportResponse(404, '', '')
        );

        $this->get(self::url('youtube', self::YT_ID));
        $this->get(self::url('youtube', self::YT_ID));

        $this->assertCount(2, $this->transport->calls);
    }

    public function testVimeoUnlistedUsesOembedWithHashThenTheCdnThumbnail(): void
    {
        $this->transport->append(
            new TransportResponse(200, 'application/json', json_encode([
                'thumbnail_url' => 'https://i.vimeocdn.com/video/123456-abc-d_1280',
            ])),
            new TransportResponse(200, 'image/png', self::png())
        );

        $response = $this->get(self::url('vimeo', '76979871', 'ab12cd34ef'));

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
            $this->transport->calls = [];
            $this->transport->append(new TransportResponse(200, 'application/json', json_encode(['thumbnail_url' => $thumb])));

            $response = $this->get(self::url('vimeo', (string) (1000 + $i)));

            $this->assertSame(self::placeholder(), $response->getBody(), $thumb);
            $this->assertCount(1, $this->transport->calls, $thumb);
        }
    }

    public function testRouteSegmentIsConfigurable(): void
    {
        Config::modify()->set(PosterController::class, 'url_segment', 'media/poster');

        $this->assertStringStartsWith('/media/poster/youtube/' . self::YT_ID . '?s=', PosterController::posterLink('youtube', self::YT_ID));
        $this->assertStringStartsWith('/media/poster/vimeo/42?h=ab12&s=', PosterController::posterLink('vimeo', '42', 'ab12'));
    }

    /**
     * Behaviour changed on purpose (re-review 3): a bad or missing signature now gets the neutral placeholder
     * with a short cache lifetime instead of a 404, still without upstream request or cache write.
     */
    public function testUnsignedOrWronglySignedRequestsGetThePlaceholderWithoutUpstreamRequestOrCacheWrite(): void
    {
        $good = self::url('youtube', self::YT_ID);
        parse_str((string) parse_url($good, PHP_URL_QUERY), $query);
        $otherSignature = PosterController::signature('youtube', 'aaaaaaaaaaa');

        foreach ([
            'videoposter/youtube/' . self::YT_ID,
            'videoposter/youtube/' . self::YT_ID . '?s=',
            'videoposter/youtube/' . self::YT_ID . '?s=' . str_repeat('0', strlen($query['s'])),
            'videoposter/youtube/' . self::YT_ID . '?s=' . $otherSignature,
            'videoposter/youtube/' . self::YT_ID . '?s[]=' . $query['s'],
            # The hash is covered by the signature too
            'videoposter/vimeo/76979871?h=ab12cd34ef&s=' . PosterController::signature('vimeo', '76979871'),
        ] as $url) {
            $response = $this->get($url);
            $this->assertSame(200, $response->getStatusCode(), $url);
            $this->assertSame(self::placeholder(), $response->getBody(), $url);
            $this->assertStringContainsString('max-age=' . Config::inst()->get(PosterController::class, 'failure_max_age'), $response->getHeader('Cache-Control'), $url);
        }
        $this->assertSame([], $this->transport->calls);
        $this->assertSame([], $this->cacheStore->getValues());
    }

    public function testSignatureDependsOnTheSecret(): void
    {
        Config::modify()->set(PosterController::class, 'signing_secret', 'one');
        $one = PosterController::signature('youtube', self::YT_ID);
        Config::modify()->set(PosterController::class, 'signing_secret', 'two');
        $two = PosterController::signature('youtube', self::YT_ID);

        $this->assertNotSame($one, $two);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $one);
        # A link made with secret "one" no longer works once the secret is "two"
        $this->transport->append(new TransportResponse(200, 'image/png', self::png()));
        $this->assertSame(self::placeholder(), $this->get('videoposter/youtube/' . self::YT_ID . '?s=' . $one)->getBody());
        $this->assertSame(self::png(), $this->get(self::url('youtube', self::YT_ID))->getBody());
    }

    public function testWithoutConfigOrEnvASecretIsGeneratedOnceAndStoredInTheDatabase(): void
    {
        $this->assertSame(0, VideoGateSecret::get()->count());

        $first = PosterController::signature('youtube', self::YT_ID);
        $stored = VideoGateSecret::get()->first();
        $this->assertSame(1, VideoGateSecret::get()->count());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $stored->Secret);

        # Another process (or server, or release) reads the same secret back
        PosterController::resetSigningSecret();
        $this->assertSame($first, PosterController::signature('youtube', self::YT_ID));
        $this->assertSame(1, VideoGateSecret::get()->count());
        $this->assertSame(substr(hash_hmac('sha256', 'youtube|' . self::YT_ID . '|', (string) $stored->Secret), 0, 32), $first);
    }

    public function testSecretIsNeverDerivedFromInstallSettings(): void
    {
        $derived = substr(hash_hmac('sha256', 'youtube|' . self::YT_ID . '|', hash('sha256', implode('|', [
            'video-consent-gate', BASE_PATH,
            (string) Environment::getEnv('SS_DATABASE_SERVER'), (string) Environment::getEnv('SS_DATABASE_NAME'),
            (string) Environment::getEnv('SS_DATABASE_USERNAME'), (string) Environment::getEnv('SS_DATABASE_PASSWORD'),
        ]))), 0, 32);

        $this->assertNotSame($derived, PosterController::signature('youtube', self::YT_ID));
    }

    public function testConfigBeatsEnvBeatsDatabase(): void
    {
        $fromDb = PosterController::signature('youtube', self::YT_ID);

        Environment::setEnv('SS_VIDEO_CONSENT_GATE_SECRET', 'from-env');
        PosterController::resetSigningSecret();
        $fromEnv = PosterController::signature('youtube', self::YT_ID);
        $this->assertSame(substr(hash_hmac('sha256', 'youtube|' . self::YT_ID . '|', 'from-env'), 0, 32), $fromEnv);

        Config::modify()->set(PosterController::class, 'signing_secret', 'from-config');
        PosterController::resetSigningSecret();
        $this->assertSame(substr(hash_hmac('sha256', 'youtube|' . self::YT_ID . '|', 'from-config'), 0, 32), PosterController::signature('youtube', self::YT_ID));
        $this->assertNotSame($fromDb, $fromEnv);
    }

    public function testLiveModeWithoutConfiguredSecretLogsANotice(): void
    {
        $logger = new class extends AbstractLogger {
            public array $records = [];

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message];
            }
        };
        Injector::inst()->registerService($logger, LoggerInterface::class);
        $kernel = Injector::inst()->get(Kernel::class);
        $previous = $kernel->getEnvironment();
        $kernel->setEnvironment('live');
        try {
            PosterController::signature('youtube', self::YT_ID);
        } finally {
            $kernel->setEnvironment($previous);
        }

        $notices = array_filter($logger->records, fn ($r) => $r[0] === 'notice' && str_contains($r[1], 'SS_VIDEO_CONSENT_GATE_SECRET'));
        $this->assertCount(1, $notices);
    }
}
