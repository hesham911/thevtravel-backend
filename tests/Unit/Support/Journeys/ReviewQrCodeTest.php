<?php

namespace Tests\Unit\Support\Journeys;

use App\Support\Journeys\ReviewQrCode;
use PHPUnit\Framework\TestCase;

/**
 * The QR code is printed on a card and scanned off it, so the file has to
 * carry its own colours.
 *
 * The defect these pin: the generator emitted CSS classes and no fills,
 * which a stylesheet could have coloured but a downloaded .svg has none of.
 * Opened in Preview, a browser tab or a printer's software every path took
 * the SVG default fill — black — so the light modules and the quiet zone
 * painted black along with the dark ones and the file was a solid black
 * square. A decoder confirmed it: the shipped file read as nothing at all,
 * the fixed one reads back the review URL.
 */
class ReviewQrCodeTest extends TestCase
{
    private const URL = 'https://thevtravel.test/review/abc123';

    public function test_every_module_carries_its_own_colour(): void
    {
        $svg = ReviewQrCode::svg(self::URL);

        preg_match_all('/<path\b[^>]*>/', $svg, $paths);

        $this->assertNotEmpty($paths[0], 'The QR code drew no paths at all.');

        foreach ($paths[0] as $path) {
            $this->assertMatchesRegularExpression(
                '/\sfill="#[0-9a-fA-F]{3,6}"/',
                $path,
                'A path has no fill, so a standalone viewer paints it the default black.',
            );
        }
    }

    public function test_the_only_colours_used_are_black_and_white(): void
    {
        preg_match_all('/fill="([^"]*)"/', ReviewQrCode::svg(self::URL), $fills);

        $colours = array_values(array_unique($fills[1]));
        sort($colours);

        $this->assertSame([ReviewQrCode::DARK, ReviewQrCode::LIGHT], $colours);
    }

    /**
     * Dark modules on white, not the other way round and not two shades of
     * the same thing: a scanner needs the contrast, and an inverted code is
     * read by some readers and not others.
     */
    public function test_the_dark_modules_are_dark_and_the_light_ones_are_white(): void
    {
        $svg = ReviewQrCode::svg(self::URL);

        preg_match_all('/<path class="([^"]*)" fill="([^"]*)"/', $svg, $matches, PREG_SET_ORDER);

        $this->assertNotEmpty($matches);

        foreach ($matches as [, $class, $fill]) {
            $expected = str_contains($class, 'dark') ? ReviewQrCode::DARK : ReviewQrCode::LIGHT;

            $this->assertSame($expected, $fill, "The `{$class}` modules are the wrong colour.");
        }
    }

    /**
     * The margin a scanner needs in order to find the code at all. Drawn
     * rather than merely reserved: an undrawn quiet zone is transparent,
     * which is black again over a dark background.
     */
    public function test_a_white_quiet_zone_is_drawn_around_the_code(): void
    {
        $svg = ReviewQrCode::svg(self::URL);

        $this->assertStringContainsString('quietzone', $svg);

        preg_match('/<path class="[^"]*quietzone[^"]*" fill="([^"]*)"/', $svg, $quietZone);

        $this->assertSame(ReviewQrCode::LIGHT, $quietZone[1] ?? null);

        // 4 modules of margin on each side, the minimum the QR standard asks
        // for — a 29-module code therefore measures 37.
        preg_match('/viewBox="0 0 (\d+) (\d+)"/', $svg, $box);
        $this->assertSame($box[1], $box[2], 'The code is not square.');
        $this->assertGreaterThanOrEqual(29 + 8, (int) $box[1]);
    }

    /** Nothing outside the file decides how it looks. */
    public function test_the_file_depends_on_no_external_stylesheet(): void
    {
        $svg = ReviewQrCode::svg(self::URL);

        $this->assertStringNotContainsString('<link', $svg);
        $this->assertStringNotContainsString('currentColor', $svg);
    }

    public function test_the_download_filename_names_the_booking(): void
    {
        $this->assertSame('journey-review-jb-2026-0007.svg', ReviewQrCode::filename('JB-2026-0007'));
    }
}
