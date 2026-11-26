<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests\Support;

use Restruct\Silverstripe\VideoConsentGate\Net\HttpTransport;
use Restruct\Silverstripe\VideoConsentGate\Net\TransportResponse;
use SilverStripe\Dev\TestOnly;

/**
 * Transport double: answers from a queue and records every call. An empty queue answers null (a failed
 * transfer), so an unexpected upstream call shows up as a placeholder plus an extra recorded call.
 */
class FakeTransport implements HttpTransport, TestOnly
{
    /** @var array<int, array{url: string, ip: string, limits: array}> */
    public array $calls = [];

    /** @var array<int, ?TransportResponse> */
    private array $queue = [];

    public function append(?TransportResponse ...$responses): void
    {
        foreach ($responses as $response) {
            $this->queue[] = $response;
        }
    }

    public function get(string $url, string $ip, array $limits): ?TransportResponse
    {
        $this->calls[] = ['url' => $url, 'ip' => $ip, 'limits' => $limits];

        return array_shift($this->queue);
    }
}
