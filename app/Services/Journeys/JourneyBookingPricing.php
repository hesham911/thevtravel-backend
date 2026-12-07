<?php

namespace App\Services\Journeys;

use App\DTOs\Journeys\JourneyPriceQuote;
use App\Enums\AgeBand;
use App\Enums\Journeys\JourneyBookingType;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyBookingChild;
use App\Support\Pricing\AgeBandPricing;
use App\Support\Transportation\Money;
use Illuminate\Support\Carbon;

/**
 * What a journey costs for a given party on a given date.
 *
 * The one place a journey booking's price is calculated. A price that
 * arrives from a browser is never trusted and never stored: the frontend may
 * show a quote, and this service is what the stored figures come from.
 *
 * Where the adult price comes from
 * --------------------------------
 * It is no longer a number typed into the catalogue. JourneyCostPricing
 * derives it from what the day actually costs — vehicle, guide, permits and
 * lunches, in EGP — plus the journey's markup, converted at the one
 * configured exchange rate. This service takes that adult price and applies
 * the age policy to the party, which is the division of labour that matters:
 *
 *   JourneyCostPricing   what the day costs, and what one adult must pay
 *   AgeBandPricing       what a traveller of a given age pays of that
 *   this service         the party, the lines, and the total
 *
 * `base_adult_price` on the journey row is no longer read for a price. It is
 * left in place because 24 historical bookings record the figure they were
 * sold at, and nothing recalculates those.
 *
 * The age bands themselves are not restated here — they are policy and live
 * in AgeBandPricing, which the catalogue already prices journeys with, so
 * the booking and the journey page can never disagree about what a child
 * pays. The approved policy is unchanged by the new cost model: adults pay
 * the full adult price, five to twelve half of it, under-fives nothing. The
 * cost side counts every traveller in full regardless, which is where the
 * discount actually comes from.
 *
 * Booking type is given, never inferred
 * -------------------------------------
 * Private and Group are different promises about the vehicle, so a caller
 * states which one the customer chose and a party that does not suit it is
 * refused rather than reclassified. A type is only defaulted where there is
 * no choice to respect — an indicative catalogue figure, or a booking made
 * before the choice existed.
 *
 * Age on the journey date
 * -----------------------
 * A child's price depends on how old they are when they travel, which is not
 * necessarily how old they are when the form is sent. Two inputs are
 * accepted and the difference is recorded rather than smoothed over:
 *
 *   date_of_birth   the age on the travel date is computed exactly.
 *   age             taken as the child's age ON THE TRAVEL DATE. The public
 *                   API asks for it in those words, because an age by itself
 *                   carries no birthday and cannot be aged forward without
 *                   inventing one.
 *
 * Every amount is a decimal string. Nothing here uses floats.
 *
 * Every customer-facing amount is USD. The operation books, collects, pays
 * and settles in one selling currency — the same convention the
 * transportation module already works to (see Money). Operating costs are
 * EGP, live only on the cost side, and never reach a public payload.
 */
class JourneyBookingPricing
{
    /**
     * The one currency the business sells in. Recorded on every quote so a
     * stored amount says what it is, never so that two of them can differ.
     */
    public const CURRENCY = Money::CURRENCY;

    public function __construct(private readonly JourneyCostPricing $costPricing) {}

