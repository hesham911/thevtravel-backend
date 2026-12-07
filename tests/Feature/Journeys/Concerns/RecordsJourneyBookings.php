<?php

namespace Tests\Feature\Journeys\Concerns;

use App\Actions\Journeys\CompleteJourneyDeparture;
use App\Actions\Journeys\RecordDepartureExpense;
use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Enums\Journeys\ActualExpenseStatus;
use App\Models\Admin;
use App\Models\Journey;
use App\Models\JourneyDeparture;
use App\Models\JourneyDepartureExpense;
use App\Models\JourneyPricingSetting;
use App\Services\Journeys\JourneyDepartureReconciliation;
use Database\Seeders\RolesPermissionsSeeder;

/**
 * Shared setup for the journey booking tests.
 *
 * The actions check authorization themselves, so every test needs a real
 * administrator holding real permissions — which means the permission
 * seeder has to have run. That, plus "a published journey with a price",
 * is all this trait provides; the scenarios and the assertions stay in each
 * test class where they can be read.
 */
trait RecordsJourneyBookings
{
    private ?Admin $journeyAdmin = null;

    private function seedPermissions(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
    }

    /**
     * An administrator holding every journey permission — the normal
     * operator in these tests.
     *
     * @param  array<int, string>|null  $permissions
     */
    private function journeyAdmin(?array $permissions = null): Admin
    {
        if ($permissions === null && $this->journeyAdmin !== null) {
            return $this->journeyAdmin;
        }

        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
        ]);

        $admin->givePermissionTo($permissions ?? [
            'journey_bookings.view',
            'journey_bookings.create',
            'journey_bookings.update',
            'journey_bookings.agree_price',
            'journey_bookings.assign_driver',
            'journey_bookings.assign_guide',
            'journey_bookings.confirm',
            'journey_bookings.complete',
            'journey_bookings.cancel',
            'journey_bookings.pay_guide',
            'journey_bookings.view_financials',
            'journey_bookings.manage_photos',
            'journey_finance.view',
            'journey_finance.record_collection',
            'journey_reviews.view',
            'journey_reviews.moderate',
            'journey_pricing.view',
            'journey_pricing.update',
            'journey_departures.view',
            'journey_departures.create',
            'journey_departures.update',
            'journey_departures.assign',
            'journey_departures.record_expenses',
            'journey_bookings.pay_driver',
            'driver_settlements.view',
            'driver_settlements.handover',
        ]);

        if ($permissions === null) {
            $this->journeyAdmin = $admin;
        }

        return $admin;
    }

    /** An administrator holding only the permissions named. */
    private function adminWith(string ...$permissions): Admin
    {
        return $this->journeyAdmin($permissions);
    }

    /**
     * A published journey, fully configured for the cost-based model with
     * the worked Luxor figures, and an exchange rate set.
     *
     * Both are needed for ANY quote: the adult price is derived from the
     * journey's operating costs at the configured rate, and a journey or a
     * rate that is missing one of them refuses to quote rather than falling
     * back to the old catalogue number. Which is the behaviour under test
     * elsewhere — see unconfiguredJourney().
     *
     * The adult prices these costs produce at 50 EGP per USD, for reference
     * in the assertions below:
     *
     *   Private  1 → $324    2 → $203    3 → $162
     *   Group    4 → $150    5 → $135    6 → $125    7 → $118    8 → $113
     *
     * `$adultPrice` writes `base_adult_price`, which is historical and sets
     * no price. It is kept so tests that assert the old column is ignored
     * have something to write to it.
     */
    private function publishedJourney(?string $adultPrice = '3200.00', string $currency = 'USD'): Journey
    {
        $this->configureExchangeRate();

        return Journey::factory()->withOperatingCosts()->create([
            'status' => ContentStatus::Published,
            'base_adult_price' => $adultPrice,
            'currency' => $currency,
        ]);
    }

    /**
     * A published journey with a priced minibus, so 9–16 traveller Group
     * bookings can be quoted.
     */
    private function journeyWithMinibus(string $minibusCost = '14000.00'): Journey
    {
        $this->configureExchangeRate();

        return Journey::factory()->withOperatingCosts()->withMinibus($minibusCost)->create([
            'status' => ContentStatus::Published,
        ]);
    }

    /**
     * A published journey with NO operating costs — the state every existing
     * journey is in until somebody configures it. It cannot be quoted or
     * booked, which is the point.
     */
    private function unconfiguredJourney(): Journey
    {
        $this->configureExchangeRate();

        return Journey::factory()->create([
            'status' => ContentStatus::Published,
            'base_adult_price' => '3200.00',
            'currency' => 'USD',
        ]);
    }

    /**
     * Sets the one exchange rate. Null clears it, which is how "no rate
     * configured" is tested — quoting must refuse rather than assume 50.
     */
    /**
     * Record one itemised actual expense on a departure.
     *
     * There is deliberately no vehicle or driver line to record here: those
     * are ONE agreed EGP fee on the departure, and a second place to record
     * the van is how the same money gets subtracted twice.
     *
     * Pass a null amount with a status of Pending to express the honest
     * "nobody has established this yet", which is what keeps a realised
     * total unknown instead of reporting a profit nobody has made.
     *
     * @param  array<string, mixed>  $extra
     */
    /**
     * Answers every applicable expense this departure has no figure against
     * yet with "not incurred".
     *
     * A departure's actual cost is incomplete while any expense its journey
     * budgets for has neither an amount nor an explicit answer — which is
     * the correction being tested elsewhere, and which otherwise leaves
     * every fixture's realised total null. A test that is about something
     * else says here, once, that nothing further was spent.
     *
     * Only the budgeted lines nobody has opened. An expense already
     * recorded, and an unplanned one, are left exactly as the test left
     * them.
     *
     * @param  array<string, mixed>  $extra
     */
    private function confirmNothingFurtherWasIncurred(JourneyDeparture $departure, array $extra = []): void
    {
        $reconciliation = app(JourneyDepartureReconciliation::class);

        foreach ($reconciliation->unresolved($departure->fresh()) as $line) {
            if ($line['source'] !== JourneyDepartureReconciliation::SOURCE_EXPENSE
                || ! $line['planned']
                || $line['expense_id'] !== null) {
                continue;
            }

            $this->recordDepartureExpense($departure->fresh(), $line['label'], null, [
                'item_key' => $line['key'],
                'status' => ActualExpenseStatus::NotIncurred,
                ...$extra,
            ]);
        }
    }

    private function recordDepartureExpense(
        JourneyDeparture $departure,
        string $label,
        ?string $amountEgp,
        array $extra = [],
    ): JourneyDepartureExpense {
        return app(RecordDepartureExpense::class)->handle(
            $departure,
            $this->journeyAdmin(),
            array_merge([
                'label' => $label,
                'status' => $amountEgp === null ? ActualExpenseStatus::Pending : ActualExpenseStatus::Incurred,
                'amount_egp' => $amountEgp,
            ], $extra),
        );
    }

    private function configureExchangeRate(?string $egpPerUsd = '50.0000'): void
    {
        JourneyPricingSetting::current()->forceFill(['egp_per_usd' => $egpPerUsd])->save();
    }

    /**
     * Close an operation the way the business closes one: on the day it ran.
     *
     * A departure is booked weeks ahead and completed when it comes back, so
     * these tests create one in the future and then let the date arrive. The
     * clock is moved rather than the date faked, because completion freezes
     * `completed_at`, the reporting rate and the driver's earning, and the
     * month those land in is the month the settlement guard reads.
     *
     * Going through one helper rather than calling the action at twenty-odd
     * call sites also means the rule that a future departure cannot be
     * completed is stated in exactly one place in the suite.
     */
    private function completeDeparture(JourneyDeparture $departure, ?Admin $admin = null): JourneyDeparture
    {
        $date = $departure->departure_date;

        if ($date !== null && $date->isAfter(today())) {
            $this->travelTo($date->copy()->setTimeFrom(now()));
        }

        return app(CompleteJourneyDeparture::class)->handle(
            $admin ?? $this->journeyAdmin(),
            $departure->fresh(),
        );
    }
}
