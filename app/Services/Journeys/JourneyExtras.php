<?php

namespace App\Services\Journeys;

use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Journey;
use App\Support\Pricing\Egp;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Additive expenses; existing vehicle, guide, permit and meal costs stay authoritative. */
class JourneyExtras
{
    public const BASES = ['per_traveler', 'per_adult', 'per_child', 'per_booking', 'per_departure'];

    public function validate(Journey $journey): void
    {
        Validator::make(['activity_policy' => $journey->activity_policy], [
            'activity_policy' => ['nullable', 'array'],
            'activity_policy.minimum_age' => ['nullable', 'integer', 'between:0,120'],
            'activity_policy.behavior' => ['nullable', 'in:mandatory,optional'],
            'activity_policy.approved' => ['sometimes', 'boolean'],
            'activity_policy.unavailable' => ['sometimes', 'boolean'],
        ])->validate();
        foreach (['expense_components', 'booking_options'] as $attribute) {
            Validator::make([$attribute => $journey->$attribute], [
                $attribute => ['nullable', 'array', 'max:30'],
                "$attribute.*.key" => ['required', 'string', 'alpha_dash', 'max:64', 'distinct'],
                "$attribute.*.label.en" => ['required', 'string', 'max:255'],
                "$attribute.*.basis" => ['required', Rule::in(self::BASES)],
                "$attribute.*.cost_egp" => ['nullable', 'numeric', 'min:0', 'max:9999999', 'decimal:0,2'],
                "$attribute.*.enabled" => ['required', 'boolean'],
            ])->validate();
        }
    }

    /** @return list<array<string, mixed>> */
    public function lines(Journey $journey, int $travelers, int $adults, int $children, ?string $selection = null, bool $indicative = false): array
    {
        $lines = [];
        foreach ($journey->expense_components ?? [] as $component) {
            if ($component['enabled'] ?? false) {
                $lines[] = $this->line($component, $travelers, $adults, $children);
            }
        }
        $options = array_values(array_filter($journey->booking_options ?? [], fn (array $option): bool => (bool) ($option['enabled'] ?? false)));
        $selected = null;
        foreach ($options as $option) {
            if ($selection === ($option['key'] ?? null)) {
                $selected = $option;
            }
        }
        if ($indicative && $journey->option_required && $options !== []) {
            foreach ($options as $option) {
                if (Egp::parse($option['cost_egp'] ?? null) === null) {
                    continue;
                }
                $line = $this->line($option, $travelers, $adults, $children);
                if ($selected === null || bccomp($line['total_egp'], $this->line($selected, $travelers, $adults, $children)['total_egp'], 2) < 0) {
                    $selected = $option;
                }
            }
        }
        if (($selection !== null || $journey->option_required) && $selected === null) {
            throw JourneyBookingException::journeyPricingNotConfigured(['selected_option']);
        }
        if ($selected !== null) {
            $lines[] = [...$this->line($selected, $travelers, $adults, $children), 'selected_option' => true];
        }

        return $lines;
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

    /** Cost-free public choices. */
    public function publicOptions(Journey $journey): array
    {
        return array_values(array_map(fn (array $option): array => [
            'key' => $option['key'],
            'label' => $option['label'][app()->getLocale()] ?? $option['label']['en'] ?? $option['key'],
            'available' => Egp::parse($option['cost_egp'] ?? null) !== null,
        ], array_filter($journey->booking_options ?? [], fn (array $option): bool => (bool) ($option['enabled'] ?? false))));
    }

    /** SQL counterpart for an all-adult indicative party; bounded JSON arrays, no PHP catalogue scan. */
    public static function indicativeSql(int $size): string
    {
        $columns = "COLUMNS (enabled INT PATH '$.enabled', basis VARCHAR(32) PATH '$.basis', cost DECIMAL(15,2) PATH '$.cost_egp' NULL ON EMPTY)";
        $quantity = "CASE basis WHEN 'per_traveler' THEN $size WHEN 'per_adult' THEN $size WHEN 'per_child' THEN 0 ELSE 1 END";
        $components = "(SELECT IF(COUNT(*) = COUNT(cost), COALESCE(SUM(cost * ($quantity)), 0), NULL) FROM JSON_TABLE(COALESCE(expense_components, JSON_ARRAY()), '$[*]' $columns) AS expenses WHERE enabled = 1)";
        $options = "CASE WHEN option_required = 1 THEN (SELECT MIN(cost * ($quantity)) FROM JSON_TABLE(COALESCE(booking_options, JSON_ARRAY()), '$[*]' $columns) AS choices WHERE enabled = 1) ELSE 0 END";

        return "($components + $options)";
    }
}
