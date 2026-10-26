<?php

namespace App\Http\Resources\Api\Public;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FaqResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();

        return [
            'id' => $this->id,
            // The question's stable name, which the page uses as the anchor
            // its accordion can be linked to. Null for a question written in
            // the dashboard, which has no import key.
            'slug' => $this->slug,
            'question' => $this->getTranslation('question', $locale),
            'answer' => $this->getTranslation('answer', $locale),
            'sort_order' => $this->sort_order,
            // The slugs of every published category this question is filed
            // under — stable identifiers, so the page's chips keep matching
            // after a category is renamed or translated.
            'categories' => $this->whenLoaded(
                'categories',
                fn () => $this->categories->pluck('slug')->all(),
                [],
            ),
        ];
    }
}
