<?php

namespace App\Enums\Journeys;

/**
 * How much of a booking's agreed price has actually been received.
 *
 * Derived, never stored. A status column beside the collections would be a
 * second source of truth for the same fact, and the two drift the first time
 * a collection is recorded by a path that forgets to update it. The
 * collections are the record; this is a reading of them.
 */
enum CustomerCollectionStatus: string
{
    case Unpaid = 'unpaid';
    case PartiallyPaid = 'partially_paid';
    case FullyPaid = 'fully_paid';

    public function label(): string
    {
        return __('admin.journey_collections.status_'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Unpaid => 'danger',
            self::PartiallyPaid => 'warning',
            self::FullyPaid => 'success',
        };
    }
}
