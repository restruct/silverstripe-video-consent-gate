<?php

namespace Restruct\Silverstripe\VideoConsentGate\Net;

/**
 * Resolves a host name to its IP addresses. An interface so tests (and sites with special DNS needs) can swap
 * the implementation through the Injector.
 */
interface HostResolver
{
    /**
     * @return string[] IPv4 and IPv6 addresses; empty when the name does not resolve
     */
    public function resolve(string $host): array;
}
