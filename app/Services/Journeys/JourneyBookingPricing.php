<?php

namespace App\Services\Journeys;

use App\DTOs\Journeys\JourneyPriceQuote;
use App\Enums\AgeBand;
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
 * The age bands themselves are not restated here — they are policy and live
 * in AgeBandPricing, which the catalogue already prices journeys with, so
 * the booking and the journey page can never disagree about what a child
 * pays.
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
 * Every amount is also USD. The operation books, collects, pays and settles
 * in one currency — the same convention the transportation module already
 * works to (see Money) — so there is no conversion here, no exchange rate
 * anywhere in the application, and nothing downstream has to ask what
 * currency a figure is in before adding it to another.
 */
class JourneyBookingPricing
{
    /**
     * The one currency the business books in. Recorded on every quote so a
     * stored amount says what it is, never so that two of them can differ.
     */
    public const CURRENCY = Money::CURRENCY;

    /**
     * @param  list<array{age?: int|null, date_of_birth?: string|null}>  $children
     */
    public function quote(Journey $journey, string|Carbon $travelDate, int $adultsCount, array $children = []): JourneyPriceQuote
    {
        $date = $travelDate instanceof Carbon ? $travelDate->copy() : Carbon::parse($travelDate);
        $basePrice = $journey->base_adult_price;

        // A catalogue row that holds a price in another currency is refused
        // outright. Quoting it would hand the customer that number with a
        // dollar sign in front of it, which is not a conversion — it is a
        // different price. An unpriced journey is unaffected: there is no
        // figure to misread.
        $storedCurrency = strtoupper((string) ($journey->currency ?: self::CURRENCY));

        if ($basePrice !== null && $storedCurrency !== self::CURRENCY) {
            throw JourneyBookingException::journeyPriceNotInUsd($storedCurrency);
        }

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

        foreach (array_values($children) as $position => $child) {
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

        return new JourneyPriceQuote(
            total: $this->total($basePrice, $lines),
            currency: self::CURRENCY,
            baseAdultPrice: AgeBandPricing::format($basePrice),
            pricedForDate: $date->toDateString(),
            adultsCount: $adultsCount,
            lines: $lines,
            policy: AgeBandPricing::pricedBands($basePrice),
            children: $childRows,
        );
    }

    /**
     * The quote a booking would get today for the date it now carries —
     * what the dashboard shows beside the original when an administrator has
     * moved the travel date. The children's recorded ages are reused; a
     * child whose birth date is known is re-aged for the new date, and a
     * child whose age was merely stated keeps the age they were booked with,
     * because nothing in the record says when their birthday falls.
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
        );
    }

    /**
     * The total of the priced lines, or null when the journey has no price:
     * a journey nobody has priced is not a free journey, and summing nulls
     * into 0.00 would say it is.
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
