<?php

namespace Restruct\Silverstripe\VideoConsentGate\Poster;

/**
 * A fetched and verified poster image.
 */
final class PosterImage
{
    public function __construct(
        public readonly string $body,
        public readonly string $mime
    ) {
    }
}