    /**
     * @param  array<int|string, array{age?: int|null, date_of_birth?: string|null}>  $children
     * @param  JourneyBookingType|null  $bookingType  what the customer chose;
     *                                                defaulted from the party
     *                                                size only when nobody
     *                                                has chosen
     * @param  list<string>|string|null  $selectedOptions  the optional extras
     *                                                     the customer ticked
     *
     * @throws JourneyBookingException when the party does not suit the type,
     *                                 or the journey is not priced for it
     */
    public function quote(
        Journey $journey,
        string|Carbon $travelDate,
        int $adultsCount,
        array $children = [],
        ?JourneyBookingType $bookingType = null,
        array|string|null $selectedOptions = null,
        ?int $childrenCount = null,
        ?int $youngChildrenCount = null,
    ): JourneyPriceQuote {
        $date = $travelDate instanceof Carbon ? $travelDate->copy() : Carbon::parse($travelDate);
        $children = array_values($children);
        $usesCounts = $childrenCount !== null || $youngChildrenCount !== null;
        $childrenCount ??= 0;
        $youngChildrenCount ??= 0;
        if ($usesCounts && ($children !== [] || $childrenCount < 0 || $youngChildrenCount < 0)) {
            throw JourneyBookingException::journeyPricingNotConfigured(['party']);
        }
        if ($adultsCount < 1) {
            throw JourneyBookingException::journeyPricingNotConfigured(['adults_count']);
        }
        $chosenExtras = JourneyExtras::selectionKeys($selectedOptions);

        // The approved age limit, applied to the party that is actually
        // subject to it: everybody when the restricted activity is included
        // in the price, and only the parties who chose it when it is an
        // extra. Which extra that is comes from the policy's own `item_key`
        // — never from a literal expense name, which protected exactly one
        // seeded journey and no journey an administrator created.
        $minimumAge = $journey->activity_policy['minimum_age'] ?? null;
        if ($minimumAge !== null && $minimumAge !== ''
            && app(JourneyExtras::class)->activityRestrictsParty($journey, $chosenExtras)) {
            if ($usesCounts && (($childrenCount > 0 && (int) $minimumAge > 5)
                || ($youngChildrenCount > 0 && (int) $minimumAge > 0))) {
                throw JourneyBookingException::journeyPricingNotConfigured(['activity_minimum_age']);
            }
            foreach ($children as $child) {
                if ($this->resolveAge($child, $date)[0] < (int) $minimumAge) {
                    throw JourneyBookingException::journeyPricingNotConfigured(['activity_minimum_age']);
                }
            }
        }

        // Every traveller counts toward the party, infants included: they
        // occupy a seat in the van and a permit is bought for them. What
        // they are CHARGED is the age policy's business, below.
        $travelerCount = $adultsCount + ($usesCounts ? $childrenCount + $youngChildrenCount : count($children));
        $bookingType ??= JourneyBookingType::defaultFor($travelerCount);

        if (! $bookingType->acceptsRequest($travelerCount)) {
            throw JourneyBookingException::partySizeOutOfRange($bookingType, $travelerCount);
        }

        // A catalogue row that holds its selling price in another currency is
        // refused outright, exactly as before. Quoting it would hand the
        // customer that number with a dollar sign in front of it, which is
        // not a conversion — it is a different price.
        $storedCurrency = strtoupper((string) ($journey->currency ?: self::CURRENCY));

        if ($storedCurrency !== self::CURRENCY) {
            throw JourneyBookingException::journeyPriceNotInUsd($storedCurrency);
        }

        // Throws when the party does not suit the type, when the journey is
        // missing a cost this size needs, or when no exchange rate is
        // configured. Deliberately not caught: a journey that cannot be
        // priced is not quoted at its stale catalogue number and not quoted
        // at zero.
        if ($travelerCount > JourneyCostPricing::AUTO_PRICED_MAX_PARTY) {
            $commercial = app(JourneyPublication::class)->commercialBlockers($journey);
            if ($commercial !== []) {
                throw JourneyBookingException::journeyPricingNotConfigured($commercial);
            }
            app(JourneyExtras::class)->lines($journey, $travelerCount, $adultsCount, $childrenCount, $chosenExtras);
            $operating = null;
        } else {
            $operating = $this->costPricing->price($journey, $bookingType, $travelerCount, $chosenExtras, $adultsCount + count(array_filter($children, fn (array $child): bool => $this->resolveAge($child, $date)[0] > 12)), $usesCounts ? $childrenCount : count(array_filter($children, fn (array $child): bool => ($age = $this->resolveAge($child, $date)[0]) >= 5 && $age <= 12)), false);
        }
        $basePrice = $operating?->adultPriceUsd;

        $adultUnitPrice = AgeBandPricing::priceForBand($basePrice, AgeBand::Adult);
        $lines = [];
        $childRows = [];

        if ($adultsCount > 0) {
            $lines[] = [
                'band' => AgeBand::Adult->value,
                'quantity' => $adultsCount,
                'unit_price' => $adultUnitPrice,
                'amount' => $adultUnitPrice === null
                    ? null
                    : Money::of(bcmul($adultUnitPrice, (string) $adultsCount, Money::SCALE)),
            ];
        }

        foreach ($children as $position => $child) {
            [$age, $source, $dateOfBirth] = $this->resolveAge($child, $date);
            $band = AgeBandPricing::bandForAge($age);
            $price = AgeBandPricing::priceForBand($basePrice, $band);

            $childRows[] = [
                'age' => $age,
                'date_of_birth' => $dateOfBirth,
                'age_source' => $source,
                'age_band' => $band->value,
                'price_amount' => $price,
                'position' => $position,
            ];

            $lines[] = [
                'band' => $band->value,
                'age' => $age,
                'age_source' => $source,
                'quantity' => 1,
                'unit_price' => $price,
                'amount' => $price,
            ];
        }

        if ($usesCounts) {
            foreach ([AgeBand::Child->value => $childrenCount, AgeBand::Infant->value => $youngChildrenCount] as $band => $quantity) {
                if ($quantity === 0) {
                    continue;
                }
                $price = AgeBandPricing::priceForBand($basePrice, AgeBand::from($band));
                $lines[] = [
                    'band' => $band,
                    'age_source' => 'category_count',
                    'quantity' => $quantity,
                    'unit_price' => $price,
                    'amount' => $price === null ? null : Money::of(bcmul($price, (string) $quantity, Money::SCALE)),
                ];
            }
        }

        foreach ($operating?->extraLines ?? [] as $extra) {
            if (! ($extra['selected_option'] ?? false)) {
                continue;
            }
            $quantities = $extra['basis'] === 'per_traveler'
                ? [AgeBand::Adult->value => $adultsCount + collect($childRows)->where('age_band', AgeBand::Adult->value)->count(), AgeBand::Child->value => $usesCounts ? $childrenCount : collect($childRows)->where('age_band', AgeBand::Child->value)->count(), AgeBand::Infant->value => $usesCounts ? $youngChildrenCount : collect($childRows)->where('age_band', AgeBand::Infant->value)->count()]
                : ['booking' => $extra['quantity']];
            foreach ($quantities as $band => $quantity) {
                if ($quantity < 1) {
                    continue;
                }
                $unit = $band === 'booking' ? Money::of($extra['selling_price_usd']) : AgeBandPricing::priceForBand($extra['selling_price_usd'], AgeBand::from($band));
                $lines[] = [
                    'band' => 'extra',
                    'age_band' => $band,
                    'key' => $extra['key'],
                    'label' => $extra['label'][app()->getLocale()] ?? $extra['label']['en'],
                    'quantity' => $quantity,
                    'unit_price' => $unit,
                    'amount' => Money::of(bcmul($unit, (string) $quantity, Money::SCALE)),
                ];
            }
        }

        return new JourneyPriceQuote(
            total: $this->total($basePrice, $lines),
            currency: self::CURRENCY,
            baseAdultPrice: AgeBandPricing::format($basePrice),
            pricedForDate: $date->toDateString(),
            adultsCount: $adultsCount,
            lines: $lines,
            policy: AgeBandPricing::pricedBands($basePrice),
            children: $childRows,
            bookingType: $bookingType,
            travelerCount: $travelerCount,
            operating: $operating,
            requestedExtras: $chosenExtras,
        );
    }

