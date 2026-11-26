<?php

namespace Restruct\Silverstripe\VideoConsentGate\Filter;

use DOMDocument;
use DOMElement;
use Restruct\Silverstripe\VideoConsentGate\Model\VideoRef;
use Restruct\Silverstripe\VideoConsentGate\View\VideoGate;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;

/**
 * Rewrites raw YouTube/Vimeo <iframe>s (editor embeds, pasted embed code, oEmbed output) into the consent gate
 * markup, so they go through the same gate as everything else. A raw iframe loads the provider straight away,
 * whether or not the visitor consented.
 *
 * Only the iframe itself is replaced; the rest of the HTML is returned byte for byte, so the filter cannot
 * reformat or "repair" content it has no business with. Each iframe tag is located by a tolerant pattern and
 * then parsed with DOMDocument, which does the attribute decoding (quotes, entities, case).
 *
 * Content inside <script>, <style>, <textarea>, <noscript> and <template> is never touched: an iframe there is
 * code or inert markup, not an embed.
 *
 * Used by IframeFilterMiddleware (whole responses, opt-in) and by $Field.VideoGated (one field, see
 * HTMLTextVideoGateExtension). Rewriting is idempotent: the gate markup contains no iframe.
 */
class IframeRewriter
{
    use Injectable;
    use Configurable;

    /**
     * Whether rendering a gate adds the script/stylesheet through Requirements. The middleware switches this
     * off: it runs after the page was rendered, so it adds the tags to the HTML itself.
     */
    protected bool $includeRequirements = true;

    /**
     * Number of iframes replaced by the last rewrite() call
     */
    protected int $replaced = 0;

    # An <iframe ...> start tag (quoted attribute values may contain ">"), then optionally its fallback content
    # and end tag, without running into a following iframe. A paragraph holding nothing but the iframe is taken
    # along, because the gate is a <div> and a <div> cannot sit inside a <p>.
    private const PATTERN = '~(?<p><p\b[^>]*>\s*)?(?<tag><iframe\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)(?<end>(?:(?!<iframe\b).)*?</iframe\s*>)?(?(p)(?<pend>\s*</p\s*>)|)~is';

    # Elements whose content is code or inert markup; they are split off and passed through untouched
    private const PROTECTED_PATTERN = '~(<(script|style|textarea|noscript|template)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>.*?</\2\s*>)~is';

    public function setIncludeRequirements(bool $include): static
    {
        $this->includeRequirements = $include;

        return $this;
    }

    public function getReplacedCount(): int
    {
        return $this->replaced;
    }

    public function rewrite(string $html): string
    {
        $this->replaced = 0;
        if (stripos($html, '<iframe') === false) {
            return $html;
        }

        $parts = preg_split(self::PROTECTED_PATTERN, $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        # On a regex failure (backtrack limit on a pathological input) leave the content as it was
        if ($parts === false) {
            return $html;
        }

        $out = '';
        # With one capture group inside another, preg_split yields: text, protected block, inner tag name, text...
        for ($i = 0, $n = count($parts); $i < $n; $i++) {
            if ($i % 3 === 0) {
                $out .= $this->rewriteSegment($parts[$i]);
            } elseif ($i % 3 === 1) {
                $out .= $parts[$i];
            }
        }

        return $this->replaced ? $out : $html;
    }

    protected function rewriteSegment(string $html): string
    {
        if (stripos($html, '<iframe') === false) {
            return $html;
        }

        $result = preg_replace_callback(self::PATTERN, function (array $m): string {
            $replacement = $this->gateFor($m['tag']);
            if ($replacement === null) {
                return $m[0];
            }
            $this->replaced++;

            return $replacement;
        }, $html);

        return $result ?? $html;
    }

    /**
     * Gate markup for one iframe start tag, or null when it is not a recognised YouTube/Vimeo embed
     */
    protected function gateFor(string $tag): ?string
    {
        $iframe = $this->parseTag($tag);
        if (!$iframe) {
            return null;
        }
        $ref = VideoRef::fromUrl(html_entity_decode($iframe->getAttribute('src'), ENT_QUOTES | ENT_HTML5));
        # Only real embed URLs count; a watch page URL in an iframe src is not an embed
        if (!$ref) {
            return null;
        }

        return (string) VideoGate::create()->render($ref, [
            'title' => $iframe->getAttribute('title'),
            'width' => $iframe->getAttribute('width'),
            'height' => $iframe->getAttribute('height'),
            'requirements' => $this->includeRequirements,
        ])->forTemplate();
    }

    protected function parseTag(string $tag): ?DOMElement
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        # The meta charset makes libxml read the bytes as UTF-8 instead of Latin-1
        $loaded = $doc->loadHTML(
            '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $tag . '</iframe></body></html>',
            LIBXML_NONET
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return null;
        }
        $iframe = $doc->getElementsByTagName('iframe')->item(0);

        return $iframe instanceof DOMElement && $iframe->hasAttribute('src') ? $iframe : null;
    }
}
