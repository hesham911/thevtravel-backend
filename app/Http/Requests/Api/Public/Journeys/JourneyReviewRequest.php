<?php

namespace App\Http\Requests\Api\Public\Journeys;

use App\Services\Journeys\JourneyReviewRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A customer's review, submitted through their booking's review link.
 *
 * The rating is required and the comment is asked for in a few words: a
 * review that says nothing helps nobody choose a journey. Photos are always
 * optional — a customer who writes before any photo has been uploaded is
 * the normal case — and the ids are checked against the booking's own
 * photos by the action, so a stranger's media id cannot be attached by
 * sending it here.
 *
 * `photo_publication_consent` is the customer saying their chosen photos
 * may be shown publicly. It is a separate answer from choosing them, and
 * without it nothing of theirs is ever published.
 */
class JourneyReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => [
                'required',
                'string',
                'min:'.JourneyReviewRules::COMMENT_MINIMUM,
                'max:'.JourneyReviewRules::COMMENT_MAXIMUM,
            ],
            'photo_media_ids' => ['nullable', 'array', 'max:30'],
            'photo_media_ids.*' => ['integer'],
            'photo_publication_consent' => ['nullable', 'boolean'],
            'locale' => ['nullable', 'string', 'max:8'],
        ];
    }
}
