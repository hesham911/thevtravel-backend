<?php

namespace App\Http\Controllers\Api\Public\Landing;

use App\Enums\AdminType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Public\Landing\BookingRequest;
use App\Mail\NewBookingMail;
use App\Models\Booking;
use App\Models\Setting;
use App\Support\Api\ApiResponse;
use App\Support\Notifications\BookingNotificationRecipient;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class BookingController extends Controller
{
    use ApiResponse;

    public function availability(Request $request): JsonResponse
    {
        $month = $request->filled('month') ? $request->string('month')->toString() : now()->format('Y-m');

        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return $this->errorResponse('The month must be in the YYYY-MM format.', [], 422);
        }

        $monthStart = Carbon::createFromFormat('Y-m-d', "{$month}-01")->startOfDay();
        $settings = $this->bookingSettings();

        $bookedTimes = Booking::query()
            ->whereBetween('scheduled_at', [$monthStart, $monthStart->copy()->endOfMonth()])
            ->pluck('scheduled_at')
            ->map(fn (Carbon $dateTime): string => $dateTime->format('Y-m-d H:i'))
            ->all();

        $days = [];
        $cursor = $monthStart->copy();

        while ($cursor->month === $monthStart->month) {
            $days[] = $this->dayAvailability($cursor, $settings, $bookedTimes);
            $cursor->addDay();
        }

        return $this->successResponse([
            'month' => $month,
            'meeting_duration_minutes' => $settings['duration'],
            'days' => $days,
        ]);
    }

    public function store(BookingRequest $request): JsonResponse
    {
        try {
            $booking = Booking::create([
                ...$request->validated(),
                'duration_minutes' => (int) $this->bookingSettings()['duration'],
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->errorResponse(__('api.booking.slot_unavailable'), [], 422);
        }

        $this->notifyCompanyOfNewBooking($booking);

        return $this->successResponse(null, __('api.booking.success'), 201);
    }

    /**
     * Tell the company a booking came in.
     *
     * Called from the one place a booking is ever created, immediately after
     * the row exists and only once per created row: a request that fails
     * validation or loses the slot to a concurrent booking returns above and
     * never reaches here, and later status changes made from the dashboard do
     * not pass through this controller at all. That is why this lives here
     * rather than on a model event, which would also fire for every update.
     *
     * The notice is informational, so nothing about it may affect the booking
     * the visitor just made: the row is already committed, the response is the
     * same either way, and both an unresolvable recipient and a mail transport
     * failure are logged and swallowed rather than surfaced.
     */
    private function notifyCompanyOfNewBooking(Booking $booking): void
    {
        $recipient = BookingNotificationRecipient::resolve();

        if ($recipient === null) {
            Log::warning('No recipient could be resolved for the new booking notification; no email was sent.', [
                'booking_id' => $booking->id,
                'config_key' => BookingNotificationRecipient::CONFIG_KEY,
                'env_key' => BookingNotificationRecipient::ENV_KEY,
                'expected_fallback' => 'An admin of type '.AdminType::SuperAdmin->value.' with an email address.',
            ]);

            return;
        }

        try {
            // The company reads its own notices in the application's default
            // locale; the visitor's request locale decides nothing here.
            Mail::to($recipient)
                ->locale(config('app.locale'))
                ->send(new NewBookingMail($booking));
        } catch (Throwable $exception) {
            Log::error('Failed to send the new booking notification email.', [
                'booking_id' => $booking->id,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    /** @return array{working_days: list<int>, start: string, end: string, interval: int, duration: int} */
    private function bookingSettings(): array
    {
        $settings = Setting::query()
            ->whereIn('key', [
                'booking_working_days',
                'booking_start_time',
                'booking_end_time',
                'booking_slot_interval_minutes',
                'booking_meeting_duration_minutes',
            ])
            ->pluck('value', 'key');

        return [
            'working_days' => array_map('intval', explode(',', $settings->get('booking_working_days', '0,1,2,3,4'))),
            'start' => $settings->get('booking_start_time', '10:00'),
            'end' => $settings->get('booking_end_time', '21:00'),
            'interval' => (int) $settings->get('booking_slot_interval_minutes', 60),
            'duration' => (int) $settings->get('booking_meeting_duration_minutes', 30),
        ];
    }

    /**
     * @param  array{working_days: list<int>, start: string, end: string, interval: int, duration: int}  $settings
     * @param  list<string>  $bookedTimes
     * @return array{date: string, is_working_day: bool, slots: list<array{key: string, value: string}>}
     */
    private function dayAvailability(Carbon $day, array $settings, array $bookedTimes): array
    {
        $isWorkingDay = in_array($day->dayOfWeek, $settings['working_days'], true);
        $isPastDay = $day->lt(today());

        $slots = [];

        if ($isWorkingDay && ! $isPastDay) {
            $slotCursor = $day->copy()->setTimeFromTimeString($settings['start']);
            $slotEnd = $day->copy()->setTimeFromTimeString($settings['end']);

            while ($slotCursor->lte($slotEnd)) {
                if ($slotCursor->gt(now()) && ! in_array($slotCursor->format('Y-m-d H:i'), $bookedTimes, true)) {
                    $slots[] = $this->slot($slotCursor);
                }

                $slotCursor->addMinutes($settings['interval']);
            }
        }

        return [
            'date' => $day->format('Y-m-d'),
            'is_working_day' => $isWorkingDay,
            'slots' => $slots,
        ];
    }

    /**
     * Both values derive from the same Carbon instance: `key` is the 24-hour
     * machine time the frontend combines with the date into `scheduled_at`,
     * and `value` is the 12-hour display form with the meridiem translated
     * for the request locale (AM/PM, ص/م). Only `key` is ever compared.
     *
     * @return array{key: string, value: string}
     */
    private function slot(Carbon $time): array
    {
        return [
            'key' => $time->format('H:i'),
            'value' => $time->copy()->locale(app()->getLocale())->translatedFormat('g:i A'),
        ];
    }
}
