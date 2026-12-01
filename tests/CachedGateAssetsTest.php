<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests;

use Restruct\Silverstripe\VideoConsentGate\Control\PosterController;
use Restruct\Silverstripe\VideoConsentGate\Filter\IframeFilterMiddleware;
use Restruct\Silverstripe\VideoConsentGate\Filter\IframeRewriter;
use Restruct\Silverstripe\VideoConsentGate\Model\VideoRef;
use Restruct\Silverstripe\VideoConsentGate\View\VideoGate;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Manifest\ModuleResourceLoader;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\i18n\i18n;
use SilverStripe\View\Requirements;

/**
 * Gate markup served from a cache (the embed shortcode cache, <% cached %> blocks, static page caches) was rendered
 * in an earlier request, so VideoGate never ran in this one and Requirements has no gate assets. Two safety nets:
 * the middleware adds the assets to any front-end HTML response that has a gate but not its assets (whether or not
 * its iframe rewriting is on), and the gate markup itself carries a module script that loads them when missing.
 */
class CachedGateAssetsTest extends SapphireTest
{
    private const HEAD = '<!DOCTYPE html><html><head><title>t</title></head><body><p>Intro</p>';

    private const FOOT = '<p>Outro</p></body></html>';

    protected function setUp(): void
    {
        parent::setUp();
        # Rendering signs poster links; a fixed secret keeps this database-less test off the real database
        Config::modify()->set(PosterController::class, 'signing_secret', 'test-secret');
        i18n::set_locale('en_US');
        Requirements::clear();
    }

    /**
     * Gate markup as a cache hands it back: rendered without Requirements and, like 0.1.0 markup, without the
     * template fallback
     */
    private static function cachedGate(): string
    {
        Config::modify()->set(VideoGate::class, 'template_asset_fallback', false);
        $html = (string) VideoGate::create()->render(VideoRef::fromUrl('https://youtu.be/dQw4w9WgXcQ'), ['requirements' => false])->forTemplate();
        Config::modify()->set(VideoGate::class, 'template_asset_fallback', true);

        return $html;
    }

    private static function page(string $gate, string $head = '', string $foot = ''): string
    {
        return str_replace('</head>', $head . '</head>', self::HEAD) . $gate . $foot . self::FOOT;
    }

    private static function filter(string $body, string $url = 'about-us', string $method = 'GET', int $status = 200, string $type = 'text/html; charset=utf-8'): string
    {
        $request = new HTTPRequest($method, $url);
        $response = HTTPResponse::create($body, $status)->addHeader('Content-Type', $type);

        $result = Injector::inst()->get(IframeFilterMiddleware::class)->process($request, fn () => $response);

        return (string) $result->getBody();
    }

    private static function cssUrl(): string
    {
        return (string) ModuleResourceLoader::resourceURL(VideoGate::config()->get('stylesheet'));
    }

    private static function jsUrl(): string
    {
        return (string) ModuleResourceLoader::resourceURL(VideoGate::config()->get('script'));
    }

    private static function cssTag(): string
    {
        return '<link rel="stylesheet" href="' . htmlspecialchars(self::cssUrl(), ENT_QUOTES) . '">';
    }

    private static function jsTag(): string
    {
        return '<script type="module" src="' . htmlspecialchars(self::jsUrl(), ENT_QUOTES) . '"></script>';
    }

    public function testControlCachedGateHasNoAssets(): void
    {
        # Must-match control for the tests below: the cached markup really is a gate without any asset reference
        $gate = self::cachedGate();
        $this->assertStringContainsString(' data-vcg ', $gate);
        $this->assertStringNotContainsString('video-consent-gate.js', $gate);
        $this->assertStringNotContainsString('video-consent-gate.css', $gate);
    }

