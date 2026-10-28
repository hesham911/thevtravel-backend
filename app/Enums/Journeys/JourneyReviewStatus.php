<?php

namespace App\Enums\Journeys;

/**
 * Where a customer's review stands with the moderator — and nothing else.
 *
 * Moderation is independent of verification. Publishing a review says an
 * administrator is willing to show it; it says nothing about whether the
 * journey behind it was actually performed, which is what "verified" means
 * (see JourneyReview::isVerified). The two must never be derived from each
 * other, or an approval would start asserting a journey that never ran.
 */
enum JourneyReviewStatus: string
{
    /** Submitted by the customer, waiting for a moderator. The default. */
    case Pending = 'pending';

    /** A moderator approved it. Only these are ever served publicly. */
    case Published = 'published';

    /** Published once and taken down again; the text and rating are kept. */
    case Hidden = 'hidden';

    /** Refused publication. Never served publicly, never deleted. */
    case Rejected = 'rejected';

    public function label(): string
    {
        return __('admin.journey_reviews.status_'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Published => 'success',
            self::Hidden => 'gray',
            self::Rejected => 'danger',
        };
    }

    public function isPublic(): bool
    {
        return $this === self::Published;
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
