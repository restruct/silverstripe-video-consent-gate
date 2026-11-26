<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests;

use Restruct\Silverstripe\VideoConsentGate\Filter\GatedHTMLText;
use Restruct\Silverstripe\VideoConsentGate\Filter\IframeRewriter;
use Restruct\Silverstripe\VideoConsentGate\Tests\Support\GatedTestRecord;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;

/**
 * The filter is opt-in: per field (filter_html_fields) or for every HTMLText field (filter_all_html_fields).
 */
class GatedHTMLTextTest extends SapphireTest
{
    protected static $extra_dataobjects = [GatedTestRecord::class];

    private const IFRAME = '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>';

    private static function record(): GatedTestRecord
    {
        return GatedTestRecord::create(['Body' => self::IFRAME, 'Other' => self::IFRAME]);
    }

    public function testHtmlTextFieldsAreTheGatedSubclass(): void
    {
        $this->assertInstanceOf(GatedHTMLText::class, Injector::inst()->create('HTMLText', 'X'));
        $this->assertInstanceOf(GatedHTMLText::class, self::record()->dbObject('Body'));
    }

    public function testOffByDefault(): void
    {
        $this->assertSame(self::IFRAME, self::record()->dbObject('Body')->forTemplate());
    }

    public function testListedFieldIsRewrittenOthersAreNot(): void
    {
        Config::modify()->set(IframeRewriter::class, 'filter_html_fields', [GatedTestRecord::class . '.Body']);

        $record = self::record();
        $this->assertStringContainsString('<lite-youtube', $record->dbObject('Body')->forTemplate());
        $this->assertSame(self::IFRAME, $record->dbObject('Other')->forTemplate());
    }

    public function testGlobalSwitch(): void
    {
        Config::modify()->set(IframeRewriter::class, 'filter_all_html_fields', true);

        $record = self::record();
        $this->assertStringContainsString('<lite-youtube', $record->dbObject('Body')->forTemplate());
        $this->assertStringContainsString('<lite-youtube', $record->dbObject('Other')->forTemplate());
    }

    public function testStoredValueIsNeverChanged(): void
    {
        Config::modify()->set(IframeRewriter::class, 'filter_all_html_fields', true);

        $field = self::record()->dbObject('Body');
        $field->forTemplate();
        $this->assertSame(self::IFRAME, $field->getValue());
    }
}
