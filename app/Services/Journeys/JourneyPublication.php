<?php

namespace App\Services\Journeys;

use App\Models\Journey;
use App\Support\Localization\PublicLocales;
use App\Support\Pricing\Egp;
use Illuminate\Validation\ValidationException;

/**
 * What a journey must have before the public may see it, and what must still
 * hold every time one is quoted.
 *
 * Every requirement here is a requirement of the general business model, and
 * none of them can be satisfied or escaped by what a particular journey is
 * called. A balloon flight, a museum choice and a desert lunch are rows an
 * administrator configured; the application knows that a journey has
 * expenses, a vehicle, a markup and — where one applies — a restricted
 * activity governed by an approved policy. It does not know which journey is
 * which, and nothing is published or refused on the strength of a slug.
 *
 * The split between the two methods is deliberate. blockers() is everything
 * publication needs, content and media included. commercialBlockers() is the
 * subset that must ALSO hold at quote time, because an already published
 * journey whose policy was withdrawn or whose restricted activity was
 * removed must stop being sold without waiting for somebody to unpublish it.
 */
class JourneyPublication
{
    /**
     * Everything still missing before this journey may be published, named
     * in the administrator's own words.
     *
     * @return list<string>
     */
    public function blockers(Journey $journey): array
    {
        $missing = [];
        foreach (PublicLocales::all() as $locale) {
            foreach (['title', 'short_description', 'overview', 'duration_label', 'image_alt', 'meta_title', 'meta_description'] as $field) {
                if (blank($journey->getTranslation($field, $locale, false))) {
                    $missing[] = "$field ($locale)";
                }
            }
        }
        if ($journey->destination_id === null) {
            $missing[] = __('journey_setup.destination');
        }
        if (! $journey->hasMedia('cover')) {
            $missing[] = __('journey_setup.cover');
        }
        if ($journey->itineraryStops()->count() < 2) {
            $missing[] = __('journey_setup.itinerary');
        }
        foreach ($journey->itineraryStops()->get() as $stop) {
            foreach (PublicLocales::all() as $locale) {
                if (blank($stop->getTranslation('title', $locale, false))) {
                    $missing[] = __('journey_setup.itinerary')." ($locale)";
                }
            }
        }

        // At least one party size this journey can legitimately be sold to.
        // Not every vehicle category: a journey priced for a microbus but
        // not a minibus is a normal, sellable journey, and demanding all
        // three would make the larger vehicle a publication requirement
        // nobody has agreed a price for.
        if (app(JourneyCostPricing::class)->bookableSizes($journey) === []) {
            $missing[] = __('journey_setup.costs');
        }

        $extras = app(JourneyExtras::class);

        foreach ([...$extras->mandatoryItems($journey), ...$extras->optionalItems($journey)] as $component) {
            if (($component['enabled'] ?? false) && Egp::parse($component['cost_egp'] ?? null) === null) {
                // By the name the owner gave it, as the pricing preview says
                // it. The stable key is identity and has never been on their
                // screen; telling them `item_7f3a9c` has no cost names a row
                // they cannot find.
                $missing[] = __('journey_setup.cost').': '.self::itemName($component);
            }
        }

        return array_merge($missing, $this->commercialBlockers($journey));
    }

    /**
     * Requirements that must also hold when quoting an already published
     * journey.
     *
     * @return list<string>
     */
    public function commercialBlockers(Journey $journey): array
    {
        $missing = [];
        $policy = $journey->activity_policy ?? [];

        // The operator has paused the activity — weather, a closure, a
        // supplier. Nothing is unpublished; it simply stops being quoted.
        if (($policy['unavailable'] ?? false) === true) {
            $missing[] = __('journey_setup.weather_unavailable');
        }

        // A journey whose activity needs an approved policy may not be sold
        // until that policy is complete and the owner has approved it.
        // Driven entirely by the administrator's own toggle: there is no
        // journey the application decides this about on its behalf.
        if (($policy['required'] ?? false) === true) {
            foreach (['eligibility', 'weather', 'cancellation', 'behavior', 'approved'] as $field) {
                if (empty($policy[$field])) {
                    $missing[] = __('journey_setup.activity_required').": $field";
                }
            }

            // The policy restricts an activity, so there has to be one, it
            // has to be enabled, and it has to be priced. Which row it is
            // comes from the policy's own `item_key` — never from the
            // journey's identity, and never from a name an administrator
            // might translate or correct.
            if (! app(JourneyExtras::class)->isActivityOfferable($journey)) {
                $missing[] = __('journey_setup.activity_item_missing');
            }
        }

        return $missing;
    }

    /**
     * The same predicate in SQL, for the bounded catalogue price query.
     *
     * A second implementation of one rule, which is a cost: it is here only
     * because the catalogue prices and sorts every published journey in the
     * database rather than in PHP. JourneyFlexiblePricingTest holds the two
     * to the same answers, so a change to one that is not made to the other
     * fails rather than quietly serving a different catalogue.
     */
    public static function commercialSql(): string
    {
        $text = static fn (string $key): string => "JSON_UNQUOTE(JSON_EXTRACT(activity_policy, '$.$key'))";

        $requirements = [];
        foreach (['eligibility', 'weather', 'cancellation', 'behavior'] as $key) {
            $requirements[] = 'COALESCE('.$text($key).", '') <> ''";
        }
        $requirements[] = $text('approved')." = 'true'";
        $policy = implode(' AND ', $requirements);

        // The list the governed activity must be in, chosen by the policy's
        // own behavior — exactly as JourneyExtras::activityItem() chooses it.
        $source = 'CASE WHEN '.$text('behavior')." = 'optional' THEN booking_options"
            .' ELSE COALESCE(operating_cost_items, JSON_ARRAY()) END';

        $columns = "COLUMNS (code VARCHAR(64) PATH '$.key', enabled INT PATH '$.enabled',"
            ." cost DECIMAL(15,2) PATH '$.cost_egp' NULL ON EMPTY,"
            ." sale DECIMAL(15,2) PATH '$.selling_price_usd' NULL ON EMPTY)";

        $activity = "EXISTS (SELECT 1 FROM JSON_TABLE(COALESCE($source, JSON_ARRAY()), '$[*]' $columns) AS activity"
            .' WHERE code = '.$text('item_key').' AND enabled = 1 AND cost IS NOT NULL'
            .' AND ('.$text('behavior')." <> 'optional' OR sale IS NOT NULL))";

        return 'COALESCE('.$text('unavailable').", 'false') <> 'true'"
            .' AND (COALESCE('.$text('required').", 'false') <> 'true' OR ($policy AND $activity))";
    }

    public function assertReady(Journey $journey): void
    {
        $missing = $this->blockers($journey);
        if ($missing !== []) {
            throw ValidationException::withMessages(['data.status' => __('journey_setup.publication_blocked').': '.implode('، ', $missing)]);
        }
    }

    /** An expense row's name in the current locale, however little it has. */
    private static function itemName(array $component): string
    {
        return $component['label'][app()->getLocale()]
            ?? $component['label']['en']
            ?? __('journey_setup.unnamed_expense');
    }
}
