{{--
    The read-only price table under a journey's operating costs.

    Every supported party size, priced from whatever is currently in the form
    — including unsaved edits, because the whole point is to see the effect
    of a cost before committing to it.

    Three things it insists on saying out loud:

      * markup and gross margin side by side, because they are different
        numbers and a 35% markup is a ~26% margin;
      * a loss warning where the figures show one, without changing any
        price;
      * that these totals assume every traveller pays the adult fare, so a
        real family booking will come to less while the day costs the same.
--}}
@php
    use App\Support\Pricing\Egp;
    use App\Support\Transportation\Money;
@endphp

@if ($rows === [])
    <p class="text-sm text-gray-500 dark:text-gray-400">
        {{ __('admin.journey_pricing.preview_unavailable') }}
    </p>
@else
    <div class="space-y-3">
        @if ($anyLoss)
            <div class="rounded-lg bg-danger-50 p-3 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-400">
                {{ __('admin.journey_pricing.preview_loss_warning') }}
            </div>
        @endif

        <div class="overflow-x-auto rounded-lg ring-1 ring-gray-950/5 dark:ring-white/10">
            <table class="w-full text-start text-sm">
                <thead class="bg-gray-50 text-xs uppercase text-gray-500 dark:bg-white/5 dark:text-gray-400">
                    <tr>
                        <th class="px-3 py-2 text-start font-medium">{{ __('admin.journey_pricing.preview_travellers') }}</th>
                        <th class="px-3 py-2 text-start font-medium">{{ __('admin.journey_pricing.preview_type') }}</th>
                        <th class="px-3 py-2 text-start font-medium">{{ __('admin.journey_pricing.preview_vehicle') }}</th>
                        <th class="px-3 py-2 text-end font-medium">{{ __('admin.journey_pricing.preview_cost_egp') }}</th>
                        <th class="px-3 py-2 text-end font-medium">{{ __('admin.journey_pricing.preview_cost_usd') }}</th>
                        <th class="px-3 py-2 text-end font-medium">{{ __('admin.journey_pricing.preview_adult_price') }}</th>
                        <th class="px-3 py-2 text-end font-medium">{{ __('admin.journey_pricing.preview_selling_total') }}</th>
                        <th class="px-3 py-2 text-end font-medium">{{ __('admin.journey_pricing.preview_profit') }}</th>
                        <th class="px-3 py-2 text-end font-medium">{{ __('admin.journey_pricing.preview_markup') }}</th>
                        <th class="px-3 py-2 text-end font-medium">{{ __('admin.journey_pricing.preview_margin') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($rows as $row)
                        @php
                            $price = $row['price'];
                            $loss = $price !== null && Money::isNegative($price->allAdultProfitUsd());
                        @endphp
                        <tr @class(['bg-danger-50/50 dark:bg-danger-500/5' => $loss])>
                            <td class="px-3 py-2 font-medium">{{ $row['traveler_count'] }}</td>
                            <td class="px-3 py-2">{{ $row['booking_type']->label() }}</td>
                            <td class="px-3 py-2">{{ $row['vehicle']->label() }}</td>

                            @if ($price === null)
                                <td class="px-3 py-2 text-xs text-gray-500 dark:text-gray-400" colspan="7">
                                    {{ __('admin.journey_pricing.preview_not_configured', [
                                        'fields' => collect($row['missing'])
                                            ->map(fn (string $field): string => __('admin.journey_pricing.field_'.$field))
                                            ->implode(', '),
                                    ]) }}
                                </td>
                            @else
                                <td class="px-3 py-2 text-end tabular-nums">{{ Egp::format($price->totalCostEgp) }}</td>
                                <td class="px-3 py-2 text-end tabular-nums">{{ Money::format($price->totalCostUsd) }}</td>
                                <td class="px-3 py-2 text-end font-semibold tabular-nums">{{ Money::formatWithCurrency($price->adultPriceUsd) }}</td>
                                <td class="px-3 py-2 text-end tabular-nums">{{ Money::format($price->allAdultRevenueUsd()) }}</td>
                                <td @class(['px-3 py-2 text-end tabular-nums', 'text-danger-600 dark:text-danger-400 font-semibold' => $loss])>
                                    {{ Money::format($price->allAdultProfitUsd()) }}
                                </td>
                                <td class="px-3 py-2 text-end tabular-nums">{{ Money::format($price->markupPercentage) }}%</td>
                                <td class="px-3 py-2 text-end tabular-nums">{{ Money::format($price->grossMarginPercentage()) }}%</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <p class="text-xs text-gray-500 dark:text-gray-400">
            {{ __('admin.journey_pricing.preview_age_note') }}
        </p>

        @if ($exchangeRate !== null)
            <p class="text-xs text-gray-500 dark:text-gray-400">
                {{ __('admin.journey_pricing.exchange_rate_configured_notice', ['rate' => Egp::format($exchangeRate)]) }}
            </p>
        @else
            <p class="text-xs text-danger-600 dark:text-danger-400">
                {{ __('admin.journey_pricing.exchange_rate_not_configured') }}
            </p>
        @endif
    </div>
@endif
