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
 * Rewrites raw YouTube/Vimeo iframes in front-end HTML responses into the consent gate (IframeRewriter), so
 * embeds pasted into any content go through the gate too. Off by default: set `enabled: true`.
 *
 * Only touches responses that are text/html, for requests outside the CMS and dev tools (excluded_url_prefixes).
 * Anything else, and any HTML without a YouTube/Vimeo iframe, passes through byte for byte. Because it runs after
 * the page was rendered, Requirements can no longer add the gate assets: when it replaced at least one iframe and
 * the page does not load the gate script yet, it adds the stylesheet before </head> and the script before </body>.
 * Running it twice changes nothing more: the gate markup contains no iframe, and the assets are added once.
 */
class IframeFilterMiddleware implements HTTPMiddleware
{
    use Injectable;
    use Configurable;

    /**
     * Switch the filter on
     */
    private static bool $enabled = false;

    /**
     * Request paths (relative to the base URL) the filter never touches
     */
    private static array $excluded_url_prefixes = ['admin', 'dev'];

    public function process(HTTPRequest $request, callable $delegate)
    {
        $response = $delegate($request);

        if (!static::config()->get('enabled')
            || !$response instanceof HTTPResponse
            || !$this->isFrontEnd($request)
            || !$this->isHtml($response)
        ) {
            return $response;
        }

        $body = (string) $response->getBody();
        if ($body === '' || stripos($body, '<iframe') === false) {
            return $response;
        }

        $rewriter = IframeRewriter::create()->setIncludeRequirements(false);
        $html = $rewriter->rewrite($body);
        if (!$rewriter->getReplacedCount()) {
            return $response;
        }

        if (VideoGate::config()->get('include_requirements')) {
            $html = $this->addAssets($html);
        }
        $response->setBody($html);

        return $response;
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
     * Stylesheet before </head>, module script before </body>, unless the page already loads the gate script
     */
    protected function addAssets(string $html): string
    {
        $script = (string) VideoGate::config()->get('script');
        $scriptUrl = (string) ModuleResourceLoader::resourceURL($script);
        $cssUrl = (string) ModuleResourceLoader::resourceURL((string) VideoGate::config()->get('stylesheet'));
        if ($scriptUrl === '' || str_contains($html, basename(explode(':', $script, 2)[1] ?? $script))) {
            return $html;
        }

        $css = '<link rel="stylesheet" href="' . htmlspecialchars($cssUrl, ENT_QUOTES) . '">';
        $js = '<script type="module" src="' . htmlspecialchars($scriptUrl, ENT_QUOTES) . '"></script>';

        $html = $this->insertBefore($html, '</head>', $css, true);

        return $this->insertBefore($html, '</body>', $js, false);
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
