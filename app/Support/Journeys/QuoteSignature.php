<?php

namespace App\Support\Journeys;

use App\DTOs\Journeys\JourneyPriceQuote;
use App\Models\Journey;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

/**
 * Proof of which quote a customer was actually looking at when they pressed
 * submit.
 *
 * The problem it solves. The backend has always recalculated the price at
 * submission and ignored whatever the browser sent, which stops tampering
 * but not surprise: if a cost or the exchange rate changed while the form
 * was open, the customer would be booked at a figure they never saw. Both
 * halves matter — never trust their number, and never charge them a number
 * they did not agree to.
 *
 * How it works. The quote endpoint returns an encrypted token carrying the
 * party, the date, the type and the figures it just calculated. At
 * submission the backend recalculates from scratch, opens the token and
 * compares. Agreement means the customer saw today's price and the booking
 * proceeds at the RECALCULATED figure, never at the token's. Disagreement,
 * or a token older than the configured window, means the booking is refused
 * and the fresh quote is handed back for them to review.
 *
 * The token is encrypted with the application key rather than merely signed,
 * so it is opaque as well as tamper-evident, and it is stateless: there is
 * no quote table, because a quote reserves nothing — there is no departure
 * inventory to hold.
 *
 * A token is never the authority on price. It can only cause a refusal.
 */
final class QuoteSignature
{
    /**
     * Everything that must not have changed between seeing a price and
     * accepting it, in a fixed order so the fingerprint is stable.
     *
     * @param  list<array{age?: int|null, date_of_birth?: string|null}>  $children
     */
    public static function issue(Journey $journey, JourneyPriceQuote $quote, array $children): string
    {
        return Crypt::encryptString((string) json_encode([
            'v' => 1,
            'fingerprint' => self::fingerprint($journey, $quote, $children),
            'issued_at' => now()->getTimestamp(),
        ]));
    }

    /**
     * Whether this token describes the quote just recalculated, and is still
     * young enough to be acted on.
     *
     * A malformed or undecryptable token is treated exactly like a stale
     * one: the customer is shown the current price and asked to accept it.
     * There is nothing to be gained by telling a caller which of the two it
     * was.
     *
     * @param  list<array{age?: int|null, date_of_birth?: string|null}>  $children
     */
    public static function matches(string $token, Journey $journey, JourneyPriceQuote $fresh, array $children): bool
    {
        try {
            $payload = json_decode(Crypt::decryptString($token), associative: true);
        } catch (DecryptException) {
            return false;
        }

        if (! is_array($payload) || ($payload['v'] ?? null) !== 1) {
            return false;
        }

        $issuedAt = $payload['issued_at'] ?? null;

        if (! is_int($issuedAt)) {
            return false;
        }

        $ttlMinutes = (int) config('journeys.quote_ttl_minutes', 30);

        // A token from the future is as untrustworthy as an expired one.
        if (Carbon::createFromTimestamp($issuedAt)->addMinutes($ttlMinutes)->isPast()
            || $issuedAt > now()->addMinute()->getTimestamp()) {
            return false;
        }

        return hash_equals(
            self::fingerprint($journey, $fresh, $children),
            (string) ($payload['fingerprint'] ?? ''),
        );
    }

    /**
     * A canonical string of the facts that make this quote the one the
     * customer accepted: which journey, which date, which type, who was in
     * the party, and the two figures they were shown.
     *
     * The children are normalised and sorted, because the same party sent in
     * a different order is the same party and should not look like a changed
     * one.
     *
     * @param  list<array{age?: int|null, date_of_birth?: string|null}>  $children
     */
    private static function fingerprint(Journey $journey, JourneyPriceQuote $quote, array $children): string
    {
        $party = array_map(
            fn (array $child): string => ($child['date_of_birth'] ?? '').'|'.($child['age'] ?? ''),
            $children,
        );
        foreach ($quote->toSnapshot()['category_counts'] ?? [] as $band => $quantity) {
            $party[] = $band.'|'.$quantity;
        }
        sort($party);

        return hash('sha256', (string) json_encode(self::canonical([
            'journey' => $journey->getKey(),
            'date' => $quote->pricedForDate,
            'type' => $quote->bookingType?->value,
            'adults' => $quote->adultsCount,
            'travelers' => $quote->travelerCount,
            'party' => $party,
            'adult_price' => $quote->baseAdultPrice,
            // Every extra, so a booking cannot add one after the quote was
            // signed, and cannot drop one it was charged for.
            'selected_options' => $quote->selectedOptionKeys(),
            'cost_model' => $quote->operating?->toSnapshot(),
            'total' => $quote->total,
        ])));
    }

    /**
     * The same facts in one key order, whatever order they arrived in.
     *
     * MySQL stores a JSON object with its keys reordered (shortest first,
     * then alphabetically), so a journey just edited in memory and the same
     * journey read back from the database produce identical cost figures in
     * differently ordered arrays. Hashing the encoded form directly would
     * make those two indistinguishable configurations fingerprint
     * differently and refuse a booking whose price had not moved by a
     * single cent. The fingerprint must depend on what the quote says, not
     * on how a storage engine chose to lay it out.
     *
     * Lists are left in their order, which carries meaning; only the keys of
     * associative arrays are sorted.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function canonical(array $value): array
    {
        foreach ($value as $key => $nested) {
            if (is_array($nested)) {
                $value[$key] = self::canonical($nested);
            }
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
