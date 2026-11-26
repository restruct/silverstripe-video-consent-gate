<?php

namespace Restruct\Silverstripe\VideoConsentGate\Filter;

use SilverStripe\Core\Extension;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\ORM\FieldType\DBHTMLText;

/**
 * $Content.VideoGated in a template: the field's output with raw YouTube/Vimeo iframes rewritten into the
 * consent gate. For projects that want it per field instead of the response-wide IframeFilterMiddleware.
 * The stored value is not changed.
 *
 * @extends Extension<DBHTMLText>
 */
class HTMLTextVideoGateExtension extends Extension
{
    public function VideoGated(): DBHTMLText
    {
        $html = IframeRewriter::create()->rewrite((string) $this->getOwner()->forTemplate());

        /** @var DBHTMLText $field */
        $field = DBField::create_field('HTMLFragment', $html);

        return $field;
    }
}
