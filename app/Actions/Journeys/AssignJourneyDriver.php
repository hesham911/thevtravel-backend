<?php

namespace App\Actions\Journeys;

use App\Exceptions\Journeys\JourneyDepartureException;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\JourneyDeparture;
use App\Support\Pricing\Egp;
use Illuminate\Support\Facades\DB;

/**
 * Puts a driver on a departure and records the one combined EGP fee agreed
 * for it.
 *
 * ONE amount covers the vehicle and the driver together, because that is the
 * single figure the company actually agrees: 8,500 EGP for the microbus and
 * the man driving it. There is no separate van rental and no separate wage.
 * A second column for the vehicle used to exist, which meant the same money
 * could be subtracted twice from a margin — or that an administrator had to
 * remember to type a zero into one of them.
 *
 * In pounds, because that is the currency the agreement is made and settled
 * in. Storing a converted dollar figure would make the stored amount a
 * derived number whose original is nowhere, and would silently rewrite the
 * agreement every time the office updated the exchange rate.
 *
 * One departure, one driver, one fee. A departure may carry a single booking
 * or several merged ones, and the fee does not change either way: the driver
 * agreed to drive a van on a morning, not to be paid per customer on board.
 *
 * The fee is entered by hand. It is never derived from booking revenue,
 * never from the journey's estimated vehicle cost, and never adjusted
 * because a customer was given a discount — those are three different
 * questions about three different things, and deriving one from another is
 * how an estimate quietly becomes an accounting record.
 *
 * There is no percentage agreement. A share of revenue has no meaning on a
 * departure carrying three bookings, since there is no single revenue for it
 * to be a share of. (The transportation module keeps its own percentage
 * commission for transfers, which is a different agreement about different
 * work.)
 *
 * The earning is not written here. It is frozen when the departure completes
 * (see CompleteJourneyDeparture), which is the moment the work was actually
 * done, and the driver ledger reads that frozen figure and nothing else — so
 * a later change to the agreement cannot rewrite what was earned on a
 * departure that has already run.
 */
class AssignJourneyDriver
{
    /**
     * @param  array{fee_amount?: numeric-string|float|int|null, fee_notes?: string|null}  $agreement
     */
    public function handle(JourneyDeparture $departure, Admin $admin, Driver $driver, array $agreement = []): JourneyDeparture
    {
        if (! $admin->can('assignDriver', $departure)) {
            throw JourneyDepartureException::unauthorized();
        }

        return DB::transaction(function () use ($departure, $admin, $driver, $agreement): JourneyDeparture {
            $departure->refreshForUpdate();

            if (! $departure->status->acceptsAssignmentChanges()) {
                throw JourneyDepartureException::departureClosed();
            }

            if (! $driver->isAssignable()) {
                throw JourneyDepartureException::driverNotAssignable();
            }

            // Once the departure has run, the earning is a historical fact
            // and the agreement behind it may no longer be edited.
            if ($departure->transportation_fee_earned_egp !== null) {
                throw JourneyFinanceException::compensationLockedByCompletion();
            }

            // Egp::parse refuses a negative amount outright, so a typo
            // cannot become a credit; a missing figure stays null and is
            // refused here rather than stored as zero.
            $fee = Egp::parse($agreement['fee_amount'] ?? $departure->agreed_transportation_fee_egp);

            if ($fee === null) {
                throw JourneyFinanceException::compensationNeedsAmount();
            }

            $previousDriverId = $departure->driver_id;

            $departure->forceFill([
                'driver_id' => $driver->getKey(),
                'agreed_transportation_fee_egp' => $fee,
                'transportation_fee_notes' => $agreement['fee_notes'] ?? $departure->transportation_fee_notes,
                'updated_by_admin_id' => $admin->getKey(),
            ])->save();

            activity('journeys')
                ->performedOn($departure)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $departure->reference,
                    'driver_id' => $driver->getKey(),
                    'previous_driver_id' => $previousDriverId,
                    'transportation_fee_egp' => $fee,
                    'currency' => Egp::CURRENCY,
                    // Recorded so the trail shows how many customers one fee
                    // covered, which is the fact the old per-booking
                    // agreements could not express.
                    'bookings_covered' => $departure->eligibleBookings()->count(),
                ])
                ->log('journey_departure.driver_assigned');

            return $departure->refresh();
        });
    }
}
