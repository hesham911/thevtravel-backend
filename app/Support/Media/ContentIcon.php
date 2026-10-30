<?php

namespace App\Support\Media;

use Spatie\MediaLibrary\HasMedia;

/**
 * An admin-managed content icon: where its files live, and what the public
 * API says about them.
 *
 * Every content icon in this application — a CMS card's mark, an interest
 * chip's, an FAQ chip's, a journey card's — is artwork an admin uploads,
 * never a slug naming one of the icons the frontend happens to ship. It is
 * stored as two single-file collections on the record itself: the light
 * file, which IS the icon, and an optional dark-theme counterpart beside
 * it. Separate collections so replacing or clearing one never touches the
 * other or the record's photo.
 *
 * This class is the one place those two collection names are written and
 * the one place an icon is turned into an API payload, so a record type
 * added later cannot name its collections slightly differently or serve its
 * urls under slightly different keys.
 *
 * `null` for the dark url means the frontend uses the light file in both
 * themes — a mark drawn in a theme-neutral colour needs one file, not two.
 * `null` for BOTH means the record has no icon, and the frontend holds the
 * icon's square empty rather than substituting an unrelated one (see
 * vtravel-design/components/ContentIcon.vue, which is the only place that
 * decides).
 */
final class ContentIcon
{
    /** The light-theme icon, and the icon of record. */
    public const LIGHT_COLLECTION = 'icon_image';

    /** Its optional dark-theme counterpart. */
    public const DARK_COLLECTION = 'icon_image_dark';

    /**
     * The record's icon as the public API serves it: absolute urls under the
     * keys every icon-bearing endpoint uses.
     *
     * @return array{icon_image_url: ?string, icon_image_dark_url: ?string}
     */
    public static function payload(HasMedia $record): array
    {
        return [
            'icon_image_url' => self::url($record, self::LIGHT_COLLECTION),
            'icon_image_dark_url' => self::url($record, self::DARK_COLLECTION),
        ];
    }

    private static function url(HasMedia $record, string $collection): ?string
    {
        return PublicMediaUrl::make($record->getFirstMedia($collection)?->getFullUrl());
    }
}
