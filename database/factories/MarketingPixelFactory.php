<?php

namespace Database\Factories;

use App\Enums\Marketing\MarketingPixelPlatform;
use App\Models\MarketingPixel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MarketingPixel>
 *
 * The three production rows (one per MarketingPixelPlatform case) are created
 * by the create-table migration, so this factory is for isolated coverage of
 * the model and service rather than for building application state.
 * `platform` is unique, so a caller making a second row must name a different
 * platform.
 *
 * Every value here is fake, and only platforms this application actually
 * supports are ever produced.
 */
class MarketingPixelFactory extends Factory
{
    protected $model = MarketingPixel::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'platform' => MarketingPixelPlatform::Facebook->value,
            'pixel_id' => (string) fake()->numerify('###############'),
            'is_public' => false,
        ];
    }

    /** A row for a specific platform, with an ID matching that platform's format. */
    public function platform(MarketingPixelPlatform $platform): static
    {
        return $this->state(fn (): array => [
            'platform' => $platform->value,
            'pixel_id' => match ($platform) {
                MarketingPixelPlatform::Facebook => (string) fake()->numerify('###############'),
                MarketingPixelPlatform::X => fake()->regexify('[A-Za-z0-9]{5}'),
                MarketingPixelPlatform::TikTok => fake()->regexify('[A-Z0-9]{20}'),
            },
        ]);
    }

    /** Switched on: the row is published by the public endpoint. */
    public function published(): static
    {
        return $this->state(fn (): array => ['is_public' => true]);
    }
}
