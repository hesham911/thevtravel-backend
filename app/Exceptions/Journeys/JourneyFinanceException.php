<?php

namespace App\Exceptions\Journeys;

use DomainException;

/**
 * A journey booking's money rules refused an operation.
 *
 * Every refusal here protects a record of cash. The actions in
 * App\Actions\Journeys are the only place these are raised, so the same
 * answer reaches a dashboard modal today and a console command later.
 */
class JourneyFinanceException extends DomainException
{
    public static function unauthorized(): self
    {
        return new self(__('admin.journey_finance.error_unauthorized'));
    }

    /**
     * The exchange rate offered is zero or negative. Zero is not "free
     * dollars", it is a division by zero; negative is a typo. Refused on the
     * way in rather than stored and discovered at the next quote.
     */
    public static function exchangeRateOutOfRange(): self
    {
        return new self(__('admin.journey_pricing.error_exchange_rate_out_of_range'));
    }

    /**
     * Setting pricing is its own authority, separate from agreeing one
     * customer's price. See JourneyPricingSettingPolicy.
     */
    public static function pricingUnauthorized(): self
    {
        return new self(__('admin.journey_pricing.error_unauthorized'));
    }

    // ── Tour guide payment ─────────────────────────────────────────────

    public static function guidePaymentNeedsGuide(): self
    {
        return new self(__('admin.journey_finance.error_guide_payment_needs_guide'));
    }

    public static function guidePaymentNeedsAgreedFee(): self
    {
        return new self(__('admin.journey_finance.error_guide_payment_needs_fee'));
    }

    public static function guideAlreadyPaid(): self
    {
        return new self(__('admin.journey_finance.error_guide_already_paid'));
    }

    public static function guidePaymentAmountMismatch(string $expected, string $given): self
    {
        return new self(__('admin.journey_finance.error_guide_payment_mismatch', [
            'expected' => $expected,
            'given' => $given,
        ]));
    }

    /** The agreed fee is what was paid; changing it afterwards rewrites history. */
    public static function guideFeeLockedByPayment(): self
    {
        return new self(__('admin.journey_finance.error_guide_fee_locked'));
    }

    public static function guidePaymentOnCancelledDeparture(): self
    {
        return new self(__('admin.journey_finance.error_guide_payment_cancelled'));
    }

    // ── Transportation fee payment ─────────────────────────────────────
    //
    // The driver's side of the same pattern as the guide's: one agreed EGP
    // obligation, one payment that discharges it, and the two kept as
    // separate records so a settlement never recognises the expense twice.

    public static function transportationPaymentNeedsDriver(): self
    {
        return new self(__('admin.journey_finance.error_transportation_payment_needs_driver'));
    }

    public static function transportationPaymentNeedsAgreedFee(): self
    {
        return new self(__('admin.journey_finance.error_transportation_payment_needs_fee'));
    }

    public static function transportationFeeAlreadyPaid(): self
    {
        return new self(__('admin.journey_finance.error_transportation_already_paid'));
    }

    public static function transportationPaymentAmountMismatch(string $expected, string $given): self
    {
        return new self(__('admin.journey_finance.error_transportation_payment_mismatch', [
            'expected' => $expected,
            'given' => $given,
        ]));
    }

    public static function transportationPaymentOnCancelledDeparture(): self
    {
        return new self(__('admin.journey_finance.error_transportation_payment_cancelled'));
    }

    /** The agreed fee is what was paid; changing it afterwards rewrites history. */
    public static function transportationFeeLockedByPayment(): self
    {
        return new self(__('admin.journey_finance.error_transportation_fee_locked'));
    }

    // ── Customer cash collection ───────────────────────────────────────

    public static function collectionAlreadyRecorded(): self
    {
        return new self(__('admin.journey_finance.error_collection_already_recorded'));
    }

    public static function collectionNeedsAgreedPrice(): self
    {
        return new self(__('admin.journey_finance.error_collection_needs_price'));
    }

    public static function collectionNeedsDriver(): self
    {
        return new self(__('admin.journey_finance.error_collection_needs_driver'));
    }

    public static function collectionOnCancelledBooking(): self
    {
        return new self(__('admin.journey_finance.error_collection_cancelled'));
    }

    public static function collectionAmountMismatch(string $expected, string $given): self
    {
        return new self(__('admin.journey_finance.error_collection_mismatch', [
            'expected' => $expected,
            'given' => $given,
        ]));
    }

    /**
     * Zero is not a payment and a negative one is a refund, which is a
     * different operation with a different record.
     */
    public static function collectionMustBePositive(): self
    {
        return new self(__('admin.journey_finance.error_collection_not_positive'));
    }

    /**
     * Collecting more than the customer owes. Refused rather than stored,
     * because the company has no approved overpayment or refund policy and
     * guessing one would invent a liability.
     */
    public static function collectionExceedsOutstanding(string $outstanding, string $given): self
    {
        return new self(__('admin.journey_finance.error_collection_exceeds_outstanding', [
            'outstanding' => $outstanding,
            'given' => $given,
        ]));
    }

    /**
     * A collection recorded as held by a driver with no driver to hold it.
     * The office can take a payment with nobody assigned; a driver cannot.
     */
    public static function driverCollectionNeedsRecipient(): self
    {
        return new self(__('admin.journey_finance.error_collection_needs_driver'));
    }

    // ── Driver compensation ────────────────────────────────────────────
    //
    // The journey driver fee is a fixed amount an administrator agrees for a
    // departure. There is no percentage here and no compensation type to
    // choose, so the refusals that guarded those are gone with them.

    public static function compensationNeedsAmount(): self
    {
        return new self(__('admin.journey_finance.error_compensation_needs_amount'));
    }

    /** Earned compensation is frozen at completion and is not re-agreed afterwards. */
    public static function compensationLockedByCompletion(): self
    {
        return new self(__('admin.journey_finance.error_compensation_locked'));
    }

    public static function completionNeedsCompensation(): self
    {
        return new self(__('admin.journey_finance.error_completion_needs_compensation'));
    }
}
