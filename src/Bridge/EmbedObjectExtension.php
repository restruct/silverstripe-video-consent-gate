<?php

namespace Restruct\Silverstripe\VideoConsentGate\Bridge;

use Fromholdio\EmbedField\Model\EmbedObject;
use Restruct\Silverstripe\VideoConsentGate\View\VideoGate;
use SilverStripe\Core\Extension;
use SilverStripe\ORM\FieldType\DBHTMLText;

# fromholdio/silverstripe-embedfield is optional. The config manifest autoloads every class in the module on a
# flush, so this file must not declare anything that depends on it when it is absent: return before the class.
if (!class_exists(EmbedObject::class)) {
    return;
}

/**
 * Adds $VideoGate to fromholdio/silverstripe-embedfield's EmbedObject: the stored YouTube/Vimeo embed rendered
 * through the consent gate, with the stored title and aspect ratio (Width/Height).
 *
 * The stored ThumbnailURL is NOT used as the poster: it points at the provider's image host (i.ytimg.com,
 * i.vimeocdn.com), so showing it would contact the provider before consent. The poster comes from this module's
 * poster endpoint instead, which fetches the same image server-side.
 *
 * Applied in _config/embedfield.yml, only when the module is installed.
 *
 * @extends Extension<EmbedObject>
 */
class EmbedObjectExtension extends Extension
{
    /**
     * The gate for this embed, or null when it is not a YouTube/Vimeo video (render $EmbedHTML then)
     */
    public function VideoGate(): ?DBHTMLText
    {
        $owner = $this->getOwner();
        foreach ([$owner->SourceURL, $owner->URL] as $url) {
            $gate = VideoGate::forUrl((string) $url, [
                'title' => (string) $owner->Title,
                'width' => $owner->Width,
                'height' => $owner->Height,
            ]);
            if ($gate) {
                return $gate;
            }
        }

        return null;
    }
}
