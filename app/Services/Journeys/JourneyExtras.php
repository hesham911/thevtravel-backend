<?php

namespace App\Services\Journeys;

use App\Enums\Journeys\JourneyBookingType;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Journey;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Additive expenses; existing vehicle, guide, permit and meal costs stay authoritative. */
class JourneyExtras
{
    public const BASES = ['per_traveler', 'per_adult', 'per_child', 'per_booking', 'per_departure'];

    /**
     * The bases a mandatory operating cost is charged on.
     *
     * The adult and child bases are deliberately absent: an operating cost
     * that only some of the party incurs is an age-priced extra, and
     * entering one as mandatory would charge it to the whole departure.
     *
     * @var list<string>
     */
    public const OPERATING_BASES = ['per_traveler', 'per_booking', 'per_departure'];

    /**
     * The attributes whose items carry a stable key.
     *
     * @var list<string>
     */
    private const KEYED_ATTRIBUTES = ['operating_cost_items', 'expense_components', 'booking_options'];

    /** What the owner calls the two kinds of expense on the pricing form. */
    public const MANDATORY = 'mandatory';

    public const OPTIONAL = 'optional';

    /**
     * The three stored lists as one list for the owner to edit, each row
     * saying which kind it is.
     *
     * The split between mandatory expenses and customer choices is a real
     * one — a choice is only charged when it is chosen — but it is a
     * property of an expense, not a reason to make the owner keep two
     * lists and decide which screen a cost belongs on.
     *
     * @param  array<string, mixed>  $attributes  the journey's stored values
     * @return list<array<string, mixed>>
     */
    public function editorRows(array $attributes): array
    {
        $rows = [];

        foreach ([...($attributes['operating_cost_items'] ?? []), ...($attributes['expense_components'] ?? [])] as $item) {
            $rows[] = [...$item, 'kind' => self::MANDATORY];
        }

        foreach ($attributes['booking_options'] ?? [] as $option) {
            $rows[] = [...$option, 'kind' => self::OPTIONAL];
        }

        return $rows;
    }

    /**
     * The owner's one list, back as the three the rest of the system reads.
     *
     * `expense_components` is emptied rather than kept in step: its rows are
     * mandatory expenses and are returned as such, and leaving a copy behind
     * would charge every one of them twice.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{operating_cost_items: list<array<string, mixed>>, expense_components: list<array<string, mixed>>, booking_options: list<array<string, mixed>>}
     */
    public function fromEditorRows(array $rows): array
    {
        $mandatory = [];
        $optional = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $kind = $row['kind'] ?? self::MANDATORY;
            unset($row['kind']);

            if ($kind === self::OPTIONAL) {
                $optional[] = $row;

                continue;
            }

            // A selling charge belongs to a customer choice. Carried on a
            // mandatory expense it would be a price nothing ever charges.
            unset($row['selling_price_usd']);
            $mandatory[] = $row;
        }