    public function testCachedGateGetsAssetsWithRewritingOff(): void
    {
        $this->assertFalse((bool) IframeFilterMiddleware::config()->get('enabled'), 'rewriting is off by default');

        $out = self::filter(self::page(self::cachedGate()));

        $this->assertSame(1, substr_count($out, 'video-consent-gate.css'));
        $this->assertSame(1, substr_count($out, 'video-consent-gate.js'));
        $this->assertStringContainsString(self::cssTag() . '</head>', $out);
        $this->assertStringContainsString(self::jsTag() . '</body>', $out);
        # Nothing else changes
        $this->assertStringStartsWith('<!DOCTYPE html><html><head><title>t</title>', $out);
        $this->assertStringContainsString(self::cachedGate() . '<p>Outro</p>', $out);
    }

    public function testCachedGateGetsAssetsWithRewritingOn(): void
    {
        Config::modify()->set(IframeFilterMiddleware::class, 'enabled', true);

        $out = self::filter(self::page(self::cachedGate()));

        $this->assertStringContainsString(self::cssTag() . '</head>', $out);
        $this->assertStringContainsString(self::jsTag() . '</body>', $out);
    }

    public function testPageThatAlreadyLoadsTheAssetsIsUnchanged(): void
    {
        $page = self::page(self::cachedGate(), self::cssTag(), self::jsTag());

        $this->assertSame($page, self::filter($page));
    }

    public function testOnlyTheMissingAssetIsAdded(): void
    {
        # Stylesheet in the head (e.g. a theme that links it), script missing
        $out = self::filter(self::page(self::cachedGate(), self::cssTag()));
        $this->assertSame(1, substr_count($out, 'video-consent-gate.css'));
        $this->assertStringContainsString(self::jsTag() . '</body>', $out);

        # Script present, stylesheet missing
        $out = self::filter(self::page(self::cachedGate(), '', self::jsTag()));
        $this->assertSame(1, substr_count($out, 'video-consent-gate.js'));
        $this->assertStringContainsString(self::cssTag() . '</head>', $out);
    }

    public function testRunningTwiceChangesNothingMore(): void
    {
        $once = self::filter(self::page(self::cachedGate()));

        $this->assertSame($once, self::filter($once));
    }

    public function testLinkOutPlaceholderGetsOnlyTheStylesheet(): void
    {
        Config::modify()->set(VideoGate::class, 'template_asset_fallback', false);
        $external = (string) VideoGate::create()->renderExternal('https://www.youtube.com/embed/live_stream?channel=UCxxxxxxxxxxxxxxxxxxxxxx', VideoRef::YOUTUBE, ['requirements' => false])->forTemplate();
        $this->assertStringContainsString('data-vcg-external', $external);

        $out = self::filter(self::page($external));

        $this->assertStringContainsString(self::cssTag() . '</head>', $out);
        # The gate script ignores link-out placeholders
        $this->assertStringNotContainsString('video-consent-gate.js', $out);
    }

    public function testHeadAndNotModifiedResponsesAreUntouched(): void
    {
        $page = self::page(self::cachedGate());

        $this->assertSame($page, self::filter($page, 'about-us', 'HEAD'));
        $this->assertSame($page, self::filter($page, 'about-us', 'GET', 304));
    }

    public function testNonHtmlAdminAndDevResponsesAreUntouched(): void
    {
        $page = self::page(self::cachedGate());
        $json = json_encode(['html' => self::cachedGate()]);

        $this->assertSame($json, self::filter($json, 'api/thing', 'GET', 200, 'application/json'));
        foreach (['admin/pages/edit/show/1', 'dev/build'] as $url) {
            $this->assertSame($page, self::filter($page, $url), $url);
        }
    }

    public function testHtmlWithoutAGateIsByteForByte(): void
    {
        # The marker as text, and attributes that only start with it, are not a gate
        $page = self::page('<p>The data-vcg attribute</p><div data-vcg-adapter="none" data-vcgx>x</div>');

        $this->assertSame($page, self::filter($page));
    }

    public function testHtmlFragmentsAreLeftToTheHostPage(): void
    {
        # An AJAX fragment has no <head>: the page it is inserted into loads the assets (initVideoConsentGate(root))
        $fragment = '<div class="results">' . self::cachedGate() . '</div>';

        $this->assertSame($fragment, self::filter($fragment, 'search/more'));
    }

