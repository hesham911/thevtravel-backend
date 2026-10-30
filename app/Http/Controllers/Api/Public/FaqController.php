<?php

namespace App\Http\Controllers\Api\Public;

use App\Enums\ContentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Public\FaqCategoryResource;
use App\Http\Resources\Api\Public\FaqResource;
use App\Models\Faq;
use App\Models\FaqCategory;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The published question catalogue the FAQ page renders.
 *
 * Two endpoints, because the page draws two things: the filter chips
 * (`faq-categories`) and the questions themselves (`faqs`).
 *
 * `faqs` answers with one entry per question, each naming every category it
 * belongs to, rather than with categories that contain questions. A
 * question may answer more than one chip, so a grouped response would send
 * it twice and the page's unfiltered "All questions" state would show it
 * twice; a flat list with its categories attached filters correctly in
 * every state.
 */
class FaqController extends Controller
{
    use ApiResponse;

    public function categories(): JsonResponse
    {
        $categories = FaqCategory::query()
            ->where('status', ContentStatus::Published)
            ->orderBy('sort_order')
            ->orderBy('id')
            // The chip's mark is uploaded artwork on the row.
            ->with('media')
            ->get();

        return $this->successResponse(FaqCategoryResource::collection($categories));
    }

    /**
     * Published questions in display order, optionally narrowed to one
     * category by its slug. An unknown slug matches nothing rather than
     * falling back to everything: a filter that silently stops filtering is
     * worse than an empty list.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Faq::query()
            ->where('status', ContentStatus::Published)
            ->with(['categories' => fn ($categories) => $categories->where('faq_categories.status', ContentStatus::Published)])
            ->orderBy('sort_order')
            ->orderBy('id');

        if ($request->filled('category')) {
            $slug = $request->string('category')->toString();

            $query->whereHas(
                'categories',
                fn ($categories) => $categories
                    ->where('faq_categories.slug', $slug)
                    ->where('faq_categories.status', ContentStatus::Published),
            );
        }

        return $this->successResponse(FaqResource::collection($query->get()));
    }
}
