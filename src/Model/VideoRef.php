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

    # Path words after a Vimeo id that are pages of the video, not its privacy hash
    private const VIMEO_NOT_A_HASH = ['embed', 'settings', 'likes', 'collections', 'comments', 'download', 'review', 'privacy'];

    private function __construct(
        public readonly string $provider,
        public readonly ?string $id,
        public readonly ?string $hash = null,
        public readonly ?string $playlistId = null,
        # Start offset in seconds
        public readonly ?int $start = null
    ) {
    }

    public static function youtube(string $id, ?int $start = null): ?self
    {
        return preg_match(self::YOUTUBE_ID_PATTERN, $id) ? new self(self::YOUTUBE, $id, null, null, self::validStart($start)) : null;
    }

    public static function youtubePlaylist(string $playlistId): ?self
    {
        return preg_match(self::YOUTUBE_PLAYLIST_PATTERN, $playlistId)
            ? new self(self::YOUTUBE, null, null, $playlistId)
            : null;
    }

    public static function vimeo(string $id, ?string $hash = null, ?int $start = null): ?self
    {
        if (!preg_match(self::VIMEO_ID_PATTERN, $id)) {
            return null;
        }
        if ($hash !== null && $hash !== '' && !preg_match(self::VIMEO_HASH_PATTERN, $hash)) {
            return null;
        }

        return new self(self::VIMEO, $id, $hash ?: null, null, self::validStart($start));
    }

    /**
     * Recognises the usual watch, share, embed, nocookie, shorts and playlist URLs of YouTube and the page and
     * player URLs of Vimeo, with a start time where the URL has one (YouTube t=/start=, Vimeo #t=). Anything else
     * (other hosts, look-alike hosts, odd schemes, malformed ids, channel live streams, Vimeo showcases, albums
     * and events) gives null.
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
        parse_str($parts['fragment'] ?? '', $fragment);
        $segments = array_values(array_filter(explode('/', $path), 'strlen'));
        $str = fn (array $from, string $key): ?string => is_string($from[$key] ?? null) ? $from[$key] : null;

        if (self::isYouTubeHost($host)) {
            $start = self::parseStart($str($query, 'start') ?? $str($query, 't') ?? $str($fragment, 't'));
            if (in_array($host, ['youtu.be', 'www.youtu.be'], true)) {
                return isset($segments[0]) ? self::youtube($segments[0], $start) : null;
            }
            $first = $segments[0] ?? '';
            if ($first === 'watch') {
                return ($v = $str($query, 'v')) !== null ? self::youtube($v, $start) : null;
            }
            # Playlists: /playlist?list=, /embed/videoseries?list=, /embed?listType=playlist&list=
            if ($first === 'playlist'
                || ($first === 'embed' && ($segments[1] ?? '') === 'videoseries')
                || ($first === 'embed' && !isset($segments[1]) && $str($query, 'listType') === 'playlist')
            ) {
                return ($list = $str($query, 'list')) !== null ? self::youtubePlaylist($list) : null;
            }
            # embed/live_stream?channel= is a channel's live stream, not a video ("live_stream" even fits the id pattern)
            if (in_array($first, ['embed', 'shorts', 'live', 'v'], true) && isset($segments[1]) && count($segments) === 2
                && $segments[1] !== 'live_stream'
            ) {
                return self::youtube($segments[1], $start);
            }

            return null;
        }

        if ($host === 'player.vimeo.com') {
            if (($segments[0] ?? '') !== 'video' || !isset($segments[1]) || count($segments) > 2) {
                return null;
            }
            $hash = $query['h'] ?? null;
            # h[]=... arrives as an array: not a hash
            if ($hash !== null && !is_string($hash)) {
                return null;
            }

            return self::vimeo($segments[1], $hash, self::parseStart($str($fragment, 't') ?? $str($query, 't')));
        }

        if (in_array($host, ['vimeo.com', 'www.vimeo.com'], true)) {
            $start = self::parseStart($str($fragment, 't') ?? $str($query, 't'));
            # vimeo.com/<id>[/<hash>]: the hash only directly after the id, and not a page word
            if (isset($segments[0]) && preg_match(self::VIMEO_ID_PATTERN, $segments[0])) {
                $next = $segments[1] ?? null;
                $hash = $next !== null && !in_array(strtolower($next), self::VIMEO_NOT_A_HASH, true)
                    && preg_match(self::VIMEO_HASH_PATTERN, $next) ? $next : null;

                return self::vimeo($segments[0], $hash, $start);
            }
            # channels/<name>/<id> and groups/<name>/videos/<id>; showcase, album, event, user and the rest are
            # collections or pages, not one video
            if (($segments[0] ?? '') === 'channels' && isset($segments[2]) && preg_match(self::VIMEO_ID_PATTERN, $segments[2])) {
                return self::vimeo($segments[2], null, $start);
            }
            if (($segments[0] ?? '') === 'groups' && ($segments[2] ?? '') === 'videos' && isset($segments[3])
                && preg_match(self::VIMEO_ID_PATTERN, $segments[3])
            ) {
                return self::vimeo($segments[3], null, $start);
            }

            return null;
        }

        return null;
    }

    /**
     * Whether a URL points at a YouTube or Vimeo host, recognised as a video or not. The iframe filter gates
     * anything on these hosts, so an embed this class cannot parse still does not load before consent.
     */
    public static function isProviderUrl(string $url): ?string
    {
        $url = trim($url);
        if (str_starts_with($url, '//')) {
            $url = 'https:' . $url;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return null;
        }
        if (self::isYouTubeHost($host)) {
            return self::YOUTUBE;
        }
        if ($host === 'vimeo.com' || str_ends_with($host, '.vimeo.com')) {
            return self::VIMEO;
        }

        return null;
    }

    private static function isYouTubeHost(string $host): bool
    {
        return in_array($host, [
            'youtu.be', 'www.youtu.be', 'youtube.com', 'www.youtube.com', 'm.youtube.com',
            'youtube-nocookie.com', 'www.youtube-nocookie.com',
        ], true);
    }

    /**
     * Seconds from "90", "90s", "1m30s", "1h2m3s"; null for anything else or zero
     */
    private static function parseStart(?string $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (preg_match('/^\d{1,6}$/', $value)) {
            return self::validStart((int) $value);
        }
        if (preg_match('/^(?:(\d{1,3})h)?(?:(\d{1,4})m)?(?:(\d{1,6})s)?$/', $value, $m) && $value !== '') {
            return self::validStart(3600 * (int) ($m[1] ?? 0) + 60 * (int) ($m[2] ?? 0) + (int) ($m[3] ?? 0));
        }

        return null;
    }

    private static function validStart(?int $start): ?int
    {
        return $start !== null && $start > 0 && $start < 1000000 ? $start : null;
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
