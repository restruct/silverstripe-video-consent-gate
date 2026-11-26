<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests;

use Restruct\Silverstripe\VideoConsentGate\Filter\IframeFilterMiddleware;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\i18n\i18n;
use SilverStripe\View\Requirements;

/**
 * The response-level filter: off by default; when on, it gates raw YouTube/Vimeo iframes in front-end HTML
 * responses only, adds the gate script/stylesheet once, and leaves every other response byte for byte.
 */
class IframeFilterMiddlewareTest extends SapphireTest
{
    private const PAGE = '<!DOCTYPE html><html><head><title>t</title></head><body>'
        . '<p>Intro</p><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ" title="Clip"></iframe>'
        . '</body></html>';

    protected function setUp(): void
    {
        parent::setUp();
        # Rendering signs poster links; a fixed secret keeps this database-less test off the real database
        \SilverStripe\Core\Config\Config::modify()->set(\Restruct\Silverstripe\VideoConsentGate\Control\PosterController::class, 'signing_secret', 'test-secret');
        i18n::set_locale('en_US');
        Requirements::clear();
    }

    private static function filter(string $url, string $body, string $type = 'text/html; charset=utf-8', array $headers = []): string
    {
        $request = new HTTPRequest('GET', $url);
        foreach ($headers as $name => $value) {
            $request->addHeader($name, $value);
        }
        $response = HTTPResponse::create($body, 200)->addHeader('Content-Type', $type);

        $result = Injector::inst()->get(IframeFilterMiddleware::class)->process($request, fn () => $response);

        return (string) $result->getBody();
    }

    private static function enable(): void
    {
        Config::modify()->set(IframeFilterMiddleware::class, 'enabled', true);
    }

    public function testRegisteredAsDirectorMiddleware(): void
    {
        $middlewares = Injector::inst()->get(Director::class)->getMiddlewares();
        $this->assertNotEmpty(array_filter($middlewares, fn ($m) => $m instanceof IframeFilterMiddleware));
    }

    public function testOffByDefault(): void
    {
        $this->assertSame(self::PAGE, self::filter('about-us', self::PAGE));
    }

    public function testFrontEndHtmlIsGatedWithAssetsAddedOnce(): void
    {
        self::enable();

        $out = self::filter('about-us', self::PAGE);

        $this->assertStringNotContainsString('<iframe', $out);
        $this->assertStringContainsString('videoid="dQw4w9WgXcQ"', $out);
        $this->assertStringContainsString('videotitle="Clip"', $out);
        $this->assertSame(1, substr_count($out, 'video-consent-gate.js'));
        $this->assertMatchesRegularExpression('#<script type="module" src="[^"]*video-consent-gate\.js[^"]*"></script>\s*</body>#', $out);
        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="[^"]*video-consent-gate\.css[^"]*">\s*</head>#', $out);
        # The surrounding document is untouched
        $this->assertStringStartsWith('<!DOCTYPE html><html><head><title>t</title>', $out);
        $this->assertStringContainsString('<p>Intro</p>', $out);
    }

    public function testRunningTwiceChangesNothingMore(): void
    {
        self::enable();

        $once = self::filter('about-us', self::PAGE);
        $twice = self::filter('about-us', $once);

        $this->assertSame($once, $twice);
    }

    public function testAssetsAreNotAddedWhenThePageAlreadyHasThem(): void
    {
        self::enable();
        $page = str_replace('</head>', '<script type="module" src="/_resources/x/video-consent-gate.js"></script></head>', self::PAGE);

        $out = self::filter('about-us', $page);

        $this->assertSame(1, substr_count($out, 'video-consent-gate.js'));
        $this->assertStringContainsString('videoid="dQw4w9WgXcQ"', $out);
    }

    public function testAdminAndDevRequestsAreLeftAlone(): void
    {
        self::enable();

        foreach (['admin/pages/edit/show/1', 'admin', 'dev/build'] as $url) {
            $this->assertSame(self::PAGE, self::filter($url, self::PAGE), $url);
        }
    }

    public function testNonHtmlResponsesAreLeftAlone(): void
    {
        self::enable();
        $json = json_encode(['html' => '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>']);

        $this->assertSame($json, self::filter('api/thing', $json, 'application/json'));
        $this->assertSame(self::PAGE, self::filter('feed', self::PAGE, 'application/rss+xml'));
        $this->assertSame($json, self::filter('api/thing', $json, 'application/json', ['X-Requested-With' => 'XMLHttpRequest']));
    }

    public function testHtmlWithoutVideoIframesIsByteForByte(): void
    {
        self::enable();
        $page = '<html><body><p class=x>odd &amp; <br>markup<iframe src="https://www.google.com/maps/embed?pb=1"></iframe></body></html>';

        $this->assertSame($page, self::filter('contact', $page));
    }

    public function testIframesInsideScriptsAndTemplatesAreNotTouched(): void
    {
        self::enable();
        $page = '<html><body>'
            . '<script>var tpl = \'<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>\';</script>'
            . '<template><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe></template>'
            . '<textarea><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe></textarea>'
            . '</body></html>';

        $this->assertSame($page, self::filter('page', $page));
    }
}
