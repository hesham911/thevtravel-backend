<div class="space-y-6">
    {{-- The three balances, side by side and never collapsed into one: the
         driver owes the company cash, the company owes the driver
         commission, and the net is what remains after setting the two
         against each other. --}}
    <x-filament::section>
        <x-slot name="heading">{{ __('admin.transportation_finance.section_current_balances') }}</x-slot>

        <div class="grid gap-4 sm:grid-cols-3">
            <div>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('admin.transportation_finance.field_company_receivable') }}</p>
                <p class="text-2xl font-semibold"><bdi dir="ltr">{{ $this->money($statement->current->companyReceivable) }}</bdi></p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('admin.transportation_finance.company_receivable_helper') }}</p>
            </div>

            <div>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('admin.transportation_finance.field_driver_payable') }}</p>
                <p class="text-2xl font-semibold"><bdi dir="ltr">{{ $this->money($statement->current->driverPayable) }}</bdi></p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('admin.transportation_finance.driver_payable_helper') }}</p>
            </div>

            <div>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('admin.transportation_finance.field_net_settlement') }}</p>
                <p class="text-2xl font-semibold"><bdi dir="ltr">{{ $this->money($statement->current->netSettlement()) }}</bdi></p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('admin.transportation_finance.net_direction_'.$statement->netDirection()) }}
                </p>
            </div>
        </div>
    </x-filament::section>

    <div class="grid items-start gap-6 lg:grid-cols-2">
        {{-- Brought forward: what was outstanding before this month began.
             Kept separate from the month's own activity on purpose. --}}
        <x-filament::section>
            <x-slot name="heading">{{ __('admin.transportation_finance.section_carry_forward') }}</x-slot>

            <dl class="space-y-2 text-sm">
                <div class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                    <dt>{{ __('admin.transportation_finance.field_opening_company_receivable') }}</dt>
                    <dd class="font-medium"><bdi dir="ltr">{{ $this->money($statement->opening->companyReceivable) }}</bdi></dd>
                </div>
                <div class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                    <dt>{{ __('admin.transportation_finance.field_opening_driver_payable') }}</dt>
                    <dd class="font-medium"><bdi dir="ltr">{{ $this->money($statement->opening->driverPayable) }}</bdi></dd>
                </div>
            </dl>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">{{ __('admin.transportation_finance.section_closing_balances') }}</x-slot>

            <dl class="space-y-2 text-sm">
                <div class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                    <dt>{{ __('admin.transportation_finance.field_closing_company_receivable') }}</dt>
                    <dd class="font-medium"><bdi dir="ltr">{{ $this->money($statement->closing->companyReceivable) }}</bdi></dd>
                </div>
                <div class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                    <dt>{{ __('admin.transportation_finance.field_closing_driver_payable') }}</dt>
                    <dd class="font-medium"><bdi dir="ltr">{{ $this->money($statement->closing->driverPayable) }}</bdi></dd>
                </div>
                <div class="flex flex-wrap justify-between gap-x-4 gap-y-1 border-t border-gray-200 pt-2 dark:border-white/10">
                    <dt>{{ __('admin.transportation_finance.field_net_settlement') }}</dt>
                    <dd class="font-medium"><bdi dir="ltr">{{ $this->money($statement->closing->netSettlement()) }}</bdi></dd>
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
            <div class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                <dt>{{ __('admin.transportation_finance.field_completed_revenue') }}</dt>
                <dd class="font-medium"><bdi dir="ltr">{{ $this->money($statement->completedRevenue()) }}</bdi></dd>
            </div>
            <div class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                <dt>{{ __('admin.transportation_finance.field_total_commissions') }}</dt>
                <dd class="font-medium"><bdi dir="ltr">{{ $this->money($statement->earnedCommissions()) }}</bdi></dd>
            </div>
            <div class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                <dt>{{ __('admin.transportation_finance.field_total_collections') }}</dt>
                <dd class="font-medium"><bdi dir="ltr">{{ $this->money($statement->collectionsTotal()) }}</bdi></dd>
            </div>
            <div class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                <dt>{{ __('admin.transportation_finance.field_total_handovers') }}</dt>
                <dd class="font-medium"><bdi dir="ltr">{{ $this->money($statement->handoversTotal()) }}</bdi></dd>
            </div>
            <div class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                <dt>{{ __('admin.transportation_finance.field_total_commission_payments') }}</dt>
                <dd class="font-medium"><bdi dir="ltr">{{ $this->money($statement->commissionPaymentsTotal()) }}</bdi></dd>
            </div>
            <div class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                <dt>{{ __('admin.transportation_finance.field_total_offsets') }}</dt>
                <dd class="font-medium"><bdi dir="ltr">{{ $this->money($statement->offsetsTotal()) }}</bdi></dd>
            </div>
            <div class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                <dt>{{ __('admin.transportation_finance.refund_funding_driver_cash') }}</dt>
                <dd class="font-medium"><bdi dir="ltr">{{ $this->money($statement->driverFundedRefundsTotal()) }}</bdi></dd>
            </div>
            <div class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                <dt>{{ __('admin.transportation_finance.refund_funding_company') }}</dt>
                <dd class="font-medium"><bdi dir="ltr">{{ $this->money($statement->companyFundedRefundsTotal()) }}</bdi></dd>
            </div>
        </dl>

        {{-- Where the work came from. The transfer figures are the breakdown
             of the dollar totals above, never an addition to them: a driver
             has one account with the company, not one per product.

             The journey transportation line is different and is labelled in
             pounds. The company agrees ONE combined EGP amount with the
             driver for the vehicle and the day's driving, and settles it
             separately from the dollars the driver may be holding. It is
             shown here beside the dollar figures and never added to them. --}}
        <dl class="mt-4 grid gap-3 border-t border-gray-200 pt-4 text-sm sm:grid-cols-2 dark:border-white/10">
            <div class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                <dt>{{ __('admin.journey_finance.statement_transportation_earnings') }}</dt>
                <dd class="font-medium"><bdi dir="ltr">{{ $this->money($statement->transportationEarnedCommissions()) }}</bdi></dd>
            </div>
            <div class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                <dt>{{ __('admin.journey_finance.statement_journey_earnings') }}</dt>
                <dd class="font-medium"><bdi dir="ltr">{{ \App\Support\Pricing\Egp::formatWithCurrency($statement->journeyTransportationEarnedEgp()) }}</bdi></dd>
            </div>
            <div class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                <dt>{{ __('admin.journey_finance.statement_transportation_collections') }}</dt>
                <dd class="font-medium"><bdi dir="ltr">{{ $this->money($statement->transportationCollectionsTotal()) }}</bdi></dd>
            </div>
            <div class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                <dt>{{ __('admin.journey_finance.statement_journey_collections') }}</dt>
                <dd class="font-medium"><bdi dir="ltr">{{ $this->money($statement->journeyCollectionsTotal()) }}</bdi></dd>
            </div>
        </dl>
    </x-filament::section>
</div>
