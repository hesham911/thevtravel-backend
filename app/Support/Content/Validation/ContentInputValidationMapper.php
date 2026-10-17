<?php

namespace App\Support\Content\Validation;

use App\Support\Content\Enums\ContentInputType;

/**
 * Derives Laravel validation rules from a ContentInputType alone. Website
 * Content item definitions never declare `required` — every field is
 * optional by default, and the rules below only add the type-appropriate
 * constraint on top of `nullable`.
 *
 * Rules are validated against Filament's *raw Livewire state*, not against the
 * value that is finally persisted. RichText is the one type where those differ:
 * Filament's RichEditor holds a TipTap document array in Livewire state and only
 * casts it to an HTML string on dehydration, so RichText must be validated as an
 * `array` even though `page_sections.data` stores it as HTML.
 */
class ContentInputValidationMapper
{
    /** @return list<string> */
    public function rulesFor(ContentInputType $type): array
    {
        return match ($type) {
            ContentInputType::ShortText => ['nullable', 'string', 'max:255'],
            ContentInputType::LongText => ['nullable', 'string'],
            ContentInputType::RichText => ['nullable', 'array'],
            // Content links are navigation targets (relative routes, anchors,
            // mailto:/tel:, absolute URLs alike), so no `url` rule — it would
            // reject everything but absolute http(s) URLs.
            ContentInputType::Url, ContentInputType::VideoUrl => ['nullable', 'string', 'max:2048'],
            ContentInputType::Email => ['nullable', 'email'],
            ContentInputType::Password => ['nullable', 'string'],
            ContentInputType::Phone => ['nullable', 'string', 'max:32'],
            ContentInputType::Integer => ['nullable', 'integer'],
            ContentInputType::Decimal, ContentInputType::Money, ContentInputType::Percentage => ['nullable', 'numeric'],
            ContentInputType::Boolean => ['nullable', 'boolean'],
            ContentInputType::CheckboxList, ContentInputType::MultiSelect => ['nullable', 'array'],
            ContentInputType::Radio, ContentInputType::Select => ['nullable', 'string'],
            ContentInputType::Image => [
                'nullable',
                'image',
                'mimetypes:'.implode(',', config('media.image_mime_types', [])),
                'max:'.config('media.max_image_size_kb', 5 * 1024),
            ],
            ContentInputType::MultiImage => ['nullable', 'array'],
            ContentInputType::File => [
                'nullable',
                'file',
                'mimetypes:'.implode(',', config('media.document_mime_types', [])),
                'max:'.config('media.max_document_size_kb', 10 * 1024),
            ],
            ContentInputType::VideoUpload => [
                'nullable',
                'file',
                'mimetypes:'.implode(',', config('media.video_mime_types', [])),
                'max:'.config('media.max_video_size_kb', 50 * 1024),
            ],
            ContentInputType::AudioUpload => [
                'nullable',
                'file',
                'mimetypes:'.implode(',', config('media.audio_mime_types', [])),
                'max:'.config('media.max_audio_size_kb', 20 * 1024),
            ],
            ContentInputType::Date => ['nullable', 'date'],
            ContentInputType::DateTime => ['nullable', 'date'],
            ContentInputType::Time => ['nullable', 'date_format:H:i'],
            ContentInputType::Color => ['nullable', 'string', 'max:32'],
            ContentInputType::Icon => ['nullable', 'string', 'max:255'],
            ContentInputType::Cta => ['nullable', 'array'],
            ContentInputType::Repeater => ['nullable', 'array'],
            ContentInputType::KeyValue => ['nullable', 'array'],
            ContentInputType::Hidden => ['nullable'],
        };
    }
}
