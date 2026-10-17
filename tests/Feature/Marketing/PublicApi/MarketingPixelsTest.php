<?php

namespace Tests\Feature\Marketing\PublicApi;

use App\Enums\Marketing\MarketingPixelPlatform;
use App\Models\MarketingPixel;
use App\Services\Marketing\MarketingPixelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The public pixel endpoint.
 *
 * A platform that is switched off, or that holds no ID, does not appear at
 * all — it is never rendered as a null value. Meta's Conversions API columns
 * live on the same rows and must never reach this payload.
 */
class MarketingPixelsTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/public/marketing/pixels';

    /** Update one of the migration-seeded rows. */
    private function setPixel(MarketingPixelPlatform $platform, ?string $pixelId, bool $isPublic): MarketingPixel
    {
        $pixel = MarketingPixel::query()->where('platform', $platform->value)->firstOrFail();
        $pixel->update(['pixel_id' => $pixelId, 'is_public' => $isPublic]);

        return $pixel->refresh();
    }

    // ─── Shape and access ────────────────────────────────────────────────────

    public function test_the_endpoint_is_reachable_without_authentication(): void
    {
        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_one_row_per_supported_platform_is_seeded_by_the_migration(): void
    {
        $this->assertSame(
            count(MarketingPixelPlatform::cases()),
            MarketingPixel::query()->count(),
        );

        foreach (MarketingPixelPlatform::cases() as $platform) {
            $this->assertDatabaseHas('marketing_pixels', [
                'platform' => $platform->value,
                'pixel_id' => null,
                'is_public' => false,
            ]);
        }
    }

    /**
     * The supported platform set is this application's own, deliberately
     * narrow one — a platform added to the enum without a matching migration
     * would leave the table and the enum disagreeing.
     */
    public function test_the_supported_platform_set_is_facebook_x_and_tiktok(): void
    {
        $this->assertSame(
            ['facebook', 'tiktok', 'x'],
            MarketingPixel::query()->orderBy('platform')->pluck('platform')
                ->map(fn (MarketingPixelPlatform $platform): string => $platform->value)
                ->all(),
        );
    }

    public function test_it_returns_saved_values_for_enabled_platforms(): void
    {
        $this->setPixel(MarketingPixelPlatform::Facebook, '123456789012345', true);
        $this->setPixel(MarketingPixelPlatform::TikTok, 'C4A1B2C3D4E5F6G7H8I9', true);

        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('data.facebook', '123456789012345')
            ->assertJsonPath('data.tiktok', 'C4A1B2C3D4E5F6G7H8I9');
    }

    public function test_it_returns_only_pixel_ids_and_no_other_data(): void
    {
        $this->setPixel(MarketingPixelPlatform::Facebook, '123456789012345', true);

        $data = $this->getJson($this->url)->assertOk()->json('data');

        $this->assertSame(['facebook' => '123456789012345'], $data);
    }

    public function test_an_empty_payload_is_returned_when_nothing_is_published(): void
    {
        $response = $this->getJson($this->url)->assertOk();

        $this->assertSame([], $response->json('data'));
        // An object rather than a JSON array, so the shape stays stable for the
        // frontend when every platform is switched off.
        $this->assertStringContainsString('"data":{}', $response->getContent());
    }

    // ─── The absence rule ────────────────────────────────────────────────────

    public function test_a_disabled_platform_with_a_stored_id_is_absent_entirely(): void
    {
        $this->setPixel(MarketingPixelPlatform::Facebook, '123456789012345', false);

        $response = $this->getJson($this->url)->assertOk();

        $response->assertJsonMissingPath('data.facebook');
        $this->assertArrayNotHasKey('facebook', $response->json('data'));

        // The row still holds the ID — it is withheld, not discarded.
        $this->assertDatabaseHas('marketing_pixels', [
            'platform' => 'facebook',
            'pixel_id' => '123456789012345',
            'is_public' => false,
        ]);
    }

    public function test_an_enabled_platform_without_an_id_is_absent_entirely(): void
    {
        $this->setPixel(MarketingPixelPlatform::X, null, true);

        $response = $this->getJson($this->url)->assertOk();

        $response->assertJsonMissingPath('data.x');
        $this->assertArrayNotHasKey('x', $response->json('data'));
    }

    public function test_an_enabled_platform_with_an_empty_string_id_is_absent_entirely(): void
    {
        $this->setPixel(MarketingPixelPlatform::X, '', true);

        $this->assertArrayNotHasKey('x', $this->getJson($this->url)->assertOk()->json('data'));
    }

    public function test_toggling_a_platform_back_on_republishes_the_same_stored_value(): void
    {
        $this->setPixel(MarketingPixelPlatform::TikTok, 'C4A1B2C3D4E5F6G7H8I9', false);

        $this->assertArrayNotHasKey('tiktok', $this->getJson($this->url)->json('data'));

        // Switched on WITHOUT the ID being supplied again.
        MarketingPixel::query()->where('platform', 'tiktok')->firstOrFail()->update(['is_public' => true]);

        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('data.tiktok', 'C4A1B2C3D4E5F6G7H8I9');
    }

    public function test_disabled_and_enabled_platforms_are_separated_in_one_payload(): void
    {
        $this->setPixel(MarketingPixelPlatform::Facebook, '111111111111111', true);
        $this->setPixel(MarketingPixelPlatform::TikTok, 'C4A1B2C3D4E5F6G7H8I9', false);
        $this->setPixel(MarketingPixelPlatform::X, 'o1a2b', true);

        $data = $this->getJson($this->url)->assertOk()->json('data');

        $this->assertSame(['facebook' => '111111111111111', 'x' => 'o1a2b'], $data);
    }

    // ─── Secrets ─────────────────────────────────────────────────────────────

    public function test_the_meta_conversions_api_credentials_are_never_exposed(): void
    {
        $pixel = $this->setPixel(MarketingPixelPlatform::Facebook, '123456789012345', true);
        $pixel->update([
            'meta_capi_enabled' => true,
            'meta_capi_access_token' => 'super-secret-capi-token',
            'meta_capi_access_token_last4' => 'oken',
            'meta_capi_test_mode' => true,
            'meta_capi_test_event_code' => 'TEST12345',
        ]);

        $response = $this->getJson($this->url)->assertOk();
        $content = $response->getContent();

        $this->assertStringNotContainsString('super-secret-capi-token', $content);
        $this->assertStringNotContainsString('TEST12345', $content);
        $this->assertSame(['facebook' => '123456789012345'], $response->json('data'));
    }

    // ─── Caching ─────────────────────────────────────────────────────────────

    public function test_the_payload_is_cached(): void
    {
        $this->setPixel(MarketingPixelPlatform::Facebook, '123456789012345', true);

        $this->getJson($this->url)->assertOk();

        $this->assertTrue(Cache::has(MarketingPixelService::CACHE_KEY));
        $this->assertSame(
            ['facebook' => '123456789012345'],
            Cache::get(MarketingPixelService::CACHE_KEY),
        );
    }

    public function test_saving_a_row_invalidates_the_cache(): void
    {
        $this->setPixel(MarketingPixelPlatform::Facebook, '111111111111111', true);
        $this->getJson($this->url)->assertJsonPath('data.facebook', '111111111111111');

        $this->setPixel(MarketingPixelPlatform::Facebook, '222222222222222', true);

        $this->getJson($this->url)->assertJsonPath('data.facebook', '222222222222222');
    }

    public function test_disabling_a_platform_invalidates_the_cache(): void
    {
        $this->setPixel(MarketingPixelPlatform::Facebook, '123456789012345', true);
        $this->getJson($this->url)->assertJsonPath('data.facebook', '123456789012345');

        $this->setPixel(MarketingPixelPlatform::Facebook, '123456789012345', false);

        $this->assertArrayNotHasKey('facebook', $this->getJson($this->url)->json('data'));
    }

    // ─── Isolation from the website settings endpoint ────────────────────────

    public function test_pixels_do_not_appear_in_the_website_settings_endpoint(): void
    {
        $this->setPixel(MarketingPixelPlatform::Facebook, '123456789012345', true);

        $response = $this->getJson('/api/public/settings')->assertOk();

        $this->assertStringNotContainsString('123456789012345', $response->getContent());
        $this->assertArrayNotHasKey('marketing', (array) $response->json('data'));
    }
}
