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
 * Opt-in, see GatedHTMLText: filter_html_fields lists fields ('Fully\Qualified\Class.Field'),
 * filter_all_html_fields switches it on for every HTMLText field.
 */
class IframeRewriter
{
    use Injectable;
    use Configurable;

    /**
     * HTMLText fields whose output is filtered, as 'Class.Field' (the class that declares the field)
     */
    private static array $filter_html_fields = [];

    /**
     * Filter the output of every HTMLText field
     */
    private static bool $filter_all_html_fields = false;

    # An <iframe ...> start tag (quoted attribute values may contain ">"), then optionally its fallback content
    # and end tag, without running into a following iframe. A paragraph holding nothing but the iframe is taken
    # along, because the gate is a <div> and a <div> cannot sit inside a <p>.
    private const PATTERN = '~(?<p><p\b[^>]*>\s*)?(?<tag><iframe\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)(?<end>(?:(?!<iframe\b).)*?</iframe\s*>)?(?(p)(?<pend>\s*</p\s*>)|)~is';

    public function rewrite(string $html): string
    {
        if (stripos($html, '<iframe') === false) {
            return $html;
        }

        $result = preg_replace_callback(self::PATTERN, function (array $m): string {
            $replacement = $this->gateFor($m['tag']);
            if ($replacement === null) {
                return $m[0];
            }

            return $replacement;
        }, $html);

        # On a regex failure (backtrack limit on a pathological input) leave the content as it was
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

    /**
     * Whether the output of this field should be filtered
     */
    public function appliesTo(?string $table, ?string $field): bool
    {
        if (static::config()->get('filter_all_html_fields')) {
            return true;
        }
        if (!$table || !$field) {
            return false;
        }
        foreach ((array) static::config()->get('filter_html_fields') as $entry) {
            if (!is_string($entry) || !str_contains($entry, '.')) {
                continue;
            }
            [$class, $name] = explode('.', $entry, 2);
            if ($name !== $field || !class_exists($class)) {
                continue;
            }
            # Fields carry the table they are stored in, so compare tables, not class names
            if (\SilverStripe\ORM\DataObject::getSchema()->tableName($class) === $table) {
                return true;
            }
        }

        return false;
    }
}
