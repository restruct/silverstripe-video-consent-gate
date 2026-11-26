<?php

namespace Restruct\Silverstripe\VideoConsentGate\Control;

use Psr\SimpleCache\CacheInterface;
use Psr\Log\LoggerInterface;
use Restruct\Silverstripe\VideoConsentGate\Model\VideoGateSecret;
use Restruct\Silverstripe\VideoConsentGate\Model\VideoRef;
use Restruct\Silverstripe\VideoConsentGate\Poster\PosterFetcher;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Manifest\ModuleResourceLoader;
use Throwable;

/**
 * Serves YouTube/Vimeo poster images from the site's own domain, for the click-to-play placeholder shown before
 * consent. The browser then makes no request to the provider until the visitor consents or clicks; only this
 * server fetches the image, once, and caches it.
 *
 *   /<url_segment>/youtube/<11-char id>
 *   /<url_segment>/vimeo/<numeric id>[?h=<hash>]   (hash for unlisted videos)
 *
 * Every link carries s=<HMAC-SHA256 over provider|id|hash with a site secret>, and a request without a valid
 * signature gets the neutral placeholder (short max-age) before anything else happens: the endpoint only fetches posters for videos this site
 * itself rendered, not for any id a third party cares to enumerate.
 *
 * The Director rule for the default segment ships in _config/config.yml. Fetching and the SSRF guards live in
 * PosterFetcher; this controller checks the request, caches, and picks the response.
 */
class PosterController extends Controller
{
    /**
     * First URL segment. Changing it needs a matching Director rule, see README.
     */
    private static string $url_segment = 'videoposter';

    /**
     * Browser/CDN cache for a served poster, in seconds (7 days)
     */
    private static int $max_age = 604800;

    /**
     * Browser/CDN cache for the neutral placeholder served when no poster could be fetched, in seconds
     */
    private static int $failure_max_age = 600;

    /**
     * Server-side cache lifetime of a fetched poster, in seconds (30 days)
     */
    private static int $cache_ttl = 2592000;

    /**
     * Server-side cache lifetime of a failed fetch, in seconds: a removed video must not hit upstream on every
     * page view, but a temporary failure should not stick for a month either
     */
    private static int $failure_ttl = 3600;

    /**
     * Neutral image served when no poster is available
     */
    private static string $placeholder_image = 'restruct/silverstripe-video-consent-gate:client/dist/images/poster-placeholder.png';

    /**
     * Secret for the s= signature. Empty: SS_VIDEO_CONSENT_GATE_SECRET from the environment, else a random secret
     * generated once and stored in the database (Model\VideoGateSecret). Changing it invalidates every poster
     * link already in caches.
     */
    private static string $signing_secret = '';

    /**
     * Resolved secret, memoised per process
     */
    private static ?string $resolvedSecret = null;

    private static $url_handlers = [
        '$Provider!/$ID!' => 'index',
    ];

    private static $allowed_actions = [
        'index',
    ];

