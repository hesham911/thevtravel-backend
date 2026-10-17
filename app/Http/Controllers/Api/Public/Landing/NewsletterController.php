<?php

namespace App\Http\Controllers\Api\Public\Landing;

use App\Enums\NewsletterStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Public\Landing\NewsletterSubscribeRequest;
use App\Models\NewsletterSubscriber;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

class NewsletterController extends Controller
{
    use ApiResponse;

    public function subscribe(NewsletterSubscribeRequest $request): JsonResponse
    {
        NewsletterSubscriber::updateOrCreate(
            ['email' => $request->string('email')->toString()],
            [
                'status' => NewsletterStatus::Subscribed,
                'subscribed_at' => now(),
                'unsubscribed_at' => null,
            ]
        );

        return $this->successResponse(null, 'Thanks for subscribing! We will keep you updated.', 201);
    }
}
