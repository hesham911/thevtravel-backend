<div class="space-y-6">
    {{-- The month's cash and settlement entries, listed so the totals above
         can be traced to the rows that produced them. --}}
    <x-filament::section>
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
                                <li class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                                    <span><bdi dir="ltr">{{ $collection->collected_at->format('Y-m-d') }}</bdi> · {{ $collection->booking?->reference }}</span>
                                    <span class="font-medium"><bdi dir="ltr">{{ $this->money($collection->amount_usd) }}</bdi></span>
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
                                <li class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                                    <span>
                                        <bdi dir="ltr">{{ $handover->handed_over_at->format('Y-m-d') }}</bdi> ·
                                        {{ $handover->entry_type->label() }}
                                        @if ($handover->reference) · {{ $handover->reference }} @endif
                                    </span>
                                    <span class="font-medium"><bdi dir="ltr">{{ $this->money($handover->amount_usd) }}</bdi></span>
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
                                <li class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                                    <span><bdi dir="ltr">{{ $entry->settled_at->format('Y-m-d') }}</bdi> · {{ $entry->entry_type->label() }}</span>
                                    <span class="font-medium"><bdi dir="ltr">{{ $this->money($entry->amount_usd) }}</bdi></span>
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
                                <li class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                                    <span><bdi dir="ltr">{{ $refund->refunded_at->format('Y-m-d') }}</bdi> · {{ $refund->funded_by->label() }}</span>
                                    <span class="font-medium"><bdi dir="ltr">{{ $this->money($refund->amount_usd) }}</bdi></span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        @endif
    </x-filament::section>
</div>
