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

    public function testVimeoNonVideoPathsAreRejected(): void
    {
        foreach ([
            'https://vimeo.com/showcase/123456',
            'https://vimeo.com/showcase/123456/video/76979871',
            'https://vimeo.com/album/123456',
            'https://vimeo.com/album/123456/video/76979871',
            'https://vimeo.com/event/123456',
            'https://vimeo.com/user/123456',
            'https://player.vimeo.com/event/123456/embed',
        ] as $url) {
            $this->assertNull(VideoRef::fromUrl($url), $url);
        }
    }

    public function testVimeoHashOnlyDirectlyAfterTheId(): void
    {
        foreach (['embed', 'settings', 'likes', 'collections', 'comments'] as $word) {
            $ref = VideoRef::fromUrl("https://vimeo.com/76979871/$word");
            $this->assertNotNull($ref, $word);
            $this->assertNull($ref->hash, $word);
        }
        # Under channels/ the segment after the id is not a hash either
        $this->assertNull(VideoRef::fromUrl('https://vimeo.com/channels/staffpicks/76979871/ab12cd34ef')->hash);
        $this->assertSame('ab12cd34ef', VideoRef::fromUrl('https://vimeo.com/76979871/ab12cd34ef')->hash);
        $this->assertSame('76979871', VideoRef::fromUrl('https://vimeo.com/groups/shortfilms/videos/76979871')->id);
    }

    public function testYouTubeEmbedListTypePlaylistAndLiveStream(): void
    {
        $ref = VideoRef::fromUrl('https://www.youtube.com/embed?listType=playlist&list=PLx0sYbCqOb8TBPRdmBHs5Iftvv9TPboYG');
        $this->assertSame('PLx0sYbCqOb8TBPRdmBHs5Iftvv9TPboYG', $ref?->playlistId);

        # A channel's live stream has no video id: not something the lite player can show
        $this->assertNull(VideoRef::fromUrl('https://www.youtube.com/embed/live_stream?channel=UCxxxxxxxxxxxxxxxxxxxxxx'));
    }

    public function testStartTimes(): void
    {
        $cases = [
            'https://youtu.be/dQw4w9WgXcQ?t=42' => 42,
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=1m30s' => 90,
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=1h2m3s' => 3723,
            'https://www.youtube.com/embed/dQw4w9WgXcQ?start=90' => 90,
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ#t=15' => 15,
            'https://vimeo.com/76979871#t=1m3s' => 63,
            'https://player.vimeo.com/video/76979871?h=ab12cd34ef#t=20s' => 20,
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=bogus' => null,
            'https://youtu.be/dQw4w9WgXcQ' => null,
        ];
        foreach ($cases as $url => $start) {
            $this->assertSame($start, VideoRef::fromUrl($url)?->start, $url);
        }
    }

    public function testUrlsAreNormalisedLikeBrowsersDo(): void
    {
        foreach ([
            'https:\\\\www.youtube.com\\embed\\dQw4w9WgXcQ',
            'https:www.youtube.com/embed/dQw4w9WgXcQ',
            'HTTPS:/\\www.youtube.com/embed/dQw4w9WgXcQ',
            'https://www.youtube.com./embed/dQw4w9WgXcQ',
            'https://www.%79outube.com/embed/dQw4w9WgXcQ',
            "https://www.you\ntube.com/embed/dQw4w9WgXcQ",
            "\x00 https://youtu.be/dQw4w9WgXcQ \x1f",
        ] as $url) {
            $this->assertSame('dQw4w9WgXcQ', VideoRef::fromUrl($url)?->id, json_encode($url));
        }
    }

    public function testProviderMentionsAreRecognisedForFailingClosed(): void
    {
        foreach ([
            'https://music.youtube.com/watch?v=x' => 'youtube',
            'https://youtube.googleapis.com/v/x' => 'youtube',
            'https://youtube.com.evil.example/' => 'youtube',
            'https://i.ytimg.com/x' => 'youtube',
            'https://example.com/?u=https%3A%2F%2Fyoutu.be%2Fx' => 'youtube',
            'https://vimeo.com/showcase/1' => 'vimeo',
            'https://f.vimeocdn.com/x' => 'vimeo',
        ] as $url => $provider) {
            $this->assertSame($provider, VideoRef::isProviderUrl($url), $url);
        }
        $this->assertNull(VideoRef::isProviderUrl('https://example.com/video'));
    }
}
