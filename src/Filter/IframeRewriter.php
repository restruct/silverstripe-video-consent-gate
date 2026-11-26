<?php

namespace Restruct\Silverstripe\VideoConsentGate\Filter;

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
 * reformat or "repair" content it has no business with. Each iframe tag is located by a single forward scan and
 * then parsed with a tokenizer that follows the browser's rules for attributes (see scanTag()).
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

    # Elements whose content the browser does not parse as markup (raw text), or does not render (template);
    # an iframe inside them is text or inert, so the scan skips to their end tag
    private const INERT_ELEMENTS = ['script', 'style', 'textarea', 'title', 'xmp', 'noembed', 'noframes', 'noscript', 'template'];

    private const WHITESPACE = " \t\n\r\f";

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
     * A single forward pass over the HTML, tokenised the way a browser does it as far as it matters here: every
     * tag is read to its real end (quoted values only when the quote opens the value, unquoted values may hold
     * ' and <, "/" separates attributes), comments run to -->, other <! and <? constructs (CDATA outside foreign
     * content, doctype, processing instructions) to the first >, and the content of raw-text elements (script,
     * style, textarea, ...), template and iframe itself to their end tag. Nothing is searched twice, so the cost
     * is linear in the page size, and no construct makes the scan give up and copy the rest of the page raw.
     * Only bounded regexes run (the paragraph cleanup); their failure is logged and skips that cleanup only.
     */
    public function rewrite(string $html): string
    {
        $this->replaced = 0;
        if (stripos($html, '<iframe') === false) {
            return $html;
        }

        $length = strlen($html);
        $out = '';
        # Start of the stretch not yet copied to $out
        $copyFrom = 0;
        $pos = 0;
        while (($lt = strpos($html, '<', $pos)) !== false) {
            $next = $html[$lt + 1] ?? '';

            if ($next === '!' && substr($html, $lt, 4) === '<!--') {
                $pos = $this->commentEnd($html, $lt);
                continue;
            }
            if ($next === '!' || $next === '?') {
                # Bogus comment (doctype, CDATA in HTML content, processing instruction): ends at the first >
                $gt = strpos($html, '>', $lt + 2);
                $pos = $gt === false ? $length : $gt + 1;
                continue;
            }
            if ($next === '/') {
                if (ctype_alpha($html[$lt + 2] ?? '')) {
                    $tag = $this->scanTag($html, $lt + 2);
                    $pos = $tag === null ? $length : $tag['end'];
                } else {
                    $gt = strpos($html, '>', $lt + 2);
                    $pos = $gt === false ? $length : $gt + 1;
                }
                continue;
            }
            if (!ctype_alpha($next)) {
                # A "<" that does not open a tag is text
                $pos = $lt + 1;
                continue;
            }

            $tag = $this->scanTag($html, $lt + 1);
            if ($tag === null) {
                # The input ends inside this tag: a browser drops it, so nothing after it can load
                break;
            }
            $pos = $tag['end'];

            if (in_array($tag['name'], self::INERT_ELEMENTS, true)) {
                $close = $this->endTagEnd($html, $tag['name'], $pos);
                if ($close === null) {
                    # Unclosed: the rest of the input is that element's text, as in a browser
                    break;
                }
                $pos = $close;
                continue;
            }
            if ($tag['name'] === 'plaintext') {
                break;
            }
            if ($tag['name'] !== 'iframe') {
                continue;
            }

            # An iframe's content is raw text up to </iframe> (unclosed: nothing after it renders as markup, but
            # the rest is kept and scanned on, so a later iframe is gated too)
            $end = $this->endTagEnd($html, 'iframe', $pos) ?? $pos;
            $gate = $this->gateFor($tag['attrs']);
            $pos = $end;
            if ($gate === null) {
                continue;
            }
            $this->replaced++;

            $before = substr($html, $copyFrom, $lt - $copyFrom);
            # A paragraph holding nothing but the iframe goes too: the gate is a <div>, which cannot sit in a <p>
            $after = substr($html, $end, 64);
            if ($this->matches('~^\s*</p\s*>~i', $after, $closeP)) {
                $tail = substr($out . $before, -256);
                if ($this->matches('~<p\b[^<>]*>\s*$~i', $tail, $openP)) {
                    $combined = $out . $before;
                    $out = substr($combined, 0, strlen($combined) - strlen($openP[0]));
                    $before = '';
                    $end += strlen($closeP[0]);
                    $pos = $end;
                }
            }
            $out .= $before . $gate;
            $copyFrom = $end;
        }

        if (!$this->replaced) {
            return $html;
        }

        return $out . substr($html, $copyFrom);
    }

    /**
     * Offset just past a comment starting at $start ("<!--"): "<!-->" and "<!--->" end at once, otherwise at
     * the first "-->" or "--!>"; unclosed, at the end of the input
     */
    protected function commentEnd(string $html, int $start): int
    {
        if (substr($html, $start + 4, 1) === '>') {
            return $start + 5;
        }
        if (substr($html, $start + 4, 2) === '->') {
            return $start + 6;
        }
        $a = strpos($html, '-->', $start + 4);
        $b = strpos($html, '--!>', $start + 4);
        if ($a === false && $b === false) {
            return strlen($html);
        }
        if ($b === false || ($a !== false && $a < $b)) {
            return $a + 3;
        }

        return $b + 4;
    }

    /**
     * Reads a tag from its name (at $i) to just past its ">", like a browser's tokenizer: attributes are
     * separated by whitespace or "/", a value is quoted only when a quote opens it, unquoted values run to
     * whitespace or ">". Attribute names are lower-cased, values entity-decoded, the first of a name wins.
     *
     * @return array{name: string, attrs: array<string, string>, end: int}|null Null when the input ends first
     */
    protected function scanTag(string $html, int $i): ?array
    {
        $length = strlen($html);
        $nameLength = strcspn($html, self::WHITESPACE . '/>', $i);
        $name = strtolower(substr($html, $i, $nameLength));
        $i += $nameLength;
        $attrs = [];

        while (true) {
            $i += strspn($html, self::WHITESPACE . '/', $i);
            if ($i >= $length) {
                return null;
            }
            if ($html[$i] === '>') {
                return ['name' => $name, 'attrs' => $attrs, 'end' => $i + 1];
            }
            # An attribute name may start with "=" (a parse error browsers accept)
            $attrLength = 1 + strcspn($html, self::WHITESPACE . '/>=', $i + 1);
            $attr = strtolower(substr($html, $i, $attrLength));
            $i += $attrLength;
            $i += strspn($html, self::WHITESPACE, $i);
            $value = '';
            if (($html[$i] ?? '') === '=') {
                $i++;
                $i += strspn($html, self::WHITESPACE, $i);
                $quote = $html[$i] ?? '';
                if ($quote === '"' || $quote === "'") {
                    $close = strpos($html, $quote, $i + 1);
                    if ($close === false) {
                        return null;
                    }
                    $value = substr($html, $i + 1, $close - $i - 1);
                    $i = $close + 1;
                } else {
                    $valueLength = strcspn($html, self::WHITESPACE . '>', $i);
                    $value = substr($html, $i, $valueLength);
                    $i += $valueLength;
                }
            }
            if (!array_key_exists($attr, $attrs)) {
                $attrs[$attr] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
    }

    /**
     * Offset just past the end tag </$name ...> at or after $from, or null when there is none. The name must
     * end there ("</scripts>" does not close a script).
     */
    protected function endTagEnd(string $html, string $name, int $from): ?int
    {
        $needle = '</' . $name;
        while (($found = stripos($html, $needle, $from)) !== false) {
            $after = $html[$found + strlen($needle)] ?? '';
            if ($after === '' || strpbrk($after, self::WHITESPACE . '/>') !== false) {
                $gt = strpos($html, '>', $found + strlen($needle));

                return $gt === false ? strlen($html) : $gt + 1;
            }
            $from = $found + 1;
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
     * Gate markup for one iframe (its attributes), or null when it is not a YouTube/Vimeo embed
     *
     * @param array<string, string> $attrs
     */
    protected function gateFor(array $attrs): ?string
    {
        $options = [
            'title' => $attrs['title'] ?? '',
            'width' => $attrs['width'] ?? '',
            'height' => $attrs['height'] ?? '',
            'requirements' => $this->includeRequirements,
        ];
        # srcdoc wins over src in browsers; one that embeds a provider cannot be played here: no-link placeholder
        if (isset($attrs['srcdoc'])) {
            $provider = VideoRef::isProviderUrl($attrs['srcdoc']);

            return $provider ? (string) VideoGate::create()->renderExternal(null, $provider, $options)->forTemplate() : null;
        }
        $src = trim($attrs['src'] ?? '');
        if ($src === '') {
            return null;
        }
        $ref = VideoRef::fromUrl($src);
        if ($ref) {
            return (string) VideoGate::create()->render($ref, $options)->forTemplate();
        }
        # Still a YouTube/Vimeo iframe (live stream, event, unparseable id): it must not load before consent
        # either, so it becomes a placeholder that links out to the provider
        $provider = VideoRef::isProviderUrl($src);

        return $provider ? (string) VideoGate::create()->renderExternal($src, $provider, $options)->forTemplate() : null;
    }
}
