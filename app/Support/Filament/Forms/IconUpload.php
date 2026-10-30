<?php

namespace App\Support\Filament\Forms;

use App\Support\Media\ContentIcon;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Schemas\Components\Grid;

/**
 * The one way this panel offers an admin-managed icon.
 *
 * Every content icon in the panel — a CMS card's mark, an interest chip's,
 * an FAQ chip's, a journey card's — is artwork an admin uploads, never a
 * slug picked from a list of the icons the site happens to ship. One helper
 * so the four things such a slot has to get right are settled once:
 *
 *  - The light file is the icon. The dark file is optional: a mark that
 *    reads in either theme needs one file, not two, and the frontend uses
 *    the light one in both themes when there is no dark upload (see
 *    vtravel-design/components/ContentIcon.vue, which is the only place
 *    that decides).
 *  - Each file binds to its OWN single-file collection, so replacing or
 *    clearing one never touches the other or the record's photo.
 *  - The limits are the icon ones (config/media.php `icon_mime_types` /
 *    `max_icon_size_kb`), not the 5MB photo allowance: the design draws
 *    these at around 30px.
 *  - Not `->image()`. Filament's image mode runs the file through its
 *    client-side editor/preview pipeline, which an SVG has no raster
 *    dimensions for. The accepted types are stated explicitly instead, and
 *    SVG is accepted because a vector is the right format for a glyph —
 *    every uploaded SVG is sanitized before it can be served, see
 *    App\Support\Media\SanitizeUploadedSvg.
 *
 * Where the files live — the two collection names — is settled by
 * App\Support\Media\ContentIcon, which the models and the public API read
 * from too.
 */
final class IconUpload
{
    /**
     * One icon slot bound to the record's media collection of the same name.
     */
    public static function make(string $collection): SpatieMediaLibraryFileUpload
    {
        return SpatieMediaLibraryFileUpload::make($collection)
            ->collection($collection)
            ->visibility('public')
            ->imagePreviewHeight('96')
            ->acceptedFileTypes(config('media.icon_mime_types', []))
            ->maxSize(config('media.max_icon_size_kb', 512));
    }

    /**
     * The light icon and its optional dark variant, side by side on md+ and
     * stacked below it, as one full-width row.
     *
     * Labelled from `admin.cms` so an icon slot reads the same wherever it
     * appears in the panel.
     */
    public static function pair(): Grid
    {
        return Grid::make(['default' => 1, 'md' => 2])
            ->schema([
                self::make(ContentIcon::LIGHT_COLLECTION)
                    ->label(__('admin.cms.field_icon_upload'))
                    ->helperText(__('admin.cms.field_icon_upload_helper')),
                self::make(ContentIcon::DARK_COLLECTION)
                    ->label(__('admin.cms.field_icon_upload_dark'))
                    ->helperText(__('admin.cms.field_icon_upload_dark_helper')),
            ])
            ->columnSpanFull();
    }
}
