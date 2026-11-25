<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Filament\Pages\WebsiteContentSectionsPage;
use App\Filament\Resources\PageSectionResource\Pages\EditPageSection;
use App\Models\Admin;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use Database\Seeders\AboutUsSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Website Content → About Us: the page the frontend
 * (vtravel-design/pages/about.vue) reads from the API.
 *
 * Covers the three things every page of this CMS has to get right — a
 * five-language tabbed editor where every language is its own field and the
 * shared settings are stored once, a seeder that fills only what is
 * missing, and a public endpoint that answers in each of the five content
 * languages and falls back to English for the ones an admin has not
 * written — plus the one photo this page actually owns.
 */
class AboutPageCmsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
        $this->seed(AboutUsSeeder::class);
    }

    private function superAdmin(): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::SuperAdmin,
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole('super_admin');

        return $admin;
    }

    private function section(string $sectionKey): PageSection
    {
        $page = Page::query()->where('key', 'about-us')->firstOrFail();

        return PageSection::query()->where('page_id', $page->id)->where('section_key', $sectionKey)->firstOrFail();
    }

    private function edit(string $sectionKey): Testable
    {
        return Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $this->section($sectionKey)->getRouteKey()])
            ->assertOk();
    }

    /** @return array<string, mixed> */
    private function apiSection(string $sectionKey, string $locale = 'en'): array
    {
        return collect($this->getJson('/api/public/pages/about-us/sections?lang='.$locale)->assertOk()->json('data.sections'))
            ->firstWhere('section_key', $sectionKey);
    }

    // ── Structure ──────────────────────────────────────────────────────────

    public function test_the_page_has_the_eight_blocks_the_frontend_renders_in_design_order(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'about-us'])
            ->assertOk();

        $this->assertSame(
            ['hero', 'philosophy', 'route_horizon', 'booking_steps', 'people', 'destinations', 'values', 'cta'],
            $component->instance()->getSections()->pluck('section_key')->all(),
        );
    }

    public function test_a_section_this_design_no_longer_declares_is_archived_rather_than_deleted(): void
    {
        // What an existing database still holds from the starter kit: a
        // published section this page's design has replaced.
        $page = Page::query()->where('key', 'about-us')->firstOrFail();

        $legacy = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'who_we_are',
            'status' => ContentStatus::Published,
            'data' => ['title' => ['en' => 'Who are we?', 'ar' => 'من نحن؟']],
            'sort_order' => 99,
        ]);

        $this->seed(AboutUsSeeder::class);

        $legacy->refresh();

        // The row, its content and its media are kept; it is simply not
        // published any more, so nothing serves it.
        $this->assertSame(ContentStatus::Archived, $legacy->status);
        $this->assertSame('Who are we?', $legacy->data['title']['en']);

        $served = collect($this->getJson('/api/public/pages/about-us/sections')->assertOk()->json('data.sections'))
            ->pluck('section_key');

        $this->assertFalse($served->contains('who_we_are'));
    }

    // ── Language tabs ──────────────────────────────────────────────────────

    public function test_the_hero_renders_one_field_per_content_language_and_no_arabic_field(): void
    {
        $component = $this->edit('hero');

        foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            $tab = "section_hero_locales_{$locale}";

            $component->assertFormFieldExists("{$tab}.data.subtitle.{$locale}")
                ->assertFormFieldExists("{$tab}.data.title.{$locale}")
                ->assertFormFieldExists("{$tab}.data.body.{$locale}")
                ->assertFormFieldExists("{$tab}.data.image_alt.{$locale}");
        }

        $component->assertFormFieldDoesNotExist('section_hero_locales_ar.data.title.ar');
    }

    public function test_saving_one_language_leaves_the_others_untouched(): void
    {
        $this->edit('hero')
            ->fillForm(['data.title.zh' => '埃及之旅，用心规划'])
            ->call('save')
            ->assertHasNoErrors();

        $data = $this->section('hero')->fresh()->data;

        $this->assertSame('埃及之旅，用心规划', $data['title']['zh']);
        $this->assertSame('Egypt, planned with local care', $data['title']['en']);
        $this->assertSame('L’Égypte, organisée avec une attention locale', $data['title']['fr']);
        $this->assertSame('Ägypten, mit lokaler Sorgfalt geplant', $data['title']['de']);
        $this->assertSame('Египет: путешествия с заботой местных экспертов', $data['title']['ru']);
    }

    public function test_a_cards_icon_is_artwork_it_carries_and_not_a_name_it_picks(): void
    {
        $card = $this->section('philosophy')->items()->ordered()->first();
        $row = 'items.record-'.$card->getKey();

        // The icon-name select is gone: a card's mark is the file in its own
        // `icon_image` collection, with an optional dark-theme counterpart.
        $this->edit('philosophy')
            ->assertFormFieldExists("{$row}.icon_image")
            ->assertFormFieldExists("{$row}.icon_image_dark")
            ->assertFormFieldDoesNotExist("{$row}.icon");

        // Seeding gave the card the artwork for the icon it used to draw, so
        // the page kept its marks when the select went away.
        $this->assertSame('lock.svg', $card->getFirstMedia('icon_image')->file_name);
    }

    // ── Seeding ────────────────────────────────────────────────────────────

    public function test_seeding_writes_every_card_list_in_five_languages(): void
    {
        $expected = ['philosophy' => 3, 'route_horizon' => 4, 'booking_steps' => 3, 'destinations' => 5, 'values' => 4];

        foreach ($expected as $sectionKey => $count) {
            $items = $this->section($sectionKey)->items()->ordered()->get();

            $this->assertCount($count, $items, "The {$sectionKey} list has the wrong number of cards.");

            foreach (['en', 'fr', 'de', 'ru', 'zh'] as $locale) {
                $this->assertNotEmpty($items->first()->getTranslation('title', $locale, false));
                $this->assertNotEmpty($items->first()->getTranslation('description', $locale, false));
            }
        }
    }

    public function test_the_team_photo_is_the_real_project_asset(): void
    {
        $media = $this->section('people')->getFirstMedia('image');

        $this->assertNotNull($media);
        $this->assertSame('people-team.webp', $media->file_name);
        $this->assertStringContainsString('people-team', $this->apiSection('people')['media']['image']['url']);
    }

    public function test_reseeding_keeps_every_edit_including_a_cleared_translation(): void
    {
        $card = $this->section('philosophy')->items()->ordered()->first();
        $card->setTranslation('title', 'en', 'Private, always');
        // Deliberately emptied: the import has already offered this row
        // Chinese, so it must not put the old copy back (see
        // SeededTranslations).
        $card->forgetTranslation('title', 'zh');
        $card->icon = 'shield';
        $card->save();

        $hero = $this->section('hero');
        $hero->update(['data' => ['title' => ['en' => 'Admin headline']] + $hero->data]);

        $this->seed(AboutUsSeeder::class);

        $card = $card->fresh();
        $this->assertSame('Private, always', $card->getTranslation('title', 'en'));
        $this->assertSame('shield', $card->icon);
        $this->assertFalse($card->hasTranslation('title', 'zh'));
        $this->assertCount(3, $this->section('philosophy')->items()->get());
        $this->assertSame('Admin headline', $this->section('hero')->fresh()->data['title']['en']);
    }

    public function test_a_language_a_row_has_never_been_offered_is_filled_in_on_the_next_run(): void
    {
        $card = $this->section('philosophy')->items()->ordered()->first();

        // A row imported before a language existed: no value, and no record
        // of ever having been offered one.
        $card->forgetTranslation('title', 'zh');
        $card->save();
        DB::table('seeded_translations')
            ->where('subject_type', $card->getMorphClass())
            ->where('subject_id', $card->getKey())
            ->where('attribute', 'title')
            ->where('locale', 'zh')
            ->delete();

        $this->seed(AboutUsSeeder::class);

        $this->assertSame('私密，始于设计', $card->fresh()->getTranslation('title', 'zh'));
    }

    public function test_reseeding_never_attaches_the_photo_twice(): void
    {
        $this->seed(AboutUsSeeder::class);

        $this->assertSame(1, $this->section('people')->getMedia('image')->count());
    }

    public function test_an_unseeded_card_slot_is_created_without_touching_the_others(): void
    {
        PageSectionItem::query()
            ->where('page_section_id', $this->section('values')->id)
            ->where('sort_order', 2)
            ->delete();

        $this->seed(AboutUsSeeder::class);

        $values = $this->section('values')->items()->ordered()->get();

        $this->assertCount(4, $values);
        $this->assertSame('Support local', $values[1]->getTranslation('title', 'en'));
    }

    // ── Public API ─────────────────────────────────────────────────────────

    public function test_the_api_serves_the_page_in_each_content_language(): void
    {
        $expected = [
            'en' => 'Egypt, planned with local care',
            'fr' => 'L’Égypte, organisée avec une attention locale',
            'de' => 'Ägypten, mit lokaler Sorgfalt geplant',
            'ru' => 'Египет: путешествия с заботой местных экспертов',
            'zh' => '埃及之旅，由本地团队用心规划',
        ];

        foreach ($expected as $locale => $title) {
            $this->assertSame($title, $this->apiSection('hero', $locale)['title']);
        }

        $philosophy = $this->apiSection('philosophy', 'zh');
        $this->assertSame('私人旅行，细节处皆是用心。', $philosophy['title']);
        $this->assertCount(3, $philosophy['items']);
        $this->assertSame('私密，始于设计', $philosophy['items'][0]['title']);
        $this->assertSame('lock', $philosophy['items'][0]['icon']);
    }

    public function test_a_two_line_heading_keeps_its_line_break(): void
    {
        // The frontend draws the route heading on two lines; the break is
        // stored in the field rather than split across two fields, so a
        // language that needs a different number of lines simply has one.
        $this->assertStringContainsString("\n", $this->apiSection('route_horizon')['title']);
    }

    public function test_the_closing_banner_serves_its_button_label_and_target(): void
    {
        $cta = $this->apiSection('cta', 'de');

        $this->assertNotEmpty($cta['title']);
        $this->assertSame('/journeys', $cta['data']['cta_url']);
        $this->assertNotEmpty($cta['data']['cta_text']);
    }

    public function test_a_missing_translation_falls_back_to_english(): void
    {
        $hero = $this->section('hero');
        $data = $hero->data;
        $data['title']['zh'] = '';
        unset($data['subtitle']['zh']);
        $hero->update(['data' => $data]);

        $section = $this->apiSection('hero', 'zh');

        $this->assertSame('Egypt, planned with local care', $section['title']);
        $this->assertSame('About TheVTravel', $section['subtitle']);
    }

    public function test_only_published_cards_are_served(): void
    {
        $this->section('values')->items()->ordered()->first()->update(['status' => ContentStatus::Draft]);

        $this->assertCount(3, $this->apiSection('values')['items']);
    }

    public function test_the_page_carries_seo_metadata_and_the_frontends_own_path(): void
    {
        $page = Page::query()->where('key', 'about-us')->firstOrFail();

        $this->assertSame('About TheVTravel | Egypt, planned with local care', $page->getTranslation('meta_title', 'en'));
        $this->assertSame('关于 TheVTravel | 埃及之旅，由本地团队用心规划', $page->getTranslation('meta_title', 'zh'));
        // The implemented frontend serves this page at /about, not /about-us.
        $this->assertSame('/about', $page->getTranslation('public_path', 'en'));
    }
}
