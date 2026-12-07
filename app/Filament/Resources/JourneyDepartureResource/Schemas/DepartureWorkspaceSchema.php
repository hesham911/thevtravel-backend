<?php

namespace App\Filament\Resources\JourneyDepartureResource\Schemas;

use App\Enums\Journeys\JourneyDepartureStatus;
use App\Filament\Resources\JourneyResource;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyDepartureReconciliation;
use App\Services\Journeys\JourneyDepartureWorkspace;
use App\Support\Journeys\JourneyLabel;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * One departure, as one workspace.
 *
 * The page had every fact on it already and was still not a place to work.
 * Its sections were ordered by where the data lived rather than by what an
 * operator does: the summary, then the vehicle, then readiness, then three
 * financial sections, and every action in one row of eleven buttons at the
 * top. Answering "is this ready, who is on it, what will it cost, what did
 * it cost, and who do we still owe?" meant reading the page in five places
 * and opening a modal per expense.
 *
 * So the sections are now the questions, in the order they get asked:
 *
 *   What is going out        reference, journey, date, status, party, van
 *   Can it run              the derived readiness, and what is missing
 *   Who is driving it       the crew, their vehicle, same-day conflicts
 *   What did it cost        every applicable expense, estimated beside
 *                           actual, and ONE form that answers all of them
 *   What does it earn       revenue, budget, realised cost, both margins
 *   Who do we still owe     the two EGP obligations and their payment states
 *
 * Nothing here is authority. Every figure is read from the service that owns
 * it, through one memoised assembly per render, and every change goes
 * through a domain action behind its own permission. Readiness and the
 * financial reconciliation stay separate questions: an expense nobody can
 * know yet must not hold up preparing a departure, and a departure that is
 * ready to run is not therefore reconciled.
 */
