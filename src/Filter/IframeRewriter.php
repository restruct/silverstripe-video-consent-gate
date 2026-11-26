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

    # Elements whose content is code or inert markup; they are passed through untouched
    private const PROTECTED_TAGS = ['script', 'style', 'textarea', 'noscript', 'template'];

    public function setIncludeRequirements(bool $include): static
    {
        $this->includeRequirements = $include;

        return $this;
    }

    public function getReplacedCount(): int
    {
        return $this->replaced;
    }

    /**
     * Located with string scanning (strpos), not one big regex: PCRE has backtrack and JIT stack limits, and a
     * failed match there would hand the page back unchanged, raw iframes included. Regexes are only applied to
     * small, bounded pieces (one start tag, a short tail), and their failure only skips that one iframe's
     * paragraph cleanup or logs it, never the rewrite.
     */
    public function rewrite(string $html): string
    {
        $this->replaced = 0;
        if (stripos($html, '<iframe') === false) {
            return $html;
        }

        $out = '';
        $pos = 0;
        $length = strlen($html);
        while ($pos < $length) {
            [$next, $name] = $this->nextTag($html, $pos);
            if ($next === null) {
                $out .= substr($html, $pos);
                break;
            }

            if ($name !== 'iframe') {
                # Protected element: copy through to the end of its closing tag (or to the end of the input)
                $close = stripos($html, '</' . $name, $next + 1);
                $closeEnd = $close === false ? false : strpos($html, '>', $close);
                $end = $closeEnd === false ? $length : $closeEnd + 1;
                $out .= substr($html, $pos, $end - $pos);
                $pos = $end;
                continue;
            }

            $tagEnd = $this->startTagEnd($html, $next);
            if ($tagEnd === null) {
                # A start tag that never closes is not markup a browser would load: leave the rest as it is
                $out .= substr($html, $pos);
                break;
            }
            $tag = substr($html, $next, $tagEnd - $next);

            # Fallback content and the end tag belong to the iframe, unless another iframe starts first
            $end = $tagEnd;
            $close = stripos($html, '</iframe', $tagEnd);
            $another = stripos($html, '<iframe', $tagEnd);
            if ($close !== false && ($another === false || $close < $another)) {
                $closeEnd = strpos($html, '>', $close);
                $end = $closeEnd === false ? $length : $closeEnd + 1;
            }

            $before = substr($html, $pos, $next - $pos);
            $gate = $this->gateFor($tag);
            if ($gate === null) {
                $out .= $before . substr($html, $next, $end - $next);
                $pos = $end;
                continue;
            }
            $this->replaced++;

            # A paragraph holding nothing but the iframe goes too: the gate is a <div>, which cannot sit in a <p>
            $after = substr($html, $end, 64);
            if ($this->matches('~^\s*</p\s*>~i', $after, $closeP)) {
                $tail = substr($out . $before, -256);
                if ($this->matches('~<p\b[^<>]*>\s*$~i', $tail, $openP)) {
                    $combined = $out . $before;
                    $out = substr($combined, 0, strlen($combined) - strlen($openP[0]));
                    $before = '';
                    $end += strlen($closeP[0]);
                }
            }

            $out .= $before . $gate;
            $pos = $end;
        }

        return $this->replaced ? $out : $html;
    }

    /**
     * Position and lower-case name of the next <iframe or protected start tag at or after $from
     *
     * @return array{0: ?int, 1: ?string}
     */
    protected function nextTag(string $html, int $from): array
    {
        $best = null;
        $bestName = null;
        foreach (array_merge(['iframe'], self::PROTECTED_TAGS) as $name) {
            $search = $from;
            while (($found = stripos($html, '<' . $name, $search)) !== false) {
                # The name must end there (<scripts> is not <script>)
                $char = $html[$found + strlen($name) + 1] ?? '';
                if ($char === '' || strpbrk($char, " \t\n\r\f/>") !== false) {
                    break;
                }
                $search = $found + 1;
            }
            if ($found !== false && ($best === null || $found < $best)) {
                $best = $found;
                $bestName = $name;
            }
        }

        return [$best, $bestName];
    }

    /**
     * Offset just past the ">" that ends the start tag at $start, honouring quoted attribute values
     */
    protected function startTagEnd(string $html, int $start): ?int
    {
        $length = strlen($html);
        $quote = null;
        for ($i = $start + 1; $i < $length; $i++) {
            $char = $html[$i];
            if ($quote !== null) {
                if ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '>') {
                return $i + 1;
            } elseif ($char === '<') {
                # Unquoted "<" before the end: the tag was cut off
                return null;
            }
        }

        return null;
    }

    /**
     * preg_match on a small piece; a PCRE failure is logged and counts as "no match"
     *
     * @param array<int, string> $m
     */
    protected function matches(string $pattern, string $subject, ?array &$m = null): bool
    {
        $result = preg_match($pattern, $subject, $m);
        if ($result === false) {
            \SilverStripe\Core\Injector\Injector::inst()->get(\Psr\Log\LoggerInterface::class)
                ->warning('video-consent-gate: PCRE error ' . preg_last_error_msg() . ' in IframeRewriter');

            return false;
        }

        return $result === 1;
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
        $src = html_entity_decode($iframe->getAttribute('src'), ENT_QUOTES | ENT_HTML5);
        $options = [
            'title' => $iframe->getAttribute('title'),
            'width' => $iframe->getAttribute('width'),
            'height' => $iframe->getAttribute('height'),
            'requirements' => $this->includeRequirements,
        ];
        $ref = VideoRef::fromUrl($src);
        if ($ref) {
            return (string) VideoGate::create()->render($ref, $options)->forTemplate();
        }
        # Still a YouTube/Vimeo iframe (live stream, event, unparseable id): it must not load before consent
        # either, so it becomes a placeholder that links out to the provider
        $provider = VideoRef::isProviderUrl($src);
        if ($provider) {
            $gate = VideoGate::create()->renderExternal($src, $provider, $options);

            return $gate ? (string) $gate->forTemplate() : null;
        }

        return null;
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
