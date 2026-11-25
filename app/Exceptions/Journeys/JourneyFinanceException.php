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

    public static function guidePaymentOnCancelledBooking(): self
    {
        return new self(__('admin.journey_finance.error_guide_payment_cancelled'));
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

    // ── Driver compensation ────────────────────────────────────────────

    public static function compensationNeedsDriver(): self
    {
        return new self(__('admin.journey_finance.error_compensation_needs_driver'));
    }

    public static function compensationNeedsAmount(): self
    {
        return new self(__('admin.journey_finance.error_compensation_needs_amount'));
    }

    public static function compensationPercentageOutOfRange(): self
    {
        return new self(__('admin.journey_finance.error_compensation_out_of_range'));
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
