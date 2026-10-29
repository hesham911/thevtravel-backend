<?php

namespace Database\Seeders\Concerns;

use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use App\Support\Content\Definitions\ContentItemFields;

/**
 * The default icon artwork for a CMS card.
 *
 * A card's mark used to be an icon slug an admin picked from a select, drawn
 * by the frontend's own icon set; it is now an uploaded file and nothing
 * else. So that no card written under the old model is left blank, this
 * attaches the file that stands for the slug the card already carries — one
 * committed SVG per ContentIcons slug in database/seeders/assets/icons,
 * drawn from the very icon the site used to render for it, in the brand
 * orange both themes draw it in.
 *
 * Only the light collection is seeded. Every CMS icon slot renders in
 * `--orange`, which has no dark-theme override, so one file reads correctly
 * in both themes and ContentIcon falls back to it when there is no dark
 * upload — a second, identical file would only be one more thing for an
 * admin to replace twice.
 *
 * Idempotent and never destructive, by the rules the rest of the import
 * follows:
 *
 *  - Attached only while the row's `icon_image` collection is empty, so an
 *    admin's own artwork is never replaced and a re-run never stacks
 *    duplicate media.
 *  - The slug used is the one the row carries now, not the one the seeder
 *    would write: a card whose icon an admin changed keeps the icon it shows
 *    today.
 *  - Nothing at all happens for a section that does not offer icon uploads
 *    (ContentItemFields::ICON_UPLOAD), so a list whose rows never had an
 *    icon does not gain one.
 */
trait SeedsIconImages
{
    /** The committed icon artwork, one file per ContentIcons slug. */
    private const ICON_ASSET_PATH = __DIR__.'/../assets/icons';

    /**
     * @param  string|null  $defaultSlug  The slug the seeder writes for this
     *                                    row, used only while the row itself
     *                                    carries none.
     */
    protected function seedIconImage(PageSectionItem $item, ?string $defaultSlug = null): void
    {
        if ($item->hasMedia('icon_image')) {
            return;
        }

        $section = $item->pageSection;

        if (! $section instanceof PageSection || ! $this->sectionUsesIconUpload($section)) {
            return;
        }

        $slug = $item->icon ?? $defaultSlug;

        if ($slug === null || $slug === '') {
            return;
        }

        $path = self::ICON_ASSET_PATH.'/'.$slug.'.svg';

        if (! is_file($path)) {
            $this->command?->warn("Page content import: no icon artwork for \"{$slug}\", skipped.");

            return;
        }

        $item->addMedia($path)
            ->preservingOriginal()
            ->usingFileName($slug.'.svg')
            ->toMediaCollection('icon_image');
    }

    /**
     * Whether the section's rows carry uploaded icons at all. A section the
     * definitions no longer describe — one renamed or removed since the row
     * was written — counts as not using them, rather than failing the run.
     */
    private function sectionUsesIconUpload(PageSection $section): bool
    {
        $pageKey = $section->page?->key;

        if ($pageKey === null) {
            return false;
        }

        $registry = app(ContentDefinitionRegistry::class);

        if (! $registry->hasSection($pageKey, $section->section_key)) {
            return false;
        }

        return $registry
            ->forSection($pageKey, $section->section_key)
            ->hasItemField(ContentItemFields::ICON_UPLOAD);
    }
}
