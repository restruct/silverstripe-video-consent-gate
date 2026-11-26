<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests;

use Fromholdio\EmbedField\Model\EmbedObject;
use Restruct\Silverstripe\VideoConsentGate\Bridge\EmbedObjectExtension;
use SilverStripe\Dev\SapphireTest;

/**
 * Bridge for fromholdio/silverstripe-embedfield: $VideoGate on an EmbedObject renders the stored video
 * through the gate. Only runs where that optional module is installed (the CI matrix installs it).
 */
class EmbedObjectBridgeTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        # parent::setUp() must run before skipping: SapphireTest::tearDown() reads state that setUp()
        # initialises, so a skip thrown first makes tearDown error instead of the test being skipped
        parent::setUp();
        if (!class_exists(EmbedObject::class)) {
            $this->markTestSkipped('fromholdio/silverstripe-embedfield is not installed');
        }
    }

    public function testExtensionIsApplied(): void
    {
        $this->assertTrue(EmbedObject::has_extension(EmbedObjectExtension::class));
    }

    public function testYouTubeEmbedRendersTheGateWithStoredRatioAndTitle(): void
    {
        $embed = EmbedObject::create([
            'SourceURL' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'Title' => 'Stored title',
            'Type' => 'video',
            'Width' => 640,
            'Height' => 480,
            'ThumbnailURL' => 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg',
            'EmbedHTML' => '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>',
        ]);

        $html = (string) $embed->VideoGate()->forTemplate();

        $this->assertStringContainsString('videoid="dQw4w9WgXcQ"', $html);
        $this->assertStringContainsString('videotitle="Stored title"', $html);
        $this->assertStringContainsString('--vcg-ratio: 640 / 480', $html);
        # The stored thumbnail is on the provider's host: the browser must not be sent there
        $this->assertStringNotContainsString('ytimg', $html);
    }

    public function testVimeoEmbedFallsBackToUrlWhenSourceUrlMissing(): void
    {
        $embed = EmbedObject::create(['URL' => 'https://vimeo.com/76979871/ab12cd34ef', 'Type' => 'video']);

        $this->assertStringContainsString('videohash="ab12cd34ef"', (string) $embed->VideoGate()->forTemplate());
    }

    public function testNonVideoEmbedGivesNull(): void
    {
        $embed = EmbedObject::create(['SourceURL' => 'https://twitter.com/x/status/1', 'Type' => 'rich']);

        $this->assertNull($embed->VideoGate());
    }
}
