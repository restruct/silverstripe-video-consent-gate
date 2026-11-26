<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests;

use Restruct\Silverstripe\VideoConsentGate\Control\PosterController;
use Restruct\Silverstripe\VideoConsentGate\Model\VideoRef;
use Restruct\Silverstripe\VideoConsentGate\View\VideoGate;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\i18n\i18n;
use SilverStripe\View\Requirements;
use SilverStripe\View\SSViewer;

/**
 * What the gate markup must contain: the inert lite element (hidden), a placeholder with the self-hosted
 * poster, play button and provider note, privacy-preserving player settings, and the consent adapter config
 * the gate script reads. Nothing in it may point the browser at YouTube or Vimeo before the click.
 */
class VideoGateRenderTest extends SapphireTest
{
    protected function setUp(): void
    {
        parent::setUp();
        # Rendering signs poster links; a fixed secret keeps this database-less test off the real database
        \SilverStripe\Core\Config\Config::modify()->set(\Restruct\Silverstripe\VideoConsentGate\Control\PosterController::class, 'signing_secret', 'test-secret');
        i18n::set_locale('en_US');
        Requirements::clear();
    }

    private static function html(?\SilverStripe\ORM\FieldType\DBHTMLText $field): string
    {
        return $field ? (string) $field->forTemplate() : '';
    }

    public function testYouTubeMarkup(): void
    {
        $html = self::html(VideoGate::forUrl('https://youtu.be/dQw4w9WgXcQ', ['title' => 'Intro & <Demo>']));

        $this->assertStringContainsString('<lite-youtube', $html);
        $this->assertMatchesRegularExpression('/<lite-youtube[^>]*\bhidden\b/', $html);
        $this->assertStringContainsString('videoid="dQw4w9WgXcQ"', $html);
        $this->assertMatchesRegularExpression('/<lite-youtube[^>]*\bnocookie\b/', $html);
        $this->assertStringContainsString('params="modestbranding=2&amp;rel=0"', $html);
        $this->assertStringContainsString('posterquality="maxresdefault"', $html);
        # Angle brackets and double quotes are taken out of titles (the players read the attribute back
        # decoded and some build HTML from it); & stays and is escaped
        $this->assertStringContainsString('videotitle="Intro &amp; Demo"', $html);
        $this->assertStringNotContainsString('<Demo>', $html);
        # lite-youtube must not build its noscript copy (an HTML string with the title in it)
        $this->assertMatchesRegularExpression('/<lite-youtube[^>]*\bdisablenoscript\b/', $html);
        # Self-hosted poster, never the provider's image host
        $this->assertStringContainsString('src="' . PosterController::posterLink('youtube', 'dQw4w9WgXcQ') . '"', $html);
        $this->assertStringContainsString('data-vcg-play', $html);
        $this->assertStringContainsString('This video is played via YouTube. YouTube may set cookies.', $html);
        $this->assertStringContainsString('Play video', $html);
        $this->assertNoProviderRequestBeforeConsent($html);
    }

    public function testTitlesAreCleanedForAttributes(): void
    {
        $html = self::html(VideoGate::forUrl('https://youtu.be/dQw4w9WgXcQ', ['title' => "x\" onload=\"alert(1)\" <b>\x07bold</b>"]));

        $this->assertStringContainsString('videotitle="x&#039; onload=&#039;alert(1)&#039; bbold/b"', $html);
        $this->assertStringNotContainsString('onload="', $html);
    }

    public function testNonUtf8TitlesBecomeValidUtf8(): void
    {
        # Latin-1 "Caf\xe9" and a broken sequence
        $html = self::html(VideoGate::forUrl('https://youtu.be/dQw4w9WgXcQ', ['title' => "Caf\xe9 \xff\xfe end"]));

        $this->assertTrue(mb_check_encoding($html, 'UTF-8'));
        $this->assertStringContainsString('videotitle="Caf', $html);
        $this->assertStringContainsString('end"', $html);
    }

    public function testVimeoUnlistedMarkup(): void
    {
        $html = self::html(VideoGate::forUrl('https://vimeo.com/76979871/ab12cd34ef', ['title' => 'Unlisted']));

        $this->assertStringContainsString('<lite-vimeo', $html);
        $this->assertStringContainsString('videoid="76979871"', $html);
        $this->assertStringContainsString('videohash="ab12cd34ef"', $html);
        $this->assertStringContainsString('src="' . htmlspecialchars(PosterController::posterLink('vimeo', '76979871', 'ab12cd34ef')) . '"', $html);
        $this->assertStringContainsString('This video is played via Vimeo. Vimeo may set cookies.', $html);
        $this->assertNoProviderRequestBeforeConsent($html);
    }

    public function testPlaylistHasNoPosterImage(): void
    {
        $html = self::html(VideoGate::forUrl('https://www.youtube.com/playlist?list=PLx0sYbCqOb8TBPRdmBHs5Iftvv9TPboYG'));

        $this->assertStringContainsString('playlistid="PLx0sYbCqOb8TBPRdmBHs5Iftvv9TPboYG"', $html);
        $this->assertStringNotContainsString('videoid=', $html);
        $this->assertStringNotContainsString('vcg__poster', $html);
    }

