<?php

namespace Restruct\Silverstripe\VideoConsentGate\Filter;

use Restruct\Silverstripe\VideoConsentGate\View\VideoGate;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\Middleware\HTTPMiddleware;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Manifest\ModuleResourceLoader;

/**
 * Two jobs on front-end HTML responses, switched separately:
 *
 * - `enabled` (off by default): rewrites raw YouTube/Vimeo iframes into the consent gate (IframeRewriter), so
 *   embeds pasted into any content go through the gate too.
 * - `add_missing_assets` (on by default): adds the gate stylesheet/script to a response that contains a gate but
 *   does not load them. Gate markup served from a cache (the embed shortcode cache, <% cached %> blocks, static
 *   page caches) was rendered in an earlier request, so VideoGate never ran in this one and Requirements has no
 *   gate assets: without this the placeholder shows unstyled and the play button does nothing.
 *
 * Only touches responses that are text/html with a body (no HEAD, 1xx, 204, 3xx), for requests outside the CMS and
 * dev tools (excluded_url_prefixes); missing assets are only added to whole documents (with a </head>), not to
 * AJAX fragments. Anything else, and any HTML without a YouTube/Vimeo iframe or a gate that
 * lacks its assets, passes through byte for byte. Because it runs after the page was rendered, Requirements can no
 * longer add the gate assets: it adds the stylesheet before </head> and the script before </body> itself, each
 * only when the page does not load it yet. Running it twice changes nothing more: the gate markup contains no
 * iframe, and the assets are added once.
 */
class IframeFilterMiddleware implements HTTPMiddleware
{
    use Injectable;
    use Configurable;

    /**
     * Switch the iframe rewriting on
     */
    private static bool $enabled = false;

    /**
     * Add the gate stylesheet/script to responses that contain a gate but not its assets (gate markup served from
     * a cache). Independent of `enabled`. Does nothing when VideoGate.include_requirements is off (the project
     * bundles the assets itself).
     */
    private static bool $add_missing_assets = true;

    /**
     * Request paths (relative to the base URL) the filter never touches
     */
    private static array $excluded_url_prefixes = ['admin', 'dev'];

    public function process(HTTPRequest $request, callable $delegate)
    {
        $response = $delegate($request);

        $rewrite = (bool) static::config()->get('enabled');
        $addMissing = (bool) static::config()->get('add_missing_assets');
        if ((!$rewrite && !$addMissing)
            || !$response instanceof HTTPResponse
            || !$this->hasBody($request, $response)
            || !$this->isFrontEnd($request)
            || !$this->isHtml($response)
        ) {
            return $response;
        }

        $body = (string) $response->getBody();
        if ($body === '') {
            return $response;
        }

        $html = $body;
        $rewritten = false;
        if ($rewrite && stripos($body, '<iframe') !== false) {
            $rewriter = IframeRewriter::create()->setIncludeRequirements(false);
            $rewrittenHtml = $rewriter->rewrite($body);
            if ($rewriter->getReplacedCount()) {
                $html = $rewrittenHtml;
                $rewritten = true;
            }
        }

        # Gates this filter just made always get their assets; gates already in the page (rendered earlier, served
        # from a cache) only when add_missing_assets is on, and only in a whole document: an AJAX fragment has no
        # <head>, and the page it is inserted into loads the assets (initVideoConsentGate(root))
        $addToCached = $addMissing && stripos($html, '</head>') !== false;
        if (($rewritten || $addToCached) && VideoGate::config()->get('include_requirements')) {
            $html = $this->addAssets($html);
        }
        if ($html !== $body) {
            $response->setBody($html);
        }

        return $response;
    }

    /**
     * A response whose body the browser gets and renders: not for a HEAD request, not 1xx, 204 or 3xx (304 Not
     * Modified carries no body; a redirect's body is never shown)
     */
    protected function hasBody(HTTPRequest $request, HTTPResponse $response): bool
    {
        $status = $response->getStatusCode();

        return !$request->isHEAD() && $status >= 200 && $status !== 204 && ($status < 300 || $status >= 400);
    }

