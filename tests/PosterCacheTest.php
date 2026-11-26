<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests;

use Psr\SimpleCache\CacheInterface;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;

/**
 * Posters are binary blobs up to max_bytes each: they belong in plain files, not in PHP files compiled into
 * opcache (PhpFilesAdapter, CacheFactory's default when opcache is on), and not once per reading mode (the
 * versioned module's cache segmentation), which would store every poster twice.
 */
class PosterCacheTest extends SapphireTest
{
    public function testPosterCacheIsAPlainFilesystemCache(): void
    {
        $cache = Injector::inst()->get(CacheInterface::class . '.VideoConsentGatePoster');

        $this->assertInstanceOf(Psr16Cache::class, $cache);
        $pool = (new \ReflectionProperty(Psr16Cache::class, 'pool'))->getValue($cache);
        $this->assertInstanceOf(FilesystemAdapter::class, $pool);
    }

    public function testEntriesAreNotSegmentedByReadingMode(): void
    {
        if (!class_exists(\SilverStripe\Versioned\Versioned::class)) {
            $this->markTestSkipped('silverstripe/versioned is not installed');
        }
        $cache = Injector::inst()->get(CacheInterface::class . '.VideoConsentGatePoster');
        $cache->set('vcg-test-key', 'x', 60);

        \SilverStripe\Versioned\Versioned::withVersionedMode(function () use ($cache) {
            \SilverStripe\Versioned\Versioned::set_stage(\SilverStripe\Versioned\Versioned::DRAFT);
            $this->assertSame('x', $cache->get('vcg-test-key'));
        });
        $cache->delete('vcg-test-key');
    }
}
