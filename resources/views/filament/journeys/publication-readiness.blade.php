{{--
    What this journey still needs before it may be published, always on the
    screen rather than behind a tooltip on a disabled button.

    Read from the SAVED journey — publication is decided by what is stored,
    not by what is typed and not yet saved — so the description says as much,
    and the Publish action rechecks at the moment it is pressed.

    Every group names where on this form to go, because the items are the
    owner's own words for things and not the columns they are kept in.
--}}
@if ($groups === [])
    <p class="fi-color-success text-sm text-success-700 dark:text-success-400">
        {{ __('journey_setup.readiness_ready') }}
    </p>
@else
    <div class="space-y-4">
        <p class="text-sm font-medium text-danger-700 dark:text-danger-400">
            {{ __('journey_setup.readiness_count', ['count' => $total]) }}
        </p>

        <div class="grid gap-4 md:grid-cols-2">
            @foreach ($groups as $group)
                <div class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                    <p class="text-sm font-semibold text-gray-950 dark:text-white">{{ $group['heading'] }}</p>
                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                        {{ __('journey_setup.readiness_where', ['where' => $group['where']]) }}
                    </p>
                    <ul class="mt-2 list-inside list-disc space-y-1 text-sm text-gray-700 dark:text-gray-300">
                        @foreach ($group['items'] as $item)
                            <li>{{ $item }}</li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
        </div>
    </div>
@endif
