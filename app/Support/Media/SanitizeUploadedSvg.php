<?php

namespace App\Support\Media;

use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Rewrites every SVG the media library stores with its sanitized form.
 *
 * Hung off MediaHasBeenAddedEvent rather than off a Filament field, because
 * the upload form is not the only way a file arrives: a seeder, an admin
 * resource, a future API endpoint and the test suite all go through
 * `addMedia()`, and a sanitizer that only guarded the admin form would guard
 * nothing. The file is on the disk by the time this runs, but no URL has
 * been handed out yet, so the dangerous bytes are never served.
 *
 * The file is replaced in place — same disk, same path, same name — and only
 * when sanitizing actually changed something, so a clean icon is not
 * rewritten on every save. Unparseable bytes are left exactly as they are: a
 * file that is not SVG at all is rejected by the MIME validation on the way
 * in, and must not be quietly replaced with an empty document here.
 */
class SanitizeUploadedSvg
{
    public function handle(MediaHasBeenAddedEvent $event): void
    {
        $this->sanitize($event->media);
    }

    public function sanitize(Media $media): void
    {
        if (! SvgSanitizer::isSvg($media->mime_type, $media->file_name)) {
            return;
        }

        $filesystem = Storage::disk($media->disk);
        $path = $media->getPathRelativeToRoot();

        if (! $filesystem->exists($path)) {
            return;
        }

        $original = $filesystem->get($path);

        if (! is_string($original)) {
            return;
        }

        $sanitized = SvgSanitizer::sanitize($original);

        if ($sanitized === null || $sanitized === $original) {
            return;
        }

        $filesystem->put($path, $sanitized);

        // The stored size is what the dashboard reports and what a future
        // integrity check would compare against, so it has to follow the
        // bytes. Quietly: this is not an edit an administrator made.
        $media->size = strlen($sanitized);
        $media->saveQuietly();
    }
}
