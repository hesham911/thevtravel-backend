<?php

namespace App\Exceptions\Transportation;

use DomainException;

/**
 * A financial operation was refused by the module's own accounting rules.
 *
 * Thrown by the finance actions in App\Actions\Transportation, never by a
 * Filament component: the actions are the authority, so the same refusal
 * reaches whichever caller asked — a dashboard modal today, a console
 * command later. Messages are translated because an administrator reads
 * them, and each one says what is wrong in terms of the books rather than
 * the code.
 *
 * Kept separate from TransportationBookingException so a caller can tell a
 * lifecycle refusal ("a cancelled booking cannot be completed") from a
 * financial one ("that handover exceeds what the driver owes") — the first
 * is an operational mistake, the second needs an accounting decision.
 */
class TransportationFinanceException extends DomainException
{
    public static function unauthorized(): self
    {
        return new self(__('admin.transportation_finance.error_unauthorized'));
    }

    // ── Commission configuration ───────────────────────────────────────────

    public static function commissionNotConfigured(): self
    {
        return new self(__('admin.transportation_finance.error_commission_not_configured'));
    }

    public static function commissionPercentageOutOfRange(): self
    {
        return new self(__('admin.transportation_finance.error_commission_out_of_range'));
    }

    // ── Collections ────────────────────────────────────────────────────────

    public static function collectionAlreadyRecorded(): self
    {
        return new self(__('admin.transportation_finance.error_collection_already_recorded'));
    }

    public static function collectionNeedsConfirmedPrice(): self
    {
        return new self(__('admin.transportation_finance.error_collection_needs_price'));
    }

    public static function collectionNeedsDriver(): self
    {
        return new self(__('admin.transportation_finance.error_collection_needs_driver'));
    }

    public static function collectionOnCancelledBooking(): self
    {
        return new self(__('admin.transportation_finance.error_collection_cancelled'));
    }

    public static function collectionAmountMismatch(string $expected, string $given): self
    {
        return new self(__('admin.transportation_finance.error_collection_amount_mismatch', [
            'expected' => $expected,
            'given' => $given,
        ]));
    }

    /**
     * The driver who ran the trip is not the driver the money was recorded
     * against. Completion is refused rather than guessing which of the two
     * is holding the cash — an administrator resolves it explicitly, by
     * reassigning the booking back or by correcting the collection.
     */
    public static function collectingDriverMismatch(string $collectingDriver, string $completingDriver): self
    {
        return new self(__('admin.transportation_finance.error_collecting_driver_mismatch', [
            'collecting_driver' => $collectingDriver,
            'completing_driver' => $completingDriver,
        ]));
    }

    // ── Refunds ────────────────────────────────────────────────────────────

    public static function refundExceedsCollection(string $available): self
    {
        return new self(__('admin.transportation_finance.error_refund_exceeds_collection', [
            'available' => $available,
        ]));
    }

    // ── Handovers ──────────────────────────────────────────────────────────

    public static function handoverExceedsReceivable(string $outstanding): self
    {
        return new self(__('admin.transportation_finance.error_handover_exceeds_receivable', [
            'outstanding' => $outstanding,
        ]));
    }

    public static function handoverAlreadyReversed(): self
    {
        return new self(__('admin.transportation_finance.error_handover_already_reversed'));
    }

    public static function cannotReverseAReversal(): self
    {
        return new self(__('admin.transportation_finance.error_cannot_reverse_reversal'));
    }

    // ── Settlements ────────────────────────────────────────────────────────

    public static function offsetExceedsAvailable(string $available): self
    {
        return new self(__('admin.transportation_finance.error_offset_exceeds_available', [
            'available' => $available,
        ]));
    }

    public static function commissionPaymentExceedsPayable(string $outstanding): self
    {
        return new self(__('admin.transportation_finance.error_commission_payment_exceeds_payable', [
            'outstanding' => $outstanding,
        ]));
    }

    public static function entryAlreadyReversed(): self
    {
        return new self(__('admin.transportation_finance.error_entry_already_reversed'));
    }

    public static function amountMustBePositive(): self
    {
        return new self(__('admin.transportation_finance.error_amount_not_positive'));
    }

    public static function duplicatePosting(): self
    {
        return new self(__('admin.transportation_finance.error_duplicate_posting'));
    }

    // ── Statements ─────────────────────────────────────────────────────────

    public static function statementClosed(string $period): self
    {
        return new self(__('admin.transportation_finance.error_statement_closed', [
            'period' => $period,
        ]));
    }

    public static function statementAlreadyClosed(string $period): self
    {
        return new self(__('admin.transportation_finance.error_statement_already_closed', [
            'period' => $period,
        ]));
    }
}
