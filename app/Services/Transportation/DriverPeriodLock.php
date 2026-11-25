<?php

namespace App\Services\Transportation;

use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Driver;
use App\Models\DriverMonthlyStatement;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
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
        $fields = ['status', 'completed_at', 'completed_driver_id', 'deleted_at',
            'driver_compensation_earned_amount', 'driver_commission_amount_usd',
            'confirmed_price_usd', 'final_price_amount'];
        if (! $deleting && $booking->exists && ! $booking->isDirty($fields)) {
            return;
        }

        $persisted = $booking->exists
            ? $booking->newQuery()->withTrashed()->whereKey($booking->getKey())->lockForUpdate()->firstOrFail()->getAttributes()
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