    /**
     * The quote a booking would get today for the date it now carries —
     * what the dashboard shows beside the original when an administrator has
     * moved the travel date. The children's recorded ages are reused; a
     * child whose birth date is known is re-aged for the new date, and a
     * child whose age was merely stated keeps the age they were booked with,
     * because nothing in the record says when their birthday falls.
     *
     * The booking's own recorded type is reused rather than re-derived. A
     * booking sold as Group stays Group even if an administrator has since
     * reduced it to three travellers; what to do about that is a decision
     * somebody makes explicitly, not something a re-quote settles quietly.
     */
    public function requote(JourneyBooking $booking): JourneyPriceQuote
    {
        $children = $booking->children->map(fn (JourneyBookingChild $child): array => [
            'age' => $child->age,
            'date_of_birth' => $child->date_of_birth?->toDateString(),
        ])->all();

        return $this->quote(
            $booking->journey,
            $booking->travel_date,
            $booking->adults_count,
            $children,
            $booking->booking_type,
            // The extras the booking was sold with, from its own snapshot.
            // Older bookings recorded a single key under the singular name.
            $booking->original_price_breakdown['selected_options']
                ?? $booking->original_price_breakdown['selected_option']
                ?? null,
            $booking->original_price_breakdown['category_counts']['children'] ?? null,
            $booking->original_price_breakdown['category_counts']['young_children'] ?? null,
        );
    }

    /**
     * The same as requote(), but null instead of a refusal when the journey
     * can no longer be priced — a cost was removed, the rate was cleared, or
     * the booking's party no longer suits its type.
     *
     * For read-only screens that show today's figure beside the stored one.
     * A screen that cannot show a comparison says so; it does not fail, and
     * it certainly does not rewrite the stored figure.
     */
    public function tryRequote(JourneyBooking $booking): ?JourneyPriceQuote
    {
        try {
            return $this->requote($booking);
        } catch (JourneyBookingException) {
            return null;
        }
    }

    /**
     * The total of the priced lines, or null when there is no adult price to
     * derive them from: a journey nobody has priced is not a free journey,
     * and summing nulls into 0.00 would say it is.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function total(int|float|string|null $basePrice, array $lines): ?string
    {
        if (AgeBandPricing::format($basePrice) === null) {
            return null;
        }

        $total = Money::ZERO;

        foreach ($lines as $line) {
            $total = Money::add($total, $line['amount']);
        }

        return $total;
    }

    /**
     * A child's age on the travel date, and where that age came from.
     *
     * @param  array{age?: int|null, date_of_birth?: string|null}  $child
     * @return array{0: int, 1: string, 2: string|null}
     */
    private function resolveAge(array $child, Carbon $travelDate): array
    {
        $dateOfBirth = $child['date_of_birth'] ?? null;

        if (filled($dateOfBirth)) {
            $birth = Carbon::parse($dateOfBirth)->startOfDay();
            // Completed years on the travel date: Carbon returns a fractional
            // difference, and a child is their age until the birthday, not
            // from the halfway point of the year.
            $years = (int) floor($birth->diffInYears($travelDate->copy()->startOfDay(), absolute: false));

            return [max(0, $years), JourneyBookingChild::AGE_FROM_DATE_OF_BIRTH, $birth->toDateString()];
        }

        return [(int) ($child['age'] ?? 0), JourneyBookingChild::AGE_STATED, null];
    }
}
