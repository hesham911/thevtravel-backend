<?php

namespace App\Support\Media;

use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\ResponsiveImages\ResponsiveImage;

final class JourneyImagePayload
{
    /** @return array<string, mixed> */
    public static function make(?Media $media, string $locale): array
    {
        if ($media === null) {
            return [];
        }
        $srcset = $media->getSrcset();
        $caption = $media->getCustomProperty('caption', []);

        return [
            'srcset' => $srcset === '' ? null : implode(', ', array_map(function (string $entry): string {
                $parts = preg_split('/\s+/', trim($entry), 2);

                return PublicMediaUrl::make($parts[0]).(isset($parts[1]) ? ' '.$parts[1] : '');
            }, explode(', ', $srcset))),
            'thumbnail_url' => ($thumbnail = $media->getCustomProperty('thumbnail_file'))
                ? PublicMediaUrl::make((new ResponsiveImage($thumbnail, $media))->url()) : null,
            'width' => $media->getCustomProperty('width'),
            'height' => $media->getCustomProperty('height'),
            'caption' => $caption[$locale] ?? $caption['en'] ?? null,
            'credit' => $media->getCustomProperty('credit'),
        ];
    }
}
