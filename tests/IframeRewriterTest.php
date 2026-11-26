<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests;

use Restruct\Silverstripe\VideoConsentGate\Filter\IframeRewriter;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\i18n\i18n;

/**
 * Raw YouTube/Vimeo iframes pasted into content load the provider straight away, consent or not. The rewriter
 * turns them into the gate markup and leaves everything else exactly as it was.
 */
class IframeRewriterTest extends SapphireTest
{
    private IframeRewriter $rewriter;

    protected function setUp(): void
    {
        parent::setUp();
        # Rendering signs poster links; a fixed secret keeps this database-less test off the real database
        \SilverStripe\Core\Config\Config::modify()->set(\Restruct\Silverstripe\VideoConsentGate\Control\PosterController::class, 'signing_secret', 'test-secret');
        i18n::set_locale('en_US');
        $this->rewriter = IframeRewriter::create();
    }

    public function testYouTubeIframeBecomesTheGate(): void
    {
        $in = '<p>Before</p><iframe width="560" height="315" src="https://www.youtube.com/embed/dQw4w9WgXcQ?si=x&amp;rel=0" title="Our &quot;intro&quot;" frameborder="0" allowfullscreen></iframe><p>After</p>';

        $out = $this->rewriter->rewrite($in);

        $this->assertStringNotContainsString('<iframe', $out);
        $this->assertStringContainsString('<lite-youtube', $out);
        $this->assertStringContainsString('videoid="dQw4w9WgXcQ"', $out);
        # Quotes and angle brackets never reach a title attribute: the players read it back decoded
        $this->assertStringContainsString('videotitle="Our &#039;intro&#039;"', $out);
        $this->assertStringStartsWith('<p>Before</p>', $out);
        $this->assertStringEndsWith('<p>After</p>', $out);
        # 560x315 is 16:9: no ratio override
        $this->assertStringNotContainsString('--vcg-ratio', $out);
    }

    public function testNocookieAndProtocolRelativeSrc(): void
    {
        $out = $this->rewriter->rewrite("<iframe src='//www.youtube-nocookie.com/embed/dQw4w9WgXcQ' width='640' height='480'></iframe>");

        $this->assertStringContainsString('videoid="dQw4w9WgXcQ"', $out);
        $this->assertStringContainsString('--vcg-ratio: 640 / 480', $out);
    }

    public function testVimeoWithUnlistedHash(): void
    {
        $out = $this->rewriter->rewrite('<iframe src="https://player.vimeo.com/video/76979871?h=ab12cd34ef&amp;badge=0" width="640" height="360" title="Unlisted"></iframe>');

        $this->assertStringContainsString('<lite-vimeo', $out);
        $this->assertStringContainsString('videoid="76979871"', $out);
        $this->assertStringContainsString('videohash="ab12cd34ef"', $out);
        $this->assertStringContainsString('videotitle="Unlisted"', $out);
        $this->assertStringNotContainsString('<iframe', $out);
    }

    public function testPlaylist(): void
    {
        $out = $this->rewriter->rewrite('<iframe src="https://www.youtube.com/embed/videoseries?list=PLx0sYbCqOb8TBPRdmBHs5Iftvv9TPboYG"></iframe>');

        $this->assertStringContainsString('playlistid="PLx0sYbCqOb8TBPRdmBHs5Iftvv9TPboYG"', $out);
        $this->assertStringNotContainsString('<iframe', $out);
    }

    public function testParagraphHoldingOnlyTheIframeIsReplacedWhole(): void
    {
        # A <div> inside a <p> is invalid: the browser would close the paragraph and leave an empty one
        $out = $this->rewriter->rewrite("<p>\n <iframe src=\"https://youtu.be/dQw4w9WgXcQ\"></iframe>\n</p>");

        $this->assertStringStartsWith('<div', trim($out));
        $this->assertStringNotContainsString('<p>', $out);
    }

    public function testOtherIframesAndContentAreLeftByteForByte(): void
    {
        $in = '<p class=x>Unquoted &amp; odd<br>markup</p>'
            . '<iframe src="https://www.google.com/maps/embed?pb=1" width="600"></iframe>'
            . '<iframe src="https://example.com/embed/x" title="other"></iframe>';

        $this->assertSame($in, $this->rewriter->rewrite($in));
    }

