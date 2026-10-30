<?php

namespace App\Support\Filament\Forms;

use Filament\Forms\Components\SpatieMediaLibraryFileUpload;

/**
 * The one way this panel offers a photo upload on a Create/Edit form.
 *
 * The limits were already shared (config/media.php `image_mime_types` /
 * `max_image_size_kb`); what was not was how large the thing is drawn.
 * FilePond's default preview grows to the width of whatever column it sits
 * in, so a cover photo in a full-width slot took over the screen and pushed
 * the field below it out of view — the form felt mostly empty because most
 * of it was one picture. Capping the preview height fixes that in one place
 * rather than in each resource, and leaves the dropzone a comfortable
 * target on a phone.
 *
 * The cap is a preview height only: nothing about validation, the stored
 * file, or its dimensions changes.
 */
final class ImageUpload
{
    /**
     * The tallest a preview is drawn, in pixels. Enough to judge a crop,
     * short enough that the field after it is still on screen.
     */
    public const PREVIEW_HEIGHT = '180';

    /** A single photo bound to the record's media collection of the same name. */
    public static function make(string $collection): SpatieMediaLibraryFileUpload
    {
        return SpatieMediaLibraryFileUpload::make($collection)
            ->collection($collection)
            ->visibility('public')
            ->image()
            ->imagePreviewHeight(self::PREVIEW_HEIGHT)
            ->acceptedFileTypes(config('media.image_mime_types', []))
            ->maxSize(config('media.max_image_size_kb', 5 * 1024));
    }
}
