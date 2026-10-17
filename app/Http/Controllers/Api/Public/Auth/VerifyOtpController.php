<?php

namespace App\Http\Controllers\Api\Public\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Public\Auth\VerifyOtpRequest;
use App\Services\Auth\PasswordResetOtpService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

class VerifyOtpController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly PasswordResetOtpService $otpService) {}

    public function __invoke(VerifyOtpRequest $request): JsonResponse
    {
        $result = $this->otpService->verifyOtp(
            $request->string('email')->toString(),
            $request->string('otp')->toString()
        );

        if ($result['status'] === 'too_many_attempts') {
            return $this->errorResponse(
                __('otp.too_many_attempts'),
                ['otp' => [__('otp.too_many_attempts')]],
                429
            );
        }

        if ($result['status'] === 'invalid') {
            return $this->errorResponse(
                __('otp.invalid_or_expired_code'),
                ['otp' => [__('otp.invalid_or_expired_code')]],
                422
            );
        }

        return $this->successResponse(
            ['reset_token' => $result['reset_token']],
            __('otp.otp_verified')
        );
    }
}
