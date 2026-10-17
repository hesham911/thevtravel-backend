<?php

namespace App\Http\Controllers\Api\Public\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Public\Auth\ForgotPasswordRequest;
use App\Services\Auth\PasswordResetOtpService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

class ForgotPasswordController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly PasswordResetOtpService $otpService) {}

    public function __invoke(ForgotPasswordRequest $request): JsonResponse
    {
        $this->otpService->sendOtp($request->string('email')->toString(), $request->ip(), $request->userAgent());

        // Always return a generic response to avoid exposing whether the email exists.
        return $this->successResponse(null, __('otp.generic_sent'));
    }
}
