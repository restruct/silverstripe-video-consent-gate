<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests\Support;

use Restruct\Silverstripe\VideoConsentGate\Poster\PosterFetcher;
use SilverStripe\Dev\TestOnly;

/**
 * Fetcher whose address policy additionally allows the local test server's address (127.0.0.2). Only used to
 * show that the pinned connection really goes to the checked address; production refuses it.
 */
class LocalAddressPosterFetcher extends PosterFetcher implements TestOnly
{
    protected function isAllowedAddress(string $ip): bool
    {
        return $ip === '127.0.0.2' || parent::isAllowedAddress($ip);
    }
}
