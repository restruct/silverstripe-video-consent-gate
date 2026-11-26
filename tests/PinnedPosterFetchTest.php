<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests;

use Restruct\Silverstripe\VideoConsentGate\Model\VideoRef;
use Restruct\Silverstripe\VideoConsentGate\Net\HostResolver;
use Restruct\Silverstripe\VideoConsentGate\Net\HttpTransport;
use Restruct\Silverstripe\VideoConsentGate\Poster\PosterFetcher;
use Restruct\Silverstripe\VideoConsentGate\Tests\Support\FakeResolver;
use Restruct\Silverstripe\VideoConsentGate\Tests\Support\LocalAddressPosterFetcher;
use Restruct\Silverstripe\VideoConsentGate\Tests\Support\LocalUpstreamServer;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;

/**
 * The fetcher with the real curl transport against the local upstream (see CurlTransportTest): it connects only
 * when its address policy allows the resolved address.
 */
class PinnedPosterFetchTest extends SapphireTest
{
    use LocalUpstreamServer;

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
        $this->assertSame(['i.ytimg.com.localhost:' . self::$port . ' /vi/dQw4w9WgXcQ/maxresdefault.jpg'], self::hits());
    }
}
