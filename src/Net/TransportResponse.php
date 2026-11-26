<?php

namespace Restruct\Silverstripe\VideoConsentGate\Net;

final class TransportResponse
{
    public function __construct(
        public readonly int $status,
        # Media type without parameters, lower case
        public readonly string $contentType,
        public readonly string $body
    ) {
    }
}
