<?php

namespace Tests\Feature\Cms\Concerns;

use App\Models\Page;

trait ApprovesLegalFixtures
{
    /** Explicit editorial approval for fixtures testing the published API contract. */
    private function approveLegalFixtures(): void
    {
        Page::query()->whereIn('key', ['privacy-policy', 'terms-and-conditions'])->get()->each(function (Page $page): void {
            $page->forceFill(['legal_approved_hash' => $page->legalContentHash()])->save();
        });
    }
}
