<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests\Support;

use Restruct\Silverstripe\VideoConsentGate\Net\HostResolver;
use SilverStripe\Dev\TestOnly;

/**
 * Resolver double: answers from a fixed host => IPs map, so no test touches real DNS.
 * Hosts not in the map resolve to a public documentation-free address (Google's 8.8.8.8 range is
 * not used on purpose: 93.184.215.14 is a stable public address, never contacted because the
 * HTTP client is mocked too).
 */
class FakeResolver implements HostResolver, TestOnly
{
    /** @var string[] Hosts asked for, in order */
    public array $asked = [];

    /**
     * @param array<string, string[]> $map
     */
    public function __construct(private array $map = [])
    {
    }

    public function resolve(string $host): array
    {
        $this->asked[] = $host;

        return $this->map[$host] ?? ['93.184.215.14'];
    }
}
