<?php

namespace App\Actions\Journeys;

use App\Enums\ContentStatus;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Models\Admin;
use App\Models\Journey;
use App\Models\JourneyDeparture;
use App\Support\Journeys\JourneyBusinessDate;
use App\Support\Journeys\JourneyDepartureReference;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * Opens an operational departure: one journey, one date, no bookings yet.
 *
 * Created explicitly by an administrator, never implied. There is no
 * automatic merging anywhere in this module — the decision that two parties
 * should share a van is an operational judgement about pickup times, guides
 * and the customers themselves, and nothing here is in a position to make
 * it.
 *
 * A departure starts empty and carries no vehicle. The vehicle follows from
 * the bookings put on it, which is the whole point: a departure that chose
 * its van before it knew its passengers would be choosing twice.
 */
class CreateJourneyDeparture
{
    /** How many times a reference collision is retried. */
    private const UNIQUE_ATTEMPTS = 3;

    public function handle(Admin $admin, Journey $journey, string|Carbon $departureDate, ?string $notes = null): JourneyDeparture
    {
        if (! $admin->can('create', JourneyDeparture::class)) {
            throw JourneyDepartureException::unauthorized();
        }

        // A draft journey has no agreed description or price for a customer
        // to have agreed to, so there is nothing to run a departure of. The
        // same rule the booking action holds an administrator to.
        if ($journey->status !== ContentStatus::Published) {
            throw JourneyBookingException::journeyNotBookable();
        }

        $date = $departureDate instanceof Carbon
            ? $departureDate->copy()->startOfDay()
            : Carbon::parse($departureDate)->startOfDay();

        if ($date->toDateString() < JourneyBusinessDate::today()->toDateString()) {
            throw JourneyDepartureException::dateInPast();
        }

        $departure = $this->createWithUniqueReference([
            'status' => JourneyDepartureStatus::Planned,
            'journey_id' => $journey->getKey(),
            'departure_date' => $date->toDateString(),
            'notes' => $notes,
            'created_by_admin_id' => $admin->getKey(),
            'updated_by_admin_id' => $admin->getKey(),
        ]);

        activity('journeys')
            ->performedOn($departure)
            ->causedBy($admin)
            ->withProperties([
                'reference' => $departure->reference,
                'journey_id' => $journey->getKey(),
                'departure_date' => $departure->departure_date->toDateString(),
            ])
            ->log('journey_departure.created');

        return $departure;
    }

    /**
     * The unique index on `reference` is the authority on uniqueness: a
     * concurrent request can generate the same value between the
     * generator's check and this insert, so the database's refusal is
     * answered with a fresh value rather than escaping as a 500.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function createWithUniqueReference(array $attributes): JourneyDeparture
    {
        for ($attempt = 1; $attempt <= self::UNIQUE_ATTEMPTS; $attempt++) {
            try {
                $departure = new JourneyDeparture;
                // forceFill, not create(): the reference, the status and
                // every cost column are kept out of $fillable precisely so a
                // request payload can never set them.
                $departure->forceFill([
                    ...$attributes,
                    'reference' => JourneyDepartureReference::generate(),
                ])->save();

                return $departure;
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === self::UNIQUE_ATTEMPTS) {
                    throw $exception;
                }
            }
        }

        throw new \LogicException('Could not allocate a journey departure reference.');
    }
}
