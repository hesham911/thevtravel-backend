<?php

return [

    /*
     * TEMPORARY TEST OTP: Remove after frontend/mobile verification testing.
     *
     * When set, this code is accepted in place of the real code by the
     * password reset OTP verification flow only. Every other guard (pending
     * request, ownership, attempts, throttling, expiry, consumption) still
     * applies. Set AUTH_TEST_OTP_CODE to an empty value to disable the bypass.
     */
    'test_otp_code' => env('AUTH_TEST_OTP_CODE'),

    'login' => [
        /*
         * Controls whether users with "pending" account status may log in.
         * Suspended and blocked users are always denied regardless of this setting.
         */
        'allow_pending_users' => env('AUTH_ALLOW_PENDING_LOGIN', true),
    ],

    'password_reset' => [
        /*
         * The base URL of the frontend application.
         * Used to construct email links for password reset and email verification.
         */
        'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),

        /*
         * The frontend path appended to frontend_url for the reset-password page.
         * Resulting link: {frontend_url}{path}?token={token}&email={email}
         */
        'path' => env('AUTH_PASSWORD_RESET_PATH', '/reset-password'),

        /*
         * Settings for the OTP-based, stateless password reset API flow
         * (see App\Services\Auth\PasswordResetOtpService).
         */
        'otp' => [
            // Number of digits in the generated OTP code.
            'length' => env('AUTH_PASSWORD_RESET_OTP_LENGTH', 6),

            // How long an OTP / the reset request it belongs to stays valid, in minutes.
            'expire_minutes' => env('AUTH_PASSWORD_RESET_OTP_EXPIRE_MINUTES', 10),

            // Minimum number of seconds a user must wait between resend requests.
            'resend_cooldown_seconds' => env('AUTH_PASSWORD_RESET_OTP_RESEND_COOLDOWN', 60),

            // Maximum number of incorrect OTP verification attempts before the request is rejected.
            'max_attempts' => env('AUTH_PASSWORD_RESET_OTP_MAX_ATTEMPTS', 5),
        ],
    ],

    'email_verification' => [
        /*
         * Frontend redirect paths after email verification attempt.
         * These are appended to FRONTEND_URL.
         */
        'success_path' => env('AUTH_EMAIL_VERIFIED_SUCCESS_PATH', '/email/verified?status=success'),
        'failed_path' => env('AUTH_EMAIL_VERIFIED_FAILED_PATH', '/email/verified?status=failed'),
    ],

    'super_admin' => [
        /*
         * Explicit credentials for initial creation only; no default account
         * or password is installed. Re-seeding preserves existing accounts.
         * Protection of super admin accounts is enforced
         * by AdminType::SuperAdmin, not by comparing against this email.
         */
        'email' => env('SUPER_ADMIN_EMAIL'),
        'password' => env('SUPER_ADMIN_PASSWORD'),
    ],

];
