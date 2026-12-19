<?php

namespace Tests\Unit\Support\Media;

use App\Support\Media\JourneyVideoUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The itinerary video address becomes the `src` of an `<iframe>` on the public
 * site, so what this class accepts decides which third-party document a
 * visitor's browser loads. The hostile cases below are the point of the test:
 * a host that merely reads as YouTube is not YouTube.
 */
class JourneyVideoUrlTest extends TestCase
{
    private const YOUTUBE_ID = 'dQw4w9WgXcQ';

    #[DataProvider('supportedYouTubeProvider')]
    public function test_it_accepts_every_supported_youtube_form(string $url): void
    {
        $this->assertTrue(JourneyVideoUrl::isSupported($url), "rejected a supported address: {$url}");
        $this->assertSame('youtube', JourneyVideoUrl::provider($url));
    }

    public static function supportedYouTubeProvider(): array
    {
        $id = self::YOUTUBE_ID;

        return [
            'watch' => ["https://www.youtube.com/watch?v={$id}"],
            'watch, bare host' => ["https://youtube.com/watch?v={$id}"],
            'watch, mobile' => ["https://m.youtube.com/watch?v={$id}"],
            'watch with a timestamp' => ["https://www.youtube.com/watch?v={$id}&t=42s"],
            'watch, id last in the query' => ["https://www.youtube.com/watch?t=42s&v={$id}"],
            'short link' => ["https://youtu.be/{$id}"],
            'short link with a timestamp' => ["https://youtu.be/{$id}?t=42"],
            'shorts' => ["https://www.youtube.com/shorts/{$id}"],
            'embed' => ["https://www.youtube.com/embed/{$id}"],
            'embed, nocookie' => ["https://www.youtube-nocookie.com/embed/{$id}"],
            'http rather than https' => ["http://www.youtube.com/watch?v={$id}"],
            'surrounded by whitespace' => ["  https://www.youtube.com/watch?v={$id}  "],
            'an id using its whole alphabet' => ['https://youtu.be/aB3-_xYz9Q0'],
        ];
    }

    #[DataProvider('supportedVimeoProvider')]
    public function test_it_accepts_every_supported_vimeo_form(string $url): void
    {
        $this->assertTrue(JourneyVideoUrl::isSupported($url), "rejected a supported address: {$url}");
        $this->assertSame('vimeo', JourneyVideoUrl::provider($url));
    }

    public static function supportedVimeoProvider(): array
    {
        return [
            'page' => ['https://vimeo.com/76979871'],
            'page, www' => ['https://www.vimeo.com/76979871'],
            'player' => ['https://player.vimeo.com/video/76979871'],
            'player with an unlisted token' => ['https://player.vimeo.com/video/76979871?h=abc123def4'],
            'page with an unlisted token' => ['https://vimeo.com/76979871/abc123def4'],
            'http rather than https' => ['http://vimeo.com/76979871'],
        ];
    }

    #[DataProvider('hostileHostProvider')]
    public function test_it_refuses_a_host_that_only_reads_as_a_provider(string $url): void
    {
        $this->assertFalse(JourneyVideoUrl::isSupported($url), "accepted a hostile host: {$url}");
        $this->assertNull(JourneyVideoUrl::provider($url));
    }

    public static function hostileHostProvider(): array
    {
        $id = self::YOUTUBE_ID;

        return [
            // Each of these is a host somebody else controls. Matching a host
            // by suffix or substring instead of by equality would embed it.
            'provider as a subdomain of another host' => ["https://youtube.com.example.com/watch?v={$id}"],
            'provider plus www as a subdomain' => ["https://www.youtube.com.example.com/watch?v={$id}"],
            'provider as a prefix' => ["https://notyoutube.com/watch?v={$id}"],
            'provider inside a longer name' => ["https://myyoutube.com/watch?v={$id}"],
            'provider as a label of another domain' => ["https://youtube.evil.com/watch?v={$id}"],
            'vimeo as a subdomain of another host' => ['https://vimeo.com.example.com/76979871'],
            'vimeo player as a subdomain' => ['https://player.vimeo.com.example.com/video/76979871'],
            'vimeo inside a longer name' => ['https://evil-vimeo.com/76979871'],
            // A real provider domain, but not a host it serves a player from.
            'an unused provider subdomain' => ["https://evil.youtube.com/watch?v={$id}"],
            'the studio subdomain' => ["https://studio.youtube.com/watch?v={$id}"],
            // Credentials: reads as YouTube, resolves to example.com.
            'credentials in the authority' => ["https://www.youtube.com@example.com/watch?v={$id}"],
            'user and password in the authority' => ["https://www.youtube.com:pass@example.com/watch?v={$id}"],
            // Neither provider is served on a non-default port.
            'an explicit port' => ["https://www.youtube.com:8080/watch?v={$id}"],
        ];
    }

