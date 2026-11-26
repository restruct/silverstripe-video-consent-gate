<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests;

use Restruct\Silverstripe\VideoConsentGate\View\VideoGate;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;

/**
 * The consent adapter is chosen in config and handed to the gate script as data attributes on each gate.
 */
class ConsentAdapterConfigTest extends SapphireTest
{
    protected function setUp(): void
    {
        parent::setUp();
        # Rendering signs poster links; a fixed secret keeps this database-less test off the real database
        \SilverStripe\Core\Config\Config::modify()->set(\Restruct\Silverstripe\VideoConsentGate\Control\PosterController::class, 'signing_secret', 'test-secret');
    }

    private static function html(): string
    {
        return (string) VideoGate::forUrl('https://youtu.be/dQw4w9WgXcQ')->forTemplate();
    }

    public function testDefaultIsClickToPlayOnly(): void
    {
        $this->assertSame(['adapter' => 'none'], VideoGate::create()->adapterConfig());
        $this->assertStringContainsString('data-vcg-adapter="none"', self::html());
    }

    public function testConsentStudioWithDefaultMarketingCategory(): void
    {
        Config::modify()->set(VideoGate::class, 'consent_adapter', 'consent-studio');

        $this->assertSame(['adapter' => 'consent-studio', 'category' => 'marketing'], VideoGate::create()->adapterConfig());
        $html = self::html();
        $this->assertStringContainsString('data-vcg-adapter="consent-studio"', $html);
        $this->assertStringContainsString('data-vcg-category="marketing"', $html);
    }

    public function testCategoryIsConfigurable(): void
    {
        Config::modify()->set(VideoGate::class, 'consent_adapter', 'consent-studio');
        Config::modify()->set(VideoGate::class, 'consent_category', 'analytics');

        $this->assertSame('analytics', VideoGate::create()->adapterConfig()['category']);
    }

    public function testInvalidCategoryFallsBackToMarketing(): void
    {
        Config::modify()->set(VideoGate::class, 'consent_adapter', 'consent-studio');
        Config::modify()->set(VideoGate::class, 'consent_category', 'marketing"><script>');

        $this->assertSame('marketing', VideoGate::create()->adapterConfig()['category']);
    }

    public function testUnknownAdapterFallsBackToClickToPlay(): void
    {
        # Failing safe: a typo must never load the players without consent
        Config::modify()->set(VideoGate::class, 'consent_adapter', 'cookiebot');

        $this->assertSame(['adapter' => 'none'], VideoGate::create()->adapterConfig());
    }

    public function testCustomAdapterModule(): void
    {
        Config::modify()->set(VideoGate::class, 'consent_adapter', 'custom');
        Config::modify()->set(VideoGate::class, 'adapter_module', 'restruct/silverstripe-video-consent-gate:client/dist/js/adapters/none.js');
        Config::modify()->set(VideoGate::class, 'consent_category', 'marketing');

        $config = VideoGate::create()->adapterConfig();
        $this->assertSame('custom', $config['adapter']);
        $this->assertStringContainsString('client/dist/js/adapters/none.js', $config['url']);
        $this->assertStringContainsString('data-vcg-adapter-url="', self::html());
    }

    public function testCustomAdapterWithoutModuleFallsBackToClickToPlay(): void
    {
        Config::modify()->set(VideoGate::class, 'consent_adapter', 'custom');
        Config::modify()->set(VideoGate::class, 'adapter_module', '');

        $this->assertSame(['adapter' => 'none'], VideoGate::create()->adapterConfig());
    }
}
