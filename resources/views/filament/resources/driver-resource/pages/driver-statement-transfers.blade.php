<div class="space-y-6">
    {{-- The trips, each with the commission percentage snapshotted on it.
         Two lines in one month can carry different percentages, which is
         exactly what the snapshot exists to preserve. --}}
    <x-filament::section>
        <x-slot name="heading">{{ __('admin.transportation_finance.section_trips') }}</x-slot>

        @if ($statement->completedBookings->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('admin.transportation_finance.statement_no_trips') }}</p>
        @else
            <div class="statement-table" tabindex="0" role="region" aria-label="{{ __('admin.transportation_finance.section_monthly_statement') }}">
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
                            <td class="py-2"><bdi dir="ltr">{{ $line['reference'] }}</bdi></td>
                            <td class="py-2"><bdi dir="ltr">{{ $line['completed_at']?->format('Y-m-d H:i') }}</bdi></td>
                            <td class="py-2 text-end"><bdi dir="ltr">{{ $this->money($line['fare']) }}</bdi></td>
                            <td class="py-2 text-end"><bdi dir="ltr">{{ $this->percentage($line['commission_percentage']) }}</bdi></td>
                            <td class="py-2 text-end"><bdi dir="ltr">{{ $this->money($line['commission_amount']) }}</bdi></td>
                            <td class="py-2 text-end">
                                {{ $line['has_collection']
                                    ? __('admin.transportation_finance.collection_recorded')
                                    : __('admin.transportation_finance.collection_not_recorded') }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endif
    </x-filament::section>
</div>
