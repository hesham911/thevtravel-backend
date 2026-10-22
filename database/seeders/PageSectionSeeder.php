<?php

namespace Database\Seeders;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use App\Support\Content\Definitions\ContentSectionDefinition;
use App\Support\Content\Definitions\PageContentDefinition;
use Illuminate\Database\Seeder;

/**
 * Seeds the page_sections system for every page defined in
 * WebsiteContentDefinitions (home, about-us, privacy-policy,
 * terms-and-conditions, contact-us, booking-call, how-booking-works) —
 * the single source of truth for which Website Content pages/sections exist.
 *
 * Behavior is intentionally seed-once for content: a section's `data` is
 * only written when the row is first created. On every later run, only
 * structural metadata (sort_order, label) is refreshed — an admin's edited
 * content is never touched. The one addition on later runs is backfilling
 * `default_data` keys the row doesn't have at all yet (a field added to a
 * definition after the row was seeded, e.g. the hero's `body`), so
 * a new editorial field renders straight after seeding instead of coming
 * back null; a key that already exists — whatever its value — is left alone.
 *
 * Since Phase 3H, pages/sections are created and matched purely by
 * `key`/`page_id` + `section_key` — the legacy page_key/type/title/
 * subtitle/body/is_public columns no longer exist.
 */
class PageSectionSeeder extends Seeder
{
    /** @var list<string> */
    private const DESIGNED_PAGE_KEYS = [
        'home', 'about-us',
        'privacy-policy', 'terms-and-conditions', 'contact-us',
        'booking-call', 'how-booking-works',
    ];

    public function run(): void
    {
        $registry = app(ContentDefinitionRegistry::class);

        foreach (self::DESIGNED_PAGE_KEYS as $pageKey) {
            $this->seedPage($registry, $pageKey);
        }
    }

    /**
     * Public so a page-scoped seeder can seed only its own page — see
     * HowBookingWorksSeeder, which must not touch any other page's rows.
     */
    public function seedPage(ContentDefinitionRegistry $registry, string $pageKey): void
    {
        $definition = $registry->forPage($pageKey);
        $page = $this->resolvePage($pageKey, $definition);

        foreach ($definition->orderedSections() as $section) {
            $this->seedSection($page, $section);
        }
    }

    /** Looked up by `key`; creates the Page row itself if it doesn't exist yet. */
    private function resolvePage(string $pageKey, PageContentDefinition $definition): Page
    {
        $page = Page::query()->where('key', $pageKey)->first();

        if ($page !== null) {
            return $page;
        }

        return Page::create([
            'key' => $pageKey,
            'label' => $definition->labelEn,
            'status' => ContentStatus::Published,
            'sort_order' => 0,
        ]);
    }

    private function seedSection(Page $page, ContentSectionDefinition $section): void
    {
        $pageSection = PageSection::firstOrCreate(
            ['page_id' => $page->id, 'section_key' => $section->sectionKey],
            [
                'label' => $section->labelEn,
                'data' => $section->defaultData,
                'sort_order' => $section->sortOrder,
                'status' => ContentStatus::Published,
            ]
        );

        // Structural metadata only — never touch status, and only ever ADD
        // data keys (never overwrite) on a section that already existed
        // before this run.
        $pageSection->forceFill([
            'label' => $section->labelEn,
            'sort_order' => $section->sortOrder,
            'data' => $this->backfillMissingKeys($pageSection->data ?? [], $section->defaultData),
        ])->saveQuietly();
    }

    /**
     * Adds keys the row doesn't have yet and nothing else — recursively, so
     * a translation map that predates a locale ({"en": …, "ar": …} before
     * French, German, Russian and Chinese were served) gains the missing
     * languages while every value already stored, seeded or admin-edited,
     * is left exactly as it is. A key that exists with an empty value counts
     * as present: blanking a field is an editorial decision, not a gap.
     *
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    private function backfillMissingKeys(array $existing, array $defaults): array
    {
        foreach ($defaults as $key => $default) {
            if (! array_key_exists($key, $existing)) {
                $existing[$key] = $default;

                continue;
            }

            if (is_array($default) && is_array($existing[$key]) && ! array_is_list($default)) {
                $existing[$key] = $this->backfillMissingKeys($existing[$key], $default);
            }
        }

        return $existing;
    }
}
