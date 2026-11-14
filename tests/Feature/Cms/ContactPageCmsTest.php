<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Filament\Pages\WebsiteContentSectionsPage;
use App\Filament\Resources\PageSectionResource\Pages\EditPageSection;
use App\Models\Admin;
use App\Models\Faq;
use App\Models\Page;
use App\Models\PageSection;
use Database\Seeders\ContactUsSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Website Content → Contact Us: the page the frontend
 * (vtravel-design/pages/contact.vue) reads from the API.
 *
 * The page's words, its three contact channels, its three request paths and
 * the five questions it answers. The message form is deliberately absent
 * from this content model: its labels are interface text, and submitting it
 * is not part of this work.
 */
class ContactPageCmsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
        $this->seed(ContactUsSeeder::class);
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
        $page = Page::query()->where('key', 'contact-us')->firstOrFail();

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
        return collect($this->getJson('/api/public/pages/contact-us/sections?lang='.$locale)->assertOk()->json('data.sections'))
            ->firstWhere('section_key', $sectionKey);
    }

    // ── Structure ──────────────────────────────────────────────────────────

    public function test_the_page_has_the_blocks_the_frontend_renders_in_design_order(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'contact-us'])
            ->assertOk();

        $this->assertSame(
            ['hero', 'methods', 'form', 'paths', 'service_area', 'faq', 'cta'],
            $component->instance()->getSections()->pluck('section_key')->all(),
        );
    }

    public function test_the_message_forms_fields_are_not_content(): void
    {
        // Only the words around the form are editable: its labels are
        // interface text the site translates itself.
        $component = $this->edit('form');

        $component->assertFormFieldExists('section_form_locales_en.data.subtitle.en')
            ->assertFormFieldDoesNotExist('section_form_locales_en.data.name_label.en')
            ->assertFormFieldDoesNotExist('section_form_locales_en.data.subject_options.en');
    }

    // ── Language tabs ──────────────────────────────────────────────────────

    public function test_a_channel_card_writes_its_label_per_language_and_its_target_once(): void
    {
        $component = $this->edit('methods');
        $row = 'items.record-'.$this->section('methods')->items()->ordered()->first()->getKey();

        foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            $tab = "{$row}.section_item_locales_{$locale}";

            $component->assertFormFieldExists("{$tab}.title.{$locale}")
                ->assertFormFieldExists("{$tab}.description.{$locale}")
                // The link's label — "Open WhatsApp", the address itself.
                ->assertFormFieldExists("{$tab}.data.subtitle.{$locale}");
        }

        // The target is shared between languages and stored once.
        $component->assertFormFieldExists("{$row}.link")
            ->assertFormFieldExists("{$row}.icon");
    }

    public function test_saving_one_language_leaves_the_others_untouched(): void
    {
        $this->edit('hero')
            ->fillForm(['data.title.fr' => 'Planifions ce voyage ensemble.'])
            ->call('save')
            ->assertHasNoErrors();

        $data = $this->section('hero')->fresh()->data;

        $this->assertSame('Planifions ce voyage ensemble.', $data['title']['fr']);
        $this->assertSame('Let’s plan the journey together.', $data['title']['en']);
        $this->assertSame('让我们一起规划这段旅程。', $data['title']['zh']);
    }

    // ── Seeding ────────────────────────────────────────────────────────────

    public function test_seeding_writes_the_channels_paths_and_questions_in_five_languages(): void
    {
        $expected = ['methods' => 3, 'paths' => 3, 'faq' => 5];

        foreach ($expected as $sectionKey => $count) {
            $items = $this->section($sectionKey)->items()->ordered()->get();

            $this->assertCount($count, $items, "The {$sectionKey} list has the wrong number of rows.");

            foreach (['en', 'fr', 'de', 'ru', 'zh'] as $locale) {
                $this->assertNotEmpty($items->first()->getTranslation('title', $locale, false));
            }
        }
    }

    public function test_the_whatsapp_channel_holds_no_address_of_its_own(): void
    {
        $whatsapp = $this->section('methods')->items()->ordered()->first();

        $this->assertSame('whatsapp', $whatsapp->icon);
        // The WhatsApp address lives in Settings → Social, so there is never
        // a second copy of the number to keep in step.
        $this->assertNull($whatsapp->link);
    }

    public function test_the_email_channels_point_at_real_addresses(): void
    {
        $channels = $this->section('methods')->items()->ordered()->get();

        $this->assertSame('mailto:hello@thevtravel.com', $channels[1]->link);
        $this->assertSame('mailto:support@thevtravel.com', $channels[2]->link);
    }

    // ── Public API ─────────────────────────────────────────────────────────

    public function test_the_api_serves_the_page_in_each_content_language(): void
    {
        $expected = [
            'en' => 'Let’s plan the journey together.',
            'fr' => 'Planifions votre voyage ensemble.',
            'de' => 'Planen wir Ihre Reise gemeinsam.',
            'ru' => 'Давайте спланируем путешествие вместе.',
            'zh' => '让我们一起规划这段旅程。',
        ];

        foreach ($expected as $locale => $title) {
            $this->assertSame($title, $this->apiSection('hero', $locale)['title']);
        }
    }

    public function test_a_channel_card_is_served_with_its_label_target_and_icon(): void
    {
        $methods = $this->apiSection('methods', 'zh');

        $this->assertCount(3, $methods['items']);
        $this->assertSame('通过 WhatsApp 联系我们', $methods['items'][0]['title']);
        $this->assertSame('打开 WhatsApp', $methods['items'][0]['subtitle']);
        $this->assertSame('whatsapp', $methods['items'][0]['icon']);
        $this->assertNull($methods['items'][0]['link']);
        $this->assertSame('mailto:hello@thevtravel.com', $methods['items'][1]['link']);
    }

    public function test_the_service_area_block_serves_both_paragraphs_and_its_button(): void
    {
        $area = $this->apiSection('service_area');

        $this->assertSame('We create private journeys and transfers across Egypt.', $area['body']);
        $this->assertStringContainsString("\n", $area['sub_body']);
        $this->assertSame('/journeys', $area['data']['cta_url']);
    }

    public function test_the_pages_own_questions_are_its_rows_not_faq_records(): void
    {
        $faq = $this->apiSection('faq', 'de');

        $this->assertCount(5, $faq['items']);
        $this->assertNotEmpty($faq['items'][0]['title']);
        $this->assertNotEmpty($faq['items'][0]['description']);
        // The FAQ page publishes its own, larger catalogue; this block is the
        // contact page's copy and adds no chip to that page's filter.
        $this->assertSame(0, Faq::query()->count());
    }

    public function test_a_missing_translation_falls_back_to_english(): void
    {
        $hero = $this->section('hero');
        $data = $hero->data;
        $data['title']['ru'] = '';
        $hero->update(['data' => $data]);

        $this->assertSame('Let’s plan the journey together.', $this->apiSection('hero', 'ru')['title']);
    }

    public function test_only_published_rows_are_served(): void
    {
        $this->section('paths')->items()->ordered()->first()->update(['status' => ContentStatus::Draft]);

        $this->assertCount(2, $this->apiSection('paths')['items']);
    }

    public function test_the_page_carries_seo_metadata_and_the_frontends_own_path(): void
    {
        $page = Page::query()->where('key', 'contact-us')->firstOrFail();

        $this->assertSame('Contact Us | TheVTravel', $page->getTranslation('meta_title', 'en'));
        $this->assertSame('联系我们 | TheVTravel', $page->getTranslation('meta_title', 'zh'));
        // The implemented frontend serves this page at /contact.
        $this->assertSame('/contact', $page->getTranslation('public_path', 'en'));
    }
}
