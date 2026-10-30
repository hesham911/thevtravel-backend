<?php

namespace Database\Seeders\Concerns;

use App\Support\Media\ContentIcon;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;

/**
 * The default icon artwork for any record whose mark is an uploaded file.
 *
 * A content icon used to be a slug an admin picked from a select, drawn by
 * the frontend's own icon set; it is now an uploaded file and nothing else
 * (see App\Support\Media\ContentIcon). So that no record written under the
 * old model is left blank, this attaches the file that stands for the slug
 * the record already carries — one committed SVG per slug in
 * database/seeders/assets/icons, drawn from the very icon the site used to
 * render for it, in the brand orange both themes draw it in.
 *
 * Only the light collection is seeded. Every content icon slot renders in
 * `--orange`, which has no dark-theme override, so one file reads correctly
 * in both themes and ContentIcon falls back to it when there is no dark
 * upload — a second, identical file would only be one more thing for an
 * admin to replace twice.
 *
 * Idempotent and never destructive, by the rules the rest of the import
 * follows:
 *
 *  - Attached only while the record's light collection is EMPTY, so an
 *    admin's own artwork is never replaced and a re-run never stacks
 *    duplicate media.
 *  - The slug used is the one the record carries now, not the one the
 *    seeder would write: a record whose icon an admin changed keeps the
 *    icon it shows today.
 *  - A record with no slug at all is left without an icon. The design draws
 *    an empty square there, which is the honest state — never an unrelated
 *    icon standing in for one that was never chosen.
 */
trait SeedsContentIcons
{
    /** The committed icon artwork, one file per slug. */
    private const ICON_ASSET_PATH = __DIR__.'/../assets/icons';

    /**
     * Attach the committed artwork for `$slug` to the record's light icon
     * collection, unless it already holds a file.
     *
     * @param  string|null  $slug  The slug to draw the artwork from. Defaults
     *                             to the record's own `icon` column, which is
     *                             what every seeded record carries.
     */
    protected function seedContentIcon(Model&HasMedia $record, ?string $slug = null): void
    {
        if ($record->hasMedia(ContentIcon::LIGHT_COLLECTION)) {
            return;
        }

        $slug ??= $record->getAttribute('icon');

        if (! is_string($slug) || $slug === '') {
            return;
        }

        $path = self::ICON_ASSET_PATH.'/'.$slug.'.svg';

        if (! is_file($path)) {
            $this->command?->warn("Content icons: no artwork for \"{$slug}\", skipped.");

            return;
        }

        $record->addMedia($path)
            ->preservingOriginal()
            ->usingFileName($slug.'.svg')
            ->toMediaCollection(ContentIcon::LIGHT_COLLECTION);
    }
}
