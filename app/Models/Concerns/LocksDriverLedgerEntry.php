<?php

namespace App\Models\Concerns;

use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\DriverMonthlyStatement;
use App\Models\JourneyBooking;
use App\Models\TransportationBooking;
use App\Services\Transportation\DriverPeriodLock;
use DomainException;

/** Keeps the domain guard and the Eloquent write inside the same database transaction. */
trait LocksDriverLedgerEntry
{
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(function () use ($options): bool {
            $lock = app(DriverPeriodLock::class);
            if ($this instanceof JourneyBooking || $this instanceof TransportationBooking) {
                $lock->assertEarningChangeAllowed($this);
            } else {
                if ($this->exists && $this->isDirty()) {
                    throw new DomainException(__('admin.transportation_finance.error_immutable_entry'));
                }
                if (! $this->exists) {
                    $dateColumn = match ($this->getTable()) {
                        'driver_cash_handovers' => 'handed_over_at',
                        'driver_settlement_entries' => 'settled_at',
                        'transportation_collection_refunds' => 'refunded_at',
                        default => 'collected_at',
                    };
                    $lock->assertOpen((int) $this->driver_id, $this->{$dateColumn});
                    if ($this->driver_monthly_statement_id !== null) {
                        $statement = DriverMonthlyStatement::query()
                            ->whereKey($this->driver_monthly_statement_id)->lockForUpdate()->firstOrFail();
                        if ($statement->isClosed() || $statement->driver_id !== $this->driver_id) {
                            throw TransportationFinanceException::statementClosed($statement->periodLabel());
                        }
                    }
                }
            }

            return parent::save($options);
        });
    }

    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(function (): ?bool {
            if ($this instanceof JourneyBooking || $this instanceof TransportationBooking) {
                app(DriverPeriodLock::class)->assertEarningChangeAllowed($this, deleting: true);

                return parent::delete();
            }

            throw new DomainException(__('admin.transportation_finance.error_immutable_entry'));
        });
    }
}
