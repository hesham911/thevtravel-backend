<?php

namespace App\Exceptions\Journeys;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use DomainException;

/**
 * A journey booking's lifecycle rules refused an operation.
 *
 * Thrown by the actions in App\Actions\Journeys, never by a Filament
 * component: the actions are the authority, so the same refusal reaches
 * whichever caller asked. Messages are translated because an administrator
 * reads them.
 *
 * Kept separate from JourneyFinanceException so a caller can tell an
 * operational mistake ("a cancelled booking cannot be completed") from one
 * that needs an accounting decision ("the guide has already been paid").
 */
class JourneyBookingException extends DomainException
{
    public static function unauthorized(): self
    {
        return new self(__('admin.journey_bookings.error_unauthorized'));
    }

    public static function invalidTransition(JourneyBookingStatus $from, JourneyBookingStatus $to): self
    {
        return new self(__('admin.journey_bookings.error_invalid_transition', [
            'from' => $from->label(),
            'to' => $to->label(),
        ]));
    }

    public static function journeyNotBookable(): self
    {
        return new self(__('admin.journey_bookings.error_journey_not_bookable'));
    }

    /**
     * The catalogue row carries a price in something other than the one
     * currency this application books in. It is not converted and it is
     * not read as dollars: the journey simply cannot be quoted until
     * somebody decides what that number was meant to say.
     */
    public static function journeyPriceNotInUsd(string $currency): self
    {
        return new self(__('admin.journey_bookings.error_price_not_usd', ['currency' => $currency]));
    }

    /**
     * The party does not suit the booking type the customer chose.
     *
     * Refused rather than reclassified: Private and Group are different
     * promises about the vehicle, so a party of five that asked for Private
     * is told the rule and asked to choose, never quietly moved onto a
     * shared microbus.
     */
    public static function partySizeOutOfRange(JourneyBookingType $bookingType, int $travelers): self
    {
        return new self(__('admin.journey_pricing.error_party_size_out_of_range', [
            'type' => $bookingType->label(),
            'travelers' => $travelers,
            'min' => $bookingType->minTravelers(),
            'max' => $bookingType->maxTravelers(),
        ]));
    }

    /** Larger than the biggest vehicle the operation runs. */
    public static function noVehicleSeatsParty(int $travelers): self
    {
        return new self(__('admin.journey_pricing.error_no_vehicle_seats_party', [
            'travelers' => $travelers,
            'max' => (int) config('journeys.party.group_max'),
        ]));
    }

    /**
     * The journey is missing operating costs this party size needs.
     *
     * Every missing field is named in one message: an administrator setting
     * a journey up should be told the whole list, not the first item of it.
     * The journey is not quoted from its old catalogue price and not quoted
     * at zero — it simply is not bookable at this size yet.
     *
     * @param  list<string>  $missingFields
     */
    public static function journeyPricingNotConfigured(array $missingFields): self
    {
        $labels = array_map(
            fn (string $field): string => str_starts_with($field, 'passenger_markups.')
                ? __('journey_setup.markup_for', ['count' => substr($field, strlen('passenger_markups.'))])
                : (__('admin.journey_pricing.field_'.$field) === 'admin.journey_pricing.field_'.$field ? $field : __('admin.journey_pricing.field_'.$field)),
            $missingFields,
        );

        return new self(__('admin.journey_pricing.error_pricing_not_configured', [
            'fields' => implode(', ', $labels),
        ]));
    }

    /**
     * No exchange rate is configured. Quoting stops here rather than
     * guessing a rate, because a guessed rate yields a plausible price that
     * nobody double-checks.
     */
    public static function exchangeRateNotConfigured(): self
    {
        return new self(__('admin.journey_pricing.error_exchange_rate_not_configured'));
    }

