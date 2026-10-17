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

/**
 * TEMPORARY TEST OTP: Remove this file together with the
 * `auth_features.test_otp_code` config entry once frontend testing is done.
 */
class TestOtpBypassTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_OTP = '999999';

    private string $forgotUrl = '/api/public/auth/forgot-password';

    private string $verifyOtpUrl = '/api/public/auth/forgot-password/verify-otp';

    private string $resetUrl = '/api/public/auth/reset-password';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('auth_features.test_otp_code', self::TEST_OTP);
    }

    private function activeUser(): User
    {
        return User::factory()->create([
            'status' => AccountStatus::Active,
        ]);
    }

    private function requestEmailOtp(User $user): string
    {
        Notification::fake();

        $this->postJson($this->forgotUrl, ['email' => $user->email])->assertOk();

        $otp = null;
        Notification::assertSentTo($user, PasswordResetOtpNotification::class, function (PasswordResetOtpNotification $notification) use (&$otp): bool {
            $otp = $notification->otp;

            return true;
        });

        return $otp;
    }

    // ─── Email OTP ──────────────────────────────────────────────────────────────

    public function test_test_otp_verifies_a_pending_password_reset_challenge(): void
    {
        $user = $this->activeUser();
        $this->requestEmailOtp($user);

        $response = $this->postJson($this->verifyOtpUrl, [
            'email' => $user->email,
            'otp' => self::TEST_OTP,
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertIsString($response->json('data.reset_token'));
        $this->assertNotEmpty($response->json('data.reset_token'));
    }

    public function test_test_otp_returns_a_working_reset_token_stored_hashed(): void
    {
        $user = $this->activeUser();
        $this->requestEmailOtp($user);

        $resetToken = $this->postJson($this->verifyOtpUrl, [
            'email' => $user->email,
            'otp' => self::TEST_OTP,
        ])->assertOk()->json('data.reset_token');

        $record = PasswordResetOtp::where('email', $user->email)->whereNull('consumed_at')->sole();

        $this->assertNotEquals($resetToken, $record->reset_token_hash);
        $this->assertTrue(Hash::check($resetToken, $record->reset_token_hash));
        $this->assertNotNull($record->verified_at);
    }

    public function test_email_otp_record_is_consumed_normally_after_test_otp_reset(): void
    {
        $user = $this->activeUser();
        $this->requestEmailOtp($user);

        $resetToken = $this->postJson($this->verifyOtpUrl, [
            'email' => $user->email,
            'otp' => self::TEST_OTP,
        ])->assertOk()->json('data.reset_token');

        $this->postJson($this->resetUrl, [
            'email' => $user->email,
            'reset_token' => $resetToken,
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertOk();

        $record = PasswordResetOtp::where('email', $user->email)->sole();
        $this->assertNotNull($record->consumed_at);
        $this->assertNull($record->reset_token_hash);
        $this->assertTrue(Hash::check('NewPassword123!', $user->fresh()->password));
    }

    public function test_test_otp_fails_when_no_pending_email_otp_exists(): void
    {
        $user = $this->activeUser();

        $this->postJson($this->verifyOtpUrl, [
            'email' => $user->email,
            'otp' => self::TEST_OTP,
        ])->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_test_otp_cannot_verify_another_emails_challenge(): void
    {
        $owner = $this->activeUser();
        $other = $this->activeUser();

        $this->requestEmailOtp($owner);

        $this->postJson($this->verifyOtpUrl, [
            'email' => $other->email,
            'otp' => self::TEST_OTP,
        ])->assertStatus(422)->assertJsonPath('success', false);

        $this->assertNull(
            PasswordResetOtp::where('email', $owner->email)->sole()->verified_at
        );
    }

    public function test_test_otp_cannot_reuse_a_consumed_email_challenge(): void
    {
        $user = $this->activeUser();
        $this->requestEmailOtp($user);

        $resetToken = $this->postJson($this->verifyOtpUrl, [
            'email' => $user->email,
            'otp' => self::TEST_OTP,
        ])->assertOk()->json('data.reset_token');

        $this->postJson($this->resetUrl, [
            'email' => $user->email,
            'reset_token' => $resetToken,
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertOk();

        // The challenge is consumed: the test OTP must no longer verify it.
        $this->postJson($this->verifyOtpUrl, [
            'email' => $user->email,
            'otp' => self::TEST_OTP,
        ])->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_test_otp_does_not_bypass_email_otp_expiration(): void
    {
        $user = $this->activeUser();
        $this->requestEmailOtp($user);

        $this->travel(11)->minutes();

        $this->postJson($this->verifyOtpUrl, [
            'email' => $user->email,
            'otp' => self::TEST_OTP,
        ])->assertStatus(422);
    }

    public function test_test_otp_does_not_bypass_email_attempt_limit(): void
    {
        $user = $this->activeUser();
        $this->requestEmailOtp($user);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson($this->verifyOtpUrl, [
                'email' => $user->email,
                'otp' => '000000',
            ])->assertStatus(422);
        }

        $this->postJson($this->verifyOtpUrl, [
            'email' => $user->email,
            'otp' => self::TEST_OTP,
        ])->assertStatus(429);
    }

    public function test_resend_cooldown_is_unchanged(): void
    {
        $user = $this->activeUser();
        $this->requestEmailOtp($user);

        $this->postJson('/api/public/auth/forgot-password/resend', ['email' => $user->email])
            ->assertStatus(429);

        $this->travel(61)->seconds();

        $this->postJson('/api/public/auth/forgot-password/resend', ['email' => $user->email])
            ->assertOk();
    }

    public function test_test_otp_still_obeys_request_validation(): void
    {
        $user = $this->activeUser();
        $this->requestEmailOtp($user);

        $this->postJson($this->verifyOtpUrl, [
            'email' => $user->email,
            'otp' => '99999',
        ])->assertStatus(422)->assertJsonValidationErrors(['otp']);
    }

    public function test_real_email_otp_still_verifies_normally(): void
    {
        $user = $this->activeUser();
        $otp = $this->requestEmailOtp($user);

        $this->postJson($this->verifyOtpUrl, [
            'email' => $user->email,
            'otp' => $otp,
        ])->assertOk()->assertJsonPath('success', true);
    }

    public function test_null_config_disables_the_email_bypass(): void
    {
        config()->set('auth_features.test_otp_code', null);

        $user = $this->activeUser();
        $this->requestEmailOtp($user);

        $this->postJson($this->verifyOtpUrl, [
            'email' => $user->email,
            'otp' => self::TEST_OTP,
        ])->assertStatus(422)->assertJsonPath('success', false);
    }

    // ─── Phone OTP ──────────────────────────────────────────────────────────────
    // ─── Rate limiting is untouched ─────────────────────────────────────────────

    public function test_verify_rate_limit_is_unchanged_for_the_test_otp(): void
    {
        // No pending challenge, so per-request attempt counting never starts and
        // the 429 below can only come from the otp-verify throttle (10/minute).
        for ($i = 0; $i < 10; $i++) {
            $this->postJson($this->verifyOtpUrl, [
                'email' => 'nobody@example.com',
                'otp' => self::TEST_OTP,
            ])->assertStatus(422);
        }

        $this->postJson($this->verifyOtpUrl, [
            'email' => 'nobody@example.com',
            'otp' => self::TEST_OTP,
        ])->assertStatus(429);
    }
}
