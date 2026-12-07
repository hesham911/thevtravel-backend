<div class="space-y-6">
    {{-- The departures this driver drove, each with the combined EGP fee
         frozen onto it at completion. One line per operation: the fee covers
         the vehicle, the driver and the whole departure, so the bookings
         column says how many customers travelled under that single fee
         rather than repeating it for each of them.

         The revenue column is dollars and the fee column is pounds, labelled
         as such. They are not comparable and nothing here totals them: the
         customers pay in USD and the driver is owed in EGP. --}}
    <x-filament::section>
        <x-slot name="heading">{{ __('admin.journey_finance.statement_section_journeys') }}</x-slot>

        @if ($statement->journeyDepartures->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('admin.journey_finance.statement_no_journeys') }}</p>
        @else
            <div class="statement-table" tabindex="0" role="region" aria-label="{{ __('admin.transportation_finance.section_monthly_statement') }}">
            <table class="w-full text-start text-sm">
                <thead class="text-xs uppercase text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="py-2 text-start">{{ __('admin.journey_departures.reference') }}</th>
                        <th class="py-2 text-start">{{ __('admin.journey_bookings.journey') }}</th>
                        <th class="py-2 text-end">{{ __('admin.journey_departures.bookings_covered') }}</th>
                        <th class="py-2 text-end">{{ __('admin.journey_bookings.final_price') }}</th>
                        <th class="py-2 text-end">{{ __('admin.journey_departures.field_transportation_fee_earned_egp') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($statement->journeyLines() as $line)
                        <tr>
                            <td class="py-2"><bdi dir="ltr">{{ $line['reference'] }}</bdi></td>
                            <td class="py-2">{{ $line['journey'] }}</td>
                            <td class="py-2 text-end"><bdi dir="ltr">{{ $line['bookings'] }}</bdi></td>
                            <td class="py-2 text-end"><bdi dir="ltr">{{ $this->money($line['revenue']) }}</bdi></td>
                            <td class="py-2 text-end"><bdi dir="ltr">{{ \App\Support\Pricing\Egp::formatWithCurrency($line['transportation_fee_egp']) }}</bdi></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endif
    </x-filament::section>
</div>
