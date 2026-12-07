@php
    use App\Enums\AgeBand;
    use App\Support\Transportation\Money;
@endphp
{{--
    The price this booking will be taken at, calculated by the same service
    the creating action calls — see JourneyBookingResource::quotationData().

    Nothing on this panel is an input and nothing it shows is stored. Every
    figure comes from JourneyBookingPricing::quote(); none of them is a
    total this page worked out, and none of them reaches the database. The
    booking's stored price is recalculated by the action from the journey's
    own costs.

    Customer-facing amounts only. The operating costs, the markup and the
    profit are the company's and stay behind journey_bookings.view_financials
    where the rest of the dashboard keeps them.
--}}
<div class="space-y-4" wire:key="booking-quotation-{{ $state }}">
    @if ($state === 'incomplete')
        <p class="text-sm text-gray-500 dark:text-gray-400">
            {{ __('admin.journey_bookings.quotation_incomplete') }}
        </p>
    @else
        <dl class="grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
            @foreach ($summary as $label => $value)
                <div class="flex min-w-0 items-baseline justify-between gap-3 border-b border-gray-100 py-1 dark:border-white/5">
                    <dt class="shrink-0 text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                    <dd class="min-w-0 break-words text-end font-medium" dir="auto">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>

        @if ($extras !== [])
            <div class="text-sm">
                <p class="text-gray-500 dark:text-gray-400">{{ __('journey_setup.optional_extras') }}</p>
                <p class="font-medium" dir="auto">{{ \App\Support\Localization\LocalizedText::list($extras) }}</p>
            </div>
        @endif
    @endif

    @if ($state === 'refused')
        {{-- The service's own refusal, word for word. No zero stands in for it. --}}
        <div class="rounded-lg bg-danger-50 p-3 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-400">
            <p class="font-medium">{{ __('admin.journey_bookings.quotation_unavailable') }}</p>
            <p dir="auto">{{ $reason }}</p>
        </div>
    @endif

    @if ($state === 'on_request')
        <div class="rounded-lg bg-warning-50 p-3 text-sm text-warning-700 dark:bg-warning-500/10 dark:text-warning-400">
            <p class="font-medium">{{ __('admin.journey_bookings.quotation_on_request') }}</p>
            <p>{{ __('admin.journey_bookings.quotation_on_request_body') }}</p>
        </div>
    @endif

    @if ($state === 'quoted' && $quote !== null)
        <div class="overflow-x-auto">
            <table class="w-full text-start text-sm">
                <thead>
                    <tr class="border-b border-gray-200 dark:border-white/10">
                        <th scope="col" class="px-3 py-2 text-start font-medium">{{ __('admin.journey_bookings.quotation_line') }}</th>
                        <th scope="col" class="px-3 py-2 text-start font-medium">{{ __('admin.journey_bookings.quotation_quantity') }}</th>
                        <th scope="col" class="px-3 py-2 text-start font-medium">{{ __('admin.journey_bookings.quotation_unit') }}</th>
                        <th scope="col" class="px-3 py-2 text-start font-medium">{{ __('admin.journey_bookings.quotation_amount') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($quote->lines as $line)
                        @php
                            $band = $line['band'] ?? null;
                            $name = $band === 'extra'
                                ? ($line['label'] ?? '')
                                : (AgeBand::tryFrom((string) $band)?->label() ?? $band);
                            $age = $line['age'] ?? null;
                        @endphp
                        <tr class="border-b border-gray-100 dark:border-white/5">
                            <td class="px-3 py-2" dir="auto">
                                {{ $name }}@if ($age !== null) <span class="text-gray-500 dark:text-gray-400">({{ __('admin.journey_bookings.quotation_age', ['age' => $age]) }})</span>@endif
                            </td>
                            <td class="px-3 py-2 tabular-nums">{{ $line['quantity'] ?? 1 }}</td>
                            <td class="px-3 py-2 tabular-nums">{{ $line['unit_price'] === null ? '—' : Money::formatWithCurrency($line['unit_price']) }}</td>
                            <td class="px-3 py-2 tabular-nums">{{ $line['amount'] === null ? '—' : Money::formatWithCurrency($line['amount']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <th scope="row" colspan="3" class="px-3 py-2 text-start font-semibold">{{ __('admin.journey_bookings.quotation_total') }}</th>
                        <td class="px-3 py-2 text-base font-semibold tabular-nums">{{ Money::formatWithCurrency($quote->total) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <div class="space-y-1 text-xs text-gray-500 dark:text-gray-400">
            <p>{{ __('admin.journey_bookings.quotation_adult_price', ['price' => Money::formatWithCurrency($quote->baseAdultPrice)]) }}</p>

            {{-- The approved child policy, as it applies to THIS adult price. --}}
            <p>
                {{ __('admin.journey_bookings.quotation_child_policy') }}
                @foreach ($quote->pricedBands() as $index => $band)
                    @php($label = AgeBand::tryFrom($band['band'])?->label() ?? $band['band'])
                    {{ $label }}{{ $band['price'] === null ? ' —' : ' '.Money::formatWithCurrency($band['price']) }}@if ($index < count($quote->pricedBands()) - 1){{ \App\Support\Localization\LocalizedText::separator() }}@endif
                @endforeach
            </p>

            @if ($quote->vehicle() !== null)
                <p>{{ __('admin.journey_bookings.quotation_vehicle', ['vehicle' => $quote->vehicle()->label()]) }}</p>
            @endif

            <p>{{ __('admin.journey_bookings.quotation_recalculated') }}</p>
        </div>
    @endif
</div>
