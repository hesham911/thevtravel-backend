<?php

namespace App\Enums\Transportation;

/**
 * The kinds of row in the settlement ledger.
 *
 * Cash received from a driver is deliberately not one of them: that is a
 * handover, so the company receivable keeps exactly one reducer.
 *
 * Every amount is stored positive; a reversal is its own row that the
 * balance subtracts.
 */
enum SettlementEntryType: string
{
    /**
     * Sets the two balances against each other: reduces the company
     * receivable AND the driver payable by the same amount, exactly once.
     */
    case Offset = 'offset';

    /** Undoes one earlier offset on both sides. */
    case OffsetReversal = 'offset_reversal';

    /** The company paid the driver commission. Reduces the driver payable only. */
    case CommissionPayment = 'commission_payment';

    /** Undoes one earlier commission payment. */
    case CommissionPaymentReversal = 'commission_payment_reversal';

    public function label(): string
    {
        return __('admin.transportation_finance.settlement_type_'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Offset => 'info',
            self::CommissionPayment => 'success',
            self::OffsetReversal, self::CommissionPaymentReversal => 'danger',
        };
    }

    /** The entry type that undoes this one, or null when it is itself a reversal. */
    public function reversalType(): ?self
    {
        return match ($this) {
            self::Offset => self::OffsetReversal,
            self::CommissionPayment => self::CommissionPaymentReversal,
            self::OffsetReversal, self::CommissionPaymentReversal => null,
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
