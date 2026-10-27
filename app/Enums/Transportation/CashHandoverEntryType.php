<?php

namespace App\Enums\Transportation;

/**
 * The two kinds of row in the cash-handover ledger.
 *
 * Amounts are always stored positive. A reversal is its own row that the
 * balance subtracts, rather than a negative amount, so no query has to
 * remember a sign convention and no reversal can be mistaken for a receipt.
 */
enum CashHandoverEntryType: string
{
    /** Cash received by the company from the driver. */
    case Handover = 'handover';

    /** Undoes one earlier handover that should not have been posted. */
    case Reversal = 'reversal';

    public function label(): string
    {
        return __('admin.transportation_finance.handover_type_'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Handover => 'success',
            self::Reversal => 'danger',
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
