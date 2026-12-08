<?php

namespace App\Actions\Journeys;

use App\DTOs\Journeys\JourneyPriceQuote;
use App\Enums\ContentStatus;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Admin;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyBookingChild;
use App\Services\Journeys\JourneyBookingPricing;
use App\Support\Journeys\JourneyBookingReference;
use App\Support\Journeys\JourneyBusinessDate;
use App\Support\Journeys\QuoteSignature;
use App\Support\Journeys\ReviewToken;
use App\Support\Transportation\CustomerPhone;
use App\Support\Transportation\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Records a request for a journey — the only way a journey booking is ever
 * created, whether a guest sent it or an administrator typed it in.
 *
 * One path on purpose. An administrator entering a booking for a customer
 * who phoned gets the same pricing, the same validation and the same
 * immutable snapshot as the website's own form; a second, looser path is
 * how two sets of numbers start to disagree. `source` records which door
 * the request came through and changes nothing else.
 *
 * What this action writes is either supplied by the customer or fixed by
 * this module: the reference, the review token, the pending status and the
 * price the backend itself calculated. No agreed price, no driver, no guide
 * and no lifecycle timestamp is set here, and the array is read key by key
 * rather than spread into the model, so an administrative field in a public
 * payload cannot reach the row even by accident.
 *
 * The price it stores is the backend's own. A figure that arrives from a
 * browser is ignored entirely — it is never read, so it can never be
 * stored — and the snapshot it writes is never recalculated afterwards.
 *
 * @phpstan-type JourneyBookingData array{
 *     journey_id: int,
 *     full_name: string,
 *     phone_country_code: string,
 *     phone_number: string,
 *     email?: string|null,
 *     notes?: string|null,
 *     travel_date: string,
 *     adults_count: int,
 *     children_count?: int,
 *     young_children_count?: int,
 *     booking_type?: string|JourneyBookingType|null,
 *     children?: array<int|string, array{age?: int|null, date_of_birth?: string|null}>,
 *     quote_token?: string|null,
 *     admin_notes?: string|null,
 * }
 */
class CreateJourneyBooking
{
    /** How many times a reference or token collision is retried. */
    private const UNIQUE_ATTEMPTS = 3;

    public function __construct(private readonly JourneyBookingPricing $pricing) {}

