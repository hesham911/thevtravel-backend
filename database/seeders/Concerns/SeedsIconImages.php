<?php

namespace Database\Seeders\Concerns;

use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use App\Support\Content\Definitions\ContentItemFields;
use App\Support\Media\ContentIcon;

/**
 * The default icon artwork for a CMS card.
 *
 * The attaching itself — which file, when, and the rules that keep a re-run
 * from replacing an admin's own artwork — is SeedsContentIcons, shared with
 * every other record whose mark is an uploaded file. This adds the one rule
 * that is specific to a CMS card: nothing at all happens for a section that
 * does not offer icon uploads (ContentItemFields::ICON_UPLOAD), so a list
 * whose rows never had an icon does not gain one.
 */
trait SeedsIconImages
{
    use SeedsContentIcons;

    /**
     * @param  string|null  $defaultSlug  The slug the seeder writes for this
     *                                    row, used only while the row itself
     *                                    carries none.
     */
    protected function seedIconImage(PageSectionItem $item, ?string $defaultSlug = null): void
    {
        if ($item->hasMedia(ContentIcon::LIGHT_COLLECTION)) {
            return;
        }

        $section = $item->pageSection;

        if (! $section instanceof PageSection || ! $this->sectionUsesIconUpload($section)) {
            return;
        }

        $this->seedContentIcon($item, $item->icon ?? $defaultSlug);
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
