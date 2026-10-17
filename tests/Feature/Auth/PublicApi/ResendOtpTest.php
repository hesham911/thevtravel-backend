<?php

namespace Tests\Feature\Auth\PublicApi;

use App\Enums\AccountStatus;
use App\Models\PasswordResetOtp;
use App\Models\User;
use App\Notifications\PasswordResetOtpNotification;
use App\Services\Auth\PasswordResetOtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ResendOtpTest extends TestCase
{
    use RefreshDatabase;

    private string $forgotUrl = '/api/public/auth/forgot-password';

    private string $resendUrl = '/api/public/auth/forgot-password/resend';

    private function activeUser(): User
    {
        return User::factory()->create([
            'status' => AccountStatus::Active,
        ]);
    }

    public function test_resend_is_throttled_within_cooldown(): void
    {
        Notification::fake();

        $user = $this->activeUser();

        $this->postJson($this->forgotUrl, ['email' => $user->email])->assertOk();

        $this->postJson($this->resendUrl, ['email' => $user->email])
            ->assertStatus(429)
            ->assertJsonPath('success', false);
    }

    public function test_resend_after_cooldown_sends_new_otp_and_invalidates_previous(): void
    {
        Notification::fake();

        $user = $this->activeUser();

        $this->postJson($this->forgotUrl, ['email' => $user->email])->assertOk();
        $firstId = PasswordResetOtp::where('email', $user->email)->whereNull('consumed_at')->sole()->id;

        $this->travel(61)->seconds();

        $this->postJson($this->resendUrl, ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('password_reset_otps', ['id' => $firstId]);
        $this->assertEquals(1, PasswordResetOtp::where('email', $user->email)->whereNull('consumed_at')->count());

        Notification::assertSentToTimes($user, PasswordResetOtpNotification::class, 2);
    }

    /**
     * The cooldown remainder is a sub-second float straight out of Carbon, and
     * it is interpolated into a message the user reads, so it has to be whole
     * and rounded up — never "wait 59.5 seconds", and never a second short of
     * the real cooldown.
     *
     * The column stores whole seconds, so the half second is created by moving
     * the clock rather than by storing a fractional timestamp.
     */
    public function test_retry_after_is_a_whole_number_of_seconds_rounded_up(): void
    {
        Notification::fake();

        // Pinned to a whole second: the column holds whole seconds, so a frozen
        // instant carrying microseconds would be truncated on the way in and
        // shift the remainder by a fraction.
        $this->travelTo(Carbon::parse('2026-01-01 12:00:00'));

        $user = $this->activeUser();

        // Built directly rather than through the endpoint: an HTTP request does
        // not keep the frozen clock, and the assertion below needs the
        // remainder to be exactly 59.5 seconds.
        PasswordResetOtp::create([
            'email' => $user->email,
            'otp_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
            'resend_available_at' => now()->addSeconds(60),
        ]);

        // Half a second into the 60 second cooldown: 59.5 seconds remain, which
        // a bare cast would floor to 59 and report as over before it is.
        $this->travel(500)->milliseconds();

        $result = app(PasswordResetOtpService::class)->resendOtp($user->email, null, null);

        $this->assertSame('throttled', $result['status']);
        $this->assertIsInt($result['retry_after']);
        $this->assertSame(60, $result['retry_after']);

        $response = $this->postJson($this->resendUrl, ['email' => $user->email])
            ->assertStatus(429);

        $this->assertMatchesRegularExpression(
            '/^Please wait \d+ seconds before requesting another code\.$/',
            $response->json('message')
        );

        // Once the cooldown has elapsed, the resend goes through.
        $this->travel(61)->seconds();

        $this->postJson($this->resendUrl, ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_resend_returns_generic_response_for_unknown_email(): void
    {
        Notification::fake();

        $this->postJson($this->resendUrl, ['email' => 'nobody@example.com'])
            ->assertOk()
            ->assertJsonPath('success', true);

        Notification::assertNothingSent();
    }

    public function test_validates_email_format(): void
    {
        $this->postJson($this->resendUrl, ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }
}
