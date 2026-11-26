<?php

namespace Restruct\Silverstripe\VideoConsentGate\Poster;

use Restruct\Silverstripe\VideoConsentGate\Model\VideoRef;
use Restruct\Silverstripe\VideoConsentGate\Net\HostResolver;
use Restruct\Silverstripe\VideoConsentGate\Net\HttpTransport;
use Restruct\Silverstripe\VideoConsentGate\Net\IpGuard;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;

/**
 * Fetches the poster image of a YouTube or Vimeo video, server-side, so the visitor's browser never has to
 * contact the provider before consent.
 *
 * SSRF guards, in the order they apply:
 * - only a validated VideoRef gets here (strict id/hash patterns, see VideoRef);
 * - every URL is built from a fixed host (i.ytimg.com, vimeo.com) or, for the Vimeo thumbnail that oEmbed
 *   returns, must be https on *.vimeocdn.com with no port and no userinfo;
 * - the host is resolved here and EVERY address must be public (IpGuard); the transport then connects to the
 *   checked address only (CurlTransport pins it), so a DNS answer that changes between check and connect
 *   (rebinding) cannot redirect the connection;
 * - https only, no proxy, redirects never followed, connect and total timeouts, a size cap enforced while
 *   reading (CurlTransport);
 * - the response must declare an allowed type AND the bytes must sniff as that kind of image.
 */
class PosterFetcher
{
    use Injectable;
    use Configurable;

    /**
     * Largest poster accepted, in bytes
     */
    private static int $max_bytes = 2097152;

    /**
     * Seconds to wait for the TCP/TLS connection
     */
    private static float $connect_timeout = 3.0;

    /**
     * Seconds for the whole request
     */
    private static float $timeout = 5.0;

    /**
     * Image types a poster may have. SVG is deliberately not allowed (it can carry script).
     */
    private static array $allowed_mime_types = ['image/jpeg', 'image/png', 'image/webp'];

    /**
     * Width asked from Vimeo's oEmbed, which sizes the thumbnail_url it returns
     */
    private static int $vimeo_thumbnail_width = 1280;

    private static array $dependencies = [
        'transport' => '%$' . HttpTransport::class,
        'resolver' => '%$' . HostResolver::class,
    ];

    protected ?HttpTransport $transport = null;

    protected ?HostResolver $resolver = null;

    public function setTransport(HttpTransport $transport): static
    {
        $this->transport = $transport;

        return $this;
    }

    public function setResolver(HostResolver $resolver): static
    {
        $this->resolver = $resolver;

        return $this;
    }

    public function fetch(VideoRef $ref): ?PosterImage
    {
        # A playlist has no single poster; the placeholder covers it
        if ($ref->id === null) {
            return null;
        }

        return $ref->provider === VideoRef::VIMEO
            ? $this->fetchVimeo($ref->id, $ref->hash)
            : $this->fetchYouTube($ref->id);
    }

    protected function fetchYouTube(string $id): ?PosterImage
    {
        # maxresdefault does not exist for every video (404): fall back to hqdefault, as lite-youtube itself does
        foreach (['maxresdefault', 'hqdefault'] as $quality) {
            $body = $this->get("https://i.ytimg.com/vi/{$id}/{$quality}.jpg", $this->allowedMimeTypes());
            $image = $body === null ? null : $this->asImage($body);
            if ($image) {
                return $image;
            }
        }

        return null;
    }

    protected function fetchVimeo(string $id, ?string $hash): ?PosterImage
    {
        # Unlisted videos need their hash in the video URL, or oEmbed answers 404
        $videoUrl = 'https://vimeo.com/' . $id . ($hash ? '/' . $hash : '');
        $json = $this->get(
            'https://vimeo.com/api/oembed.json?width=' . (int) static::config()->get('vimeo_thumbnail_width')
                . '&url=' . rawurlencode($videoUrl),
            ['application/json']
        );
        $data = $json === null ? null : json_decode($json, true);
        $thumb = is_array($data) && is_string($data['thumbnail_url'] ?? null) ? $data['thumbnail_url'] : '';

        if (!$this->isVimeoCdnUrl($thumb)) {
            return null;
        }
        $body = $this->get($thumb, $this->allowedMimeTypes());

        return $body === null ? null : $this->asImage($body);
    }

    /**
     * The thumbnail URL comes from a response, so it is checked like user input: https, Vimeo's own image CDN,
     * default port, no credentials.
     */
    protected function isVimeoCdnUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return (bool) preg_match('/^([a-z0-9-]+\.)*vimeocdn\.com$/', strtolower($parts['host'] ?? ''));
    }

    /**
     * @return string[]
     */
    protected function allowedMimeTypes(): array
    {
        return (array) static::config()->get('allowed_mime_types');
    }

    /**
     * Accepts the body only when its bytes are one of the allowed image types (the Content-Type header alone
     * proves nothing).
     */
    protected function asImage(string $body): ?PosterImage
    {
        $info = @getimagesizefromstring($body);
        $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';

        return in_array($mime, $this->allowedMimeTypes(), true) ? new PosterImage($body, $mime) : null;
    }

    /**
     * Whether the fetcher may connect to this address. Public unicast only (IpGuard); a seam for the test suite,
     * which allows its local server.
     */
    protected function isAllowedAddress(string $ip): bool
    {
        return IpGuard::isPublic($ip);
    }

    /**
     * GET an https URL on a host that resolves only to allowed addresses, connected to the checked address,
     * through the transport's limits. Null on any failure.
     *
     * @param string[] $expectTypes Content-Type values (without parameters) that are acceptable
     */
    protected function get(string $url, array $expectTypes): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || parse_url($url, PHP_URL_SCHEME) !== 'https' || !$this->transport || !$this->resolver) {
            return null;
        }

        $ips = $this->resolver->resolve($host);
        if (!$ips) {
            return null;
        }
        foreach ($ips as $ip) {
            # One refused answer is enough to refuse the host: a resolver may hand out any of them
            if (!$this->isAllowedAddress($ip)) {
                return null;
            }
        }
        $maxBytes = (int) static::config()->get('max_bytes');

        $response = $this->transport->get($url, $ips[0], [
            'connect_timeout' => (float) static::config()->get('connect_timeout'),
            'timeout' => (float) static::config()->get('timeout'),
            'max_bytes' => $maxBytes,
            'accept' => $expectTypes,
        ]);

        if (!$response
            || $response->status !== 200
            || !in_array($response->contentType, $expectTypes, true)
            || $response->body === ''
            # The transport enforces the cap; checked again so a replacement transport cannot skip it
            || strlen($response->body) > $maxBytes
        ) {
            return null;
        }

        return $response->body;
    }
}
