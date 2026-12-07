<?php

namespace App\Enums\Journeys;

/**
 * Where a journey booking stands operationally — and nothing else.
 *
 * Deliberately not a payment state, and deliberately not four states rolled
 * into one. A booking that is Completed says the journey was performed; it
 * says nothing about whether the customer's cash was collected, whether the
 * driver handed it over, or whether the tour guide has been paid. Each of
 * those is recorded separately (see JourneyBooking), because a journey can
 * run with the guide unpaid, and cash can be collected on a journey that was
 * never performed.
 *
 * Mirrors TransportationBookingStatus on purpose: the two booking types move
 * through the same operational shape, and an administrator should not have to
 * learn a second vocabulary.
 */
enum JourneyBookingStatus: string
{
    case Pending = 'pending';
    case InReview = 'in_review';
    case Confirmed = 'confirmed';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __('admin.journey_bookings.status_'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::InReview => 'info',
            self::Confirmed => 'success',
            self::Completed => 'gray',
            self::Cancelled => 'danger',
        };
    }

    /** A finished booking: the journey itself does not change any more. */
    public function isFinal(): bool
    {
        return $this === self::Completed || $this === self::Cancelled;
    }

    /**
     * Whether the agreed price is still being negotiated — before anybody
     * promised the customer anything.
     */
    public function allowsPriceNegotiation(): bool
    {
        return $this === self::Pending || $this === self::InReview;
    }

    /**
     * Whether the agreed price may still be adjusted at all.
     *
     * A confirmed booking is included deliberately. Prices do change after
     * confirmation in this business — a child is added, a discount is agreed
     * with a repeat customer, a party shrinks — and the only route the
     * software used to offer was cancel-and-rebook, which threw away the
     * booking's history, its departure assignment and the payments already
     * recorded against it just to change one figure. So the adjustment is
     * allowed and recorded instead, with a reason and an audit entry, and
     * with a floor at what the customer has already paid.
     *
     * A completed or cancelled booking is NOT included. Those are closed
     * financial records: a performed journey's price is what the driver was
     * accountable for, and a cancelled one is history.
     */
    public function allowsCommercialAdjustment(): bool
    {
        return $this->allowsPriceNegotiation() || $this === self::Confirmed;
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), strict: true);
    }

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Pending => [self::InReview, self::Confirmed, self::Cancelled],
            self::InReview => [self::Confirmed, self::Cancelled],
            self::Confirmed => [self::Completed, self::Cancelled],
            self::Completed, self::Cancelled => [],
        };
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
