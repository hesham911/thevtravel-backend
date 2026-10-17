<?php

namespace App\Http\Controllers\Api\Public\Landing;

use App\Enums\ContentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Public\Landing\ContactUsRequest;
use App\Http\Resources\Api\Public\Landing\PageSectionResource;
use App\Models\ContactMessage;
use App\Models\Page;
use App\Services\Landing\LandingContentCache;
use App\Services\Pages\ContactDetails;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

class ContactUsController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly LandingContentCache $cache,
        private readonly ContactDetails $contactDetails,
    ) {}

    public function show(): JsonResponse
    {
        $data = $this->cache->remember('contact', function (): array {
            $page = Page::query()
                ->where('key', 'contact-us')
                ->with(['sections' => fn ($query) => $query
                    ->where('status', ContentStatus::Published)
                    ->with('items')
                    ->orderBy('sort_order')])
                ->first();

            $content = $page?->sections->firstWhere('section_key', 'hero')
                ?? $page?->sections->firstWhere('section_key', 'content')
                ?? $page?->sections->first();
            $getInTouch = $page?->sections->firstWhere('section_key', 'get_in_touch');
            $contentPayload = $content !== null
                ? (new PageSectionResource($content))->toArray(request())
                : null;

            if ($contentPayload !== null && $getInTouch !== null) {
                $contentPayload['latitude'] = $getInTouch->data['latitude'] ?? null;
                $contentPayload['longitude'] = $getInTouch->data['longitude'] ?? null;
            }

            return [
                'content' => $contentPayload,
                'info' => $this->contactInfo(),
            ];
        });

        return $this->successResponse($data);
    }

    public function store(ContactUsRequest $request): JsonResponse
    {
        ContactMessage::create($request->validated());

        return $this->successResponse(null, __('api.contact.success'), 201);
    }

    /** @return array<string, mixed> */
    private function contactInfo(): array
    {
        $data = $this->contactDetails->publicData();

        return [
            'phone' => $data['phones'][0] ?? null,
            'phones' => $data['phones'],
            'email' => $data['email'],
            'address' => $data['address'],
            'working_hours' => $data['working_hours'],
            'map_url' => $data['map_url'],
            'social' => collect($data['social_media'])->pluck('url', 'platform')->all(),
        ];
    }
}
