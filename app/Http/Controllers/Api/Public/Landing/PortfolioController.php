<?php

namespace App\Http\Controllers\Api\Public\Landing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Public\Landing\PortfolioRequest;
use App\Mail\CompanyPortfolioMail;
use App\Support\Api\ApiResponse;
use App\Support\Settings\CompanyPortfolio;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * "Future-Ready Insights" on Home: a visitor leaves an email address and gets
 * the company portfolio PDF back as an attachment.
 *
 * The attachment is always the portfolio currently configured under Site
 * Settings → General; the request carries nothing but the address, so it can
 * neither choose nor override the file that is sent.
 */
class PortfolioController extends Controller
{
    use ApiResponse;

    public function store(PortfolioRequest $request): JsonResponse
    {
        $path = CompanyPortfolio::storedPath();

        // No portfolio configured (or the configured file has gone missing):
        // say so in the visitor's language and send nothing. The reason stays
        // internal — the response names no key, disk or path.
        if ($path === null) {
            return $this->errorResponse(__('api.portfolio.unavailable'), [], 422);
        }

        $email = $request->string('email')->toString();

        try {
            Mail::to($email)->send(new CompanyPortfolioMail($path));
        } catch (Throwable $exception) {
            // Transport failures are an infrastructure problem, not something
            // the visitor can act on or should read about.
            Log::error('Failed to send the company portfolio email.', [
                'exception' => $exception->getMessage(),
            ]);

            return $this->errorResponse(__('api.portfolio.send_failed'), [], 500);
        }

        return $this->successResponse(null, __('api.portfolio.success'));
    }
}
