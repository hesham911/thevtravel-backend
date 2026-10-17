<?php

namespace App\Http\Controllers\Api\Public\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Public\Auth\ResendOtpRequest;
use App\Services\Auth\PasswordResetOtpService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

class ResendOtpController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly PasswordResetOtpService $otpService) {}

    public function __invoke(ResendOtpRequest $request): JsonResponse
    {
        $result = $this->otpService->resendOtp(
            $request->string('email')->toString(),
            $request->ip(),
            $request->userAgent()
        );

        if ($result['status'] === 'throttled') {
            return $this->errorResponse(
                __('otp.resend_throttled', ['seconds' => $result['retry_after']]),
                ['email' => [__('otp.resend_throttled', ['seconds' => $result['retry_after']])]],
                429
            );
        }

        return $this->successResponse(null, __('otp.generic_sent'));
    }
}
