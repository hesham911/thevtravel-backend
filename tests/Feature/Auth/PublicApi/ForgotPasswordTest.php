<?php

namespace Tests\Feature\Auth\PublicApi;

use App\Enums\AccountStatus;
use App\Models\PasswordResetOtp;
use App\Models\User;
use App\Notifications\PasswordResetOtpNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ForgotPasswordTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/public/auth/forgot-password';

    private function activeUser(): User
    {
        return User::factory()->create([
            'status' => AccountStatus::Active,
        ]);
    }

    public function test_sends_otp_for_existing_user(): void
    {
        Notification::fake();

        $user = $this->activeUser();

        $this->postJson($this->url, ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('success', true);

        Notification::assertSentTo($user, PasswordResetOtpNotification::class);
    }

    public function test_returns_safe_response_for_unknown_email(): void
    {
        Notification::fake();

        $this->postJson($this->url, ['email' => 'nobody@example.com'])
            ->assertOk()
            ->assertJsonPath('success', true);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('password_reset_otps', 0);
    }

    public function test_otp_is_six_digits(): void
    {
        Notification::fake();

        $user = $this->activeUser();

        $this->postJson($this->url, ['email' => $user->email])->assertOk();

        Notification::assertSentTo($user, PasswordResetOtpNotification::class, function (PasswordResetOtpNotification $notification): bool {
            return strlen($notification->otp) === 6 && ctype_digit($notification->otp);
        });
    }

    public function test_otp_is_stored_hashed_not_plain_text(): void
    {
        Notification::fake();

        $user = $this->activeUser();

        $this->postJson($this->url, ['email' => $user->email])->assertOk();

        $otp = null;
        Notification::assertSentTo($user, PasswordResetOtpNotification::class, function (PasswordResetOtpNotification $notification) use (&$otp): bool {
            $otp = $notification->otp;

            return true;
        });

        $record = PasswordResetOtp::where('email', $user->email)->firstOrFail();

        $this->assertNotEquals($otp, $record->otp_hash);
        $this->assertTrue(Hash::check($otp, $record->otp_hash));
    }

    public function test_second_request_invalidates_previous_otp_request(): void
    {
        Notification::fake();

        $user = $this->activeUser();

        $this->postJson($this->url, ['email' => $user->email])->assertOk();
        $firstId = PasswordResetOtp::where('email', $user->email)->whereNull('consumed_at')->sole()->id;

        $this->postJson($this->url, ['email' => $user->email])->assertOk();

        $this->assertDatabaseMissing('password_reset_otps', ['id' => $firstId]);
        $this->assertEquals(1, PasswordResetOtp::where('email', $user->email)->whereNull('consumed_at')->count());
    }

    public function test_validates_email_format(): void
    {
        $this->postJson($this->url, ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_email_is_required(): void
    {
        $this->postJson($this->url, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_no_registration_routes_exist(): void
    {
        $this->postJson('/api/public/auth/register', [])->assertStatus(404);
    }

    public function test_no_phone_reset_routes_exist(): void
    {
        $this->postJson('/api/public/auth/phone/reset', [])->assertStatus(404);
    }
}