    protected function isFrontEnd(HTTPRequest $request): bool
    {
        $url = trim((string) $request->getURL(), '/');
        $prefixes = (array) static::config()->get('excluded_url_prefixes');
        # The CMS may live under a different segment than "admin"
        if (class_exists('SilverStripe\\Admin\\AdminRootController')) {
            $prefixes[] = trim(\SilverStripe\Admin\AdminRootController::admin_url(), '/');
        }
        foreach ($prefixes as $prefix) {
            $prefix = trim((string) $prefix, '/');
            if ($prefix !== '' && ($url === $prefix || str_starts_with($url, $prefix . '/'))) {
                return false;
            }
        }

        return true;
    }

    protected function isHtml(HTTPResponse $response): bool
    {
        # SS sends text/html by default; anything else (JSON, XML, files) is not ours to touch
        $type = strtolower(trim(explode(';', (string) $response->getHeader('Content-Type'))[0]));

        return $type === '' || $type === 'text/html';
    }

    /**
     * Stylesheet before </head> when the page has a gate or link-out placeholder, module script before </body> when
     * it has a gate (the script ignores link-out placeholders); each only when the page does not load it yet
     */
    protected function addAssets(string $html): string
    {
        # Cheap test first: most pages have no gate at all
        if (stripos($html, 'data-vcg') === false) {
            return $html;
        }
        # The markers of View/VideoGate.ss (data-vcg) and VideoGateExternal.ss (data-vcg-external) inside a tag;
        # not data-vcg-css, data-vcg-adapter and the like, and not the word in text
        if (!preg_match_all('/<[a-z][^<>]*?\sdata-vcg(-external)?(?=[\s=>\/])/i', $html, $markers)) {
            return $html;
        }
        $needsScript = in_array('', $markers[1], true);

        $script = (string) VideoGate::config()->get('script');
        $stylesheet = (string) VideoGate::config()->get('stylesheet');
        $scriptUrl = (string) ModuleResourceLoader::resourceURL($script);
        $cssUrl = (string) ModuleResourceLoader::resourceURL($stylesheet);

        if ($cssUrl !== '' && !$this->loadsAsset($html, 'link', 'href', $stylesheet)) {
            $css = '<link rel="stylesheet" href="' . htmlspecialchars($cssUrl, ENT_QUOTES) . '">';
            $html = $this->insertBefore($html, '</head>', $css, true);
        }
        if ($needsScript && $scriptUrl !== '' && !$this->loadsAsset($html, 'script', 'src', $script)) {
            $js = '<script type="module" src="' . htmlspecialchars($scriptUrl, ENT_QUOTES) . '"></script>';
            $html = $this->insertBefore($html, '</body>', $js, false);
        }

        return $html;
    }

    /**
     * Whether a <link href> or <script src> in the page points at this module resource's file name (any path or
     * query string: Requirements, the template fallback in the gate markup, or a theme that links it). Only a real
     * tag counts, so the gate's data-vcg-css attribute does not stand in for a loaded stylesheet.
     */
    protected function loadsAsset(string $html, string $tag, string $attribute, string $resource): bool
    {
        $file = basename(explode(':', $resource, 2)[1] ?? $resource);
        if ($file === '') {
            return false;
        }
        $pattern = '/<' . $tag . '\b[^<>]*?\s' . $attribute . '\s*=\s*["\']?[^"\'\s>]*'
            . preg_quote($file, '/') . '(?=[?#"\'\s>])/i';

        return (bool) preg_match($pattern, $html);
    }

    /**
     * Insert before the first (head) or last (body) closing tag; append when the tag is missing (a fragment)
     */
    protected function insertBefore(string $html, string $closing, string $insert, bool $first): string
    {
        $pos = $first ? stripos($html, $closing) : strripos($html, $closing);
        if ($pos === false) {
            return $first ? $insert . $html : $html . $insert;
        }

        return substr($html, 0, $pos) . $insert . substr($html, $pos);
    }
}