        return [
            'operating_cost_items' => $mandatory,
            'expense_components' => [],
            'booking_options' => $optional,
        ];
    }

    /**
     * Put the owner's pricing configuration into the shape the rest of the
     * system reads it in, without changing anything they decided.
     */
    public function normalizeConfiguration(Journey $journey): void
    {
        $this->assignMissingKeys($journey);
        $this->normalizeAmounts($journey);
        $this->normalizePassengerMarkups($journey);
    }

    /**
     * Store every amount as a two-decimal string, whatever typed it.
     *
     * A numeric form field hands over 2500 and 0.1 as an integer and a
     * float; the whole pricing path is BCMath on decimal strings, and a
     * float that reached the JSON column would carry its binary
     * approximation into every price derived from it. Anything that is not a
     * usable amount is left untouched for validate() to refuse by name.
     *
     * Blank translations are dropped here for the same reason.
     */
    private function normalizeAmounts(Journey $journey): void
    {
        foreach (self::KEYED_ATTRIBUTES as $attribute) {
            $items = $journey->$attribute;

            if (! is_array($items) || $items === []) {
                continue;
            }

            foreach ($items as $index => $item) {
                if (! is_array($item)) {
                    continue;
                }

                // A language the owner never filled in is absent, not an
                // empty one: the fallback to English is what a blank is
                // for, and a stored null would be a translation that is
                // there and says nothing.
                if (isset($item['label']) && is_array($item['label'])) {
                    $items[$index]['label'] = array_filter($item['label'], fn (mixed $name): bool => filled($name));
                }

                foreach (['cost_egp' => Egp::class, 'selling_price_usd' => Money::class] as $field => $currency) {
                    $amount = $item[$field] ?? null;

                    if ($amount === null || ! is_numeric($amount) || $amount < 0) {
                        continue;
                    }

                    $items[$index][$field] = $currency::parse($amount);
                }
            }

            $journey->$attribute = $items;
        }
    }

    /**
     * Keep the traveller counts the owner priced, as two-decimal strings.
     *
     * A blank percentage and an absent one mean the same thing — this count
     * is not configured and cannot be quoted — and storing the first as a
     * null would leave the saved configuration listing counts it does not
     * actually price.
     */
    private function normalizePassengerMarkups(Journey $journey): void
    {
        if (! is_array($journey->passenger_markups)) {
            return;
        }

        $markups = [];

        foreach ($journey->passenger_markups as $count => $markup) {
            if ($markup === null || $markup === '') {
                continue;
            }

            $markups[$count] = is_numeric($markup) && $markup >= 0 ? Money::parse($markup) : $markup;
        }

        $journey->passenger_markups = $markups;
    }

    /**
     * Give every item that has no stable key one, and leave every existing
     * key exactly as it is.
     *
     * The key is identity: booking snapshots, departure costing and the
     * publication checks all name a cost by it. The owner therefore never
     * types one and never sees one — a cost added on the pricing form
     * arrives here with a name and no key, and gets an opaque one that no
     * later rename can disturb.
     */
    public function assignMissingKeys(Journey $journey): void
    {
        foreach (self::KEYED_ATTRIBUTES as $attribute) {
            $items = $journey->$attribute;

            if (! is_array($items) || $items === []) {
                continue;
            }

            $taken = array_values(array_filter(array_map(
                fn (mixed $item): mixed => is_array($item) ? ($item['key'] ?? null) : null,
                $items,
            ), fn (mixed $key): bool => is_string($key) && $key !== ''));

            foreach ($items as $index => $item) {
                if (! is_array($item) || (isset($item['key']) && is_string($item['key']) && $item['key'] !== '')) {
                    continue;
                }

                do {
                    $key = 'item_'.Str::lower(Str::random(12));
                } while (in_array($key, $taken, true));

                $taken[] = $key;
                $items[$index]['key'] = $key;
            }

            $journey->$attribute = $items;
        }
    }

    public function validate(Journey $journey): void
    {
        Validator::make(['activity_policy' => $journey->activity_policy], [
            'activity_policy' => ['nullable', 'array'],
            'activity_policy.minimum_age' => ['nullable', 'integer', 'between:0,120'],
            'activity_policy.behavior' => ['nullable', 'in:mandatory,optional'],
            'activity_policy.approved' => ['sometimes', 'boolean'],
            'activity_policy.unavailable' => ['sometimes', 'boolean'],
        ])->validate();
        Validator::make(['passenger_markups' => $journey->passenger_markups], [
            'passenger_markups' => ['nullable', 'array'],
            'passenger_markups.*' => ['nullable', 'numeric', 'min:0', 'max:9999', 'decimal:0,2'],
        ])->after(function ($validator) use ($journey): void {
            foreach (array_keys($journey->passenger_markups ?? []) as $count) {
                if (! ctype_digit((string) $count) || (int) $count < 1 || (int) $count > (int) config('journeys.party.group_max')) {
                    $validator->errors()->add('passenger_markups', 'Unsupported passenger count.');
                }
            }
        })->validate();
        foreach (['operating_cost_items', 'expense_components', 'booking_options'] as $attribute) {
            Validator::make([$attribute => $journey->$attribute], [
                $attribute => ['nullable', 'array', 'max:30'],
                "$attribute.*.key" => ['required', 'string', 'alpha_dash', 'max:64', 'distinct'],
                "$attribute.*.label.en" => ['required', 'string', 'max:255'],
                "$attribute.*.basis" => ['required', Rule::in(self::BASES)],
                "$attribute.*.cost_egp" => ['nullable', 'numeric', 'min:0', 'max:9999999', 'decimal:0,2'],
                "$attribute.*.applicability" => ['sometimes', Rule::in(['private', 'group', 'both'])],
                "$attribute.*.selling_price_usd" => ['nullable', 'numeric', 'min:0', 'max:9999999', 'decimal:0,2'],
                "$attribute.*.enabled" => ['required', 'boolean'],
            ])->validate();
        }
        $keys = [];
        foreach (array_merge($journey->operating_cost_items ?? [], $journey->expense_components ?? [], $journey->booking_options ?? []) as $item) {
            if (! ($item['enabled'] ?? false)) {
                continue;
            }
            if (in_array($item['key'], $keys, true)) {
                throw ValidationException::withMessages(['operating_cost_items' => 'An enabled cost code may only be configured once.']);
            }
            $keys[] = $item['key'];
        }
    }

    /**
     * The expense lines a party of this size incurs: every applicable
     * mandatory cost, plus each optional extra the customer actually chose.
     *
     * Any number of extras may be chosen, and none is the normal case. An
     * extra nobody picked contributes neither its cost nor its charge, which
     * is the whole difference between an extra and a mandatory expense.
     *
     * @param  list<string>|string|null  $selection  the keys the customer chose
     * @return list<array<string, mixed>>
     */
    public function lines(Journey $journey, int $travelers, int $adults, int $children, array|string|null $selection = null, bool $indicative = false): array
    {
        $lines = [];
        $type = JourneyBookingType::defaultFor($travelers)->value;
        foreach (array_merge($journey->operating_cost_items ?? [], $journey->expense_components ?? []) as $component) {
            if (($component['enabled'] ?? false) && in_array($component['applicability'] ?? 'both', ['both', $type], true)) {
                $lines[] = $this->line($component, $travelers, $adults, $children);
            }
        }
        $options = array_values(array_filter($journey->booking_options ?? [], fn (array $option): bool => (bool) ($option['enabled'] ?? false) && in_array($option['applicability'] ?? 'both', ['both', JourneyBookingType::defaultFor($travelers)->value], true)));
        $chosen = self::selectionKeys($selection);
        if ($indicative) {
            if ($journey->option_required && ! collect($options)->contains(fn (array $option): bool => Egp::parse($option['cost_egp'] ?? null) !== null && Money::parse($option['selling_price_usd'] ?? null) !== null)) {
                throw JourneyBookingException::journeyPricingNotConfigured(['selected_options']);
            }

            return $lines;
        }
        if ($journey->option_required && $chosen === []) {
            throw JourneyBookingException::journeyPricingNotConfigured(['selected_options']);
        }
        $offered = array_column($options, null, 'key');

        foreach ($chosen as $key) {
            // A key nobody offers is refused rather than ignored: the
            // customer was shown something, and silently dropping it would
            // charge them for a trip they did not ask for.
            if (! isset($offered[$key])) {
                throw JourneyBookingException::journeyPricingNotConfigured(['selected_options']);
            }
        }

        // Stored order, not the order they were ticked in: two identical
        // selections must produce byte-identical snapshots and signatures.
        foreach ($options as $option) {
            if (! in_array($option['key'] ?? null, $chosen, true)) {
                continue;
            }
            if (Money::parse($option['selling_price_usd'] ?? null) === null) {
                throw JourneyBookingException::journeyPricingNotConfigured(['selected_options.selling_price_usd']);
            }
            $lines[] = [...$this->line($option, $travelers, $adults, $children), 'selected_option' => true];
        }

        return $lines;
    }

    /**
     * The chosen extra keys, however the caller holds them.
     *
     * A single string is still accepted: bookings taken before extras could
     * be combined recorded one key, and a re-quote of one of those reads the
     * snapshot it was sold with.
     *
     * @param  list<string>|string|null  $selection
     * @return list<string>
     */
    public static function selectionKeys(array|string|null $selection): array
    {
        $keys = is_array($selection) ? $selection : [$selection];

        return array_values(array_unique(array_filter(
            array_map(fn (mixed $key): string => is_scalar($key) ? (string) $key : '', $keys),
            fn (string $key): bool => $key !== '',
        )));
    }

    /** @return array<string, mixed> */
    private function line(array $component, int $travelers, int $adults, int $children): array
    {
        $cost = Egp::parse($component['cost_egp'] ?? null);
        if ($cost === null || ! in_array($component['basis'] ?? null, self::BASES, true)) {
            throw JourneyBookingException::journeyPricingNotConfigured([$component['key'] ?? 'expense']);
        }
        $quantity = match ($component['basis']) {
            'per_traveler' => $travelers,
            'per_adult' => $adults,
            'per_child' => $children,
            default => 1,
        };

        return [...$component, 'quantity' => $quantity, 'total_egp' => Egp::times($cost, $quantity)];
    }

    /**
     * The extras a customer may add, in their own language and currency.
     *
     * The EGP cost the operation pays is deliberately absent, and the only
     * amount here is the selling charge the owner set. `basis` says whether
     * that charge is per traveller or once for the booking, so a booking
     * form can show the arithmetic without performing it: the authoritative
     * total still comes from the quote endpoint.
     *
     * @return list<array<string, mixed>>
     */
    public function publicOptions(Journey $journey): array
    {
        return array_values(array_map(fn (array $option): array => [
            'key' => $option['key'],
            'label' => $option['label'][app()->getLocale()] ?? $option['label']['en'] ?? $option['key'],
            'available' => Egp::parse($option['cost_egp'] ?? null) !== null && Money::parse($option['selling_price_usd'] ?? null) !== null,
            'price' => Money::parse($option['selling_price_usd'] ?? null),
            'currency' => Money::CURRENCY,
            // Only two of the five stored bases can apply to a customer
            // extra, and the public contract says so in those terms rather
            // than exporting the internal vocabulary.
            'basis' => ($option['basis'] ?? null) === 'per_traveler' ? 'per_traveler' : 'per_booking',
        ], array_filter($journey->booking_options ?? [], fn (array $option): bool => (bool) ($option['enabled'] ?? false))));
    }

    /** SQL counterpart for applicable mandatory items and required choices. */
    public static function indicativeSql(int $size): string
    {
        $type = JourneyBookingType::defaultFor($size)->value;
        $columns = "COLUMNS (enabled INT PATH '$.enabled', basis VARCHAR(32) PATH '$.basis', applicability VARCHAR(16) PATH '$.applicability' NULL ON EMPTY, cost DECIMAL(15,2) PATH '$.cost_egp' NULL ON EMPTY)";
        $quantity = "CASE basis WHEN 'per_traveler' THEN $size WHEN 'per_adult' THEN $size WHEN 'per_child' THEN 0 ELSE 1 END";
        $sum = static fn (string $attribute): string => "(SELECT IF(COUNT(*) = COUNT(cost), COALESCE(SUM(cost * ($quantity)), 0), NULL) FROM JSON_TABLE(COALESCE($attribute, JSON_ARRAY()), '$[*]' $columns) AS expenses WHERE enabled = 1 AND COALESCE(applicability, 'both') IN ('both', '$type'))";
        $components = $sum('expense_components');
        $operating = $sum('operating_cost_items');
        $optionsReady = "(option_required = 0 OR EXISTS (SELECT 1 FROM JSON_TABLE(COALESCE(booking_options, JSON_ARRAY()), '$[*]' COLUMNS (enabled INT PATH '$.enabled', cost DECIMAL(15,2) PATH '$.cost_egp', sale DECIMAL(15,2) PATH '$.selling_price_usd', applicability VARCHAR(16) PATH '$.applicability' NULL ON EMPTY)) AS choices WHERE enabled = 1 AND cost IS NOT NULL AND sale IS NOT NULL AND COALESCE(applicability, 'both') IN ('both', '$type')))";

        return "CASE WHEN $optionsReady THEN ($components + $operating) ELSE NULL END";
    }
}
