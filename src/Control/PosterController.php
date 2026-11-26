<?php

namespace Restruct\Silverstripe\VideoConsentGate\Control;

use Psr\SimpleCache\CacheInterface;
use Restruct\Silverstripe\VideoConsentGate\Model\VideoRef;
use Restruct\Silverstripe\VideoConsentGate\Poster\PosterFetcher;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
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
 * The Director rule for the default segment ships in _config/routes.yml. Fetching and the SSRF guards live in
 * PosterFetcher; this controller validates the request, caches, and picks the response.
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

        return $hash ? $link . '?h=' . rawurlencode($hash) : $link;
    }

    public function index(HTTPRequest $request): HTTPResponse
    {
        $provider = strtolower((string) $request->param('Provider'));
        $id = (string) $request->param('ID');
        $hash = $request->getVar('h');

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
