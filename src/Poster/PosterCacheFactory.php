<?php

namespace Restruct\Silverstripe\VideoConsentGate\Poster;

use SilverStripe\Core\Injector\Factory;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;

/**
 * Cache for poster images: a plain FilesystemAdapter under TEMP_PATH/video-consent-gate.
 *
 * Not CacheFactory's default, for two reasons. With opcache on it picks PhpFilesAdapter, which compiles every
 * entry into a PHP file held in opcache: wrong for binary blobs of up to max_bytes. And with silverstripe/versioned
 * installed every cache is segmented by reading mode, so each poster would be stored once per stage. One file per
 * video, typically 50 to 300 KB (max_bytes caps it), removed by a flush of TEMP_PATH like any other cache.
 */
class PosterCacheFactory implements Factory
{
    public function create($service, array $params = []): ?object
    {
        $directory = (string) ($params['directory'] ?? (TEMP_PATH . DIRECTORY_SEPARATOR . 'video-consent-gate'));
        $lifetime = (int) ($params['defaultLifetime'] ?? 0);

        return new Psr16Cache(new FilesystemAdapter('posters', $lifetime, $directory));
    }
}
