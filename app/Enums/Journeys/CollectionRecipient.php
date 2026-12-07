<?php

namespace App\Enums\Journeys;

/**
 * Who actually took the customer's money.
 *
 * The distinction is a financial one, not a bookkeeping nicety. The company
 * does not owe itself: a payment made into the office is revenue collected
 * and nothing more. Cash handed to a driver is the company's money in
 * somebody else's pocket, which is a receivable against that driver until
 * they hand it over.
 *
 * Recording both as "collected by the driver" invents a debt for every
 * card payment and bank transfer the office takes. Recording both as
 * company money loses the custody the driver is accountable for. So the
 * recipient is stored on each collection, frozen when it is recorded, and
 * the ledger reads only the driver ones.
 */
enum CollectionRecipient: string
{
    /** Paid straight to the company. Creates no driver debt. */
    case Company = 'company';

    /** Held by a driver on the company's behalf, until handed over. */
    case Driver = 'driver';

    public function label(): string
    {
        return __('admin.journey_collections.recipient_'.$this->value);
    }

    /**
     * Whether this receipt puts the company's cash in a driver's custody,
     * and therefore onto that driver's balance.
     */
    public function createsDriverCustody(): bool
    {
        return $this === self::Driver;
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
