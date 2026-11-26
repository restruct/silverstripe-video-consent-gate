<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests;

use Restruct\Silverstripe\VideoConsentGate\Model\VideoRef;
use SilverStripe\Dev\SapphireTest;

class VideoRefTest extends SapphireTest
{
    public function testYouTubeUrlsInTheirCommonShapes(): void
    {
        $urls = [
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'https://youtube.com/watch?v=dQw4w9WgXcQ&t=42s',
            'http://m.youtube.com/watch?feature=share&v=dQw4w9WgXcQ',
            'https://youtu.be/dQw4w9WgXcQ',
            'https://youtu.be/dQw4w9WgXcQ?si=abc',
            'https://www.youtube.com/embed/dQw4w9WgXcQ?rel=0',
            '//www.youtube-nocookie.com/embed/dQw4w9WgXcQ',
            'https://www.youtube.com/shorts/dQw4w9WgXcQ',
            'https://www.youtube.com/live/dQw4w9WgXcQ',
        ];
        foreach ($urls as $url) {
            $ref = VideoRef::fromUrl($url);
            $this->assertNotNull($ref, $url);
            $this->assertSame('youtube', $ref->provider, $url);
            $this->assertSame('dQw4w9WgXcQ', $ref->id, $url);
            $this->assertNull($ref->playlistId, $url);
        }
    }

    public function testYouTubePlaylists(): void
    {
        $list = 'PLx0sYbCqOb8TBPRdmBHs5Iftvv9TPboYG';
        foreach ([
            "https://www.youtube.com/embed/videoseries?list=$list",
            "https://www.youtube-nocookie.com/embed/videoseries?si=x&list=$list",
            "https://www.youtube.com/playlist?list=$list",
        ] as $url) {
            $ref = VideoRef::fromUrl($url);
            $this->assertNotNull($ref, $url);
            $this->assertSame('youtube', $ref->provider);
            $this->assertNull($ref->id);
            $this->assertSame($list, $ref->playlistId);
        }
    }

    public function testVimeoUrlsIncludingTheUnlistedHash(): void
    {
        $cases = [
            'https://vimeo.com/76979871' => ['76979871', null],
            'https://vimeo.com/76979871/ab12cd34ef' => ['76979871', 'ab12cd34ef'],
            'https://player.vimeo.com/video/76979871' => ['76979871', null],
            'https://player.vimeo.com/video/76979871?h=ab12cd34ef&badge=0' => ['76979871', 'ab12cd34ef'],
            'https://vimeo.com/channels/staffpicks/76979871' => ['76979871', null],
        ];
        foreach ($cases as $url => [$id, $hash]) {
            $ref = VideoRef::fromUrl($url);
            $this->assertNotNull($ref, $url);
            $this->assertSame('vimeo', $ref->provider);
            $this->assertSame($id, $ref->id, $url);
            $this->assertSame($hash, $ref->hash, $url);
        }
    }

    public function testOtherOrMalformedUrlsGiveNull(): void
    {
        foreach ([
            '',
            'not a url',
            'https://www.google.com/maps/embed?pb=1',
            'https://youtube.com.evil.example/watch?v=dQw4w9WgXcQ',
            'https://evil.example/?u=https://youtu.be/dQw4w9WgXcQ',
            'https://www.youtube.com/watch?v=tooShort',
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ"onerror=',
            'https://vimeo.com/abc',
            'https://player.vimeo.com/video/76979871?h=<script>',
            'javascript:alert(1)//youtu.be/dQw4w9WgXcQ',
            'ftp://youtu.be/dQw4w9WgXcQ',
        ] as $url) {
            $this->assertNull(VideoRef::fromUrl($url), $url);
        }
    }

    public function testFactoriesValidate(): void
    {
        $this->assertNotNull(VideoRef::youtube('dQw4w9WgXcQ'));
        $this->assertNull(VideoRef::youtube('dQw4w9WgXc'));
        $this->assertNotNull(VideoRef::vimeo('42', 'ab12'));
        $this->assertNull(VideoRef::vimeo('42', 'a/b'));
        $this->assertNull(VideoRef::vimeo('4x2'));
        $this->assertNotNull(VideoRef::youtubePlaylist('PLx0sYbCqOb8TBPRdmBHs5Iftvv9TPboYG'));
        $this->assertNull(VideoRef::youtubePlaylist('PL"x'));
    }
}