    /**
     * The price moved between the quote the customer saw and the moment they
     * submitted, or the quote is older than this application accepts.
     *
     * The booking is not created at either figure. The customer is shown the
     * current one and asked to accept it: charging them a price they never
     * saw is the thing this refusal exists to prevent.
     */
    public static function quoteNoLongerValid(): StaleJourneyQuoteException
    {
        return new StaleJourneyQuoteException(__('admin.journey_pricing.error_quote_stale'));
    }

    /** The submitted traveller counts do not add up to the stated total. */
    public static function travelerCountMismatch(): self
    {
        return new self(__('admin.journey_pricing.error_traveler_count_mismatch'));
    }

    public static function travelDateInPast(): self
    {
        return new self(__('admin.journey_bookings.error_travel_date_past'));
    }

    /** The journey has already been agreed; the date is part of that agreement. */
    public static function travelDateLocked(): self
    {
        return new self(__('admin.journey_bookings.error_travel_date_locked'));
    }

    public static function priceLocked(): self
    {
        return new self(__('admin.journey_bookings.error_price_locked'));
    }

    /**
     * An adjustment that would put the booking below what has already been
     * collected against it.
     *
     * Refused rather than recorded, because there is no agreed way to hand
     * money back: the booking would silently owe the customer a refund that
     * nothing in the system is going to pay.
     */
    public static function priceBelowCollected(string $collected, string $attempted): self
    {
        return new self(__('admin.journey_bookings.error_price_below_collected', [
            'collected' => $collected,
            'attempted' => $attempted,
        ]));
    }

    public static function priceOverrideNeedsReason(): self
    {
        return new self(__('admin.journey_bookings.error_price_override_needs_reason'));
    }

    public static function confirmationNeedsPrice(): self
    {
        return new self(__('admin.journey_bookings.error_confirmation_needs_price'));
    }

    /**
     * A booking cannot be performed without an operation to perform it on:
     * the driver, the guide and their fees all belong to the departure.
     */
    public static function completionNeedsDeparture(): self
    {
        return new self(__('admin.journey_bookings.error_completion_needs_departure'));
    }

    /** A promise to the customer needs an operation that will keep it. */
    public static function confirmationNeedsDeparture(): self
    {
        return new self(__('admin.journey_bookings.error_confirmation_needs_departure'));
    }

    public static function confirmationNeedsDriver(): self
    {
        return new self(__('admin.journey_bookings.error_confirmation_needs_driver'));
    }

    public static function confirmationNeedsTourGuide(): self
    {
        return new self(__('admin.journey_bookings.error_confirmation_needs_guide'));
    }

    public static function driverNotAssignable(): self
    {
        return new self(__('admin.journey_bookings.error_driver_not_assignable'));
    }

    public static function tourGuideNotAssignable(): self
    {
        return new self(__('admin.journey_bookings.error_guide_not_assignable'));
    }

    /** Assignments are frozen once the journey is over or written off. */
    public static function bookingIsFinal(): self
    {
        return new self(__('admin.journey_bookings.error_booking_final'));
    }

    public static function cancellationNeedsReason(): self
    {
        return new self(__('admin.journey_bookings.error_cancellation_needs_reason'));
    }

    public static function reviewAccessUnavailable(): self
    {
        return new self(__('admin.journey_bookings.error_review_access_unavailable'));
    }

    public static function reviewAlreadySubmitted(): self
    {
        return new self(__('admin.journey_reviews.error_already_submitted'));
    }

    public static function photoNotOnBooking(): self
    {
        return new self(__('admin.journey_reviews.error_photo_not_on_booking'));
    }

    public static function publicationNeedsConsent(): self
    {
        return new self(__('admin.journey_reviews.error_publication_needs_consent'));
    }

    public static function invalidRating(): self
    {
        return new self(__('admin.journey_reviews.error_invalid_rating'));
    }

    public static function bookingNotOnJourney(): self
    {
        return new self(__('admin.journey_reviews.error_booking_not_on_journey'));
    }
}
