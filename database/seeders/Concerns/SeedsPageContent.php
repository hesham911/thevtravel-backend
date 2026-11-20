<?php

namespace Database\Seeders\Concerns;

use App\Content\PageContentData;
use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Support\Content\Import\SeededTranslations;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;

/**
 * The shared mechanics every page seeder in this project needs: resolving a
 * page and its sections, importing a section's child rows from
 * database/data/pages, and attaching a real project photo.
 *
 * All of it is scoped and idempotent, by the rules the journey import
 * already follows:
 *
 *  - A child row is created only while its slot — the section plus its
 *    position — is empty, so a card an administrator has edited, reordered
 *    or removed is never recreated or overwritten.
 *  - A language is written once, the first time (see SeededTranslations).
 *    After that the field belongs to whoever edits it: rewritten, translated
 *    further, or deliberately cleared, the import leaves it alone. A row
 *    imported before a language existed still gains that language on the run
 *    that introduces it.
 *  - A row's shared settings (its icon, its link) are written at creation
 *    and then left alone — they are the administrator's to change.
 *  - A photo is attached only while its collection is empty, so changing
 *    text in Filament never disturbs an upload and re-running never stacks
 *    duplicate media.
 *  - A card's icon artwork follows the same rule, for rows that already
 *    exist as much as for new ones, so no card is left without a mark now
 *    that the icon is a file rather than a slug — see SeedsIconImages.
 */
trait SeedsPageContent
{
    use SeedsIconImages;

    /** Real project artwork, copied into this repository so seeding needs no sibling checkout. */
    private const PAGE_ASSET_PATH = __DIR__.'/../assets/pages';

    private ?SeededTranslations $seededTranslations = null;

    protected function pageByKey(string $pageKey): Page
    {
        return Page::query()->where('key', $pageKey)->firstOrFail();
    }

    protected function pageSection(Page $page, string $sectionKey): PageSection
    {
        return PageSection::query()
            ->where('page_id', $page->id)
            ->where('section_key', $sectionKey)
            ->firstOrFail();
    }

    /**
     * Imports one section's child rows from its data file, in list order.
     *
     * Each row's translatable text is filled language by language; `icon`
     * and `link` are shared settings stored once at creation.
     */
    protected function seedSectionItems(PageSection $section, string $dataFile, string $sectionKey): void
    {
        foreach (PageContentData::items($dataFile, $sectionKey) as $index => $row) {
            $this->seedSectionItem($section, $index + 1, $row);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function seedSectionItem(PageSection $section, int $sortOrder, array $row): void
    {
        $translatable = array_filter(
            ['title' => $row['title'] ?? null, 'description' => $row['description'] ?? null],
            fn (mixed $value): bool => is_array($value),
        );

        $data = isset($row['subtitle']) ? ['subtitle' => $row['subtitle']] : [];

        $item = PageSectionItem::query()
            ->where('page_section_id', $section->id)
            ->where('sort_order', $sortOrder)
            ->first();

        if ($item === null) {
            $created = PageSectionItem::create([
                'page_section_id' => $section->id,
                'sort_order' => $sortOrder,
                ...$translatable,
                'icon' => $row['icon'] ?? null,
                'link' => $row['link'] ?? null,
                'data' => $data === [] ? null : $data,
                'status' => ContentStatus::Published,
            ]);

            $created->setRelation('pageSection', $section);

            $this->translations()->markCreated($created, $translatable);
            $this->seedIconImage($created, $row['icon'] ?? null);

            return;
        }

        $changed = false;

        foreach ($translatable as $attribute => $translations) {
            $changed = $this->translations()->fillOnce($item, $attribute, $translations) || $changed;
        }

        $existingData = $item->data ?? [];
        foreach ($data as $key => $defaults) {
            if (! array_key_exists($key, $existingData)) {
                $existingData[$key] = $defaults;
            } elseif (is_array($existingData[$key]) && is_array($defaults)) {
                $existingData[$key] = array_replace($defaults, $existingData[$key]);
            }
        }
        if ($existingData !== ($item->data ?? [])) {
            $item->data = $existingData;
            $changed = true;
        }

        if ($changed) {
            $item->save();
        }

        // Also for a row that already existed: a card written before the
        // icon was artwork has an empty collection and would otherwise be
        // left with no mark at all.
        $item->setRelation('pageSection', $section);
        $this->seedIconImage($item, $row['icon'] ?? null);
    }

    /** A real project photo, attached only while the collection is empty. */
    protected function attachPageAsset(HasMedia&Model $model, string $collection, string $fileName): void
    {
        if ($model->hasMedia($collection)) {
            return;
        }

        $path = self::PAGE_ASSET_PATH.'/'.$fileName;

        if (! is_file($path)) {
            $this->command?->warn("Page content import: missing image {$fileName}, skipped.");

            return;
        }

        $model->addMedia($path)
            ->preservingOriginal()
            ->usingFileName($fileName)
            ->toMediaCollection($collection);
    }

    private function translations(): SeededTranslations
    {
        return $this->seededTranslations ??= app(SeededTranslations::class);
    }
}
