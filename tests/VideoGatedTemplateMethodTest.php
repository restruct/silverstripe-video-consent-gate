<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests;

use SilverStripe\Dev\SapphireTest;
use SilverStripe\i18n\i18n;
use SilverStripe\ORM\FieldType\DBField;

/**
 * Per-field use without the middleware: $Content.VideoGated in a template.
 */
class VideoGatedTemplateMethodTest extends SapphireTest
{
    protected function setUp(): void
    {
        parent::setUp();
        # Rendering signs poster links; a fixed secret keeps this database-less test off the real database
        \SilverStripe\Core\Config\Config::modify()->set(\Restruct\Silverstripe\VideoConsentGate\Control\PosterController::class, 'signing_secret', 'test-secret');
    }

    private const IFRAME = '<p>x</p><iframe src="https://player.vimeo.com/video/76979871?h=ab12cd34ef"></iframe>';

    public function testHtmlTextHasVideoGated(): void
    {
        i18n::set_locale('en_US');
        $field = DBField::create_field('HTMLText', self::IFRAME);

        $out = (string) $field->VideoGated()->forTemplate();

        $this->assertStringContainsString('videohash="ab12cd34ef"', $out);
        $this->assertStringNotContainsString('<iframe', $out);
        $this->assertStringStartsWith('<p>x</p>', $out);
        # The field itself is not changed
        $this->assertSame(self::IFRAME, $field->getValue());
        $this->assertSame(self::IFRAME, (string) $field->forTemplate());
    }
}
