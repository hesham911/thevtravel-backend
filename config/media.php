<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Upload limits and accepted MIME types
    |--------------------------------------------------------------------------
    |
    | Shared by MediaUploadService consumers (Filament resources/pages) so
    | upload constraints aren't hardcoded in each place a file is uploaded.
    | This is app-level config, separate from Spatie's own media-library.php.
    |
    */

    'max_image_size_kb' => env('MEDIA_MAX_IMAGE_SIZE_KB', 5 * 1024),

    'max_document_size_kb' => env('MEDIA_MAX_DOCUMENT_SIZE_KB', 10 * 1024),

    'max_video_size_kb' => env('MEDIA_MAX_VIDEO_SIZE_KB', 50 * 1024),

    'max_audio_size_kb' => env('MEDIA_MAX_AUDIO_SIZE_KB', 20 * 1024),

    /*
    |--------------------------------------------------------------------------
    | Content icons
    |--------------------------------------------------------------------------
    |
    | A CMS card's icon is a small mark, not artwork: a tight size limit keeps
    | an admin from uploading a photograph where the design draws a 30px glyph,
    | and the narrower MIME list leaves out the formats that have no business
    | being an icon (GIF). SVG is accepted because a vector icon is the right
    | format for a glyph, and every uploaded SVG is sanitized before it is
    | ever served — see App\Support\Media\SvgSanitizer.
    |
    */

    'icon_mime_types' => [
        'image/svg+xml',
        'image/png',
        'image/webp',
    ],

    'max_icon_size_kb' => env('MEDIA_MAX_ICON_SIZE_KB', 512),

    'image_mime_types' => [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/svg+xml',
        'image/gif',
    ],

    'document_mime_types' => [
        'application/pdf',
    ],

    'video_mime_types' => [
        'video/mp4',
        'video/webm',
        'video/quicktime',
    ],

    'audio_mime_types' => [
        'audio/mpeg',
        'audio/mp4',
        'audio/wav',
        'audio/ogg',
    ],

];
