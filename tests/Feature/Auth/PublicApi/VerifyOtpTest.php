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

class VerifyOtpTest extends TestCase
{
    use RefreshDatabase;

    private string $forgotUrl = '/api/public/auth/forgot-password';

    private string $verifyUrl = '/api/public/auth/forgot-password/verify-otp';

    private function activeUser(): User
    {
        return User::factory()->create([
            'status' => AccountStatus::Active,
        ]);
    }

    private function requestOtp(User $user): string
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

    public function test_verifies_valid_otp_and_returns_reset_token(): void
    {
        $user = $this->activeUser();
        $otp = $this->requestOtp($user);

        $response = $this->postJson($this->verifyUrl, [
            'email' => $user->email,
            'otp' => $otp,
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertIsString($response->json('data.reset_token'));
        $this->assertNotEmpty($response->json('data.reset_token'));
    }

    public function test_reset_token_is_stored_hashed(): void
    {
        $user = $this->activeUser();
        $otp = $this->requestOtp($user);

        $response = $this->postJson($this->verifyUrl, [
            'email' => $user->email,
            'otp' => $otp,
        ])->assertOk();

        $resetToken = $response->json('data.reset_token');
        $record = PasswordResetOtp::where('email', $user->email)->whereNull('consumed_at')->sole();

        $this->assertNotEquals($resetToken, $record->reset_token_hash);
        $this->assertTrue(Hash::check($resetToken, $record->reset_token_hash));
        $this->assertNotNull($record->verified_at);
    }

    public function test_rejects_incorrect_otp_and_increments_attempts(): void
    {
        $user = $this->activeUser();
        $this->requestOtp($user);

        $this->postJson($this->verifyUrl, [
            'email' => $user->email,
            'otp' => '000000',
        ])->assertStatus(422)->assertJsonPath('success', false);

        $record = PasswordResetOtp::where('email', $user->email)->whereNull('consumed_at')->sole();
        $this->assertEquals(1, $record->attempts);
    }

    public function test_rejects_after_max_attempts_exceeded(): void
    {
        $user = $this->activeUser();
        $this->requestOtp($user);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson($this->verifyUrl, [
                'email' => $user->email,
                'otp' => '000000',
            ])->assertStatus(422);
        }

        $this->postJson($this->verifyUrl, [
            'email' => $user->email,
            'otp' => '000000',
        ])->assertStatus(429);
    }

    public function test_rejects_expired_otp(): void
    {
        $user = $this->activeUser();
        $otp = $this->requestOtp($user);

        $this->travel(11)->minutes();

        $this->postJson($this->verifyUrl, [
            'email' => $user->email,
            'otp' => $otp,
        ])->assertStatus(422);
    }

    public function test_returns_generic_invalid_for_unknown_email(): void
    {
        $this->postJson($this->verifyUrl, [
            'email' => 'nobody@example.com',
            'otp' => '123456',
        ])->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_validates_otp_must_be_six_digits(): void
    {
        $user = $this->activeUser();

        $this->postJson($this->verifyUrl, [
            'email' => $user->email,
            'otp' => '123',
        ])->assertStatus(422)->assertJsonValidationErrors(['otp']);
    }

    public function test_otp_is_required(): void
    {
        $this->postJson($this->verifyUrl, ['email' => 'nobody@example.com'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['otp']);
    }
}
