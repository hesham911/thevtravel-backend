<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\Log;

/**
 * TEMPORARY TEST OTP: Remove after frontend/mobile verification testing.
 *
 * Centralizes the single configured test code so it never appears as a literal
 * in controllers or services. Leaving `auth_features.test_otp_code` null
 * (the default) disables the bypass everywhere at once.
 */
class TestOtpService
{
    /**
     * Whether the submitted code matches the temporarily configured test code.
     *
     * Returns false whenever no test code is configured.
     */
    public function matches(string $submittedCode): bool
    {
        $testCode = config('auth_features.test_otp_code');

        return is_string($testCode)
            && $testCode !== ''
            && hash_equals($testCode, $submittedCode);
    }

    /**
     * Record a successful bypass with non-sensitive context only.
     *
     * The code itself, the full email and the full phone number are never logged.
     */
    public function logUsage(string $flow, string $identifier, ?int $userId = null): void
    {
        Log::warning('Temporary test OTP accepted.', [
            'flow' => $flow,
            'user_id' => $userId,
            'identifier' => $this->mask($identifier),
        ]);
    }

    /**
     * Mask an email or phone number, keeping only enough to correlate logs.
     */
    private function mask(string $identifier): string
    {
        if (str_contains($identifier, '@')) {
            [$local, $domain] = explode('@', $identifier, 2);

            return mb_substr($local, 0, 1).str_repeat('*', max(mb_strlen($local) - 1, 1)).'@'.$domain;
        }

        $visible = mb_substr($identifier, -3);

        return str_repeat('*', max(mb_strlen($identifier) - 3, 0)).$visible;
    }
}
