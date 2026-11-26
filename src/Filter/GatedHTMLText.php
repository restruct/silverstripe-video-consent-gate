<?php

namespace Restruct\Silverstripe\VideoConsentGate\Filter;

use SilverStripe\ORM\FieldType\DBHTMLText;

/**
 * HTMLText that rewrites raw YouTube/Vimeo iframes in its rendered output into the consent gate, when the field
 * is opted in (IframeRewriter.filter_html_fields / filter_all_html_fields). Otherwise it behaves exactly like
 * DBHTMLText. The stored value is never changed: only RAW() output, which forTemplate() uses, is filtered.
 *
 * Registered as the 'HTMLText' service in _config/htmltext.yml; see README for sites that already replace it.
 */
class GatedHTMLText extends DBHTMLText
{
    public function RAW(): ?string
    {
        $html = parent::RAW();
        if ($html === null || $html === '' || stripos($html, '<iframe') === false) {
            return $html;
        }

        $rewriter = IframeRewriter::singleton();

        return $rewriter->appliesTo($this->getTable(), $this->getName()) ? $rewriter->rewrite($html) : $html;
    }
}
