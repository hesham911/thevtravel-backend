<?php

namespace App\Services\Transportation;

use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Driver;
use App\Models\DriverMonthlyStatement;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/** Serializes closure and all ledger writes on the driver's persistent account row. */
class DriverPeriodLock
{
    public function lock(int $driverId): void
    {
        Driver::withTrashed()->whereKey($driverId)->lockForUpdate()->firstOrFail();
    }

    public function assertOpen(int $driverId, CarbonInterface $effectiveAt): void
    {
        $this->lock($driverId);
        $date = $effectiveAt->copy()->setTimezone(config('app.timezone'));

        /** Earlier postings also change the opening and closing carry-forward of later closed months. */
        $closed = DriverMonthlyStatement::query()
            ->where('driver_id', $driverId)
            ->whereNotNull('closed_at')
            ->where(function ($query) use ($date): void {
                $query->where('year', '>', $date->year)
                    ->orWhere(fn ($query) => $query->where('year', $date->year)->where('month', '>=', $date->month));
            })
            ->orderBy('year')->orderBy('month')
            ->lockForUpdate()
            ->first();

        if ($closed !== null) {
            throw TransportationFinanceException::statementClosed($closed->periodLabel());
        }
    }

    /** Checks both sides of a changed earning, including its previous effective date and account. */
    public function assertEarningChangeAllowed(Model $booking, bool $deleting = false): void
    {
        // Both kinds of work are read the same way: a completed row naming a
        // driver and a date. `transportation_fee_earned_egp` is the journey
        // side's earning, which lives on the departure rather than on each
        // booking it carried, and is denominated in pounds because that is
        // the currency the agreement was made in.
        $fields = ['status', 'completed_at', 'completed_driver_id', 'deleted_at',
            'transportation_fee_earned_egp', 'driver_commission_amount_usd',
            'confirmed_price_usd', 'final_price_amount'];
        if (! $deleting && $booking->exists && ! $booking->isDirty($fields)) {
            return;
        }

        // A soft-deleted row still carries an earning, so trashed ones are
        // included where the model has that notion. A journey departure does
        // not: it is cancelled rather than deleted, which keeps the record of
        // which van was arranged.
        $query = $booking->newQuery();

        if (in_array(SoftDeletes::class, class_uses_recursive($booking), strict: true)) {
            $query->withTrashed();
        }

        $persisted = $booking->exists
            ? $query->whereKey($booking->getKey())->lockForUpdate()->firstOrFail()->getAttributes()
            : [];
        $updated = $booking->exists ? array_replace($persisted, $booking->getDirty()) : $booking->getAttributes();
        $entries = [];
        foreach ([$persisted, $updated] as $attributes) {
            if (($attributes['status'] ?? null) === 'completed'
                && isset($attributes['completed_driver_id'], $attributes['completed_at'])) {
                $entries[] = [$attributes['completed_driver_id'], $attributes['completed_at']];
            }
        }
        usort($entries, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        foreach ($entries as [$driverId, $date]) {
            $this->assertOpen((int) $driverId, Carbon::parse($date, config('app.timezone')));
        }
    }
}
