<?php

namespace Tests\Unit\Marketing;

use App\Enums\Marketing\MarketingPixelPlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The platform set and each platform's own ID format.
 *
 * The set is deliberately narrow: adding a case here means adding a row to
 * `marketing_pixels`, a tab to the settings page and a key to the public
 * payload, so the list is asserted explicitly rather than derived.
 */
class MarketingPixelPlatformTest extends TestCase
{
    public function test_the_supported_platforms_are_facebook_x_and_tiktok(): void
    {
        $this->assertSame(
            ['facebook', 'x', 'tiktok'],
            array_column(MarketingPixelPlatform::cases(), 'value'),
        );
    }

    /** @return array<string, array{MarketingPixelPlatform, string}> */
    public static function validIdProvider(): array
    {
        return [
            'meta 15 digits' => [MarketingPixelPlatform::Facebook, '123456789012345'],
            'meta 6 digits' => [MarketingPixelPlatform::Facebook, '123456'],
            'x short' => [MarketingPixelPlatform::X, 'o1a2'],
            'x alphanumeric' => [MarketingPixelPlatform::X, 'O1A2b3C4'],
            'tiktok alphanumeric' => [MarketingPixelPlatform::TikTok, 'C4A1B2C3D4E5F6G7H8I9'],
        ];
    }

    #[DataProvider('validIdProvider')]
    public function test_a_well_formed_id_matches_its_platform_pattern(
        MarketingPixelPlatform $platform,
        string $id,
    ): void {
        $this->assertSame(1, preg_match($platform->pattern(), $id));
    }

    /** @return array<string, array{MarketingPixelPlatform, string}> */
    public static function invalidIdProvider(): array
    {
        return [
            'meta with letters' => [MarketingPixelPlatform::Facebook, 'not-a-meta-pixel'],
            'meta too short' => [MarketingPixelPlatform::Facebook, '12345'],
            'meta with inner space' => [MarketingPixelPlatform::Facebook, '123 456789012345'],
            'x too short' => [MarketingPixelPlatform::X, 'o1a'],
            'x too long' => [MarketingPixelPlatform::X, str_repeat('a', 17)],
            'x with a dash' => [MarketingPixelPlatform::X, 'o1a2-b'],
            'tiktok too short' => [MarketingPixelPlatform::TikTok, 'C4A1B2C'],
            'tiktok with a dash' => [MarketingPixelPlatform::TikTok, 'too-short-but-long-enough'],
        ];
    }

    #[DataProvider('invalidIdProvider')]
    public function test_a_malformed_id_is_rejected_by_its_platform_pattern(
        MarketingPixelPlatform $platform,
        string $id,
    ): void {
        $this->assertSame(0, preg_match($platform->pattern(), $id));
    }

    public function test_every_platform_declares_a_max_length_a_pattern_and_a_placeholder(): void
    {
        foreach (MarketingPixelPlatform::cases() as $platform) {
            $this->assertGreaterThan(0, $platform->maxLength());
            $this->assertNotSame('', $platform->pattern());
            $this->assertNotSame('', $platform->placeholder());
        }
    }

    /** Each placeholder is shown to admins as an example, so it must be a valid one. */
    public function test_every_placeholder_satisfies_its_own_platform_pattern(): void
    {
        foreach (MarketingPixelPlatform::cases() as $platform) {
            $this->assertSame(
                1,
                preg_match($platform->pattern(), $platform->placeholder()),
                "The {$platform->value} placeholder does not match its own pattern.",
            );
            $this->assertLessThanOrEqual($platform->maxLength(), strlen($platform->placeholder()));
        }
    }
}