    public function testAspectRatioOnlyWhenNotSixteenByNine(): void
    {
        $wide = self::html(VideoGate::forUrl('https://youtu.be/dQw4w9WgXcQ', ['width' => 1280, 'height' => 720]));
        $this->assertStringNotContainsString('--vcg-ratio', $wide);

        $square = self::html(VideoGate::forUrl('https://youtu.be/dQw4w9WgXcQ', ['width' => 640, 'height' => 480]));
        $this->assertStringContainsString('--vcg-ratio: 640 / 480', $square);
    }

    public function testUnrecognisedUrlRendersNothing(): void
    {
        $this->assertNull(VideoGate::forUrl('https://example.com/video.mp4'));
        $this->assertNull(VideoGate::forUrl(''));
    }

    public function testTemplateHelper(): void
    {
        $tpl = '<div>$VideoGate($URL, $Title)</div>';
        # ArrayData moved from SilverStripe\View (5) to SilverStripe\Model (6)
        $arrayData = class_exists('SilverStripe\\Model\\ArrayData') ? 'SilverStripe\\Model\\ArrayData' : 'SilverStripe\\View\\ArrayData';
        $model = $arrayData::create(['URL' => 'https://youtu.be/dQw4w9WgXcQ', 'Title' => 'From a template']);
        # SS6 moved string templates to the template engine; SS5 still renders them through SSViewer
        if (class_exists(\SilverStripe\TemplateEngine\SSTemplateEngine::class)) {
            $out = \SilverStripe\TemplateEngine\SSTemplateEngine::create()
                ->renderString($tpl, \SilverStripe\View\ViewLayerData::create($model));
        } else {
            $out = SSViewer::fromString($tpl)->process($model);
        }
        $out = (string) $out;

        $this->assertStringContainsString('videoid="dQw4w9WgXcQ"', $out);
        $this->assertStringContainsString('videotitle="From a template"', $out);
        # Rendered as HTML, not escaped as text
        $this->assertStringNotContainsString('&lt;lite-youtube', $out);
    }

    public function testDutchStrings(): void
    {
        i18n::set_locale('nl_NL');

        $html = self::html(VideoGate::forUrl('https://youtu.be/dQw4w9WgXcQ'));

        $this->assertStringContainsString('Deze video wordt afgespeeld via YouTube. YouTube kan daarbij cookies plaatsen.', $html);
        $this->assertStringContainsString('Video afspelen', $html);
    }

    public function testRequirementsAreIncludedUnlessSwitchedOff(): void
    {
        VideoGate::forUrl('https://youtu.be/dQw4w9WgXcQ')->forTemplate();
        $js = implode(' ', array_keys(Requirements::backend()->getJavascript()));
        $css = implode(' ', array_keys(Requirements::backend()->getCSS()));
        $this->assertStringContainsString('video-consent-gate.js', $js);
        $this->assertSame('module', Requirements::backend()->getJavascript()[array_key_first(Requirements::backend()->getJavascript())]['type']);
        $this->assertStringContainsString('video-consent-gate.css', $css);

        Requirements::clear();
        Config::modify()->set(VideoGate::class, 'include_requirements', false);
        VideoGate::forUrl('https://youtu.be/dQw4w9WgXcQ')->forTemplate();
        $this->assertSame([], Requirements::backend()->getJavascript());
    }

    public function testRenderFromProviderAndId(): void
    {
        $html = self::html(VideoGate::create()->render(VideoRef::vimeo('42')));

        $this->assertStringContainsString('<lite-vimeo', $html);
        $this->assertStringContainsString('videoid="42"', $html);
        $this->assertStringNotContainsString('videohash', $html);
    }

    public function testStartTimeAttributes(): void
    {
        $yt = self::html(VideoGate::forUrl('https://youtu.be/dQw4w9WgXcQ?t=42'));
        $vm = self::html(VideoGate::forUrl('https://vimeo.com/76979871#t=1m3s'));

        $this->assertStringContainsString('videostartat="42"', $yt);
        $this->assertStringContainsString('start="63s"', $vm);
        $this->assertStringNotContainsString('videostartat', self::html(VideoGate::forUrl('https://youtu.be/dQw4w9WgXcQ')));
    }

    private function assertNoProviderRequestBeforeConsent(string $html): void
    {
        # Only attributes the browser fetches by itself matter: src/srcset/href/poster/style url()
        preg_match_all('/\b(?:src|srcset|href|poster|data)\s*=\s*"([^"]*)"/i', $html, $m);
        preg_match_all('/url\(([^)]*)\)/i', $html, $u);
        foreach (array_merge($m[1], $u[1]) as $url) {
            # The host decides where the browser goes; our own poster path may well contain "youtube"
            $host = (string) parse_url(html_entity_decode(trim($url, '\'" ')), PHP_URL_HOST);
            $this->assertDoesNotMatchRegularExpression('/youtube|youtu\.be|ytimg|vimeo|googlevideo/i', $host, $url);
        }
    }
}
