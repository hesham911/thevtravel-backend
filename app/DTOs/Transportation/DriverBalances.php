<?php

namespace App\DTOs\Transportation;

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
 * Amounts are two-decimal strings, never floats.
 */
final class DriverBalances
{
    private function __construct(
        /** Collected cash the driver has not yet handed over, refunded or offset. */
        public readonly string $companyReceivable,
        /** Earned commission the company has not yet paid or offset. */
        public readonly string $driverPayable,
        /** @var array<string, string> The components each balance was built from. */
        public readonly array $components,
    ) {}

    /** @param  array<string, string>  $components */
    public static function make(string $companyReceivable, string $driverPayable, array $components = []): self
    {
        return new self(
            Money::of($companyReceivable),
            Money::of($driverPayable),
            $components,
        );
    }

    /**
     * Company receivable minus driver payable.
     *
     * Positive: the driver owes the company. Negative: the company owes the
     * driver. Zero: the two offset exactly. The sign is the answer, so it is
     * deliberately not clamped.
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

    public function isFullySettled(): bool
    {
        return Money::isZero($this->companyReceivable) && Money::isZero($this->driverPayable);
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
