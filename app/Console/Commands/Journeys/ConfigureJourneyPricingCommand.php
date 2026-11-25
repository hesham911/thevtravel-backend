<?php

namespace App\Console\Commands\Journeys;

use App\Models\Journey;
use App\Models\JourneyPricingSetting;
use App\Services\Journeys\JourneyCostPricing;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use Illuminate\Console\Command;

use function Laravel\Prompts\table;

/**
 * Writes a journey's operating costs — the one safe way to configure a
 * journey's pricing from the command line.
 *
 * Why a command rather than a seeder. A seeder runs as part of `db:seed` and
 * would eventually run against a database somebody did not intend it to.
 * This takes the slug as a required argument, so it can only ever touch the
 * journey that was named, and it says what it changed.
 *
 * Three safety properties, each deliberate:
 *
 * 1. It never overwrites a configured value. A column that already holds a
 *    cost is left exactly as it is and reported as skipped. Re-running the
 *    command is therefore a no-op, which is what makes it safe to put in a
 *    runbook. `--force` is the only way past that, and it names every value
 *    it replaces.
 *
 * 2. It writes nothing else. No status, no title, no media, no translation
 *    and no booking is touched, and no existing booking is re-priced —
 *    every booking carries its own frozen snapshot.
 *
 * 3. It will not invent an exchange rate. If none is configured it says so
 *    and the preview is omitted, because a preview at a guessed rate is
 *    worse than no preview.
 *
 * The default figures are the worked Luxor example: 2 500 EGP of permits and
 * 500 EGP of lunch per traveller, a 6 000 EGP private car, a 9 000 EGP
 * microbus, a 3 000 EGP guide, 35% Private and 25% Group markup. The minibus
 * is left unpriced on purpose — no minibus has been quoted, so a 9 to 16
 * traveller booking is refused rather than costed from the microbus.
 */
class ConfigureJourneyPricingCommand extends Command
{
    protected $signature = 'journeys:configure-pricing
        {slug : The slug of the journey to configure}
        {--permit=2500.00 : Attraction permits per traveller, EGP}
        {--meal=500.00 : Lunch per traveller, EGP}
        {--private-vehicle=6000.00 : Private car and driver per booking, EGP}
        {--microbus=9000.00 : Microbus and driver per departure, EGP}
        {--minibus= : Minibus and driver per departure, EGP (left unset by default)}
        {--guide=3000.00 : Tour guide per departure, EGP}
        {--private-markup=35.00 : Private markup percentage}
        {--group-markup=25.00 : Group markup percentage}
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
