<?php

namespace App\Enums\Transportation;

/**
 * Where a transportation booking stands operationally — and nothing else.
 *
 * This is deliberately not a payment state. `Completed` means the car ran,
 * not that the customer paid or that the driver has handed any cash over;
 * Phase 2's collections carry that separately.
 *
 * The allowed moves live here rather than in the Filament actions so the
 * rules are the same whichever code path asks (see canTransitionTo).
 */
enum TransportationBookingStatus: string
{
    case Pending = 'pending';
    case InReview = 'in_review';
    case Confirmed = 'confirmed';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __('admin.transportation.status_'.$this->value);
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

    /**
     * A finished booking: nothing about the trip itself changes any more, and
     * no driver may be assigned or reassigned to it.
     */
    public function isFinal(): bool
    {
        return $this === self::Completed || $this === self::Cancelled;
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
