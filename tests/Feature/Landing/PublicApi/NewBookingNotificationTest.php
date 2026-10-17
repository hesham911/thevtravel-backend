<?php

namespace Tests\Feature\Landing\PublicApi;

use App\Enums\BookingStatus;
use App\Filament\Resources\BookingResource;
use App\Mail\NewBookingMail;
use App\Models\Admin;
use App\Models\Booking;
use App\Support\Notifications\BookingNotificationRecipient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/**
 * POST /api/booking — the internal "New Booking Received" notice sent to the
 * company once a booking row has been created.
 *
 * The booking itself is covered by BookingTest; this file is only about the
 * notification: who receives it, how many go out, and the guarantee that
 * nothing about it can affect the booking the visitor just made.
 */
class NewBookingNotificationTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/booking';

    /** @return array<string, string> */
    private function payload(array $overrides = []): array
    {
        return [
            'full_name' => 'Jane Visitor',
            'email' => 'jane@example.com',
            'phone_number' => '+201234567890',
            'notes' => 'Interested in a brand refresh.',
            'scheduled_at' => Carbon::parse('next monday 14:00')->format('Y-m-d H:i'),
            ...$overrides,
        ];
    }

    private function book(array $overrides = []): TestResponse
    {
        return $this->postJson($this->url, $this->payload($overrides));
    }

    private function assertBookingWasCreated(string $email = 'jane@example.com'): void
    {
        $this->assertDatabaseHas('bookings', ['email' => $email]);
    }

    // ─── Recipient resolution ────────────────────────────────────────────────

    public function test_the_configured_address_receives_the_notification(): void
    {
        config([BookingNotificationRecipient::CONFIG_KEY => 'bookings@company.test']);
        Mail::fake();

        $this->book()->assertStatus(201);

        Mail::assertSent(NewBookingMail::class, fn (NewBookingMail $mail): bool => $mail->hasTo('bookings@company.test'));
    }

    /** The config value wins even when a Super Admin exists. */
    public function test_the_configured_address_takes_priority_over_the_super_admin(): void
    {
        Admin::factory()->superAdmin()->create(['email' => 'root@company.test']);
        config([BookingNotificationRecipient::CONFIG_KEY => 'bookings@company.test']);
        Mail::fake();

        $this->book()->assertStatus(201);

        Mail::assertSent(NewBookingMail::class, function (NewBookingMail $mail): bool {
            return $mail->hasTo('bookings@company.test') && ! $mail->hasTo('root@company.test');
        });
    }

    public function test_without_a_configured_address_the_super_admin_receives_the_notification(): void
    {
        Admin::factory()->superAdmin()->create(['email' => 'root@company.test']);
        config([BookingNotificationRecipient::CONFIG_KEY => null]);
        Mail::fake();

        $this->book()->assertStatus(201);

        Mail::assertSent(NewBookingMail::class, fn (NewBookingMail $mail): bool => $mail->hasTo('root@company.test'));
    }

    /** An env value left blank in .env is an unset value, not an address. */
    public function test_a_blank_configured_address_falls_back_to_the_super_admin(): void
    {
        Admin::factory()->superAdmin()->create(['email' => 'root@company.test']);
        config([BookingNotificationRecipient::CONFIG_KEY => '   ']);
        Mail::fake();

        $this->book()->assertStatus(201);

        Mail::assertSent(NewBookingMail::class, fn (NewBookingMail $mail): bool => $mail->hasTo('root@company.test'));
    }

    /** Ordinary admins are not the fallback: only AdminType::SuperAdmin is. */
    public function test_a_plain_admin_is_not_used_as_the_fallback_recipient(): void
    {
        Admin::factory()->create(['email' => 'editor@company.test']);
        config([BookingNotificationRecipient::CONFIG_KEY => null]);
        Mail::fake();

        $this->book()->assertStatus(201);

        $this->assertBookingWasCreated();
        Mail::assertNothingSent();
    }

    /** A soft-deleted Super Admin is no longer a recipient. */
    public function test_a_soft_deleted_super_admin_is_not_used_as_the_fallback_recipient(): void
    {
        Admin::factory()->superAdmin()->create(['email' => 'root@company.test'])->delete();
        config([BookingNotificationRecipient::CONFIG_KEY => null]);
        Mail::fake();

        $this->book()->assertStatus(201);

        $this->assertBookingWasCreated();
        Mail::assertNothingSent();
    }

    /** No address is hardcoded anywhere: with nothing resolvable, nothing is sent. */
    public function test_with_no_recipient_the_booking_still_succeeds_and_nothing_is_sent(): void
    {
        config([BookingNotificationRecipient::CONFIG_KEY => null]);
        Mail::fake();

        $this->book()
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', __('api.booking.success'));

        $this->assertBookingWasCreated();
        Mail::assertNothingSent();
    }

    public function test_a_missing_recipient_is_logged_as_a_warning_with_diagnostic_context(): void
    {
        config([BookingNotificationRecipient::CONFIG_KEY => null]);
        Mail::fake();
        Log::spy();

        $this->book()->assertStatus(201);

        $booking = Booking::query()->sole();

        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($booking): bool {
            return str_contains($message, 'new booking notification')
                && $context['booking_id'] === $booking->id
                && $context['config_key'] === BookingNotificationRecipient::CONFIG_KEY
                && $context['env_key'] === BookingNotificationRecipient::ENV_KEY;
        });
    }

    // ─── Exactly one email per created booking ───────────────────────────────

    public function test_one_booking_sends_exactly_one_notification(): void
    {
        config([BookingNotificationRecipient::CONFIG_KEY => 'bookings@company.test']);
        Mail::fake();

        $this->book()->assertStatus(201);

        Mail::assertSent(NewBookingMail::class, 1);
    }

    public function test_a_rejected_double_booking_sends_no_second_notification(): void
    {
        config([BookingNotificationRecipient::CONFIG_KEY => 'bookings@company.test']);
        Mail::fake();

        $slot = Carbon::parse('next monday 14:00')->format('Y-m-d H:i');

        $this->book(['scheduled_at' => $slot])->assertStatus(201);
        $this->book(['email' => 'other@example.com', 'scheduled_at' => $slot])
            ->assertStatus(422)
            ->assertJsonPath('message', __('api.booking.slot_unavailable'));

        Mail::assertSent(NewBookingMail::class, 1);
    }

    public function test_a_validation_failure_sends_nothing(): void
    {
        config([BookingNotificationRecipient::CONFIG_KEY => 'bookings@company.test']);
        Mail::fake();

        $this->postJson($this->url, ['email' => 'not-an-email'])->assertStatus(422);

        Mail::assertNothingSent();
    }

    /** Dashboard status changes are not booking creations and send nothing. */
    public function test_updating_a_booking_afterwards_sends_nothing(): void
    {
        config([BookingNotificationRecipient::CONFIG_KEY => 'bookings@company.test']);
        Mail::fake();

        $this->book()->assertStatus(201);

        Booking::query()->sole()->update(['status' => BookingStatus::Confirmed]);

        Mail::assertSent(NewBookingMail::class, 1);
    }

    // ─── Mail failure must not cost the booking ──────────────────────────────

    public function test_a_mail_transport_failure_leaves_the_booking_created(): void
    {
        config([BookingNotificationRecipient::CONFIG_KEY => 'bookings@company.test']);
        Log::spy();

        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('smtp is down'));

        $this->book()
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', __('api.booking.success'));

        $this->assertBookingWasCreated();
        $this->assertSame(1, Booking::query()->count());

        Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context): bool {
            return str_contains($message, 'new booking notification')
                && $context['exception'] === 'smtp is down';
        });
    }

    // ─── Contents ────────────────────────────────────────────────────────────

    /** The real message, built and transported through the array mailer. */
    public function test_the_delivered_notification_carries_the_submitted_booking_details(): void
    {
        config([BookingNotificationRecipient::CONFIG_KEY => 'bookings@company.test']);

        $scheduledAt = Carbon::parse('next monday 14:00');

        $this->book(['scheduled_at' => $scheduledAt->format('Y-m-d H:i')])->assertStatus(201);

        $booking = Booking::query()->sole();
        $messages = Mail::getSymfonyTransport()->messages();

        $this->assertCount(1, $messages);

        $sent = $messages[0]->getOriginalMessage();
        $body = $sent->getHtmlBody();

        $this->assertSame(__('booking_notification.subject', locale: config('app.locale')), $sent->getSubject());
        $this->assertSame('bookings@company.test', $sent->getTo()[0]->getAddress());

        $this->assertStringContainsString((string) $booking->id, $body);
        $this->assertStringContainsString('Jane Visitor', $body);
        $this->assertStringContainsString('jane@example.com', $body);
        $this->assertStringContainsString('+201234567890', $body);
        $this->assertStringContainsString($scheduledAt->format('Y-m-d H:i'), $body);
        $this->assertStringContainsString('Interested in a brand refresh.', $body);
    }

    public function test_the_notification_links_to_the_booking_in_the_dashboard(): void
    {
        config([BookingNotificationRecipient::CONFIG_KEY => 'bookings@company.test']);

        $this->book()->assertStatus(201);

        $booking = Booking::query()->sole();
        $expected = BookingResource::getUrl('view', ['record' => $booking], panel: 'admin');
        $body = Mail::getSymfonyTransport()->messages()[0]->getOriginalMessage()->getHtmlBody();

        $this->assertStringContainsString($expected, $body);
    }

    /** Optional fields the visitor left out do not leave empty labels behind. */
    public function test_a_booking_without_notes_omits_the_notes_line(): void
    {
        config([BookingNotificationRecipient::CONFIG_KEY => 'bookings@company.test']);

        $this->book(['notes' => null])->assertStatus(201);

        $body = Mail::getSymfonyTransport()->messages()[0]->getOriginalMessage()->getHtmlBody();

        $this->assertStringNotContainsString(__('booking_notification.fields.notes', locale: config('app.locale')), $body);
        $this->assertStringContainsString('Jane Visitor', $body);
    }

    /**
     * The visitor's own language decides the API response, not the language of
     * the company's internal notice.
     */
    public function test_an_arabic_request_still_sends_the_notice_in_the_default_locale(): void
    {
        config([BookingNotificationRecipient::CONFIG_KEY => 'bookings@company.test']);

        $this->postJson($this->url.'?lang=ar', $this->payload())
            ->assertStatus(201)
            ->assertJsonPath('message', __('api.booking.success', locale: 'ar'));

        $sent = Mail::getSymfonyTransport()->messages()[0]->getOriginalMessage();

        $this->assertSame(__('booking_notification.subject', locale: config('app.locale')), $sent->getSubject());
    }

    // ─── Sender ──────────────────────────────────────────────────────────────

    /**
     * The mailable must not name a sender of its own: no `from` on the
     * envelope and no `from` set on the mailable, so Laravel applies the
     * global `mail.from` from MAIL_FROM_ADDRESS / MAIL_FROM_NAME.
     */
    public function test_the_mailable_does_not_override_the_global_sender(): void
    {
        $mail = new NewBookingMail(Booking::factory()->create());

        $this->assertNull($mail->envelope()->from);
        $this->assertSame([], $mail->from);
        $this->assertSame([], $mail->replyTo);
    }

    public function test_the_delivered_notification_uses_the_configured_global_sender(): void
    {
        // Set before the request, because the mailer reads mail.from once,
        // when it is first resolved.
        config([
            'mail.from.address' => 'no-reply@configured-sender.test',
            'mail.from.name' => 'Configured Sender',
            BookingNotificationRecipient::CONFIG_KEY => 'bookings@company.test',
        ]);

        $this->book()->assertStatus(201);

        $from = Mail::getSymfonyTransport()->messages()[0]->getOriginalMessage()->getFrom();

        $this->assertCount(1, $from);
        $this->assertSame('no-reply@configured-sender.test', $from[0]->getAddress());
        $this->assertSame('Configured Sender', $from[0]->getName());
    }

    // ─── The booking endpoint itself is untouched ────────────────────────────

    public function test_the_booking_response_and_row_are_unchanged_by_the_notification(): void
    {
        config([BookingNotificationRecipient::CONFIG_KEY => 'bookings@company.test']);
        Mail::fake();

        $response = $this->book()
            ->assertStatus(201)
            ->assertExactJsonStructure(['success', 'message', 'data']);

        $this->assertTrue($response->json('success'));
        $this->assertNull($response->json('data'));
        $this->assertSame(__('api.booking.success'), $response->json('message'));

        $this->assertDatabaseHas('bookings', [
            'full_name' => 'Jane Visitor',
            'email' => 'jane@example.com',
            'phone_number' => '+201234567890',
            'notes' => 'Interested in a brand refresh.',
            'status' => BookingStatus::Pending->value,
            'duration_minutes' => 30,
        ]);
    }

    public function test_availability_is_unaffected_and_sends_nothing(): void
    {
        config([BookingNotificationRecipient::CONFIG_KEY => 'bookings@company.test']);
        Mail::fake();

        $this->getJson('/api/booking/availability')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['month', 'meeting_duration_minutes', 'days']]);

        Mail::assertNothingSent();
    }
}