    /**
     * URL of the poster for a video, as used in the placeholder markup
     */
    public static function posterLink(string $provider, string $id, ?string $hash = null): string
    {
        $link = Controller::join_links(
            Director::baseURL(),
            static::config()->get('url_segment'),
            rawurlencode($provider),
            rawurlencode($id)
        );

        $query = $hash ? ['h' => $hash] : [];
        $query['s'] = static::signature($provider, $id, $hash);

        return $link . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Signature of a poster link: HMAC-SHA256 over provider|id|hash, first 128 bits as hex
     */
    public static function signature(string $provider, string $id, ?string $hash = null): string
    {
        return substr(hash_hmac('sha256', strtolower($provider) . '|' . $id . '|' . (string) $hash, static::signingSecret()), 0, 32);
    }

    /**
     * The configured secret, else SS_VIDEO_CONSENT_GATE_SECRET, else the random one stored in the database. Never
     * derived from install settings (paths, database credentials), which are neither secret nor stable enough.
     */
    protected static function signingSecret(): string
    {
        $secret = (string) static::config()->get('signing_secret');
        if ($secret !== '') {
            return $secret;
        }
        $secret = (string) Environment::getEnv('SS_VIDEO_CONSENT_GATE_SECRET');
        if ($secret !== '') {
            return $secret;
        }
        if (self::$resolvedSecret !== null) {
            return self::$resolvedSecret;
        }

        if (Director::isLive()) {
            Injector::inst()->get(LoggerInterface::class)->notice(
                'video-consent-gate: no SS_VIDEO_CONSENT_GATE_SECRET set; poster links are signed with a secret stored '
                . 'in the database. Set SS_VIDEO_CONSENT_GATE_SECRET in the environment (a long random string).'
            );
        }
        try {
            self::$resolvedSecret = VideoGateSecret::current();
        } catch (Throwable $e) {
            # No table yet (before dev/build): links signed with a per-process secret simply get the placeholder
            # elsewhere, which is the safe outcome
            Injector::inst()->get(LoggerInterface::class)->warning('video-consent-gate: cannot read the signing secret: ' . $e->getMessage());
            self::$resolvedSecret = bin2hex(random_bytes(32));
        }

        return self::$resolvedSecret;
    }

    /**
     * Forget the memoised secret (tests, or after rotating the stored one)
     */
    public static function resetSigningSecret(): void
    {
        self::$resolvedSecret = null;
    }

    public function index(HTTPRequest $request): HTTPResponse
    {
        $provider = strtolower((string) $request->param('Provider'));
        $id = (string) $request->param('ID');
        $hash = $request->getVar('h');
        $signature = $request->getVar('s');

        # Validate before anything is built into an upstream URL or a cache key
        if (!is_string($hash ?? '')) {
            return $this->httpError(404);
        }
        $ref = match ($provider) {
            VideoRef::YOUTUBE => VideoRef::youtube($id),
            VideoRef::VIMEO => VideoRef::vimeo($id, $hash),
            default => null,
        };
        if (!$ref) {
            return $this->httpError(404);
        }
        # A link this site did not sign: the neutral placeholder, briefly cached, without touching cache or upstream
        if (!is_string($signature) || $signature === ''
            || !hash_equals(static::signature($provider, $id, $hash === '' ? null : $hash), $signature)
        ) {
            return $this->placeholderResponse();
        }

        $key = $ref->provider . '_' . $ref->id . ($ref->hash ? '_' . $ref->hash : '');
        $cache = Injector::inst()->get(CacheInterface::class . '.VideoConsentGatePoster');

        try {
            $cached = $cache->get($key);
        } catch (Throwable $e) {
            $cached = null;
        }

        if ($cached === null) {
            $image = Injector::inst()->get(PosterFetcher::class)->fetch($ref);
            # A miss is cached too (as ''), briefly
            $cached = $image ? ['mime' => $image->mime, 'body' => $image->body] : '';
            try {
                $cache->set($key, $cached, (int) static::config()->get($image ? 'cache_ttl' : 'failure_ttl'));
            } catch (Throwable $e) {
                # A broken cache costs a refetch, not the response
            }
        }

        if (is_array($cached) && isset($cached['mime'], $cached['body'])) {
            return $this->imageResponse($cached['body'], $cached['mime'], (int) static::config()->get('max_age'));
        }

        return $this->placeholderResponse();
    }

    protected function placeholderResponse(): HTTPResponse
    {
        $path = ModuleResourceLoader::singleton()->resolvePath(static::config()->get('placeholder_image'));
        $body = is_string($path) && is_file($path) ? (string) file_get_contents($path) : '';
        if ($body === '') {
            return $this->httpError(404);
        }
        $mime = @getimagesizefromstring($body)['mime'] ?? 'image/png';

        return $this->imageResponse($body, $mime, (int) static::config()->get('failure_max_age'));
    }

    protected function imageResponse(string $body, string $mime, int $maxAge): HTTPResponse
    {
        return HTTPResponse::create($body, 200)
            ->addHeader('Content-Type', $mime)
            ->addHeader('Cache-Control', 'public, max-age=' . $maxAge)
            ->addHeader('X-Content-Type-Options', 'nosniff')
            # Never a document: no scripts, no framing, even if something odd slipped through
            ->addHeader('Content-Security-Policy', "default-src 'none'; sandbox");
    }
}
