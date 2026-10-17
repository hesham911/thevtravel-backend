<?php

namespace App\Http\Controllers\Api\Public\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Public\Auth\ResetPasswordRequest;
use App\Services\Auth\PasswordResetOtpService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

class ResetPasswordController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly PasswordResetOtpService $otpService) {}

    public function __invoke(ResetPasswordRequest $request): JsonResponse
    {
        $status = $this->otpService->resetPassword(
            $request->string('email')->toString(),
            $request->string('reset_token')->toString(),
            $request->string('password')->toString()
        );

        if ($status === 'reset') {
            return $this->successResponse(null, __('otp.password_reset_success'));
        }

        if ($status === 'same_password') {
            return $this->errorResponse(
                __('otp.password_same_as_current'),
                ['password' => [__('otp.password_same_as_current')]],
                422
            );
        }

        return $this->errorResponse(
            __('otp.invalid_or_expired_request'),
            ['email' => [__('otp.invalid_or_expired_request')]],
            422
        );
    }
}
