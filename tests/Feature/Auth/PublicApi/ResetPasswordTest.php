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

class ResetPasswordTest extends TestCase
{
    use RefreshDatabase;

    private string $forgotUrl = '/api/public/auth/forgot-password';

    private string $verifyUrl = '/api/public/auth/forgot-password/verify-otp';

    private string $resetUrl = '/api/public/auth/reset-password';

    private function activeUser(): User
    {
        return User::factory()->create([
            'status' => AccountStatus::Active,
            'password' => 'old-password',
        ]);
    }

    private function validResetToken(User $user): string
    {
        Notification::fake();

        $this->postJson($this->forgotUrl, ['email' => $user->email])->assertOk();

        $otp = null;
        Notification::assertSentTo($user, PasswordResetOtpNotification::class, function (PasswordResetOtpNotification $notification) use (&$otp): bool {
            $otp = $notification->otp;

            return true;
        });

        $response = $this->postJson($this->verifyUrl, [
            'email' => $user->email,
            'otp' => $otp,
        ])->assertOk();

        return $response->json('data.reset_token');
    }

    public function test_resets_password_with_valid_reset_token(): void
    {
        $user = $this->activeUser();
        $resetToken = $this->validResetToken($user);

        $this->postJson($this->resetUrl, [
            'reset_token' => $resetToken,
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_updates_user_password(): void
    {
        $user = $this->activeUser();
        $resetToken = $this->validResetToken($user);

        $this->postJson($this->resetUrl, [
            'reset_token' => $resetToken,
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-password-123', $user->fresh()->password));
    }

    public function test_old_password_no_longer_works_after_reset(): void
    {
        $user = $this->activeUser();
        $resetToken = $this->validResetToken($user);

        $this->postJson($this->resetUrl, [
            'reset_token' => $resetToken,
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertOk();

        $this->assertFalse(Hash::check('old-password', $user->fresh()->password));
    }

    public function test_existing_sanctum_tokens_are_revoked_after_reset(): void
    {
        $user = $this->activeUser();
        $user->createToken('api');
        $user->createToken('mobile');
        $this->assertEquals(2, $user->tokens()->count());

        $resetToken = $this->validResetToken($user);

        $this->postJson($this->resetUrl, [
            'reset_token' => $resetToken,
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertOk();

        $this->assertEquals(0, $user->tokens()->count());
    }

    public function test_request_is_marked_consumed_after_successful_reset(): void
    {
        $user = $this->activeUser();
        $resetToken = $this->validResetToken($user);

        $this->postJson($this->resetUrl, [
            'reset_token' => $resetToken,
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertOk();

        $record = PasswordResetOtp::where('email', $user->email)->sole();
        $this->assertNotNull($record->consumed_at);
    }

    public function test_reset_token_cannot_be_reused(): void
    {
        $user = $this->activeUser();
        $resetToken = $this->validResetToken($user);

        $this->postJson($this->resetUrl, [
            'reset_token' => $resetToken,
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertOk();

        $this->postJson($this->resetUrl, [
            'reset_token' => $resetToken,
            'email' => $user->email,
            'password' => 'another-password-456',
            'password_confirmation' => 'another-password-456',
        ])->assertStatus(422);
    }

    public function test_fails_with_invalid_reset_token(): void
    {
        $user = $this->activeUser();

        $this->postJson($this->resetUrl, [
            'reset_token' => 'invalid-token',
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertStatus(422);
    }

    public function test_fails_when_otp_was_never_verified(): void
    {
        Notification::fake();

        $user = $this->activeUser();

        $this->postJson($this->forgotUrl, ['email' => $user->email])->assertOk();

        $this->postJson($this->resetUrl, [
            'reset_token' => 'some-token',
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertStatus(422);
    }

    public function test_fails_when_password_confirmation_does_not_match(): void
    {
        $user = $this->activeUser();
        $resetToken = $this->validResetToken($user);

        $this->postJson($this->resetUrl, [
            'reset_token' => $resetToken,
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'different-password',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
    }

    public function test_validates_password_minimum_length(): void
    {
        $user = $this->activeUser();
        $resetToken = $this->validResetToken($user);

        $this->postJson($this->resetUrl, [
            'reset_token' => $resetToken,
            'email' => $user->email,
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
    }

    public function test_reset_token_field_is_required(): void
    {
        $user = $this->activeUser();

        $this->postJson($this->resetUrl, [
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['reset_token']);
    }

    public function test_fails_when_new_password_matches_current_password(): void
    {
        $user = $this->activeUser();
        $resetToken = $this->validResetToken($user);

        $this->postJson($this->resetUrl, [
            'reset_token' => $resetToken,
            'email' => $user->email,
            'password' => 'old-password',
            'password_confirmation' => 'old-password',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['password'])
            ->assertJsonPath('message', __('otp.password_same_as_current'));
    }

    public function test_password_hash_is_unchanged_when_new_password_matches_current_password(): void
    {
        $user = $this->activeUser();
        $originalHash = $user->fresh()->password;
        $resetToken = $this->validResetToken($user);

        $this->postJson($this->resetUrl, [
            'reset_token' => $resetToken,
            'email' => $user->email,
            'password' => 'old-password',
            'password_confirmation' => 'old-password',
        ])->assertStatus(422);

        $this->assertSame($originalHash, $user->fresh()->password);
    }

    public function test_reset_request_is_not_consumed_when_new_password_matches_current_password(): void
    {
        $user = $this->activeUser();
        $resetToken = $this->validResetToken($user);

        $this->postJson($this->resetUrl, [
            'reset_token' => $resetToken,
            'email' => $user->email,
            'password' => 'old-password',
            'password_confirmation' => 'old-password',
        ])->assertStatus(422);

        $record = PasswordResetOtp::where('email', $user->email)->sole();
        $this->assertNull($record->consumed_at);
    }

    public function test_can_retry_with_a_different_password_after_same_password_rejection(): void
    {
        $user = $this->activeUser();
        $resetToken = $this->validResetToken($user);

        $this->postJson($this->resetUrl, [
            'reset_token' => $resetToken,
            'email' => $user->email,
            'password' => 'old-password',
            'password_confirmation' => 'old-password',
        ])->assertStatus(422);

        $this->postJson($this->resetUrl, [
            'reset_token' => $resetToken,
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-password-123', $user->fresh()->password));
    }
}
