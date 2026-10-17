<x-mail::message>
# {{ __('booking_notification.heading') }}

{{ __('booking_notification.intro') }}

- **{{ __('booking_notification.fields.reference') }}:** #{{ $booking->id }}
- **{{ __('booking_notification.fields.full_name') }}:** {{ $booking->full_name }}
- **{{ __('booking_notification.fields.email') }}:** {{ $booking->email }}
- **{{ __('booking_notification.fields.phone_number') }}:** {{ $booking->phone_number }}
- **{{ __('booking_notification.fields.scheduled_at') }}:** {{ $booking->scheduled_at->format('Y-m-d H:i') }}
- **{{ __('booking_notification.fields.duration_minutes') }}:** {{ trans_choice('booking_notification.minutes', $booking->duration_minutes) }}
@if (filled($booking->notes))
- **{{ __('booking_notification.fields.notes') }}:** {{ $booking->notes }}
@endif

@if ($dashboardUrl !== null)
<x-mail::button :url="$dashboardUrl">
{{ __('booking_notification.action') }}
</x-mail::button>
@endif
</x-mail::message>
