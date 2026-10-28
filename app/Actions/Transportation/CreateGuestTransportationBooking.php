<?php

namespace App\Actions\Transportation;

use App\Enums\Transportation\TransportationBookingStatus;
use App\Enums\Transportation\TripType;
use App\Models\TransportationBooking;
use App\Support\Transportation\BookingReference;
use App\Support\Transportation\CustomerPhone;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * Takes a guest's request for a car and records it as a pending booking.
 *
 * The only way a booking is ever created. Everything it writes is either
 * supplied by the guest or fixed by this module: the reference, the pending
 * status. No price, no driver, no administrative note and no lifecycle
 * timestamp is set here, and the array this action is given is read key by
 * key rather than spread into the model, so an administrative field in a
 * public payload cannot reach the row even by accident.
 *
 * @phpstan-type GuestBookingData array{
 *     full_name: string,
 *     phone_country_code: string,
 *     phone_number: string,
 *     email?: string|null,
 *     notes?: string|null,
 *     pickup_location: string,
 *     pickup_latitude?: float|null,
 *     pickup_longitude?: float|null,
 *     dropoff_location: string,
 *     dropoff_latitude?: float|null,
 *     dropoff_longitude?: float|null,
 *     address_details?: string|null,
 *     pickup_at: string,
 *     trip_type: string,
 *     return_at?: string|null,
 *     return_dropoff_location?: string|null,
 *     driver_waiting_requested?: bool|null,
 *     estimated_waiting_minutes?: int|null,
 *     adults_count: int,
 *     children_count?: int|null,
 *     young_children_count?: int|null,
 *     luggage_count?: int|null,
 * }
 */
class CreateGuestTransportationBooking
{
    /** How many times a reference collision is retried before giving up. */
    private const REFERENCE_ATTEMPTS = 3;

    /** @param  GuestBookingData  $data */
    public function handle(array $data): TransportationBooking
    {
        $tripType = TripType::from($data['trip_type']);
        $phone = CustomerPhone::make($data['phone_country_code'], $data['phone_number']);
        $isReturn = $tripType->isReturn();
        $waitingRequested = (bool) ($data['driver_waiting_requested'] ?? false);

        $attributes = [
            'status' => TransportationBookingStatus::Pending,

            'customer_full_name' => $data['full_name'],
            'customer_phone_country_code' => $phone->countryCode,
            'customer_phone_number' => $phone->nationalNumber,
            'customer_phone_e164' => $phone->e164,
            'customer_email' => $data['email'] ?? null,
            'customer_notes' => $data['notes'] ?? null,

            'pickup_location' => $data['pickup_location'],
            // The precise point, where the guest placed one. The address
            // text stays authoritative — a guest who typed an address rather
            // than dropping a pin has no coordinates, and the picker clears
            // them the moment the text is edited by hand, so the two can
            // never contradict each other.
            'pickup_latitude' => self::coordinate($data['pickup_latitude'] ?? null),
            'pickup_longitude' => self::coordinate($data['pickup_longitude'] ?? null),
            'dropoff_location' => $data['dropoff_location'],
            'dropoff_latitude' => self::coordinate($data['dropoff_latitude'] ?? null),
            'dropoff_longitude' => self::coordinate($data['dropoff_longitude'] ?? null),
            'address_details' => $data['address_details'] ?? null,
            'pickup_at' => self::instant($data['pickup_at']),
            'trip_type' => $tripType,
            // A one-way trip carries no return leg at all. The request
            // already rejects these fields on a one-way booking; dropping
            // them here as well means no future caller can store a return
            // time on a trip that has no return.
            'return_at' => $isReturn ? self::instant($data['return_at'] ?? null) : null,
            'return_dropoff_location' => $isReturn ? ($data['return_dropoff_location'] ?? null) : null,
            'driver_waiting_requested' => $waitingRequested,
            'estimated_waiting_minutes' => $waitingRequested ? ($data['estimated_waiting_minutes'] ?? null) : null,

            // The three traveller categories are the contiguous age bands
            // in App\Enums\Transportation\TravelerCategory: over 12, 5 to
            // 12, and under 5. Nobody is counted twice, and none of these
            // numbers takes part in a price.
            'adults_count' => $data['adults_count'],
            'children_count' => $data['children_count'] ?? 0,
            'young_children_count' => $data['young_children_count'] ?? 0,
            'luggage_count' => $data['luggage_count'] ?? null,
        ];

        $booking = $this->createWithUniqueReference($attributes);

        activity('transportation')
            ->performedOn($booking)
            ->withProperties([
                'reference' => $booking->reference,
                'trip_type' => $booking->trip_type->value,
                'pickup_at' => $booking->pickup_at->toDateTimeString(),
            ])
            ->log('transportation_booking.submitted');

        return $booking;
    }

    /**
     * A coordinate, or null.
     *
     * A blank string is null rather than 0.0: a form that submits an empty
     * field means "no pin", and the Gulf of Guinea is not where anyone is
     * being collected from.
     */
    private static function coordinate(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * Reads a submitted date and time as the moment it names.
     *
     * A browser form that serializes a local time sends its offset
     * ("…T09:30:00+02:00"), and Eloquent's datetime cast stores the
     * wall-clock digits while labelling them with the application's
     * timezone — so an offset booking would land two hours late with
     * nothing to show for it. Converting here keeps the instant and leaves
     * an offset-free string, which is already in application time,
     * untouched.
     */
    private static function instant(mixed $value): ?CarbonInterface
    {
        if (blank($value)) {
            return null;
        }

        return Carbon::parse($value)->setTimezone(config('app.timezone'));
    }

    /**
     * The unique index on `reference` is the one authority on uniqueness: a
     * concurrent request can generate the same reference between the
     * generator's check and this insert, so the database's refusal is
     * answered with a fresh reference rather than escaping as a 500.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function createWithUniqueReference(array $attributes): TransportationBooking
    {
        for ($attempt = 1; $attempt <= self::REFERENCE_ATTEMPTS; $attempt++) {
            try {
                $booking = new TransportationBooking;
                // forceFill, not create(): `reference` and `status` are
                // administrative columns kept out of $fillable precisely so a
                // request payload can never set them, and this action is the
                // one place allowed to write them.
                $booking->forceFill([
                    ...$attributes,
                    'reference' => BookingReference::generate(),
                ])->save();

                return $booking;
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === self::REFERENCE_ATTEMPTS) {
                    throw $exception;
                }
            }
        }

        // Unreachable: the loop either returns or rethrows on its last pass.
        throw new \LogicException('Could not allocate a booking reference.');
    }
}
