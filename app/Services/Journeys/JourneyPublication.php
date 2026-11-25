<?php

namespace App\Services\Journeys;

use App\Models\Journey;
use App\Support\Localization\PublicLocales;
use App\Support\Pricing\Egp;
use Illuminate\Validation\ValidationException;

class JourneyPublication
{
    /** @return list<string> */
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
        if (app(JourneyCostPricing::class)->bookableSizes($journey) === []) {
            $missing[] = __('journey_setup.costs');
        }
        foreach (array_merge($journey->operating_cost_items ?? [], $journey->expense_components ?? [], $journey->booking_options ?? []) as $component) {
            if (($component['enabled'] ?? false) && Egp::parse($component['cost_egp'] ?? null) === null) {
                // By the name the owner gave it, as the pricing preview says
                // it. The stable key is identity and has never been on their
                // screen; telling them `item_7f3a9c` has no cost names a row
                // they cannot find.
                $missing[] = __('journey_setup.cost').': '.($component['label'][app()->getLocale()] ?? $component['label']['en'] ?? __('journey_setup.unnamed_expense'));
            }
        }

        return array_merge($missing, $this->commercialBlockers($journey));
    }

    /** Requirements that must also hold when quoting an already published journey. */
    public function commercialBlockers(Journey $journey): array
    {
        $missing = [];
        $policy = $journey->activity_policy ?? [];
        if (($policy['required'] ?? false) || $journey->slug === 'luxor-balloon-tour-from-hurghada') {
            foreach (['eligibility', 'weather', 'cancellation', 'behavior', 'approved'] as $field) {
                if (empty($policy[$field])) {
                    $missing[] = __('journey_setup.activity_required').": $field";
                }
            }
            $balloonLines = ($policy['behavior'] ?? null) === 'mandatory' ? array_merge($journey->operating_cost_items ?? [], $journey->expense_components ?? []) : ($journey->booking_options ?? []);
            if ($journey->slug === 'luxor-balloon-tour-from-hurghada' && ! collect($balloonLines)->contains(fn (array $line): bool => ($line['key'] ?? '') === 'balloon' && ($line['enabled'] ?? false) && Egp::parse($line['cost_egp'] ?? null) !== null)) {
                $missing[] = __('journey_setup.balloon_cost');
            }
        }
        if ($journey->slug === 'cairo-day-trip-from-hurghada'
            && (! $journey->option_required || collect($journey->booking_options ?? [])->filter(fn (array $option): bool => in_array($option['key'] ?? null, ['gem', 'tahrir'], true) && ($option['enabled'] ?? false) && Egp::parse($option['cost_egp'] ?? null) !== null)->count() !== 2)) {
            $missing[] = __('journey_setup.museum_choices');
        }

        if (($policy['unavailable'] ?? false) === true) {
            $missing[] = __('journey_setup.weather_unavailable');
        }

        return $missing;
    }

    /** SQL availability predicate used by the bounded catalogue price query. */
    public static function commercialSql(): string
    {
        $text = static fn (string $key): string => "JSON_UNQUOTE(JSON_EXTRACT(activity_policy, '$.$key'))";
        $requirements = [];
        foreach (['eligibility', 'weather', 'cancellation', 'behavior'] as $key) {
            $requirements[] = 'COALESCE('.$text($key).", '') <> ''";
        }
        $requirements[] = $text('approved')." = 'true'";
        $policy = implode(' AND ', $requirements);
        $museum = "(SELECT COUNT(*) FROM JSON_TABLE(COALESCE(booking_options, JSON_ARRAY()), '$[*]' COLUMNS (code VARCHAR(64) PATH '$.key', enabled INT PATH '$.enabled', cost DECIMAL(15,2) PATH '$.cost_egp')) AS museums WHERE code IN ('gem', 'tahrir') AND enabled = 1 AND cost IS NOT NULL) = 2";
        $balloonSource = 'CASE WHEN '.$text('behavior')." = 'mandatory' THEN JSON_MERGE_PRESERVE(COALESCE(operating_cost_items, JSON_ARRAY()), COALESCE(expense_components, JSON_ARRAY())) ELSE booking_options END";
        $balloon = "EXISTS (SELECT 1 FROM JSON_TABLE(COALESCE($balloonSource, JSON_ARRAY()), '$[*]' COLUMNS (code VARCHAR(64) PATH '$.key', enabled INT PATH '$.enabled', cost DECIMAL(15,2) PATH '$.cost_egp')) AS balloons WHERE code = 'balloon' AND enabled = 1 AND cost IS NOT NULL)";

        return 'COALESCE('.$text('unavailable').", 'false') <> 'true'"
            .' AND ((COALESCE('.$text('required').", 'false') <> 'true' AND slug <> 'luxor-balloon-tour-from-hurghada') OR ($policy))"
            ." AND (slug <> 'luxor-balloon-tour-from-hurghada' OR ($balloon))"
            ." AND (slug <> 'cairo-day-trip-from-hurghada' OR (option_required = 1 AND $museum))";
    }

    public function assertReady(Journey $journey): void
    {
        $missing = $this->blockers($journey);
        if ($missing !== []) {
            throw ValidationException::withMessages(['data.status' => __('journey_setup.publication_blocked').': '.implode('، ', $missing)]);
        }
    }
}