    #[DataProvider('unsafeSchemeProvider')]
    public function test_it_refuses_an_unsafe_or_incomplete_scheme(string $url): void
    {
        $this->assertFalse(JourneyVideoUrl::isSupported($url), "accepted an unsafe address: {$url}");
    }

    public static function unsafeSchemeProvider(): array
    {
        $id = self::YOUTUBE_ID;

        return [
            'javascript' => ["javascript:alert(1)//www.youtube.com/watch?v={$id}"],
            'data' => ['data:text/html,<script>alert(1)</script>'],
            'blob' => ['blob:https://www.youtube.com/0b5c2f1a'],
            'file' => ['file:///Users/someone/video.mp4'],
            'vbscript' => ['vbscript:msgbox(1)'],
            'protocol relative' => ["//www.youtube.com/watch?v={$id}"],
            'no scheme at all' => ["www.youtube.com/watch?v={$id}"],
            'a path on its own' => ["/watch?v={$id}"],
        ];
    }

    #[DataProvider('unsupportedProvider')]
    public function test_it_refuses_an_unsupported_source(string $url): void
    {
        $this->assertFalse(JourneyVideoUrl::isSupported($url), "accepted an unsupported source: {$url}");
    }

    public static function unsupportedProvider(): array
    {
        return [
            // Other video sites: supporting one means embedding it, which is a
            // decision, not an oversight.
            'dailymotion' => ['https://www.dailymotion.com/video/x8abcde'],
            'facebook' => ['https://www.facebook.com/watch/?v=123456789012345'],
            'twitch' => ['https://www.twitch.tv/videos/123456789'],
            'tiktok' => ['https://www.tiktok.com/@someone/video/7200000000000000000'],
            'google drive' => ['https://drive.google.com/file/d/1a2b3c/view'],
            // A direct file. The card is an embed; it has no player of its own.
            'an mp4 on a CDN' => ['https://cdn.example.com/journeys/luxor.mp4'],
            'a webm on a CDN' => ['https://cdn.example.com/journeys/luxor.webm'],
            'an mp4 on our own storage' => ['https://thevtravel-backend.test/storage/videos/luxor.mp4'],
            'an mp4 path on youtube.com' => ['https://www.youtube.com/luxor.mp4'],
        ];
    }

    #[DataProvider('malformedProvider')]
    public function test_it_refuses_a_malformed_address(string $url): void
    {
        $this->assertFalse(JourneyVideoUrl::isSupported($url), "accepted a malformed address: {$url}");
    }

    public static function malformedProvider(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['   '],
            'prose' => ['not a url'],
            'scheme only' => ['https://'],
            'a space inside the host' => ['https:// www.youtube.com'],
        ];
    }

    #[DataProvider('idlessProvider')]
    public function test_it_refuses_a_provider_address_with_no_playable_id(string $url): void
    {
        $this->assertFalse(JourneyVideoUrl::isSupported($url), "accepted an address with no usable id: {$url}");
    }

    public static function idlessProvider(): array
    {
        $id = self::YOUTUBE_ID;

        return [
            'watch with no v' => ['https://www.youtube.com/watch'],
            'watch with an empty v' => ['https://www.youtube.com/watch?v='],
            'an id that is too short' => ['https://www.youtube.com/watch?v=tooshort'],
            'an id that is too long' => ["https://www.youtube.com/watch?v={$id}XXXXXX"],
            'an id outside the alphabet' => ['https://www.youtube.com/watch?v=abcdefghij!'],
            'the home page' => ['https://www.youtube.com/'],
            'a feed' => ['https://www.youtube.com/feed/subscriptions'],
            'a channel' => ['https://www.youtube.com/@somechannel'],
            'embed with no id' => ['https://www.youtube.com/embed/'],
            'shorts with no id' => ['https://www.youtube.com/shorts/'],
            'a short link with no id' => ['https://youtu.be/'],
            'a short link with extra segments' => ['https://youtu.be/abc/def'],
            'vimeo home' => ['https://vimeo.com/'],
            'a vimeo name rather than an id' => ['https://vimeo.com/abcdef'],
            'a vimeo id that is too short' => ['https://vimeo.com/123'],
            'the vimeo player with no id' => ['https://player.vimeo.com/video/'],
            'a vimeo page path on the player host' => ['https://player.vimeo.com/76979871'],
        ];
    }

    public function test_a_blank_address_is_not_this_classs_decision(): void
    {
        // The field is optional. `nullable` decides blank before the rule runs,
        // so these report "unsupported" without that meaning "invalid".
        $this->assertFalse(JourneyVideoUrl::isSupported(null));
        $this->assertFalse(JourneyVideoUrl::isSupported(''));
    }
}
