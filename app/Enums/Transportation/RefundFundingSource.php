<?php

namespace App\Enums\Transportation;

/**
 * Who actually funded a refund to the customer — and therefore whether the
 * driver still owes the company the cash they collected.
 *
 * This is the one thing a refund entry has to get right. The money was
 * collected by the driver and belongs to the company until it is handed
 * over; a refund either comes out of that cash or it does not.
 */
enum RefundFundingSource: string
{
    /**
     * The driver handed the customer back cash they were holding for the
     * company. That obligation is genuinely extinguished, so the company
     * receivable is reduced.
     */
    case DriverCash = 'driver_cash';

    /**
     * The company refunded the customer itself. The driver is still holding
     * the original cash and still owes it, so the receivable is NOT reduced —
     * doing so would discharge one obligation twice for a single refund.
     */
    case Company = 'company';

    public function label(): string
    {
        return __('admin.transportation_finance.refund_funding_'.$this->value);
    }

    /** Whether an entry of this kind reduces the company receivable. */
    public function reducesCompanyReceivable(): bool
    {
        return $this === self::DriverCash;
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
