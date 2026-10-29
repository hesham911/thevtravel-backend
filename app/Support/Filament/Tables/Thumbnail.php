<?php

namespace App\Support\Filament\Tables;

use Closure;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;

/**
 * The one way this panel builds a media thumbnail for a table.
 *
 * Every resource that shows a picture in its list uses it, so the three
 * things such a column has to get right are settled once:
 *
 *  - It reads ONE named collection. The column is record-scoped already —
 *    Filament resolves it from the row's own eager-loaded `media` relation —
 *    but a record with several collections (a Journey has both a `cover` and
 *    an `itinerary_poster`) must never be able to show the wrong one, so the
 *    collection is always named explicitly and never left to default.
 *  - A record with no file shows a neutral placeholder, never a blank box and
 *    never the picture belonging to another row.
 *  - The size is the same everywhere, so one list does not have thumbnails
 *    twice the height of the next.
 *
 * It is also why no column here is built from a media URL. A plain
 * ImageColumn treats its state as a PATH on a disk unless the string passes
 * FILTER_VALIDATE_URL, and this panel's media URLs are host-relative on
 * purpose (`/storage/...`, so a preview stays same-origin), which that filter
 * rejects — the column then looks for a file named `/storage/...` on the
 * default disk, finds none, and silently falls back to the placeholder.
 * Naming the collection lets Media Library resolve the file instead.
 *
 * It deliberately does NOT set a disk: media rows carry their own, and the
 * panel's uploads are already on the host-relative `filament_public` disk so
 * a preview stays same-origin (see AdminPreviewOriginTest).
 *
 * It DOES declare the files public, because every collection drawn in a table
 * is. Private media — a booking's customer photos, say — is not shown in a
 * table at all and must never be given a column built here: doing so would
 * publish it. If such a thumbnail is ever wanted, it needs its own column
 * with a signed url and an authorization check, not this one.
 */
class Thumbnail
{
    /** The edge length, in pixels, every table thumbnail is drawn at. */
    public const SIZE = 48;

    /**
     * A square thumbnail of the record's own `$collection` file.
     *
     * @param  string  $name  The column name; also the state path Filament
     *                        reports errors against.
     */
    public static function square(string $name, string|Closure $collection): SpatieMediaLibraryImageColumn
    {
        return self::base($name, $collection)->square();
    }

    /** The same thumbnail, masked to a circle — for avatars and icon marks. */
    public static function circular(string $name, string|Closure $collection): SpatieMediaLibraryImageColumn
    {
        return self::base($name, $collection)->circular();
    }

    private static function base(string $name, string|Closure $collection): SpatieMediaLibraryImageColumn
    {
        return SpatieMediaLibraryImageColumn::make($name)
            ->collection($collection)
            // Load-bearing. Left unset, the column takes its private branch
            // and asks the disk for a TEMPORARY url: an absolute, expiring
            // link on the public host, which is cross-origin for the panel
            // and defeats the same-origin preview the relative
            // `filament_public` url exists to provide. These collections are
            // public files, so say so and let the plain url be used.
            ->visibility('public')
            ->size(self::SIZE)
            ->defaultImageUrl(self::placeholder());
    }

    /**
     * The "no picture here" mark: a muted frame drawn inline, so an empty row
     * costs no request and nothing 404s in the network panel. Inline rather
     * than a file in `public/` because it must render identically whichever
     * host the panel is served from, and its grey reads on both the light and
     * the dark theme.
     */
    private static function placeholder(): string
    {
        $svg = <<<'SVG'
        <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="#9ca3af" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="1.5"/><path d="m21 15-4.5-4.5L5 21"/></svg>
        SVG;

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
