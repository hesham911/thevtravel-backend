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
use Database\Seeders\HowBookingWorksSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Website Content → How Booking Works: the page the frontend
 * (vtravel-design/pages/how-booking-works.vue) now reads from the API.
 *
 * Covers the three things this page introduced — a five-language tabbed
 * editor where every language is its own field and the shared settings are
 * stored once, a seeder that fills only what is missing, and a public
 * endpoint that answers in each of the five content languages and falls
 * back to English for the ones an admin has not written.
 */
class HowBookingWorksCmsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
        $this->seed(HowBookingWorksSeeder::class);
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
        $page = Page::query()->where('key', 'how-booking-works')->firstOrFail();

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
        return collect($this->getJson('/api/public/pages/how-booking-works/sections?lang='.$locale)->assertOk()->json('data.sections'))
            ->firstWhere('section_key', $sectionKey);
    }

    // ── Structure ──────────────────────────────────────────────────────────

    public function test_the_page_has_the_three_sections_the_frontend_renders(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'how-booking-works'])
            ->assertOk();

        $this->assertSame(
            ['hero', 'steps', 'payment_note'],
            $component->instance()->getSections()->pluck('section_key')->all()
        );
    }

    // ── Language tabs ──────────────────────────────────────────────────────

    public function test_the_hero_renders_one_field_per_content_language_and_no_arabic_field(): void
    {
        $component = $this->edit('hero');

        // Each language lives in its own tab, which namespaces its fields —
        // the state they write is still data.<key>.<locale>.
        foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            $tab = "section_hero_locales_{$locale}";

            $component->assertFormFieldExists("{$tab}.data.title.{$locale}")
                ->assertFormFieldExists("{$tab}.data.subtitle.{$locale}")
                ->assertFormFieldExists("{$tab}.data.body.{$locale}")
                ->assertFormFieldExists("{$tab}.data.image_alt.{$locale}");
        }

        $component->assertFormFieldDoesNotExist('section_hero_locales_ar.data.title.ar');
    }

    public function test_saving_one_language_leaves_the_others_untouched(): void
    {
        $this->edit('hero')
            ->fillForm(['data.title.zh' => '预订流程（更新）'])
            ->call('save')
            ->assertHasNoErrors();

        $data = $this->section('hero')->fresh()->data;

        $this->assertSame('预订流程（更新）', $data['title']['zh']);
        $this->assertSame('How booking works', $data['title']['en']);
        $this->assertSame('Comment fonctionne la réservation', $data['title']['fr']);
        $this->assertSame('So funktioniert die Buchung', $data['title']['de']);
        $this->assertSame('Как работает бронирование', $data['title']['ru']);
    }

    public function test_a_step_row_has_a_field_per_language_and_stores_its_icon_once(): void
    {
        $component = $this->edit('steps');

        // Repeater rows are keyed by the row's own id, which MySQL keeps
        // incrementing across tests — read it rather than assuming "1".
        $row = 'items.record-'.$this->section('steps')->items()->ordered()->first()->getKey();

        foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            $tab = "{$row}.section_item_locales_{$locale}";

            $component->assertFormFieldExists("{$tab}.title.{$locale}")
                ->assertFormFieldExists("{$tab}.description.{$locale}");
        }

        // The icon, link and status are shared settings: one field for the
        // row, outside the language tabs.
        $component->assertFormFieldExists("{$row}.icon")
            ->assertFormFieldExists("{$row}.link")
            ->assertFormFieldExists("{$row}.status");
    }

    // ── Seeding ────────────────────────────────────────────────────────────

    public function test_seeding_writes_six_steps_in_five_languages(): void
    {
        $steps = $this->section('steps')->items()->ordered()->get();

        $this->assertCount(6, $steps);
        $this->assertSame(
            ['search', 'booking-calendar', 'person', 'chat', 'checklist', 'pin'],
            $steps->pluck('icon')->all()
        );

        foreach (['en', 'fr', 'de', 'ru', 'zh'] as $locale) {
            $this->assertNotEmpty($steps->first()->getTranslation('title', $locale, false));
            $this->assertNotEmpty($steps->first()->getTranslation('description', $locale, false));
        }
    }

    public function test_reseeding_keeps_admin_edits_and_only_fills_what_is_missing(): void
    {
        $step = $this->section('steps')->items()->ordered()->first();
        $step->setTranslation('title', 'en', 'Browse our journeys');
        $step->forgetTranslation('title', 'zh');
        $step->icon = 'compass';
        $step->save();

        $this->section('hero')->update(['data' => ['title' => ['en' => 'Admin headline']] + $this->section('hero')->data]);

        $this->seed(HowBookingWorksSeeder::class);

        $step = $step->fresh();
        $this->assertSame('Browse our journeys', $step->getTranslation('title', 'en'));
        $this->assertSame('compass', $step->icon);
        $this->assertSame('探索旅程', $step->getTranslation('title', 'zh'));
        $this->assertCount(6, $this->section('steps')->items()->get());
        $this->assertSame('Admin headline', $this->section('hero')->fresh()->data['title']['en']);
    }

    // ── Public API ─────────────────────────────────────────────────────────

    public function test_the_api_serves_the_page_in_each_content_language(): void
    {
        $expected = [
            'en' => 'How booking works',
            'fr' => 'Comment fonctionne la réservation',
            'de' => 'So funktioniert die Buchung',
            'ru' => 'Как работает бронирование',
            'zh' => '预订流程',
        ];

        foreach ($expected as $locale => $title) {
            $this->assertSame($title, $this->apiSection('hero', $locale)['title']);
        }

        $steps = $this->apiSection('steps', 'zh');
        $this->assertSame('六个简单步骤，开启您的旅程', $steps['title']);
        $this->assertCount(6, $steps['items']);
        $this->assertSame('探索旅程', $steps['items'][0]['title']);
        $this->assertSame('search', $steps['items'][0]['icon']);

        $this->assertSame('无需在线支付', $this->apiSection('payment_note', 'zh')['title']);
        $this->assertSame('支付信息', $this->apiSection('payment_note', 'zh')['data']['aria_label']);
    }

    public function test_a_missing_translation_falls_back_to_english(): void
    {
        $hero = $this->section('hero');
        $data = $hero->data;
        $data['title']['zh'] = '';
        unset($data['subtitle']['zh']);
        $hero->update(['data' => $data]);

        $section = $this->apiSection('hero', 'zh');

        $this->assertSame('How booking works', $section['title']);
        $this->assertSame('Simple, private & personal', $section['subtitle']);
    }

    public function test_only_published_steps_are_served(): void
    {
        $step = $this->section('steps')->items()->ordered()->first();
        $step->update(['status' => ContentStatus::Draft]);

        $this->assertCount(5, $this->apiSection('steps')['items']);
    }

    public function test_the_page_carries_seo_metadata_and_a_public_path(): void
    {
        $page = Page::query()->where('key', 'how-booking-works')->firstOrFail();

        $this->assertSame('How Booking Works | TheVTravel', $page->getTranslation('meta_title', 'en'));
        $this->assertSame('预订流程 | TheVTravel', $page->getTranslation('meta_title', 'zh'));
        $this->assertSame('/how-booking-works', $page->getTranslation('public_path', 'en'));
    }

    public function test_an_unseeded_step_slot_is_created_without_touching_the_others(): void
    {
        PageSectionItem::query()->where('page_section_id', $this->section('steps')->id)->where('sort_order', 3)->delete();

        $this->seed(HowBookingWorksSeeder::class);

        $steps = $this->section('steps')->items()->ordered()->get();
        $this->assertCount(6, $steps);
        $this->assertSame('We confirm availability', $steps[2]->getTranslation('title', 'en'));
    }
}
