<?php

namespace App\Support\Journeys;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Data\QRMatrix;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use ReflectionClass;

/**
 * The QR code a customer scans to open their review page.
 *
 * Drawn with chillerlan/php-qrcode, which this application already has —
 * Filament uses it for its own two-factor codes — so a card printed for a
 * car's dashboard costs no new dependency and no external service. Nothing
 * is sent anywhere to produce one: the image is generated here, from the
 * URL, every time it is asked for.
 *
 * SVG rather than a raster: the same code prints sharply on a sticker and
 * on an A4 sheet, and the markup is small enough to inline in a page.
 *
 * Error correction is set to a level that still scans with a logo over it
 * or a thumbprint on it, because these are read off a phone screen in a car
 * park rather than in good light.
 *
 * The colours are written onto every path as `fill` attributes, and that is
 * not a detail. The alternative the library offers is to emit CSS classes
 * and leave the colours to a stylesheet — which works for a code inlined
 * into a styled page and fails completely for the one this class exists to
 * produce. A downloaded .svg is opened in Preview, a browser tab or a
 * printer's software, none of which have the application's stylesheet, so
 * every path falls back to the SVG default fill of black: the light modules
 * AND the quiet zone paint black along with the dark ones, and the file is a
 * solid black square. Self-contained colours are what make the downloaded
 * file scannable at all.
 */
final class ReviewQrCode
{
    /** Pure black on pure white: the maximum contrast a scanner can get. */
    public const DARK = '#000000';

    public const LIGHT = '#ffffff';

    /**
     * Each module type the renderer can emit, coloured by the one bit that
     * decides it: QRMatrix::IS_DARK. Built from the library's own constants
     * rather than listed by hand, because the list is not what it looks
     * like — `M_FINDER_DOT` is already the dark variant and its light
     * counterpart is `M_FINDER_DOT_LIGHT`, so a hand-written map gets a
     * region's colour backwards and the code stops scanning.
     *
     * @return array<int, string>
     */
    private static function moduleColours(): array
    {
        $colours = [];

        foreach ((new ReflectionClass(QRMatrix::class))->getConstants() as $name => $value) {
            if (! str_starts_with($name, 'M_') || ! is_int($value)) {
                continue;
            }

            $colours[$value] = ($value & QRMatrix::IS_DARK) === QRMatrix::IS_DARK
                ? self::DARK
                : self::LIGHT;
        }

        return $colours;
    }

    /** The QR code as raw SVG markup, ready to inline or to save as a file. */
    public static function svg(string $url): string
    {
        $dataUri = self::dataUri($url);
        $base64 = substr($dataUri, strpos($dataUri, ',') + 1);

        return (string) base64_decode($base64, strict: true);
    }

    /** The QR code as a `data:` URI, for an `<img src>`. */
    public static function dataUri(string $url): string
    {
        return (new QRCode(new QROptions([
            'outputType' => QROutputInterface::MARKUP_SVG,
            'eccLevel' => EccLevel::M,
            'scale' => 6,
            // Self-contained colours — see the class docblock. Stated
            // explicitly rather than left to the library's defaults, because
            // the whole defect was a colour decision made somewhere else.
            'svgUseFillAttributes' => true,
            'moduleValues' => self::moduleColours(),
            // Drawn, not merely reserved: a quiet zone that paints nothing
            // is transparent, and a scanner pointed at a dark surface (or a
            // dark-mode viewer) then has no margin at all.
            'addQuietzone' => true,
            'quietzoneSize' => 4,
            'drawLightModules' => true,
        ])))->render($url);
    }

    /** A filename for the downloaded code, naming the booking it belongs to. */
    public static function filename(string $reference): string
    {
        return 'journey-review-'.strtolower(str_replace(' ', '-', $reference)).'.svg';
    }
}
