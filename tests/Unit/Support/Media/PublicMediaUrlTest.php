<?php

namespace Tests\Unit\Support\Media;

use App\Support\Media\PublicMediaUrl;
use Tests\TestCase;

/**
 * The public API's media URLs must stay absolute even though admin-managed
 * media is published under a host-relative URL for the admin panel's benefit.
 */
class PublicMediaUrlTest extends TestCase
{
    /**
     * The configured APP_URL, normalised without a trailing slash. Which host
     * it is does not matter to the behaviour under test — only that the helper
     * resolves against the configured one — so it is read from config rather
     * than pinned to a domain any rename would invalidate.
     */
    private string $appUrl;

    protected function setUp(): void
    {
        parent::setUp();

        $this->appUrl = rtrim((string) config('app.url'), '/');

        $this->assertNotSame('', $this->appUrl, 'APP_URL must be configured for these expectations to mean anything.');

        config()->set('app.url', $this->appUrl);
    }

    public function test_a_host_relative_storage_path_becomes_absolute(): void
    {
        $this->assertSame(
            $this->appUrl.'/storage/page-sections/hero.webp',
            PublicMediaUrl::make('/storage/page-sections/hero.webp'),
        );
    }

    public function test_an_already_absolute_url_is_left_untouched(): void
    {
        $url = $this->appUrl.'/storage/legacy/logo.png';

        $this->assertSame($url, PublicMediaUrl::make($url));
    }

    /** Media on a remote disk (S3, CDN) must never be rewritten onto APP_URL. */
    public function test_a_remote_url_is_left_untouched(): void
    {
        $url = 'https://cdn.example.com/media/1/photo.jpg';

        $this->assertSame($url, PublicMediaUrl::make($url));
    }

    public function test_a_protocol_relative_url_is_left_untouched(): void
    {
        $this->assertSame('//cdn.example.com/a.png', PublicMediaUrl::make('//cdn.example.com/a.png'));
    }

    public function test_a_trailing_slash_on_the_app_url_does_not_double_up(): void
    {
        config()->set('app.url', $this->appUrl.'/');

        $this->assertSame(
            $this->appUrl.'/storage/a.png',
            PublicMediaUrl::make('/storage/a.png'),
        );
    }

    public function test_no_media_stays_null(): void
    {
        $this->assertNull(PublicMediaUrl::make(null));
        $this->assertNull(PublicMediaUrl::make(''));
    }
}
