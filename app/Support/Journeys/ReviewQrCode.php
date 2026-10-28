<?php

namespace App\Support\Journeys;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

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
 */
final class ReviewQrCode
{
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
            'svgUseFillAttributes' => false,
            'addQuietzone' => true,
        ])))->render($url);
    }

    /** A filename for the downloaded code, naming the booking it belongs to. */
    public static function filename(string $reference): string
    {
        return 'journey-review-'.strtolower(str_replace(' ', '-', $reference)).'.svg';
    }
}
