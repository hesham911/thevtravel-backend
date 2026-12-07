<?php

namespace App\DTOs\Transportation;

use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;

/**
 * A driver's two financial obligations at a point in time, and the net
 * between them.
 *
 * They are kept apart here for the same reason they are kept apart in
 * storage: they are obligations in opposite directions and collapsing them
 * loses information an administrator needs. The driver is holding cash that
 * belongs to the company (companyReceivable) while the company owes them
 * commission they have earned (driverPayable).
 *
 * A THIRD obligation, in another currency
 * ---------------------------------------
 * `journeyTransportationPayableEgp` is what the company owes this driver in
 * EGP for the journeys they drove: one combined fee per operation covering
 * the vehicle and the day's driving. It is deliberately not part of
 * `driverPayable`, which is dollars, and it is deliberately not netted
 * against `companyReceivable` either.
 *
 * Both of those would be the same mistake in two forms. Adding pounds to
 * dollars produces a figure that is neither and would leave the account
 * wrong by a factor of fifty with nothing to show it. Netting them invents
 * an exchange the parties never agreed: the business settles these as two
 * separate acts — the driver hands over the customers' dollars, and the
 * company pays the pounds — and `netSettlement()` is therefore the USD
 * position only, with the pounds reported beside it.
 *
 * Amounts are two-decimal strings, never floats.
 */
final class DriverBalances
{
    private function __construct(
        /** Collected cash the driver has not yet handed over, refunded or offset. */
        public readonly string $companyReceivable,
        /** Earned transfer commission, in USD, the company has not yet paid or offset. */
        public readonly string $driverPayable,
        /**
         * Earned journey transportation fees, in EGP, the company has not
         * yet paid. A separate currency and a separate obligation: never
         * summed with, or netted against, the two USD balances above.
         */
        public readonly string $journeyTransportationPayableEgp,
        /** @var array<string, string> The components each balance was built from. */
        public readonly array $components,
    ) {}

    /** @param  array<string, string>  $components */
    public static function make(
        string $companyReceivable,
        string $driverPayable,
        array $components = [],
        string $journeyTransportationPayableEgp = Egp::ZERO,
    ): self {
        return new self(
            Money::of($companyReceivable),
            Money::of($driverPayable),
            // Through Egp, not Money: a negative pound balance is possible
            // (an overpayment) and the sign is the answer, so it is not
            // clamped — but the scale and the currency are kept explicit.
            bcadd($journeyTransportationPayableEgp, '0', Egp::SCALE),
            $components,
        );
    }

    /**
     * Company receivable minus driver payable, in USD.
     *
     * Positive: the driver owes the company. Negative: the company owes the
     * driver. Zero: the two offset exactly. The sign is the answer, so it is
     * deliberately not clamped.
     *
     * The EGP journey payable is NOT in this figure. It is a separate
     * obligation in a separate currency, settled separately, and converting
     * it in here at some rate to produce a single tidy number would invent
     * an exchange nobody agreed.
     */
    public function netSettlement(): string
    {
        return Money::subtract($this->companyReceivable, $this->driverPayable);
    }

    /** The largest offset that both balances can absorb. */
    public function offsettableAmount(): string
    {
        return Money::min($this->companyReceivable, $this->driverPayable);
    }

    /**
     * Whether this driver's account is clear — all three obligations, in
     * both currencies. A driver still owed 9,000 EGP for driving is not
     * settled, however tidy their dollar balances look.
     */
    public function isFullySettled(): bool
    {
        return Money::isZero($this->companyReceivable)
            && Money::isZero($this->driverPayable)
            && bccomp($this->journeyTransportationPayableEgp, Egp::ZERO, Egp::SCALE) === 0;
    }

    /** Whether the company still owes this driver pounds for journeys driven. */
    public function owesJourneyTransportationEgp(): bool
    {
        return bccomp($this->journeyTransportationPayableEgp, Egp::ZERO, Egp::SCALE) > 0;
    }

    public function hasOutstandingBalance(): bool
    {
        return ! $this->isFullySettled();
    }

    public function driverOwesCompany(): bool
    {
        return Money::isPositive($this->netSettlement());
    }

    public function companyOwesDriver(): bool
    {
        return Money::isNegative($this->netSettlement());
    }

    public function component(string $key): string
    {
        return Money::of($this->components[$key] ?? Money::ZERO);
    }
}
