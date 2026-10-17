<?php

namespace Database\Seeders\Concerns;

use App\Models\Page;

/**
 * Page-level SEO defaults for GET /api/public/pages/{key}, stored on the
 * pages row's translatable meta_title/meta_description columns (edited under
 * Website Content → {page} → Page Settings, and read ahead of any `content`
 * section by PageResource). Each locale is filled only while it is blank,
 * so a value an admin has already typed is never replaced, and re-running
 * is a no-op once every locale has a value.
 */
trait SeedsPageMeta
{
    /** @param  array<string, array<string, string>>  $defaults  attribute => [locale => value] */
    protected function seedPageMeta(Page $page, array $defaults): void
    {
        foreach ($defaults as $attribute => $translations) {
            foreach ($translations as $locale => $value) {
                if (blank($page->getTranslation($attribute, $locale, false))) {
                    $page->setTranslation($attribute, $locale, $value);
                }
            }
        }

        if ($page->isDirty()) {
            $page->save();
        }
    }
}