    public function testHtmlWithoutIframesIsReturnedUntouched(): void
    {
        foreach (['', 'plain text', '<p>Hello <b>world</p>', '<div data-x="<iframe">'] as $in) {
            $this->assertSame($in, $this->rewriter->rewrite($in));
        }
    }

    public function testMalformedHtmlDoesNotBreak(): void
    {
        # Unclosed iframe, an iframe tag cut off, stray closing tags, and an attribute with a > in it
        $cases = [
            '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ">' => true,
            '<p>text <iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"' => false,
            '</div></iframe><iframe title="a > b" src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe></p>' => true,
            '<IFRAME SRC="https://www.youtube.com/embed/dQw4w9WgXcQ"></IFRAME>' => true,
        ];
        foreach ($cases as $in => $rewritten) {
            $out = $this->rewriter->rewrite($in);
            if ($rewritten) {
                $this->assertStringContainsString('videoid="dQw4w9WgXcQ"', $out, $in);
                $this->assertDoesNotMatchRegularExpression('/<iframe[^>]*youtube/i', $out, $in);
            } else {
                $this->assertSame($in, $out, $in);
            }
        }
    }

    public function testTwoIframesAreBothRewritten(): void
    {
        $out = $this->rewriter->rewrite(
            '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>text<iframe src="https://player.vimeo.com/video/42"></iframe>'
        );

        $this->assertSame(1, substr_count($out, '<lite-youtube'));
        $this->assertSame(1, substr_count($out, '<lite-vimeo'));
        $this->assertStringContainsString('text', $out);
    }

    /**
     * A regex failure (backtrack or JIT stack limit) must never mean "pass the page through": the iframe would
     * then load the provider before consent. These inputs are sized past PCRE's default limits.
     */
    public function testLargeInlineScriptBeforeTheIframe(): void
    {
        $html = '<script>var data = "' . str_repeat('a<b>"c\\"', 260000) . '";</script>'
            . '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>';

        $out = $this->rewriter->rewrite($html);

        # Plain booleans: a failing string assertion would print megabytes
        $this->assertTrue(str_contains($out, 'videoid="dQw4w9WgXcQ"'), 'iframe after a 2MB inline script is gated');
        $this->assertFalse((bool) preg_match('/<iframe[^>]*youtube/i', substr($out, -5000)), 'no raw iframe left');
        $this->assertTrue(str_starts_with($out, '<script>var data = "'), 'script kept');
    }

    public function testLargeFallbackContentInsideTheIframe(): void
    {
        $html = '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ">' . str_repeat('<p>fallback</p> ', 20000) . '</iframe><p>after</p>';

        $out = $this->rewriter->rewrite($html);

        $this->assertTrue(str_contains($out, 'videoid="dQw4w9WgXcQ"'), 'iframe with 300KB fallback content is gated');
        $this->assertFalse(str_contains($out, 'fallback'), 'fallback content removed with the iframe');
        $this->assertTrue(str_ends_with($out, '<p>after</p>'), 'content after kept');
    }

    public function testWorksWithTinyPcreLimits(): void
    {
        $backtrack = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.backtrack_limit', '100');
        ini_set('pcre.jit', '0');
        try {
            $html = str_repeat('<div class="x">text</div>', 5000)
                . '<iframe title="t" src="https://player.vimeo.com/video/42"></iframe>'
                . str_repeat('<span>more</span>', 5000);
            $out = $this->rewriter->rewrite($html);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $backtrack);
            ini_set('pcre.jit', (string) $jit);
        }

