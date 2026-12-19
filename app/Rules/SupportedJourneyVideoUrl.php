<?php

namespace App\Rules;

use App\Support\Media\JourneyVideoUrl;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses an itinerary video address the website cannot embed.
 *
 * The rule exists so the refusal happens where the editor can still fix it.
 * Without it a link to another provider, or to an .mp4, saves cleanly and
 * then does nothing on the page, which is indistinguishable from a bug in
 * the site.
 *
 * Blank is somebody else's decision: the field is optional, so `nullable`
 * runs first and this rule is never reached for an empty value.
 */
class SupportedJourneyVideoUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        if (! JourneyVideoUrl::isSupported($value)) {
            $fail('admin.journeys.field_itinerary_video_url_unsupported')->translate();
        }
    }
}
