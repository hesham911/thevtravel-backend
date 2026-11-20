<?php

namespace Tests\Feature;

use App\Models\Journey;
use App\Models\Page;
use App\Models\Setting;
use App\Support\Content\ApprovedContentBaseline;
use App\Support\Localization\PublicLocales;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ApprovedContentBaselineTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_install_is_repeatable_and_contains_no_demo_journeys_or_testimonials(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(DatabaseSeeder::class);
        $first = app(ApprovedContentBaseline::class)->capture();
        $this->seed(DatabaseSeeder::class);
        $this->assertSame($first, app(ApprovedContentBaseline::class)->capture());
        $this->assertSame(3, Journey::query()->count());
        $this->assertDatabaseCount('testimonials', 0);
        $this->assertCount(9, $first['pages']);
        $this->assertNotEmpty($first['faqs']);
        $this->assertLocaleMaps($first);
    }

    public function test_capture_excludes_unrelated_records_and_private_settings(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(DatabaseSeeder::class);
        Page::factory()->create(['key' => 'private-page', 'label' => 'PRIVATE_VALUE']);
        Setting::create(['key' => 'private-secret', 'value' => 'SECRET_VALUE', 'is_public' => false]);
        $snapshot = app(ApprovedContentBaseline::class)->capture();
        $this->assertStringNotContainsString('PRIVATE_VALUE', json_encode($snapshot));
        $this->assertStringNotContainsString('SECRET_VALUE', json_encode($snapshot));
    }

    public function test_reviewed_edits_are_restored_from_the_baseline_and_ordinary_seeding_preserves_them(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(DatabaseSeeder::class);
        $page = Page::where('key', 'home')->firstOrFail();
        $hero = $page->sections()->where('section_key', 'journeys_hero')->firstOrFail();
        $data = $hero->data;
        $data['title']['en'] = 'Reviewed home title';
        $hero->update(['data' => $data, 'sort_order' => 7]);
        $page->sections()->where('section_key', 'why_travel')->firstOrFail()->items()->where('sort_order', 4)->firstOrFail()->forceDelete();
        $baseline = app(ApprovedContentBaseline::class)->capture();
        $path = tempnam(sys_get_temp_dir(), 'cms-baseline-');
        file_put_contents($path, json_encode($baseline));
        config(['cms.approved_baseline_path' => $path]);
        try {
            foreach ($page->sections as $section) {
                $section->items()->withTrashed()->get()->each(fn ($item) => $item->forceDelete());
                $section->forceDelete();
            }
            $page->forceDelete();
            $this->seed(DatabaseSeeder::class);
            $this->assertSame($baseline, app(ApprovedContentBaseline::class)->capture());
            $this->artisan('cms:baseline --check')->assertSuccessful();
        } finally {
            unlink($path);
        }
    }

    public function test_capture_rejects_media_without_a_reviewed_source_asset(): void
    {
        Storage::fake('filament_public');
        $this->seed(DatabaseSeeder::class);
        $page = Page::where('key', 'home')->firstOrFail();
        $hero = $page->sections()->where('section_key', 'journeys_hero')->firstOrFail();
        $hero->addMediaFromString('<svg xmlns="http://www.w3.org/2000/svg"><text>Unapproved upload</text></svg>')->usingFileName('unapproved.svg')->toMediaCollection('image');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('has no matching source-controlled');
        app(ApprovedContentBaseline::class)->capture();
    }

    /** @param array<string|int, mixed> $data */
    private function assertLocaleMaps(array $data, string $field = ''): void
    {
        if (isset($data['en']) && is_string($data['en']) && $data['en'] !== ''
            && $field !== 'public_path' && $data['en'] !== 'TheVTravel'
            && filter_var($data['en'], FILTER_VALIDATE_EMAIL) === false) {
            foreach (PublicLocales::content() as $locale) {
                $this->assertNotEmpty($data[$locale] ?? null, "Missing {$locale} for {$field}");
            }
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $this->assertLocaleMaps($value, (string) $key);
            }
        }
    }
}