        $this->assertTrue(str_contains($out, '<lite-vimeo'), 'gated with tiny PCRE limits');
        $this->assertFalse(str_contains($out, '<iframe'), 'no raw iframe left');
    }

    /**
     * A YouTube/Vimeo iframe the module cannot turn into a lite player must still not load before consent: it
     * becomes a placeholder that links out to the provider (a navigation on click, no request before it).
     * Behaviour changed on purpose (review finding 5); this case used to be left untouched.
     */
    public function testUnrecognisedProviderIframesBecomeALinkOutPlaceholder(): void
    {
        foreach ([
            'https://www.youtube.com/embed/live_stream?channel=UCxxxxxxxxxxxxxxxxxxxxxx' => 'YouTube',
            'https://www.youtube.com/embed/notAnId' => 'YouTube',
            'https://player.vimeo.com/event/12345/embed' => 'Vimeo',
        ] as $src => $provider) {
            $out = $this->rewriter->rewrite('<iframe src="' . $src . '" title="Live"></iframe>');

            $this->assertStringNotContainsString('<iframe', $out, $src);
            $this->assertStringNotContainsString('<lite-', $out, $src);
            $this->assertStringContainsString('data-vcg-external', $out, $src);
            $this->assertStringContainsString('href="' . htmlspecialchars($src) . '"', $out, $src);
            $this->assertStringContainsString('rel="noopener noreferrer"', $out, $src);
            $this->assertStringContainsString("This video is played via $provider.", $out, $src);
            $this->assertStringContainsString("Watch on $provider", $out, $src);
            $this->assertDoesNotMatchRegularExpression('/\bsrc=/', str_replace('href=', '', $out), $src);
        }
    }

    public function testYouTubePlaylistEmbedWithListType(): void
    {
        $out = $this->rewriter->rewrite('<iframe src="https://www.youtube.com/embed?listType=playlist&amp;list=PLx0sYbCqOb8TBPRdmBHs5Iftvv9TPboYG"></iframe>');

        $this->assertStringContainsString('playlistid="PLx0sYbCqOb8TBPRdmBHs5Iftvv9TPboYG"', $out);
    }

    public function testStartTimeIsCarried(): void
    {
        $yt = $this->rewriter->rewrite('<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ?start=90"></iframe>');
        $vm = $this->rewriter->rewrite('<iframe src="https://player.vimeo.com/video/76979871#t=1m3s"></iframe>');

        $this->assertStringContainsString('videostartat="90"', $yt);
        $this->assertStringContainsString('start="63s"', $vm);
    }

    /**
     * One odd tag or a comment before the video must not make the scanner give up and copy the rest of the page
     * raw (review: "fails open"). Every case ends with a YouTube iframe that has to be gated.
     */
    public function testOddMarkupBeforeTheIframeDoesNotStopTheScan(): void
    {
        $iframe = '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>';
        $cases = [
            'unquoted apostrophe' => '<img title=Don\'t src=x.png>' . $iframe,
            'later apostrophe in text' => '<a href=/x title=it\'s>link</a><p>Rock \'n\' roll</p>' . $iframe,
            'unquoted value with <' => '<div data-x=a<b>text</div>' . $iframe,
            'script opener in a comment' => '<!-- <script src="/old.js"> -->' . $iframe,
            'noscript opener in a comment' => '<!-- <noscript> -->' . $iframe,
            'CDATA in svg' => '<svg><![CDATA[ <script> ]]></svg>' . $iframe,
            'script opener in an attribute' => '<div title="<script>">x</div>' . $iframe,
            'cut-off tag inside text' => '<p>a < b and c <d</p>' . $iframe,
            'bogus comment' => '<!DOCTYPE html><? xml ?>' . $iframe,
            'iframe opener in a comment, then a real one' => '<!-- <iframe src="https://www.youtube.com/embed/aaaaaaaaaaa"> -->' . $iframe,
        ];
        foreach ($cases as $label => $html) {
            $out = $this->rewriter->rewrite($html);
            $this->assertStringContainsString('videoid="dQw4w9WgXcQ"', $out, $label);
            $this->assertStringNotContainsString($iframe, $out, $label);
        }
    }

    public function testCommentsAndRawTextAreLeftAlone(): void
    {
        $html = '<!-- <iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe> -->'
            . '<style>/* <iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"> */</style>'
            . '<textarea><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe></textarea>';

        $this->assertSame($html, $this->rewriter->rewrite($html));
    }

    public function testSlashSeparatedAttributes(): void
    {
        $out = $this->rewriter->rewrite('<iframe/src="https://www.youtube.com/embed/dQw4w9WgXcQ"/title="Slash"></iframe>');

        $this->assertStringContainsString('videoid="dQw4w9WgXcQ"', $out);
        $this->assertStringContainsString('videotitle="Slash"', $out);
    }

    /**
     * The scan must be linear in the page size: no re-searching the rest of the page for every tag.
     * Generous bound, so it holds on a slow CI runner.
     */
    public function testManyProtectedBlocksStayFast(): void
    {
        $block = '<script>var x = 1; /* ' . str_repeat('a', 500) . ' */</script><p>text</p>';
        $html = str_repeat($block, 3000) . '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>';
        $this->assertGreaterThan(1400000, strlen($html));

        $start = microtime(true);
        $out = $this->rewriter->rewrite($html);
        $elapsed = microtime(true) - $start;

        $this->assertTrue(str_contains($out, 'videoid="dQw4w9WgXcQ"'), 'gated');
        $this->assertLessThan(0.5, $elapsed, sprintf('took %.2fs', $elapsed));
    }

    /**
     * Browsers repair sloppy URLs before loading them; the filter has to see the same host the browser will
     * load. Behaviour changed on purpose (re-review 2): look-alike hosts and srcdoc mentioning a provider used
     * to be left untouched, they are now gated (fail closed).
     */
    public function testSloppyProviderUrlsAreGatedLikeTheBrowserReadsThem(): void
    {
        foreach ([
            'https:\\\\www.youtube.com\\embed\\dQw4w9WgXcQ',
            'https:www.youtube.com/embed/dQw4w9WgXcQ',
            'https:/\\www.youtube.com/embed/dQw4w9WgXcQ',
            'https://www.youtube.com./embed/dQw4w9WgXcQ',
            'https://www.%79outube.com/embed/dQw4w9WgXcQ',
            "https://www.you\ttube.com/embed/dQw4w9WgXcQ",
            ' //www.youtube-nocookie.com/embed/dQw4w9WgXcQ ',
        ] as $src) {
            $out = $this->rewriter->rewrite('<iframe src="' . htmlspecialchars($src) . '"></iframe>');
            $this->assertStringContainsString('videoid="dQw4w9WgXcQ"', $out, $src);
            $this->assertStringNotContainsString('<iframe', $out, $src);
        }
    }

    public function testAnyIframeMentioningAProviderIsGated(): void
    {
        foreach ([
            'https://music.youtube.com/watch?v=dQw4w9WgXcQ&list=RDAMVM',
            'https://youtube.googleapis.com/v/dQw4w9WgXcQ',
            'https://youtube.com.evil.example/embed/dQw4w9WgXcQ',
            'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg',
            'https://vimeo.com/showcase/123456/embed',
            'https://proxy.example/?u=https%3A%2F%2Fwww.youtube.com%2Fembed%2FdQw4w9WgXcQ',
        ] as $src) {
            $out = $this->rewriter->rewrite('<iframe src="' . htmlspecialchars($src) . '"></iframe>');
            $this->assertStringNotContainsString('<iframe', $out, $src);
            $this->assertStringContainsString('data-vcg', $out, $src);
        }
    }

    public function testSrcdocMentioningAProviderIsGatedWithoutALink(): void
    {
        $out = $this->rewriter->rewrite('<iframe srcdoc="&lt;iframe src=https://www.youtube.com/embed/dQw4w9WgXcQ&gt;" src="/local"></iframe>');

        $this->assertStringNotContainsString('<iframe', $out);
        $this->assertStringContainsString('data-vcg-external', $out);
        $this->assertStringNotContainsString('href=', $out);
    }

    /**
     * Re-review 5: the link-out href is rebuilt from the parsed URL and only offered for a provider host
     */
    public function testLinkOutHrefIsRebuiltAndOnlyForProviderHosts(): void
    {
        $out = $this->rewriter->rewrite('<iframe src="https://evil.example\\@www.youtube.com/embed/live_stream?channel=UCx"></iframe>');
        $this->assertStringNotContainsString('<iframe', $out);
        $this->assertStringNotContainsString('evil.example', $out);
        $this->assertStringNotContainsString('\\', $out);
        $this->assertStringNotContainsString('href=', $out);

        $out = $this->rewriter->rewrite('<iframe src="https://user:pw@www.youtube.com:8443/embed/live_stream?channel=UCx#frag"></iframe>');
        $this->assertStringContainsString('href="https://www.youtube.com/embed/live_stream?channel=UCx"', $out);

        $out = $this->rewriter->rewrite('<iframe src="https://youtube.com.evil.example/embed/live_stream"></iframe>');
        $this->assertStringNotContainsString('href=', $out);
    }
}
