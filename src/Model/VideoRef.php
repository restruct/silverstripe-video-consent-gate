<?php

namespace Restruct\Silverstripe\VideoConsentGate\Model;

/**
 * A validated reference to one YouTube video, one YouTube playlist or one Vimeo video.
 *
 * Everything that ends up in an upstream URL (poster fetch) or in markup comes from here, so the patterns are
 * deliberately strict: an instance only exists when every part matched.
 */
final class VideoRef
{
    public const YOUTUBE = 'youtube';

    public const VIMEO = 'vimeo';

    # YouTube video ids are 11 chars of base64url
    public const YOUTUBE_ID_PATTERN = '/^[A-Za-z0-9_-]{11}$/';

    # Playlist ids (PL..., UU..., OLAK5uy_...): base64url, length varies
    public const YOUTUBE_PLAYLIST_PATTERN = '/^[A-Za-z0-9_-]{10,64}$/';

    public const VIMEO_ID_PATTERN = '/^\d{1,12}$/';

    # Privacy hash of an unlisted Vimeo video (h=...)
    public const VIMEO_HASH_PATTERN = '/^[A-Za-z0-9]{1,32}$/';

    private function __construct(
        public readonly string $provider,
        public readonly ?string $id,
        public readonly ?string $hash = null,
        public readonly ?string $playlistId = null
    ) {
    }

    public static function youtube(string $id): ?self
    {
        return preg_match(self::YOUTUBE_ID_PATTERN, $id) ? new self(self::YOUTUBE, $id) : null;
    }

    public static function youtubePlaylist(string $playlistId): ?self
    {
        return preg_match(self::YOUTUBE_PLAYLIST_PATTERN, $playlistId)
            ? new self(self::YOUTUBE, null, null, $playlistId)
            : null;
    }

    public static function vimeo(string $id, ?string $hash = null): ?self
    {
        if (!preg_match(self::VIMEO_ID_PATTERN, $id)) {
            return null;
        }
        if ($hash !== null && $hash !== '' && !preg_match(self::VIMEO_HASH_PATTERN, $hash)) {
            return null;
        }

        return new self(self::VIMEO, $id, $hash ?: null);
    }

    /**
     * Recognises the usual watch, share, embed, nocookie, shorts and playlist URLs of YouTube and the page and
     * player URLs of Vimeo. Anything else (other hosts, look-alike hosts, odd schemes, malformed ids) gives null.
     */
    public static function fromUrl(string $url): ?self
    {
        $url = trim($url);
        # Protocol-relative embeds (//www.youtube.com/embed/...) are common in pasted iframes
        if (str_starts_with($url, '//')) {
            $url = 'https:' . $url;
        }
        $parts = parse_url($url);
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';
        parse_str($parts['query'] ?? '', $query);
        $segments = array_values(array_filter(explode('/', $path), 'strlen'));

        if (in_array($host, ['youtu.be', 'www.youtu.be'], true)) {
            return isset($segments[0]) ? self::youtube($segments[0]) : null;
        }

        if (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com'], true)) {
            $first = $segments[0] ?? '';
            if ($first === 'watch') {
                return is_string($query['v'] ?? null) ? self::youtube($query['v']) : null;
            }
            if ($first === 'playlist' || ($first === 'embed' && ($segments[1] ?? '') === 'videoseries')) {
                return is_string($query['list'] ?? null) ? self::youtubePlaylist($query['list']) : null;
            }
            if (in_array($first, ['embed', 'shorts', 'live', 'v'], true) && isset($segments[1])) {
                return self::youtube($segments[1]);
            }

            return null;
        }

        if ($host === 'player.vimeo.com') {
            if (($segments[0] ?? '') !== 'video' || !isset($segments[1])) {
                return null;
            }
            $hash = $query['h'] ?? null;
            # h[]=... arrives as an array: not a hash
            if ($hash !== null && !is_string($hash)) {
                return null;
            }

            return self::vimeo($segments[1], $hash);
        }

        if (in_array($host, ['vimeo.com', 'www.vimeo.com'], true)) {
            # vimeo.com/<id>[/<hash>], also under channels/<name>/<id> and similar prefixes: take the first
            # numeric segment as the id and an alphanumeric segment straight after it as the unlisted hash
            foreach ($segments as $i => $segment) {
                if (preg_match(self::VIMEO_ID_PATTERN, $segment)) {
                    $next = $segments[$i + 1] ?? null;
                    $hash = $next !== null && preg_match(self::VIMEO_HASH_PATTERN, $next) ? $next : null;

                    return self::vimeo($segment, $hash);
                }
            }

            return null;
        }

        return null;
    }

    public function isPlaylist(): bool
    {
        return $this->playlistId !== null;
    }

    /**
     * Provider name for display ("YouTube", "Vimeo")
     */
    public function providerLabel(): string
    {
        return $this->provider === self::VIMEO ? 'Vimeo' : 'YouTube';
    }
}
