<div class="space-y-6">
    {{-- The journeys this driver ran, each with the compensation frozen onto
         it at completion. Negotiated per booking, so two lines in one month
         can be agreed quite differently — a flat amount on one and a share
         of the price on another. --}}
    <x-filament::section>
        <x-slot name="heading">{{ __('admin.journey_finance.statement_section_journeys') }}</x-slot>

        @if ($statement->journeyBookings->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('admin.journey_finance.statement_no_journeys') }}</p>
        @else
            <div class="statement-table" tabindex="0" role="region" aria-label="{{ __('admin.transportation_finance.section_monthly_statement') }}">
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
                            <td class="py-2"><bdi dir="ltr">{{ $line['reference'] }}</bdi></td>
                            <td class="py-2">{{ $line['journey'] }}</td>
                            <td class="py-2 text-end"><bdi dir="ltr">{{ $this->money($line['price']) }}</bdi></td>
                            <td class="py-2 text-end"><bdi dir="ltr">{{ $this->money($line['compensation_amount']) }}</bdi></td>
                            <td class="py-2 text-end">
                                {{ $line['has_collection']
                                    ? __('admin.journey_bookings.collection_recorded')
                                    : __('admin.journey_bookings.collection_not_recorded') }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endif
    </x-filament::section>
</div>
