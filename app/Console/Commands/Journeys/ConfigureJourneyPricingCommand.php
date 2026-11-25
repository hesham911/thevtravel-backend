<?php

namespace App\Console\Commands\Journeys;

use App\Models\Journey;
use App\Models\JourneyPricingSetting;
use App\Services\Journeys\JourneyCostPricing;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use Illuminate\Console\Command;

use function Laravel\Prompts\table;

/** Explicit owner inputs only; omitted values never supply a pricing policy. */
class ConfigureJourneyPricingCommand extends Command
{
    protected $signature = 'journeys:configure-pricing
        {slug : The slug of the journey to configure}
        {--permit= : Attraction permits per traveller, EGP}
        {--meal= : Lunch per traveller, EGP}
        {--private-vehicle= : Private car and driver per booking, EGP}
        {--microbus= : Microbus and driver per departure, EGP}
        {--minibus= : Minibus and driver per departure, EGP (left unset by default)}
        {--guide= : Tour guide per departure, EGP}
        {--private-markup= : Private markup percentage}
        {--group-markup= : Group markup percentage}
        {--markup=* : Exact passenger count and percentage, e.g. 2=10}
        {--force : Replace values that are already configured}
        {--dry-run : Show what would change and write nothing}';

    protected $description = "Configure one journey's operating costs for the cost-based pricing model";

    public function handle(): int
    {
        $slug = (string) $this->argument('slug');
        $journey = Journey::query()->where('slug', $slug)->first();

        if ($journey === null) {
            $this->error("No journey has the slug [{$slug}].");

            return self::FAILURE;
        }

        $proposed = [
            'permit_cost_per_traveler_egp' => $this->option('permit'),
            'meal_cost_per_traveler_egp' => $this->option('meal'),
            'private_vehicle_cost_egp' => $this->option('private-vehicle'),
            'microbus_cost_egp' => $this->option('microbus'),
            'minibus_cost_egp' => $this->option('minibus'),
            'guide_cost_egp' => $this->option('guide'),
            'private_markup_percentage' => $this->option('private-markup'),
            'group_markup_percentage' => $this->option('group-markup'),
        ];

        $changes = [];
        $rows = [];

        foreach ($proposed as $column => $value) {
            $current = Egp::parse($journey->{$column});
            $next = Egp::parse($value);

            // An option left empty means "do not set this", not "clear it":
            // the command's job is to configure, never to unconfigure.
            if ($next === null) {
                $rows[] = [$column, (string) ($current ?? '—'), '—', 'not offered'];

                continue;
            }

            if ($current !== null && ! $this->option('force')) {
                // Already configured. Left exactly as it is, which is what
                // makes a re-run a no-op.
                $rows[] = [$column, (string) $current, $next, 'kept (already set)'];

                continue;
            }

            if ($current !== null && $current === $next) {
                $rows[] = [$column, (string) $current, $next, 'unchanged'];

                continue;
            }

            $changes[$column] = $next;
            $rows[] = [$column, (string) ($current ?? '—'), $next, $current === null ? 'set' : 'REPLACED'];
        }

        $markups = $journey->passenger_markups ?? [];
        foreach (range(1, (int) config('journeys.party.group_max')) as $count) {
            $option = $count <= (int) config('journeys.party.private_max') ? 'private-markup' : 'group-markup';
            if ($this->option($option) !== null && (! isset($markups[$count]) || $this->option('force'))) {
                $markups[$count] = Egp::parse($this->option($option));
            }
        }
        foreach ($this->option('markup') as $input) {
            if (! preg_match('/^([1-9][0-9]*)=([0-9]+(?:\\.[0-9]{1,2})?)$/', $input, $match) || (int) $match[1] > (int) config('journeys.party.group_max')) {
                $this->error('Markup must be a supported passenger count and nonnegative percentage: count=percentage.');

                return self::FAILURE;
            }
            if (! isset($markups[(int) $match[1]]) || $this->option('force')) {
                $markups[(int) $match[1]] = Egp::parse($match[2]);
            }
        }
        if ($markups !== ($journey->passenger_markups ?? [])) {
            $changes['passenger_markups'] = $markups;
        }
        if ($journey->operating_cost_items !== null) {
            $items = $journey->operating_cost_items;
            foreach (['permit_cost_per_traveler_egp' => 'per_traveler', 'meal_cost_per_traveler_egp' => 'per_traveler', 'guide_cost_egp' => 'per_departure'] as $column => $basis) {
                if (! array_key_exists($column, $changes)) {
                    continue;
                }
                $found = false;
                foreach ($items as &$item) {
                    if ($item['key'] === $column) {
                        $item['cost_egp'] = $changes[$column];
                        $found = true;
                    }
                }
                unset($item);
                if (! $found) {
                    $items[] = ['key' => $column, 'label' => ['en' => $column], 'cost_egp' => $changes[$column], 'basis' => $basis, 'applicability' => 'both', 'enabled' => true];
                }
            }
            if ($items !== $journey->operating_cost_items) {
                $changes['operating_cost_items'] = $items;
            }
        }

        table(['Field', 'Current', 'Proposed', 'Action'], $rows);

        if ($changes === []) {
            $this->info('Nothing to change.');
            $this->preview($journey);

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->warn('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        // forceFill on the named columns only. Nothing else on the row is
        // read or written, and the model's own audit hook records the change
        // on the activity trail.
        $journey->forceFill($changes)->save();

        $this->info("Configured {$slug}: ".implode(', ', array_keys($changes)).'.');
        $this->line('Existing bookings are untouched — each carries its own price snapshot.');

        $this->preview($journey->fresh());

        return self::SUCCESS;
    }

    /**
     * What the journey can now be sold at, through the same service the
     * booking path uses — so the operator sees the real figures rather than
     * a restatement of the formula.
     */
    private function preview(Journey $journey): void
    {
        $rate = JourneyPricingSetting::egpPerUsd();

        if ($rate === null) {
            $this->warn(
                'No EGP per USD exchange rate is configured, so no price can be calculated yet. '
                .'Set one on the Journey Pricing Settings page; quoting is refused until then rather than a rate being assumed.'
            );

            return;
        }

        $rows = [];

        foreach (app(JourneyCostPricing::class)->previewTable($journey) as $row) {
            $rows[] = [
                (string) $row['traveler_count'],
                $row['booking_type']->value,
                $row['vehicle']->value,
                $row['price'] === null ? '—' : Egp::format($row['price']->totalCostEgp),
                $row['price'] === null ? '—' : Money::format($row['price']->adultPriceUsd),
                $row['price'] === null ? '—' : Money::format($row['price']->allAdultProfitUsd()),
                $row['price'] === null ? 'missing: '.implode(', ', $row['missing']) : '',
            ];
        }

        $this->newLine();
        $this->line("Prices at 1 USD = {$rate} EGP (all travellers charged the adult fare):");
        table(
            ['Travellers', 'Type', 'Vehicle', 'Cost EGP', 'Adult USD', 'Profit USD', 'Note'],
            $rows,
        );
    }
}
