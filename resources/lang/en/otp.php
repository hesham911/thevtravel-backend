<?php

return [

    'mail' => [
        'subject' => 'Your password reset code',
        'greeting' => 'Hello!',
        'intro' => 'Use the following code to reset your password:',
        'expiry' => 'This code will expire in :minutes minutes.',
        'ignore' => 'If you did not request a password reset, no further action is required.',
    ],

    'generic_sent' => 'If that email address is in our system, we have sent a verification code.',
    'resend_throttled' => 'Please wait :seconds seconds before requesting another code.',
    'invalid_or_expired_code' => 'This code is invalid or has expired.',
    'too_many_attempts' => 'Too many incorrect attempts. Please request a new code.',
    'otp_verified' => 'Code verified successfully.',
    'invalid_or_expired_request' => 'This reset request is invalid or has expired.',
    'password_reset_success' => 'Your password has been reset successfully.',
    'password_same_as_current' => 'Your new password must be different from your current password.',

    'validation' => [
        'email_required' => 'The email field is required.',
        'email_email' => 'Please provide a valid email address.',
        'otp_required' => 'The verification code is required.',
        'otp_digits' => 'The verification code must be exactly :digits digits.',
        'reset_token_required' => 'The reset token is required.',
        'password_required' => 'The password field is required.',
        'password_confirmed' => 'The password confirmation does not match.',
        'password_min' => 'The password must be at least :min characters.',
    ],

];