class DepartureWorkspaceSchema
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            self::summary(),
            self::readiness(),
            self::crew(),
            self::expenses(),
            self::economics(),
            self::settlements(),
        ]);
    }

    /**
     * What is going out, in nine facts.
     *
     * The journey is its title. Its slug is underneath as help, because an
     * operator with a URL in front of them still has to be able to match it
     * up, but a slug is not what a journey is called.
     */
    private static function summary(): Section
    {
        return Section::make(__('admin.journey_departures.section_departure'))
            ->key('departure_summary')
            ->columns(4)
            ->schema([
                TextEntry::make('reference')
                    ->label(__('admin.journey_departures.field_reference'))
                    ->copyable()
                    ->weight('bold'),
                TextEntry::make('journey.title')
                    ->label(__('admin.journey_departures.field_journey'))
                    ->state(fn (JourneyDeparture $record): ?string => $record->journey === null
                        ? null
                        : JourneyLabel::for($record->journey))
                    ->helperText(fn (JourneyDeparture $record): ?string => $record->journey?->slug)
                    ->url(fn (JourneyDeparture $record): ?string => $record->journey === null
                        ? null
                        : JourneyResource::getUrl('edit', ['record' => $record->journey]))
                    ->color('primary')
                    ->placeholder('—')
                    ->columnSpan(2),
                TextEntry::make('departure_date')
                    ->label(__('admin.journey_departures.field_departure_date'))
                    ->date(),
                TextEntry::make('status')
                    ->label(__('admin.journey_departures.field_status'))
                    ->badge()
                    ->formatStateUsing(fn (JourneyDepartureStatus $state): string => $state->label())
                    ->color(fn (JourneyDepartureStatus $state): string => $state->color()),
                // Derived, and deliberately beside the status rather than
                // merged into it: one says what the operation IS, the other
                // whether it COULD run. Conflating them would be a fourth
                // copy of facts already kept in three places.
                TextEntry::make('readiness_summary')
                    ->label(__('admin.journey_departures.readiness_heading'))
                    ->state(fn (JourneyDeparture $record): string => self::readinessLabel($record))
                    ->badge()
                    ->color(fn (JourneyDeparture $record): string => self::readinessColor($record)),
                TextEntry::make('booking_total')
                    ->label(__('admin.journey_departures.field_booking_count'))
                    ->state(fn (JourneyDeparture $record): int => $record->eligibleBookings()->count()),
                TextEntry::make('passenger_count')
                    ->label(__('admin.journey_departures.field_passenger_count'))
                    ->state(fn (JourneyDeparture $record): int => $record->passengerCount()),
                TextEntry::make('vehicle_recorded')
                    ->label(__('admin.journey_departures.field_vehicle_category'))
                    ->state(fn (JourneyDeparture $record): string => $record->operationalVehicle()?->label() ?? '—')
                    ->badge()
                    ->color(fn (JourneyDeparture $record): string => $record->isVehicleUndersized() ? 'danger' : 'gray'),
                TextEntry::make('vehicle_capacity')
                    ->label(__('admin.journey_departures.field_vehicle_capacity'))
                    ->state(fn (JourneyDeparture $record): string => (string) ($record->vehicleCapacity() ?? '—')),
                TextEntry::make('review_reason')
                    ->label(__('admin.journey_departures.field_review_reason'))
                    ->color('danger')
                    ->visible(fn (JourneyDeparture $record): bool => $record->needsReview())
                    ->columnSpanFull(),
                TextEntry::make('notes')
                    ->label(__('admin.journey_departures.field_notes'))
                    ->placeholder('—')
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Whether it can physically run, and what is missing if not.
     *
     * Each gap is one thing the person reading it can go and do. Unknown
     * expenses are deliberately absent: the permits bought on the morning
     * cannot be known in advance and must not look like a reason the van
     * cannot leave.
     */
    private static function readiness(): Section
    {
        return Section::make(__('admin.journey_departures.readiness_heading'))
            ->key('departure_readiness')
            ->description(__('admin.journey_departures.readiness_description'))
            ->columns(1)
            ->visible(fn (JourneyDeparture $record): bool => self::workspace()->readinessApplies($record))
            ->schema([
                TextEntry::make('readiness')
                    ->hiddenLabel()
                    ->state(fn (JourneyDeparture $record): array|string => self::workspace()->isReady($record)
                        ? __('admin.journey_departures.readiness_ready')
                        : self::workspace()->gaps($record))
                    ->badge()
                    ->color(fn (JourneyDeparture $record): string => self::readinessColor($record))
                    ->columnSpanFull(),
            ]);
    }

    /**
     * The crew and the vehicle: who is driving it, in what, and whether
     * either of them is already somewhere else.
     *
     * The driver's own vehicle is shown beside the capacity the party needs,
     * because the two are a question an operator asks together. The same-day
     * warning is advisory and refuses nothing — a driver's day is theirs to
     * arrange, and the office may know something the table does not.
     */
    private static function crew(): Section
    {
        return Section::make(__('admin.journey_departures.section_crew'))
            ->key('departure_crew')
            ->columns(4)
            ->schema([
                TextEntry::make('driver.name')
                    ->label(__('admin.journey_departures.field_driver'))
                    ->placeholder('—'),
                TextEntry::make('driver.vehicle_summary')
                    ->label(__('admin.journey_departures.field_driver_vehicle'))
                    ->placeholder('—'),
                TextEntry::make('vehicle_required')
                    ->label(__('admin.journey_departures.field_vehicle_required'))
                    ->state(fn (JourneyDeparture $record): string => $record->requiredVehicle()?->label() ?? '—'),
                TextEntry::make('tourGuide.name')
                    ->label(__('admin.journey_departures.field_tour_guide'))
                    ->placeholder(fn (JourneyDeparture $record): string => $record->requiresGuideService()
                        ? '—'
                        : __('admin.journey_departures.guide_not_applicable')),
                TextEntry::make('driver_conflict')
                    ->hiddenLabel()
                    ->color('warning')
                    ->state(fn (JourneyDeparture $record): string => __('admin.journey_departures.driver_same_day_warning', [
                        'count' => self::workspace()->driverSameDayDepartures($record),
                    ]))
                    ->visible(fn (JourneyDeparture $record): bool => self::workspace()->driverSameDayDepartures($record) > 0)
                    ->columnSpanFull(),
                TextEntry::make('vehicle_warning')
                    ->hiddenLabel()
                    ->color('danger')
                    ->state(fn (JourneyDeparture $record): string => __('admin.journey_departures.vehicle_undersized_warning', [
                        'capacity' => (int) $record->vehicle_category?->maxCapacity(),
                        'passengers' => $record->passengerCount(),
                    ]))
                    ->visible(fn (JourneyDeparture $record): bool => $record->isVehicleUndersized())
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Every expense this departure incurs, estimated beside actual — and the
     * one form that answers all of them.
     *
     * The list is assembled from the journey's budget and the bookings on
     * board rather than from what somebody happened to enter, so an expense
     * nobody remembered is a visible gap and not an absence that quietly
     * flatters the margin. Each line names the provider where it has one and
     * the record that owns its amount.
     *
     * The form that answers them is the page's own second action — one form
     * carrying every applicable line, not one modal per line. It is in the
     * page header rather than on this section deliberately: recording what a
     * day cost is its own permission and does not require the authority to
     * read what the operation earns, so the button must not be hidden
     * behind a section that is.
     */
    private static function expenses(): Section
    {
        return Section::make(__('admin.journey_departures.reconciliation_heading'))
            ->key('departure_expenses')
            ->description(__('admin.journey_departures.reconciliation_description'))
            ->columns(3)
            ->visible(fn (): bool => (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials'))
            ->schema([
                RepeatableEntry::make('reconciliation')
                    // Visually hidden, but announced: a field NAME is read
                    // out where there is no label at all, and on an Arabic
                    // page it was read out in English.
                    ->label(__('admin.journey_departures.section_reconciliation'))
                    ->hiddenLabel()
                    ->state(fn (JourneyDeparture $record): array => self::reconciliationRows($record))
                    ->table([
                        RepeatableEntry\TableColumn::make(__('admin.journey_departure_expenses.field_label')),
                        RepeatableEntry\TableColumn::make(__('admin.journey_departures.reconciliation_estimated')),
                        RepeatableEntry\TableColumn::make(__('admin.journey_departures.reconciliation_actual')),
                        RepeatableEntry\TableColumn::make(__('admin.journey_departures.reconciliation_variance')),
                        RepeatableEntry\TableColumn::make(__('admin.journey_departures.reconciliation_state')),
                        RepeatableEntry\TableColumn::make(__('admin.journey_departures.reconciliation_provider')),
                    ])
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('label')
                            ->label(__('admin.journey_departure_expenses.field_label')),
                        TextEntry::make('estimated_egp')
                            ->label(__('admin.journey_departures.reconciliation_estimated'))
                            // A dash for no budget at all, which is not a
                            // budget of nothing.
                            ->placeholder('—')
                            ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                        TextEntry::make('actual_egp')
                            ->label(__('admin.journey_departures.reconciliation_actual'))
                            ->placeholder('—')
                            ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                        TextEntry::make('variance_egp')
                            ->label(__('admin.journey_departures.reconciliation_variance'))
                            ->placeholder('—')
                            // Signed: under budget is the usual case and
                            // reads as a negative here.
                            ->formatStateUsing(fn (?string $state): string => $state === null
                                ? '—'
                                : (bccomp($state, '0', 2) > 0 ? '+' : '').$state.' '.Egp::CURRENCY)
                            ->color(fn (?string $state): string => $state !== null && bccomp($state, '0', 2) > 0
                                ? 'danger'
                                : 'gray'),
                        TextEntry::make('state')
                            ->label(__('admin.journey_departures.reconciliation_state'))
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => __('admin.journey_departures.reconciliation_state_'.$state))
                            ->color(fn (string $state): string => match ($state) {
                                JourneyDepartureReconciliation::INCURRED => 'success',
                                JourneyDepartureReconciliation::CONFIRMED_ZERO => 'success',
                                JourneyDepartureReconciliation::NOT_INCURRED => 'gray',
                                default => 'warning',
                            }),
                        TextEntry::make('provider')
                            ->label(__('admin.journey_departures.reconciliation_provider'))
                            ->placeholder('—'),
                    ]),

                // Said plainly, because the figures below are not a result
                // while anything above is unanswered.
                TextEntry::make('actuals_incomplete')
                    ->label(__('admin.journey_departures.actuals_incomplete_label'))
                    ->hiddenLabel()
                    ->color('warning')
                    ->state(__('admin.journey_departures.reconciliation_incomplete'))
                    ->visible(fn (JourneyDeparture $record): bool => ! self::workspace()->isReconciliationComplete($record))
                    ->columnSpanFull(),

                TextEntry::make('estimate_frozen_hint')
                    ->label(__('admin.journey_departures.estimate_frozen_label'))
                    ->hiddenLabel()
                    ->color('gray')
                    ->state(fn (): string => __('admin.journey_departures.estimate_frozen_hint'))
                    ->visible(fn (JourneyDeparture $record): bool => $record->hasFrozenEstimate())
                    ->columnSpanFull(),

                TextEntry::make('actual_cost_notes')
                    ->label(__('admin.journey_departures.field_actual_cost_notes'))
                    ->placeholder('—')
                    ->columnSpanFull(),
            ]);
    }

    /**
     * What the operation earns and what it costs, estimated and realised,
     * never merged.
     *
     * Behind the booking module's financial permission, not behind being
     * able to see a departure: an operator who arranges vans has no business
     * reading what the company earns on them.
     */
    private static function economics(): Section
    {
        return Section::make(__('admin.journey_departures.section_economics'))
            ->key('departure_economics')
            ->columns(4)
            ->visible(fn (): bool => (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials'))
            ->schema([
                TextEntry::make('revenue')
                    ->label(__('admin.journey_departures.revenue_usd'))
                    ->helperText(__('admin.journey_departures.revenue_notice'))
                    ->state(fn (JourneyDeparture $record): string => Money::formatWithCurrency(
                        self::workspace()->economics($record)->revenueUsd
                    )),
                TextEntry::make('estimated_cost_egp')
                    ->label(__('admin.journey_departures.estimated_cost_egp'))
                    ->helperText(__('admin.journey_departures.cost_estimate_notice'))
                    ->state(fn (JourneyDeparture $record): string => self::egpOrReason(
                        self::workspace()->economics($record)->estimatedCostEgp
                    )),
                TextEntry::make('estimated_cost_usd')
                    ->label(__('admin.journey_departures.estimated_cost_usd'))
                    ->state(fn (JourneyDeparture $record): string => self::usdOrReason(
                        self::workspace()->economics($record)->estimatedCostUsd()
                    )),
                TextEntry::make('estimated_profit')
                    ->label(__('admin.journey_departures.profit_usd'))
                    ->state(fn (JourneyDeparture $record): string => self::usdOrReason(
                        self::workspace()->economics($record)->estimatedProfitUsd()
                    ))
                    ->color(fn (JourneyDeparture $record): string => self::workspace()->economics($record)->isLossMaking()
                        ? 'danger'
                        : 'success')
                    ->weight('bold'),

                TextEntry::make('actual_cost_total')
                    ->label(__('admin.journey_departures.actual_cost_egp'))
                    // The WHOLE realised cost: the two agreed fees plus the
                    // recorded expenses. It used to show the expense rows
                    // alone, under a label that says cost and beside a
                    // dollar figure that included the fees — two numbers for
                    // the same thing, one of them smaller.
                    //
                    // A dash, never a zero, while anything is unanswered:
                    // the realised cost of this morning is unknown, and
                    // unknown reported as zero reads as good news.
                    ->state(fn (JourneyDeparture $record): string => self::workspace()->economics($record)->actualCostEgp() === null
                        ? '—'
                        : Egp::formatWithCurrency(self::workspace()->economics($record)->actualCostEgp())),
                TextEntry::make('actual_usd')
                    ->label(__('admin.journey_departures.actual_cost_usd'))
                    ->state(fn (JourneyDeparture $record): string => self::workspace()->economics($record)->actualCostUsd() === null
                        ? '—'
                        : Money::formatWithCurrency(self::workspace()->economics($record)->actualCostUsd())),
                TextEntry::make('cost_variance')
                    ->label(__('admin.journey_departures.cost_variance_egp'))
                    ->state(function (JourneyDeparture $record): string {
                        $variance = self::workspace()->economics($record)->costVarianceEgp();

                        return $variance === null
                            ? '—'
                            : (bccomp($variance, '0', 2) > 0 ? '+' : '').$variance.' '.Egp::CURRENCY;
                    }),
                TextEntry::make('actual_profit')
                    ->label(__('admin.journey_departures.profit_on_actual_usd'))
                    ->state(function (JourneyDeparture $record): string {
                        $profit = self::workspace()->economics($record)->actualProfitUsd();

                        return $profit === null ? '—' : Money::formatWithCurrency($profit);
                    })
                    ->weight('bold'),

                TextEntry::make('reporting_egp_per_usd')
                    ->label(__('admin.journey_departures.actual_fx_rate'))
                    ->helperText(__('admin.journey_departures.reporting_rate_notice'))
                    ->placeholder(fn (JourneyDeparture $record): string => $record->hasActualExpenses()
                        ? __('admin.journey_departures.actual_fx_reconciliation')
                        : '—'),
                TextEntry::make('financial_completeness')
                    ->label(__('admin.journey_departures.financial_completeness'))
                    ->state(fn (JourneyDeparture $record): string => self::workspace()->economics($record)->isFinanciallyComplete()
                        ? __('admin.journey_departures.financially_complete')
                        : __('admin.journey_departures.financially_incomplete'))
                    ->badge()
                    ->color(fn (JourneyDeparture $record): string => self::workspace()->economics($record)->isFinanciallyComplete()
                        ? 'success'
                        : 'warning')
                    ->columnSpan(2),

                TextEntry::make('loss_warning')
                    ->hiddenLabel()
                    ->color('danger')
                    ->state(fn (): string => __('admin.journey_departures.loss_warning'))
                    ->visible(fn (JourneyDeparture $record): bool => self::workspace()->economics($record)->isLossMaking())
                    ->columnSpanFull(),
                TextEntry::make('legacy_revenue_note')
                    ->hiddenLabel()
                    ->color('warning')
                    ->state(fn (JourneyDeparture $record): string => __('admin.journey_departures.legacy_revenue_note', [
                        'count' => self::workspace()->economics($record)->legacyPricedBookingCount,
                    ]))
                    ->visible(fn (JourneyDeparture $record): bool => self::workspace()->economics($record)->hasLegacyPricedBookings())
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Who the company still owes, and in which currency.
     *
     * Kept apart from the cost sheet because settling an obligation is not
     * recording a cost: a payment discharges a fee that was already counted,
     * and counting it again is how the same money leaves the margin twice.
     * The two obligations are in pounds and the customers' money is in
     * dollars; neither is ever netted against the other.
     *
     * The payment actions are in the page's own menu, for the same reason
     * the cost sheet is: paying a provider is its own permission and does
     * not require the authority to read the margin this section shows.
     */
    private static function settlements(): Section
    {
        return Section::make(__('admin.journey_departures.operational_obligations'))
            ->key('departure_settlements')
            ->description(__('admin.journey_departures.fees_once_hint'))
            ->columns(4)
            ->visible(fn (): bool => (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials'))
            ->schema([
                TextEntry::make('agreed_transportation_fee_egp')
                    ->label(__('admin.journey_departures.field_agreed_transportation_fee_egp'))
                    ->placeholder('—')
                    ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                TextEntry::make('transportation_fee_earned_egp')
                    ->label(__('admin.journey_departures.field_transportation_fee_earned_egp'))
                    ->placeholder('—')
                    ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                TextEntry::make('transportation_fee_paid_egp')
                    ->label(__('admin.journey_departures.field_transportation_fee_paid_egp'))
                    ->placeholder('—')
                    ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                TextEntry::make('transportation_outstanding')
                    ->label(__('admin.journey_departures.transportation_outstanding_egp'))
                    ->state(function (JourneyDeparture $record): string {
                        $outstanding = $record->outstandingTransportationFeeEgp();

                        return $outstanding === null ? '—' : Egp::formatWithCurrency($outstanding);
                    })
                    ->badge()
                    ->color(fn (JourneyDeparture $record): string => $record->isTransportationFeePaid() ? 'success' : 'warning'),

                TextEntry::make('agreed_guide_fee_egp')
                    ->label(__('admin.journey_departures.field_agreed_guide_fee_egp'))
                    ->placeholder(fn (JourneyDeparture $record): string => $record->requiresGuideService()
                        ? '—'
                        : __('admin.journey_departures.guide_not_applicable'))
                    ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                TextEntry::make('tour_guide_paid_egp')
                    ->label(__('admin.journey_departures.field_tour_guide_paid_egp'))
                    ->placeholder('—')
                    ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                TextEntry::make('guide_payment_state')
                    ->label(__('admin.journey_departures.guide_payment_state'))
                    ->state(fn (JourneyDeparture $record): string => match (true) {
                        ! $record->requiresGuideService() => __('admin.journey_departures.guide_not_applicable'),
                        $record->isTourGuidePaid() => __('admin.journey_departures.guide_paid'),
                        $record->agreed_guide_fee_egp === null => __('admin.journey_departures.reconciliation_state_missing'),
                        default => __('admin.journey_departures.guide_unpaid'),
                    })
                    ->badge()
                    ->color(fn (JourneyDeparture $record): string => match (true) {
                        ! $record->requiresGuideService() => 'gray',
                        $record->isTourGuidePaid() => 'success',
                        default => 'warning',
                    }),
                TextEntry::make('obligations_total')
                    ->label(__('admin.journey_departures.operational_obligations'))
                    // A dash, not a total, while either fee is unagreed:
                    // adding an unagreed fee in as zero would read as "this
                    // crew costs nothing".
                    ->state(function (JourneyDeparture $record): ?string {
                        $obligations = self::workspace()->economics($record)->obligationsEgp();

                        return $obligations === null ? null : Egp::formatWithCurrency($obligations);
                    })
                    ->placeholder('—')
                    ->weight('bold'),

                TextEntry::make('settlement_notice')
                    ->hiddenLabel()
                    ->color('gray')
                    ->state(fn (): string => __('admin.journey_departures.settlement_notice'))
                    ->columnSpanFull(),
            ]);
    }

    // ── Internals ────────────────────────────────────────────────────────

    /**
     * The reconciliation lines, each with the provider it is owed to where
     * it has one.
     *
     * @return list<array<string, mixed>>
     */
    private static function reconciliationRows(JourneyDeparture $record): array
    {
        return array_map(function (array $line) use ($record): array {
            return [
                ...$line,
                'label' => $line['planned'] || $line['source'] !== JourneyDepartureReconciliation::SOURCE_EXPENSE
                    ? $line['label']
                    : $line['label'].' — '.__('admin.journey_departures.reconciliation_unplanned'),
                // A provider only where the money is owed to a named person
                // under an agreement. An expense row is a receipt, not an
                // agreement, and inventing a supplier for it would be the
                // supplier module this domain deliberately does not have.
                'provider' => match ($line['source']) {
                    JourneyDepartureReconciliation::SOURCE_TRANSPORTATION => $record->driver?->name
                        ?? $record->completedDriver?->name,
                    JourneyDepartureReconciliation::SOURCE_GUIDE => $record->tourGuide?->name,
                    default => null,
                },
            ];
        }, self::workspace()->lines($record));
    }

    private static function readinessLabel(JourneyDeparture $record): string
    {
        if (! self::workspace()->readinessApplies($record)) {
            return __('admin.journey_departures.readiness_not_applicable');
        }

        return self::workspace()->isReady($record)
            ? __('admin.journey_departures.readiness_ready')
            : __('admin.journey_departures.readiness_blocked', [
                'count' => count(self::workspace()->gaps($record)),
            ]);
    }

    private static function readinessColor(JourneyDeparture $record): string
    {
        if (! self::workspace()->readinessApplies($record)) {
            return 'gray';
        }

        return self::workspace()->isReady($record) ? 'success' : 'warning';
    }

    private static function egpOrReason(?string $amount): string
    {
        return $amount === null
            ? __('admin.journey_departures.cost_not_estimable')
            : Egp::formatWithCurrency($amount);
    }

    private static function usdOrReason(?string $amount): string
    {
        return $amount === null
            ? __('admin.journey_departures.cost_not_estimable')
            : Money::formatWithCurrency($amount);
    }

    private static function workspace(): JourneyDepartureWorkspace
    {
        return app(JourneyDepartureWorkspace::class);
    }
}
