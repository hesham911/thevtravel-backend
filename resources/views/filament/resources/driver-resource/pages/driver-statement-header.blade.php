<div class="space-y-6">
    {{-- Period picker. The selected month lives in the URL, so a statement
         can be linked to and reloaded. --}}
    <div class="flex flex-wrap items-center gap-3">
        <label for="statement-period" class="text-sm font-medium">{{ __('admin.transportation_finance.field_statement_month') }}</label>

        <select
            id="statement-period"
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
                <bdi dir="ltr">{{ $period->closed_at?->format('Y-m-d H:i') }}</bdi>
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
                        <bdi dir="ltr">{{ $booking->completed_at?->format('Y-m-d') }}</bdi> ·
                        <bdi dir="ltr">{{ $this->money($booking->confirmed_price_usd) }}</bdi>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif
</div>
