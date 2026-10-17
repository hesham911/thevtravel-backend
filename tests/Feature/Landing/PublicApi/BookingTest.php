<?php

namespace Tests\Feature\Landing\PublicApi;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BookingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function freezeToAWorkingDayMorning(): Carbon
    {
        // Working days default to Sun(0)-Thu(4); land on a Sunday well before
        // the slot window closes so "now" never eats into the day's slots.
        $now = Carbon::parse('next sunday')->setTime(6, 0);
        Carbon::setTestNow($now);

        return $now;
    }

    /** Widen the slot window so both a morning and a late-evening slot exist. */
    private function configureSlotWindow(string $start, string $end): void
    {
        Setting::factory()->inGroup('booking')->create(['key' => 'booking_start_time', 'value' => $start]);
        Setting::factory()->inGroup('booking')->create(['key' => 'booking_end_time', 'value' => $end]);
    }

    /** @return array{key: string, value: string}|null */
    private function slotForToday(Carbon $now, string $lang, string $key): ?array
    {
        $response = $this->getJson('/api/booking/availability?month='.$now->format('Y-m').'&lang='.$lang);
        $day = collect($response->json('data.days'))->firstWhere('date', $now->toDateString());

        return collect($day['slots'])->firstWhere('key', $key);
    }

    // ─── GET /api/booking/availability ───────────────────────────────────

    public function test_returns_a_day_entry_for_every_day_in_the_month(): void
    {
        $now = $this->freezeToAWorkingDayMorning();

        $response = $this->getJson('/api/booking/availability?month='.$now->format('Y-m'));

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount($now->daysInMonth, 'data.days');
    }

    public function test_working_day_has_hourly_slots_from_start_to_end(): void
    {
        $now = $this->freezeToAWorkingDayMorning();

        $response = $this->getJson('/api/booking/availability?month='.$now->format('Y-m'));

        $day = collect($response->json('data.days'))->firstWhere('date', $now->toDateString());

        $this->assertTrue($day['is_working_day']);
        $this->assertSame(
            ['10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00', '18:00', '19:00', '20:00', '21:00'],
            array_column($day['slots'], 'key')
        );
        $this->assertSame(
            ['10:00 AM', '11:00 AM', '12:00 PM', '1:00 PM', '2:00 PM', '3:00 PM', '4:00 PM', '5:00 PM', '6:00 PM', '7:00 PM', '8:00 PM', '9:00 PM'],
            array_column($day['slots'], 'value')
        );
    }

    public function test_english_pm_slot_has_24_hour_key_and_12_hour_value(): void
    {
        $now = $this->freezeToAWorkingDayMorning();
        $this->configureSlotWindow('09:00', '22:00');

        $this->assertSame(['key' => '22:00', 'value' => '10:00 PM'], $this->slotForToday($now, 'en', '22:00'));
    }

    public function test_english_am_slot_has_24_hour_key_and_12_hour_value(): void
    {
        $now = $this->freezeToAWorkingDayMorning();
        $this->configureSlotWindow('09:00', '22:00');

        $this->assertSame(['key' => '09:00', 'value' => '9:00 AM'], $this->slotForToday($now, 'en', '09:00'));
    }

    public function test_arabic_pm_slot_uses_localized_meridiem(): void
    {
        $now = $this->freezeToAWorkingDayMorning();
        $this->configureSlotWindow('09:00', '22:00');

        $this->assertSame(['key' => '22:00', 'value' => '10:00 م'], $this->slotForToday($now, 'ar', '22:00'));
    }

    public function test_arabic_am_slot_uses_localized_meridiem(): void
    {
        $now = $this->freezeToAWorkingDayMorning();
        $this->configureSlotWindow('09:00', '22:00');

        $this->assertSame(['key' => '09:00', 'value' => '9:00 ص'], $this->slotForToday($now, 'ar', '09:00'));
    }

    public function test_arabic_slot_values_never_contain_english_meridiem(): void
    {
        $now = $this->freezeToAWorkingDayMorning();
        $this->configureSlotWindow('09:00', '22:00');

        $response = $this->getJson('/api/booking/availability?month='.$now->format('Y-m').'&lang=ar');
        $day = collect($response->json('data.days'))->firstWhere('date', $now->toDateString());

        foreach (array_column($day['slots'], 'value') as $value) {
            $this->assertDoesNotMatchRegularExpression('/AM|PM/', $value);
        }
    }

    public function test_non_working_day_has_no_slots(): void
    {
        $now = $this->freezeToAWorkingDayMorning();
        $friday = $now->copy()->next(Carbon::FRIDAY);
        // Stay within the same month as the frozen "now" for a clean lookup.
        $month = $friday->month === $now->month ? $now->format('Y-m') : $friday->format('Y-m');

        $response = $this->getJson('/api/booking/availability?month='.$month);

        $day = collect($response->json('data.days'))->firstWhere('date', $friday->toDateString());

        $this->assertFalse($day['is_working_day']);
        $this->assertSame([], $day['slots']);
    }

    public function test_booked_slot_is_excluded(): void
    {
        $now = $this->freezeToAWorkingDayMorning();
        Booking::factory()->create(['scheduled_at' => $now->copy()->setTime(11, 0)]);

        $response = $this->getJson('/api/booking/availability?month='.$now->format('Y-m'));

        $day = collect($response->json('data.days'))->firstWhere('date', $now->toDateString());

        $keys = array_column($day['slots'], 'key');
        $this->assertNotContains('11:00', $keys);
        $this->assertContains('10:00', $keys);
    }

    public function test_booked_slot_is_excluded_regardless_of_display_locale(): void
    {
        $now = $this->freezeToAWorkingDayMorning();
        Booking::factory()->create(['scheduled_at' => $now->copy()->setTime(13, 0)]);

        $this->assertNull($this->slotForToday($now, 'ar', '13:00'));
        $this->assertSame(['key' => '14:00', 'value' => '2:00 م'], $this->slotForToday($now, 'ar', '14:00'));
    }

    public function test_past_day_has_no_slots(): void
    {
        $now = $this->freezeToAWorkingDayMorning();

        $response = $this->getJson('/api/booking/availability?month='.$now->format('Y-m'));

        $yesterday = $now->copy()->subDay();
        $day = collect($response->json('data.days'))->firstWhere('date', $yesterday->toDateString());

        $this->assertSame([], $day['slots']);
    }

    public function test_invalid_month_format_is_rejected(): void
    {
        $this->getJson('/api/booking/availability?month=not-a-month')->assertStatus(422);
    }

    public function test_does_not_require_authentication(): void
    {
        $this->getJson('/api/booking/availability')->assertStatus(200);
    }

    // ─── POST /api/booking ───────────────────────────────────────────────

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'full_name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'phone_number' => '+201234567890',
            'scheduled_at' => now()->addDays(3)->setTime(11, 0)->toDateTimeString(),
        ], $overrides);
    }

    public function test_valid_booking_is_created(): void
    {
        $response = $this->postJson('/api/booking', $this->validPayload());

        $response->assertStatus(201)->assertJsonPath('success', true);

        $this->assertDatabaseHas('bookings', [
            'full_name' => 'Jane Doe',
            'email' => 'jane@example.com',
        ]);
    }

    public function test_booking_defaults_to_pending_status_and_configured_duration(): void
    {
        $this->postJson('/api/booking', $this->validPayload())->assertStatus(201);

        $booking = Booking::first();
        $this->assertSame(BookingStatus::Pending, $booking->status);
        $this->assertSame(30, $booking->duration_minutes);
    }

    public function test_double_booking_the_same_slot_is_rejected(): void
    {
        $slot = now()->addDays(3)->setTime(11, 0)->toDateTimeString();

        $this->postJson('/api/booking', $this->validPayload(['scheduled_at' => $slot]))->assertStatus(201);

        $this->postJson('/api/booking', $this->validPayload([
            'scheduled_at' => $slot,
            'email' => 'someone-else@example.com',
        ]))->assertStatus(422);

        $this->assertSame(1, Booking::count());
    }

    public function test_booking_with_24_hour_scheduled_at_built_from_slot_key_is_stored_exactly(): void
    {
        $now = $this->freezeToAWorkingDayMorning();
        $this->configureSlotWindow('09:00', '22:00');

        $slot = $this->slotForToday($now, 'ar', '22:00');
        $scheduledAt = $now->toDateString().' '.$slot['key'].':00';

        $this->postJson('/api/booking', $this->validPayload(['scheduled_at' => $scheduledAt]))->assertStatus(201);

        $this->assertSame($now->toDateString().' 22:00:00', Booking::first()->scheduled_at->toDateTimeString());
        $this->assertNull($this->slotForToday($now, 'en', '22:00'));
    }

    public function test_booking_rejects_the_localized_display_value_as_scheduled_at(): void
    {
        $this->postJson('/api/booking', $this->validPayload(['scheduled_at' => '10:00 م']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['scheduled_at']);
    }

    public function test_scheduled_at_must_be_in_the_future(): void
    {
        $this->postJson('/api/booking', $this->validPayload(['scheduled_at' => now()->subDay()->toDateTimeString()]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['scheduled_at']);
    }

    public function test_required_fields_are_validated(): void
    {
        $this->postJson('/api/booking', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['full_name', 'email', 'phone_number', 'scheduled_at']);
    }

    public function test_does_not_require_authentication_for_store(): void
    {
        $this->postJson('/api/booking', $this->validPayload())->assertStatus(201);
    }

    // ─── POST /api/booking — localization ────────────────────────────────

    public function test_english_success_message(): void
    {
        $this->postJson('/api/booking?lang=en', $this->validPayload())
            ->assertStatus(201)
            ->assertExactJson([
                'success' => true,
                'message' => 'Your booking has been submitted successfully.',
                'data' => null,
            ]);
    }

    public function test_arabic_success_message(): void
    {
        $this->postJson('/api/booking?lang=ar', $this->validPayload())
            ->assertStatus(201)
            ->assertExactJson([
                'success' => true,
                'message' => 'تم إرسال طلب الحجز بنجاح.',
                'data' => null,
            ]);
    }

    public function test_arabic_success_message_via_accept_language_header(): void
    {
        $this->postJson('/api/booking', $this->validPayload(), ['Accept-Language' => 'ar'])
            ->assertStatus(201)
            ->assertJsonPath('message', 'تم إرسال طلب الحجز بنجاح.');
    }

    public function test_english_validation_messages(): void
    {
        $this->postJson('/api/booking?lang=en', [])
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['full_name', 'email', 'phone_number', 'scheduled_at']])
            ->assertJsonPath('message', 'The full name field is required. (and 3 more errors)')
            ->assertJsonPath('errors.full_name.0', 'The full name field is required.')
            ->assertJsonPath('errors.email.0', 'The email field is required.')
            ->assertJsonPath('errors.phone_number.0', 'The phone number field is required.')
            ->assertJsonPath('errors.scheduled_at.0', 'The scheduled at field is required.');

        $this->postJson('/api/booking?lang=en', $this->validPayload(['scheduled_at' => '10:00 م']))
            ->assertStatus(422)
            ->assertJsonPath('errors.scheduled_at.0', 'The scheduled at field must be a valid date.');

        $this->postJson('/api/booking?lang=en', $this->validPayload(['scheduled_at' => now()->subDay()->toDateTimeString()]))
            ->assertStatus(422)
            ->assertJsonPath('errors.scheduled_at.0', 'The scheduled at field must be a date after now.');
    }

    public function test_arabic_validation_messages(): void
    {
        $this->postJson('/api/booking?lang=ar', ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['full_name', 'email', 'phone_number', 'scheduled_at']])
            ->assertJsonPath('message', 'حقل الاسم الكامل مطلوب. (و 3 أخطاء أخرى)')
            ->assertJsonPath('errors.full_name.0', 'حقل الاسم الكامل مطلوب.')
            ->assertJsonPath('errors.email.0', 'يجب أن يكون البريد الإلكتروني صالحًا.')
            ->assertJsonPath('errors.phone_number.0', 'حقل رقم الهاتف مطلوب.')
            ->assertJsonPath('errors.scheduled_at.0', 'حقل موعد الحجز مطلوب.');
    }

    public function test_arabic_scheduled_at_messages_use_a_readable_attribute_name(): void
    {
        $invalidDate = $this->postJson('/api/booking?lang=ar', $this->validPayload(['scheduled_at' => '10:00 م']))
            ->assertStatus(422)
            ->assertJsonPath('errors.scheduled_at.0', 'يجب أن يكون موعد الحجز تاريخًا صالحًا.');

        $pastDate = $this->postJson('/api/booking?lang=ar', $this->validPayload(['scheduled_at' => now()->subDay()->toDateTimeString()]))
            ->assertStatus(422)
            ->assertJsonPath('errors.scheduled_at.0', 'يجب أن يكون موعد الحجز بعد الوقت الحالي.');

        foreach ([$invalidDate, $pastDate] as $response) {
            foreach ($response->json('errors.scheduled_at') as $message) {
                $this->assertStringNotContainsString('scheduled_at', $message);
                $this->assertStringNotContainsString('scheduled at', $message);
                $this->assertStringNotContainsString('now', $message);
            }
        }
    }
}
