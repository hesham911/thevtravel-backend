<?php

namespace App\Services\Auth;

use App\Models\PasswordResetOtp;
use App\Models\User;
use App\Notifications\PasswordResetOtpNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class PasswordResetOtpService
{
    public function __construct(private readonly TestOtpService $testOtpService) {}

    /**
     * @return array{status: string, retry_after?: int}
     */
    public function sendOtp(string $email, ?string $ip, ?string $userAgent): array
    {
        $user = User::where('email', $email)->first();

        if (! $user) {
            return ['status' => 'sent'];
        }

        $this->invalidateActiveRequests($email);
        $this->createOtp($user, $ip, $userAgent);

        return ['status' => 'sent'];
    }

    /**
     * @return array{status: string, retry_after?: int}
     */
    public function resendOtp(string $email, ?string $ip, ?string $userAgent): array
    {
        $active = PasswordResetOtp::where('email', $email)
            ->whereNull('consumed_at')
            ->latest('id')
            ->first();

        if ($active && $active->resend_available_at && $active->resend_available_at->isFuture()) {
            return [
                'status' => 'throttled',
                'retry_after' => (int) ceil(now()->diffInSeconds($active->resend_available_at)),
            ];
        }

        $user = User::where('email', $email)->first();

        if (! $user) {
            return ['status' => 'sent'];
        }

        $this->invalidateActiveRequests($email);
        $this->createOtp($user, $ip, $userAgent);

        return ['status' => 'sent'];
    }

    /**
     * @return array{status: string, reset_token?: string}
     */
    public function verifyOtp(string $email, string $otp): array
    {
        $request = $this->findActiveRequest($email);

        if (! $request || $request->isExpired()) {
            return ['status' => 'invalid'];
        }

        if ($request->attempts >= $this->maxAttempts()) {
            return ['status' => 'too_many_attempts'];
        }

        // TEMPORARY TEST OTP: Remove after frontend/mobile verification testing.
        $isTestOtp = $this->testOtpService->matches($otp);

        if (! $isTestOtp && ! Hash::check($otp, $request->otp_hash)) {
            $request->increment('attempts');

            return ['status' => 'invalid'];
        }

        if ($isTestOtp) {
            $this->testOtpService->logUsage('password_reset_email_otp', $email);
        }

        $resetToken = Str::random(64);

        $request->forceFill([
            'verified_at' => now(),
            'reset_token_hash' => Hash::make($resetToken),
        ])->save();

        return ['status' => 'verified', 'reset_token' => $resetToken];
    }

    public function resetPassword(string $email, string $resetToken, string $password): string
    {
        $request = $this->findActiveRequest($email);

        if (! $request || $request->isExpired() || ! $request->isVerified()) {
            return 'invalid';
        }

        if (! $request->reset_token_hash || ! Hash::check($resetToken, $request->reset_token_hash)) {
            return 'invalid';
        }

        $user = User::where('email', $email)->first();

        if (! $user) {
            return 'invalid';
        }

        if (Hash::check($password, $user->password)) {
            return 'same_password';
        }

        $user->forceFill(['password' => Hash::make($password)])->save();
        $user->tokens()->delete();

        $request->forceFill([
            'consumed_at' => now(),
            'reset_token_hash' => null,
        ])->save();

        return 'reset';
    }

    private function findActiveRequest(string $email): ?PasswordResetOtp
    {
        return PasswordResetOtp::where('email', $email)
            ->whereNull('consumed_at')
            ->latest('id')
            ->first();
    }

    private function invalidateActiveRequests(string $email): void
    {
        PasswordResetOtp::where('email', $email)
            ->whereNull('consumed_at')
            ->delete();
    }

    private function createOtp(User $user, ?string $ip, ?string $userAgent): PasswordResetOtp
    {
        $otp = $this->generateOtp();
        $expireMinutes = (int) config('auth_features.password_reset.otp.expire_minutes', 10);
        $cooldownSeconds = (int) config('auth_features.password_reset.otp.resend_cooldown_seconds', 60);

        $request = PasswordResetOtp::create([
            'email' => $user->email,
            'otp_hash' => Hash::make($otp),
            'expires_at' => now()->addMinutes($expireMinutes),
            'attempts' => 0,
            'resend_available_at' => now()->addSeconds($cooldownSeconds),
            'ip_address' => $ip,
            'user_agent' => $userAgent,
        ]);

        $user->notify(new PasswordResetOtpNotification($otp, $expireMinutes));

        return $request;
    }

    private function generateOtp(): string
    {
        $length = (int) config('auth_features.password_reset.otp.length', 6);
        $max = (10 ** $length) - 1;

        return str_pad((string) random_int(0, $max), $length, '0', STR_PAD_LEFT);
    }

    private function maxAttempts(): int
    {
        return (int) config('auth_features.password_reset.otp.max_attempts', 5);
    }
}
