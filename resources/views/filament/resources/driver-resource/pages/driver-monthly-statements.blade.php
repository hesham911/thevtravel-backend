{{--
    One driver's financial month.

    The page is laid out in the order the office reads it: what was brought
    forward, what happened this month, where the month ended, and where the
    account stands right now. Nothing here computes anything — every figure
    comes from the statement the page built from the ledger, formatted by the
    page's own helpers.
--}}
@php
    $statement = $this->statement();
    $period = $statement->statement;
@endphp

<x-filament-panels::page>
    {{-- Period picker. The selected month lives in the URL, so a statement
         can be linked to and reloaded. --}}
    <div class="flex flex-wrap items-center gap-3">
        <span class="text-sm font-medium">{{ __('admin.transportation_finance.field_statement_month') }}</span>

        <select
            wire:change="selectPeriod($event.target.value)"
            class="fi-input block w-56 rounded-lg border-none bg-white py-1.5 pe-8 ps-3 text-sm shadow-sm ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-white dark:ring-white/20"
        >
            @foreach ($this->periodOptions() as $key => $label)
                <option value="{{ $key }}" @selected($key === $this->selectedPeriodKey())>{{ $label }}</option>
            @endforeach
        </select>

        <x-filament::badge :color="$period->status->color()">
            {{ $period->status->label() }}
        </x-filament::badge>

        @if ($period->isClosed())
            <span class="text-sm text-gray-500 dark:text-gray-400">
                {{ __('admin.transportation_finance.field_closed_at') }}:
                {{ $period->closed_at?->format('Y-m-d H:i') }}
                @if ($period->closedBy)
                    · {{ $period->closedBy->name }}
                @endif
            </span>
        @endif
    </div>

    {{-- A closed period says what closing does and does not mean, because
         "closed" is routinely misread as "paid". --}}
    @if ($period->isClosed())
        <x-filament::section icon="heroicon-o-lock-closed">
            <x-slot name="heading">{{ $period->status->label() }}</x-slot>
            <p class="text-sm">{{ __('admin.transportation_finance.statement_closed_notice') }}</p>
            @if ($period->notes)
                <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ $period->notes }}</p>
            @endif
        </x-filament::section>
    @endif

    {{-- The reconciliation check is surfaced rather than merely asserted: a
         statement that does not add up must be visible, not silently wrong. --}}
    @unless ($statement->reconciles())
        <x-filament::section icon="heroicon-o-exclamation-triangle">
            <x-slot name="heading">{{ __('admin.transportation_finance.statement_not_reconciled') }}</x-slot>
        </x-filament::section>
    @endunless

    @if ($statement->bookingsAwaitingCollection->isNotEmpty())
        <x-filament::section icon="heroicon-o-exclamation-circle">
            <x-slot name="heading">
                {{ __('admin.transportation_finance.awaiting_collection_warning', ['count' => $statement->bookingsAwaitingCollection->count()]) }}
            </x-slot>
            <ul class="list-inside list-disc text-sm">
                @foreach ($statement->bookingsAwaitingCollection as $booking)
                    <li>
                        {{ $booking->reference }} ·
                        {{ $booking->completed_at?->format('Y-m-d') }} ·
                        {{ $this->money($booking->confirmed_price_usd) }}
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif

    {{-- The three balances, side by side and never collapsed into one: the
         driver owes the company cash, the company owes the driver
         commission, and the net is what remains after setting the two
         against each other. --}}
    <x-filament::section>
        <x-slot name="heading">{{ __('admin.transportation_finance.section_current_balances') }}</x-slot>

        <div class="grid gap-4 sm:grid-cols-3">
            <div>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('admin.transportation_finance.field_company_receivable') }}</p>
                <p class="text-2xl font-semibold">{{ $this->money($statement->current->companyReceivable) }}</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('admin.transportation_finance.company_receivable_helper') }}</p>
            </div>

            <div>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('admin.transportation_finance.field_driver_payable') }}</p>
                <p class="text-2xl font-semibold">{{ $this->money($statement->current->driverPayable) }}</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('admin.transportation_finance.driver_payable_helper') }}</p>
            </div>

            <div>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('admin.transportation_finance.field_net_settlement') }}</p>
                <p class="text-2xl font-semibold">{{ $this->money($statement->current->netSettlement()) }}</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('admin.transportation_finance.net_direction_'.$statement->netDirection()) }}
                </p>
            </div>
        </div>
    </x-filament::section>

    <div class="grid gap-6 lg:grid-cols-2">
        {{-- Brought forward: what was outstanding before this month began.
             Kept separate from the month's own activity on purpose. --}}
        <x-filament::section>
            <x-slot name="heading">{{ __('admin.transportation_finance.section_carry_forward') }}</x-slot>

            <dl class="space-y-2 text-sm">
                <div class="flex justify-between">
                    <dt>{{ __('admin.transportation_finance.field_opening_company_receivable') }}</dt>
                    <dd class="font-medium">{{ $this->money($statement->opening->companyReceivable) }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt>{{ __('admin.transportation_finance.field_opening_driver_payable') }}</dt>
                    <dd class="font-medium">{{ $this->money($statement->opening->driverPayable) }}</dd>
                </div>
            </dl>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">{{ __('admin.transportation_finance.section_closing_balances') }}</x-slot>

            <dl class="space-y-2 text-sm">
                <div class="flex justify-between">
                    <dt>{{ __('admin.transportation_finance.field_closing_company_receivable') }}</dt>
                    <dd class="font-medium">{{ $this->money($statement->closing->companyReceivable) }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt>{{ __('admin.transportation_finance.field_closing_driver_payable') }}</dt>
                    <dd class="font-medium">{{ $this->money($statement->closing->driverPayable) }}</dd>
                </div>
                <div class="flex justify-between border-t border-gray-200 pt-2 dark:border-white/10">
                    <dt>{{ __('admin.transportation_finance.field_net_settlement') }}</dt>
                    <dd class="font-medium">{{ $this->money($statement->closing->netSettlement()) }}</dd>
                </div>
            </dl>

            @if ($statement->closing->hasOutstandingBalance())
                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('admin.transportation_finance.statement_outstanding_notice') }}
                </p>
            @endif
        </x-filament::section>
    </div>

    {{-- This month's movements, each counted in the month it actually
         happened in — a collection or handover dated this month, whatever
         month the trip it relates to was completed in. --}}
    <x-filament::section>
        <x-slot name="heading">{{ __('admin.transportation_finance.section_statement_activity') }}</x-slot>

        <dl class="grid gap-3 text-sm sm:grid-cols-2">
            <div class="flex justify-between">
                <dt>{{ __('admin.transportation_finance.field_completed_revenue') }}</dt>
                <dd class="font-medium">{{ $this->money($statement->completedRevenue()) }}</dd>
            </div>
            <div class="flex justify-between">
                <dt>{{ __('admin.transportation_finance.field_total_commissions') }}</dt>
                <dd class="font-medium">{{ $this->money($statement->earnedCommissions()) }}</dd>
            </div>
            <div class="flex justify-between">
                <dt>{{ __('admin.transportation_finance.field_total_collections') }}</dt>
                <dd class="font-medium">{{ $this->money($statement->collectionsTotal()) }}</dd>
            </div>
            <div class="flex justify-between">
                <dt>{{ __('admin.transportation_finance.field_total_handovers') }}</dt>
                <dd class="font-medium">{{ $this->money($statement->handoversTotal()) }}</dd>
            </div>
            <div class="flex justify-between">
                <dt>{{ __('admin.transportation_finance.field_total_commission_payments') }}</dt>
                <dd class="font-medium">{{ $this->money($statement->commissionPaymentsTotal()) }}</dd>
            </div>
            <div class="flex justify-between">
                <dt>{{ __('admin.transportation_finance.field_total_offsets') }}</dt>
                <dd class="font-medium">{{ $this->money($statement->offsetsTotal()) }}</dd>
            </div>
            <div class="flex justify-between">
                <dt>{{ __('admin.transportation_finance.refund_funding_driver_cash') }}</dt>
                <dd class="font-medium">{{ $this->money($statement->driverFundedRefundsTotal()) }}</dd>
            </div>
            <div class="flex justify-between">
                <dt>{{ __('admin.transportation_finance.refund_funding_company') }}</dt>
                <dd class="font-medium">{{ $this->money($statement->companyFundedRefundsTotal()) }}</dd>
            </div>
        </dl>

        {{-- The same two figures split by where the work came from. These are
             the breakdown of the totals above, never an addition to them: a
             driver has one account with the company, not one per product. --}}
        <dl class="mt-4 grid gap-3 border-t border-gray-200 pt-4 text-sm sm:grid-cols-2 dark:border-white/10">
            <div class="flex justify-between">
                <dt>{{ __('admin.journey_finance.statement_transportation_earnings') }}</dt>
                <dd class="font-medium">{{ $this->money($statement->transportationEarnedCommissions()) }}</dd>
            </div>
            <div class="flex justify-between">
                <dt>{{ __('admin.journey_finance.statement_journey_earnings') }}</dt>
                <dd class="font-medium">{{ $this->money($statement->journeyEarnedCompensation()) }}</dd>
            </div>
            <div class="flex justify-between">
                <dt>{{ __('admin.journey_finance.statement_transportation_collections') }}</dt>
                <dd class="font-medium">{{ $this->money($statement->transportationCollectionsTotal()) }}</dd>
            </div>
            <div class="flex justify-between">
                <dt>{{ __('admin.journey_finance.statement_journey_collections') }}</dt>
                <dd class="font-medium">{{ $this->money($statement->journeyCollectionsTotal()) }}</dd>
            </div>
        </dl>
    </x-filament::section>

    {{-- The trips, each with the commission percentage snapshotted on it.
         Two lines in one month can carry different percentages, which is
         exactly what the snapshot exists to preserve. --}}
    <x-filament::section collapsible>
        <x-slot name="heading">{{ __('admin.transportation_finance.section_trips') }}</x-slot>

        @if ($statement->completedBookings->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('admin.transportation_finance.statement_no_trips') }}</p>
        @else
            <table class="w-full text-start text-sm">
                <thead class="text-xs uppercase text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="py-2 text-start">{{ __('admin.transportation.field_reference') }}</th>
                        <th class="py-2 text-start">{{ __('admin.transportation.field_completed_at') }}</th>
                        <th class="py-2 text-end">{{ __('admin.transportation.field_confirmed_price_usd') }}</th>
                        <th class="py-2 text-end">{{ __('admin.transportation.field_driver_commission_percentage') }}</th>
                        <th class="py-2 text-end">{{ __('admin.transportation.field_driver_commission_amount') }}</th>
                        <th class="py-2 text-end">{{ __('admin.transportation_finance.field_collection_status') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($statement->tripLines() as $line)
                        <tr>
                            <td class="py-2">{{ $line['reference'] }}</td>
                            <td class="py-2">{{ $line['completed_at']?->format('Y-m-d H:i') }}</td>
                            <td class="py-2 text-end">{{ $this->money($line['fare']) }}</td>
                            <td class="py-2 text-end">{{ $this->percentage($line['commission_percentage']) }}</td>
                            <td class="py-2 text-end">{{ $this->money($line['commission_amount']) }}</td>
                            <td class="py-2 text-end">
                                {{ $line['has_collection']
                                    ? __('admin.transportation_finance.collection_recorded')
                                    : __('admin.transportation_finance.collection_not_recorded') }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    {{-- The journeys this driver ran, each with the compensation frozen onto
         it at completion. Negotiated per booking, so two lines in one month
         can be agreed quite differently — a flat amount on one and a share
         of the price on another. --}}
    <x-filament::section collapsible>
        <x-slot name="heading">{{ __('admin.journey_finance.statement_section_journeys') }}</x-slot>

        @if ($statement->journeyBookings->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('admin.journey_finance.statement_no_journeys') }}</p>
        @else
            <table class="w-full text-start text-sm">
                <thead class="text-xs uppercase text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="py-2 text-start">{{ __('admin.journey_bookings.reference') }}</th>
                        <th class="py-2 text-start">{{ __('admin.journey_bookings.journey') }}</th>
                        <th class="py-2 text-end">{{ __('admin.journey_bookings.final_price') }}</th>
                        <th class="py-2 text-end">{{ __('admin.journey_bookings.driver_compensation_earned') }}</th>
                        <th class="py-2 text-end">{{ __('admin.journey_bookings.customer_collection') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($statement->journeyLines() as $line)
                        <tr>
                            <td class="py-2">{{ $line['reference'] }}</td>
                            <td class="py-2">{{ $line['journey'] }}</td>
                            <td class="py-2 text-end">{{ $this->money($line['price']) }}</td>
                            <td class="py-2 text-end">{{ $this->money($line['compensation_amount']) }}</td>
                            <td class="py-2 text-end">
                                {{ $line['has_collection']
                                    ? __('admin.journey_bookings.collection_recorded')
                                    : __('admin.journey_bookings.collection_not_recorded') }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    {{-- The month's cash and settlement entries, listed so the totals above
         can be traced to the rows that produced them. --}}
    <x-filament::section collapsible collapsed>
        <x-slot name="heading">{{ __('admin.transportation_finance.section_financial_history') }}</x-slot>

        @if ($statement->collections->isEmpty() && $statement->handovers->isEmpty() && $statement->settlementEntries->isEmpty() && $statement->refunds->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('admin.transportation_finance.statement_no_cash_activity') }}</p>
        @else
            <div class="space-y-6">
                @if ($statement->collections->isNotEmpty())
                    <div>
                        <h3 class="mb-2 text-sm font-semibold">{{ __('admin.transportation_finance.section_collections') }}</h3>
                        <ul class="space-y-1 text-sm">
                            @foreach ($statement->collections as $collection)
                                <li class="flex justify-between">
                                    <span>{{ $collection->collected_at->format('Y-m-d') }} · {{ $collection->booking?->reference }}</span>
                                    <span class="font-medium">{{ $this->money($collection->amount_usd) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($statement->handovers->isNotEmpty())
                    <div>
                        <h3 class="mb-2 text-sm font-semibold">{{ __('admin.transportation_finance.section_handovers') }}</h3>
                        <ul class="space-y-1 text-sm">
                            @foreach ($statement->handovers as $handover)
                                <li class="flex justify-between">
                                    <span>
                                        {{ $handover->handed_over_at->format('Y-m-d') }} ·
                                        {{ $handover->entry_type->label() }}
                                        @if ($handover->reference) · {{ $handover->reference }} @endif
                                    </span>
                                    <span class="font-medium">{{ $this->money($handover->amount_usd) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($statement->settlementEntries->isNotEmpty())
                    <div>
                        <h3 class="mb-2 text-sm font-semibold">{{ __('admin.transportation_finance.section_settlement_entries') }}</h3>
                        <ul class="space-y-1 text-sm">
                            @foreach ($statement->settlementEntries as $entry)
                                <li class="flex justify-between">
                                    <span>{{ $entry->settled_at->format('Y-m-d') }} · {{ $entry->entry_type->label() }}</span>
                                    <span class="font-medium">{{ $this->money($entry->amount_usd) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($statement->refunds->isNotEmpty())
                    <div>
                        <h3 class="mb-2 text-sm font-semibold">{{ __('admin.transportation_finance.section_refunds') }}</h3>
                        <ul class="space-y-1 text-sm">
                            @foreach ($statement->refunds as $refund)
                                <li class="flex justify-between">
                                    <span>{{ $refund->refunded_at->format('Y-m-d') }} · {{ $refund->funded_by->label() }}</span>
                                    <span class="font-medium">{{ $this->money($refund->amount_usd) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