    /**
     * @param  JourneyBookingData  $data
     * @param  Admin|null  $admin  the administrator entering it, when this is
     *                             not a guest's own request
     */
    public function handle(array $data, ?Admin $admin = null): JourneyBooking
    {
        $journey = Journey::query()->findOrFail($data['journey_id']);

        // A journey that is not published is not on sale. An administrator
        // is held to this too: a draft journey has no agreed description or
        // price for a customer to have agreed to.
        if ($journey->status !== ContentStatus::Published) {
            throw JourneyBookingException::journeyNotBookable();
        }

        $travelDate = Carbon::parse($data['travel_date'])->startOfDay();

        // Any future date is acceptable: there is no departure inventory and
        // no capacity to check against. Only the past is refused.
        if ($travelDate->toDateString() < JourneyBusinessDate::today()->toDateString()) {
            throw JourneyBookingException::travelDateInPast();
        }

        $phone = CustomerPhone::make($data['phone_country_code'], $data['phone_number']);
        $children = array_values($data['children'] ?? []);
        $adultsCount = (int) $data['adults_count'];

        // What the customer chose, never inferred from the party size. A
        // booking with no stated type can only come from an older caller,
        // and defaulting is confined to that case.
        $stated = $data['booking_type'] ?? null;

        $bookingType = $stated instanceof JourneyBookingType
            ? $stated
            : JourneyBookingType::tryFrom(is_string($stated) ? $stated : '')
                ?? JourneyBookingType::defaultFor($adultsCount + (isset($data['children_count']) || isset($data['young_children_count'])
                    ? (int) ($data['children_count'] ?? 0) + (int) ($data['young_children_count'] ?? 0)
                    : count($children)));

        // Recalculated from scratch, every time. This throws when the party
        // does not suit the type, when the journey is missing an operating
        // cost for this size, or when no exchange rate is configured — none
        // of which is quoted around.
        $quote = $this->pricing->quote($journey, $travelDate, $adultsCount, $children, $bookingType, $data['selected_options'] ?? $data['selected_option'] ?? null, isset($data['children_count']) ? (int) $data['children_count'] : null, isset($data['young_children_count']) ? (int) $data['young_children_count'] : null);

        // A guest's booking must carry the quote they were actually looking
        // at. The figure stored is this recalculation, not the token's; the
        // token only establishes that the two agree, so a cost or rate that
        // moved while the form was open sends them back to review the new
        // price instead of booking them at one they never saw.
        //
        // An administrator typing in a phone booking has no token and is
        // reading the price off this same calculation as they type.
        if ($admin === null && ! $quote->isPriceOnRequest() && ! $this->customerSawThisQuote($data, $journey, $quote, $children)) {
            throw JourneyBookingException::quoteNoLongerValid();
        }

        $attributes = [
            'status' => JourneyBookingStatus::Pending,
            'source' => $admin === null ? JourneyBooking::SOURCE_PUBLIC : JourneyBooking::SOURCE_ADMIN,
            'journey_id' => $journey->getKey(),

            'customer_full_name' => $data['full_name'],
            'customer_phone_country_code' => $phone->countryCode,
            'customer_phone_number' => $phone->nationalNumber,
            'customer_phone_e164' => $phone->e164,
            'customer_email' => $data['email'] ?? null,
            'customer_notes' => $data['notes'] ?? null,

            'requested_travel_date' => $travelDate->toDateString(),
            'travel_date' => $travelDate->toDateString(),
            'adults_count' => $adultsCount,
            'children_count' => $quote->travelerCount - $adultsCount,

            // What was sold, stored as sold. The traveller count is frozen
            // here rather than derived later, because it is what the vehicle
            // and every cost line were calculated from.
            'booking_type' => $quote->bookingType,
            'vehicle_category' => $quote->vehicle(),

            'original_price_amount' => $quote->total,
            'original_base_adult_price' => $quote->baseAdultPrice,
            'original_priced_for_date' => $quote->pricedForDate,
            'original_price_breakdown' => $quote->toSnapshot(),

            // ── Why the price is what it is ─────────────────────────────
            // The rate, the markup and the operating cost that were in
            // force. Written once; this is what makes "a rate change
            // affects new quotes only" a property of the row rather than a
            // promise about the code.
            'pricing_model_version' => $quote->operating?->modelVersion(),
            'egp_per_usd_used' => $quote->operating?->egpPerUsd,
            'markup_percentage_used' => $quote->operating?->markupPercentage,
            'operating_cost_egp' => $quote->operating?->totalCostEgp,
            'operating_cost_usd' => $quote->operating?->totalCostUsd,
            // Always USD. The column records what the amounts beside it are,
            // never a choice: the business books, collects and settles in
            // one currency (see Money).
            'currency' => Money::CURRENCY,

            // An administrator's own note about the call they took. Never
            // present in a public payload: the request class does not allow
            // the key through.
            'admin_notes' => $admin === null ? null : ($data['admin_notes'] ?? null),
            'created_by_admin_id' => $admin?->getKey(),
        ];

        $booking = DB::transaction(function () use ($attributes, $quote): JourneyBooking {
            $booking = $this->createWithUniqueIdentifiers($attributes);

            foreach ($quote->children as $child) {
                JourneyBookingChild::query()->create([
                    'journey_booking_id' => $booking->getKey(),
                    ...$child,
                ]);
            }

            return $booking;
        });

        activity('journeys')
            ->performedOn($booking)
            ->causedBy($admin)
            ->withProperties([
                'reference' => $booking->reference,
                'source' => $booking->source,
                'journey_id' => $journey->getKey(),
                'travel_date' => $booking->travel_date->toDateString(),
                'adults_count' => $booking->adults_count,
                'children_count' => $booking->children_count,
                'original_price_amount' => $booking->original_price_amount,
                'currency' => $booking->currency,
                'booking_type' => $booking->booking_type?->value,
                'traveler_count' => $booking->total_travellers,
                'vehicle_category' => $booking->vehicle_category?->value,
                'egp_per_usd_used' => $booking->egp_per_usd_used,
                'markup_percentage_used' => $booking->markup_percentage_used,
                // Recorded on the trail as well as on the row: "was this
                // booking knowingly taken at a loss" is asked months later,
                // and the answer should not depend on recomputing it.
                'loss_making' => $quote->isLossMaking(),
            ])
            ->log('journey_booking.submitted');

        return $booking->load('children');
    }

    /**
     * Whether the token in the payload describes this very quote.
     *
     * Absent token, malformed token, expired token and changed price are all
     * the same answer: no. Distinguishing them would tell a caller which
     * part of the check it failed, and the remedy is identical in every
     * case — fetch the current quote and show it to the customer.
     *
     * @param  array<string, mixed>  $data
     * @param  list<array{age?: int|null, date_of_birth?: string|null}>  $children
     */
    private function customerSawThisQuote(array $data, Journey $journey, JourneyPriceQuote $quote, array $children): bool
    {
        $token = $data['quote_token'] ?? null;

        if (! is_string($token) || trim($token) === '') {
            return false;
        }

        return QuoteSignature::matches($token, $journey, $quote, $children);
    }

    /**
     * The unique indexes on `reference` and `review_token` are the authority
     * on uniqueness: a concurrent request can generate the same value
     * between the generator's check and this insert, so the database's
     * refusal is answered with fresh values rather than escaping as a 500.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function createWithUniqueIdentifiers(array $attributes): JourneyBooking
    {
        for ($attempt = 1; $attempt <= self::UNIQUE_ATTEMPTS; $attempt++) {
            try {
                $booking = new JourneyBooking;
                // forceFill, not create(): the reference, the token, the
                // status and every price column are kept out of $fillable
                // precisely so a request payload can never set them, and
                // this action is the one place allowed to write them.
                $booking->forceFill([
                    ...$attributes,
                    'reference' => JourneyBookingReference::generate(),
                    'review_token' => ReviewToken::generate(),
                ])->save();

                return $booking;
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === self::UNIQUE_ATTEMPTS) {
                    throw $exception;
                }
            }
        }

        // Unreachable: the loop either returns or rethrows on its last pass.
        throw new \LogicException('Could not allocate a journey booking reference.');
    }
}
