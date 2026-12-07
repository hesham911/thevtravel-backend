@php
    use App\Support\Localization\LocalizedText;
    use App\Support\Pricing\Egp;
    use App\Support\Transportation\Money;
@endphp
{{--
    One table, one row per traveller count, with that count's markup editable
    in the row it governs. The input writes straight into the form's state
    (`data.passenger_markups.N`), which is the same state the registered
    markup fields dehydrate from — so typing here recalculates the row at
    once and the ordinary Save button persists it.
--}}
<div class="space-y-3">
    @if ($anyLoss)
        <p class="text-sm text-danger-600 dark:text-danger-400">{{ __('journey_setup.loss_warning') }}</p>
    @endif

    <div class="overflow-x-auto">
        <table class="w-full text-start text-sm">
            <thead>
                <tr class="border-b border-gray-200 dark:border-white/10">
                    @foreach (['preview_travellers', 'preview_type', 'preview_vehicle', 'preview_cost_egp', 'unit_cost', 'preview_markup', 'unit_selling', 'preview_selling_total', 'preview_profit', 'status'] as $column)
                        <th scope="col" @class(['px-3 py-2 text-start font-medium', 'sticky start-0 z-10 bg-white dark:bg-gray-900' => $column === 'preview_travellers'])>{{ __('journey_setup.'.$column) }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    @php($price = $row['price'])
                    @php($count = $row['traveler_count'])
                    <tr class="border-b border-gray-100 dark:border-white/5" wire:key="pricing-row-{{ $count }}">
                        <th scope="row" class="sticky start-0 z-10 bg-white px-3 py-2 text-start font-medium dark:bg-gray-900">{{ $count }}</th>
                        <td class="px-3 py-2">{{ $row['booking_type']->label() }}</td>
                        <td class="px-3 py-2">{{ $row['vehicle']->label() }}</td>
                        <td class="px-3 py-2 tabular-nums">{{ $price ? Egp::formatWithCurrency($price->totalCostEgp) : '—' }}</td>
                        <td class="px-3 py-2 tabular-nums">{{ $price ? Money::formatWithCurrency(bcdiv(Egp::toUsd($price->totalCostEgp, $price->egpPerUsd), (string) $count, 2)) : '—' }}</td>
                        <td class="px-3 py-2">
                            <input
                                type="number" inputmode="decimal" min="0" max="9999" step="0.01"
                                aria-label="{{ __('journey_setup.markup_for', ['count' => $count]) }}"
                                value="{{ $markups[$count] ?? $markups[(string) $count] ?? '' }}"
                                wire:model.live.debounce.500ms="data.passenger_markups.{{ $count }}"
                                @disabled(! $editable)
                                class="fi-input w-24 rounded-lg border border-gray-300 bg-white px-2 py-1 text-sm tabular-nums shadow-sm disabled:opacity-60 dark:border-white/20 dark:bg-white/5"
                            />
                        </td>
                        <td class="px-3 py-2 font-medium tabular-nums">{{ $price ? Money::formatWithCurrency($price->adultPriceUsd) : '—' }}</td>
                        <td class="px-3 py-2 tabular-nums">{{ $price ? Money::formatWithCurrency($price->allAdultRevenueUsd()) : '—' }}</td>
                        <td @class(['px-3 py-2 tabular-nums', 'text-danger-600 dark:text-danger-400' => $price && Money::isNegative($price->allAdultProfitUsd())])>{{ $price ? Money::formatWithCurrency($price->allAdultProfitUsd()) : '—' }}</td>
                        <td class="px-3 py-2">
                            @if ($price)
                                <span class="text-success-600 dark:text-success-400">{{ __('journey_setup.available') }}</span>
                            @else
                                <span class="text-warning-600 dark:text-warning-400">{{ __('journey_setup.needs', ['items' => LocalizedText::list($row['missing'])]) }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('journey_setup.rounding_note') }}</p>
    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('admin.journey_pricing.preview_age_note') }}</p>
    <p class="text-xs">{{ $exchangeRate ? __('admin.journey_pricing.exchange_rate_configured_notice', ['rate' => $exchangeRate]) : __('admin.journey_pricing.exchange_rate_not_configured') }}</p>
</div>