    public function testAssetInjectionCanBeSwitchedOff(): void
    {
        Config::modify()->set(IframeFilterMiddleware::class, 'add_missing_assets', false);
        $page = self::page(self::cachedGate());

        $this->assertSame($page, self::filter($page));
    }

    public function testRewritingStillAddsItsAssetsWithInjectionOff(): void
    {
        Config::modify()->set(IframeFilterMiddleware::class, 'add_missing_assets', false);
        Config::modify()->set(IframeFilterMiddleware::class, 'enabled', true);

        $out = self::filter(self::page('<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>'));

        $this->assertStringContainsString('videoid="dQw4w9WgXcQ"', $out);
        $this->assertStringContainsString(self::cssTag() . '</head>', $out);
        $this->assertStringContainsString(self::jsTag() . '</body>', $out);
    }

    public function testNothingIsAddedWhenTheProjectBundlesTheAssets(): void
    {
        Config::modify()->set(VideoGate::class, 'include_requirements', false);
        $page = self::page(self::cachedGate());

        $this->assertSame($page, self::filter($page));
    }

    public function testGateMarkupCarriesTheTemplateFallback(): void
    {
        $html = (string) VideoGate::forUrl('https://youtu.be/dQw4w9WgXcQ')->forTemplate();

        # The same URLs Requirements uses, so the browser loads the module once
        $this->assertStringContainsString(self::jsTag(), $html);
        $this->assertStringContainsString('data-vcg-css="' . htmlspecialchars(self::cssUrl(), ENT_QUOTES) . '"', $html);
        # Inside the gate element, and no inline script (CSP)
        $this->assertMatchesRegularExpression('#<div [^>]*\bdata-vcg\b[^>]*>.*<script type="module" src="[^"]+"></script>\s*</div>\s*$#s', $html);
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#', $html);

        # A link-out placeholder loads nothing by itself (no src=): only the stylesheet URL, for a gate script
        # elsewhere on the page (or the middleware) to act on
        $external = (string) VideoGate::create()->renderExternal('https://www.youtube.com/embed/live_stream?channel=UCxxxxxxxxxxxxxxxxxxxxxx', VideoRef::YOUTUBE)->forTemplate();
        $this->assertStringNotContainsString('<script', $external);
        $this->assertStringContainsString('data-vcg-css="' . htmlspecialchars(self::cssUrl(), ENT_QUOTES) . '"', $external);
    }

    public function testCachedGateWithTemplateFallbackGetsOnlyTheStylesheet(): void
    {
        # The fallback script in the gate counts as loaded; the head still gets the stylesheet (no flash of an
        # unstyled placeholder until the script runs)
        $gate = (string) VideoGate::forUrl('https://youtu.be/dQw4w9WgXcQ')->forTemplate();

        $out = self::filter(self::page($gate));

        $this->assertSame(1, substr_count($out, 'src="' . htmlspecialchars(self::jsUrl(), ENT_QUOTES) . '"'));
        $this->assertStringContainsString(self::cssTag() . '</head>', $out);
    }

    public function testNoTemplateFallbackWhenTheCallerHandlesTheAssets(): void
    {
        $ref = VideoRef::fromUrl('https://youtu.be/dQw4w9WgXcQ');

        # requirements: false (the caller adds them, e.g. the middleware's own rewriting)
        $html = (string) VideoGate::create()->render($ref, ['requirements' => false])->forTemplate();
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('data-vcg-css', $html);

        # The middleware's rewriter
        $html = IframeRewriter::create()->setIncludeRequirements(false)->rewrite('<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>');
        $this->assertStringNotContainsString('<script', $html);

        # The project bundles the assets itself
        Config::modify()->set(VideoGate::class, 'include_requirements', false);
        $html = (string) VideoGate::forUrl('https://youtu.be/dQw4w9WgXcQ')->forTemplate();
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('data-vcg-css', $html);

        # Switched off on its own
        Config::modify()->set(VideoGate::class, 'include_requirements', true);
        Config::modify()->set(VideoGate::class, 'template_asset_fallback', false);
        $html = (string) VideoGate::forUrl('https://youtu.be/dQw4w9WgXcQ')->forTemplate();
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('data-vcg-css', $html);
    }
}
