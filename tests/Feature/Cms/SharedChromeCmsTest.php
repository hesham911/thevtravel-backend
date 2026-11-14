<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Enums\SettingValueType;
use App\Filament\Pages\WebsiteContentSectionsPage;
use App\Filament\Resources\PageSectionResource\Pages\EditPageSection;
use App\Models\Admin;
use App\Models\Destination;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\Setting;
use Database\Seeders\RolesPermissionsSeeder;
use Database\Seeders\SharedContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Website Content → Header & Footer: the chrome every page of the frontend
 * draws (vtravel-design/components/SiteHeader.vue and SiteFooter.vue).
 *
 * One request serves the whole thing: the `shared` page's sections carry
 * the words, and the logos, addresses and social links they display are
 * Settings rows merged into the same payload rather than a second copy in
 * the CMS. The footer's Journeys column lists Destination records, so the
 * catalogue and the footer can never disagree.
 */
class SharedChromeCmsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/public/pages/shared/sections';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
        $this->seed(SharedContentSeeder::class);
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
        $page = Page::query()->where('key', 'shared')->firstOrFail();

        return PageSection::query()->where('page_id', $page->id)->where('section_key', $sectionKey)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function apiSection(string $sectionKey, string $locale = 'en'): array
    {
        return collect($this->getJson(self::URL.'?lang='.$locale)->assertOk()->json('data.sections'))
            ->firstWhere('section_key', $sectionKey);
    }

    private function setting(string $key, string $value, SettingValueType $type = SettingValueType::String, string $group = 'general'): Setting
    {
        return Setting::factory()->create([
            'key' => $key,
            'value' => $value,
            'value_type' => $type,
            'group' => $group,
            'is_public' => true,
        ]);
    }

    // ── Structure ──────────────────────────────────────────────────────────

    public function test_the_chrome_has_the_header_its_navigation_the_buttons_the_footer_copy_and_its_four_columns(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'shared'])
            ->assertOk();

        // In the order the chrome reads: the header and its navigation, the
        // buttons the site draws outside any one page, then the footer.
        $this->assertSame(
            ['header', 'header_nav', 'site_buttons', 'footer_brand', 'footer_journeys', 'footer_transfers', 'footer_company', 'footer_help'],
            $component->instance()->getSections()->pluck('section_key')->all(),
        );
    }

    /**
     * The navigation's labels and targets are rows an administrator edits,
     * not words compiled into the site. The one row that is a button rather
     * than a link carries the target the header acts on.
     */
    public function test_the_navigation_labels_and_targets_are_editable_rows(): void
    {
        $response = $this->getJson('/api/public/pages/shared/sections')->assertOk();

        $nav = collect($response->json('data.sections'))->firstWhere('section_key', 'header_nav');

        $this->assertNotNull($nav, 'The header navigation is a section an administrator can edit.');

        $rows = collect($nav['items']);

        $this->assertSame(
            ['Journeys', 'Private Transfers', 'How booking works', 'FAQ', 'About us', 'Contact us'],
            $rows->pluck('title')->all(),
        );
        $this->assertSame(
            ['/journeys', '#transfer', '/how-booking-works', '/faq', '/about', '/contact'],
            $rows->pluck('link')->all(),
        );
    }

    /** The words on the two buttons every page draws, with no second copy anywhere. */
    public function test_the_site_wide_button_labels_are_served_with_the_chrome(): void
    {
        $response = $this->getJson('/api/public/pages/shared/sections')->assertOk();

        $buttons = collect($response->json('data.sections'))->firstWhere('section_key', 'site_buttons');

        $this->assertNotNull($buttons);
        $this->assertSame('Request a transfer', $buttons['data']['transfer_cta']);
        $this->assertSame('Chat on WhatsApp', $buttons['data']['whatsapp_cta']);
    }

    public function test_the_chrome_is_not_a_page_a_visitor_can_open(): void
    {
        $page = Page::query()->where('key', 'shared')->firstOrFail();

        // Drawn around every page rather than being one: no public path, so
        // nothing to put in a sitemap and no canonical URL to claim.
        $this->assertSame([], $page->getTranslations('public_path'));
        $this->assertNull($page->resolvedPublicUrl('en'));
    }

    public function test_the_editor_says_where_the_logos_and_addresses_live(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $this->section('footer_brand')->getRouteKey()])
            ->assertOk()
            ->assertSee(__('admin.cms.shared_chrome_helper'));
    }

    public function test_a_footer_column_is_a_list_of_labels_and_targets_not_a_menu_builder(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $this->section('footer_company')->getRouteKey()])
            ->assertOk();

        $row = 'items.record-'.$this->section('footer_company')->items()->ordered()->first()->getKey();

        foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            $component->assertFormFieldExists("{$row}.section_item_locales_{$locale}.title.{$locale}");
        }

        $component->assertFormFieldExists("{$row}.link")
            // No icons and no photos: the design draws neither.
            ->assertFormFieldDoesNotExist("{$row}.icon")
            ->assertFormFieldDoesNotExist("{$row}.image");
    }

    // ── Seeding ────────────────────────────────────────────────────────────

    public function test_seeding_writes_the_footer_links_in_five_languages(): void
    {
        $expected = ['footer_journeys' => 2, 'footer_transfers' => 4, 'footer_company' => 3, 'footer_help' => 3];

        foreach ($expected as $sectionKey => $count) {
            $items = $this->section($sectionKey)->items()->ordered()->get();

            $this->assertCount($count, $items, "The {$sectionKey} column has the wrong number of links.");

            foreach (['en', 'fr', 'de', 'ru', 'zh'] as $locale) {
                $this->assertNotEmpty($items->first()->getTranslation('title', $locale, false));
            }
        }
    }

    public function test_every_footer_link_points_at_a_route_this_application_serves(): void
    {
        $page = Page::query()->where('key', 'shared')->firstOrFail();

        $links = PageSection::query()
            ->where('page_id', $page->id)
            ->with('items')
            ->get()
            ->flatMap(fn (PageSection $section) => $section->items->pluck('link'))
            ->filter()
            ->unique()
            ->values();

        $this->assertNotEmpty($links);

        foreach ($links as $link) {
            $this->assertMatchesRegularExpression('~^(/|\#|mailto:)~', $link, "{$link} is not a route on this site.");
        }
    }

    // ── What the frontend is served ────────────────────────────────────────

    public function test_the_header_serves_its_button_label_and_logo_description(): void
    {
        $header = $this->apiSection('header', 'zh');

        $this->assertSame('探索旅程', $header['data']['cta_text']);
        $this->assertSame('TheVTravel', $header['data']['logo_alt']);
    }

    public function test_the_logos_are_served_as_urls_and_null_until_one_is_uploaded(): void
    {
        $header = $this->apiSection('header');

        // Unset, the frontend keeps the brand artwork it ships for both
        // themes — which is why this is null rather than a guess.
        $this->assertNull($header['data']['logo_light_url']);
        $this->assertNull($header['data']['logo_dark_url']);

        Storage::disk('filament_public')->put('settings/light.png', 'png');
        Storage::disk('filament_public')->put('settings/dark.png', 'png');
        $this->setting('site_logo', 'settings/light.png', SettingValueType::Image);
        $this->setting('site_logo_dark', 'settings/dark.png', SettingValueType::Image);

        $header = $this->apiSection('header');

        $this->assertStringEndsWith('/storage/settings/light.png', $header['data']['logo_light_url']);
        $this->assertStringEndsWith('/storage/settings/dark.png', $header['data']['logo_dark_url']);
    }

    public function test_the_footer_serves_the_contact_details_from_settings(): void
    {
        $this->setting('contact_email', 'hello@thevtravel.com');
        $this->setting('support_email', 'support@thevtravel.com');
        $this->setting('contact_phones', json_encode(['+20 100 000 0000']), SettingValueType::Json, 'contact');
        $this->setting('social_whatsapp', 'https://wa.me/201000000000', SettingValueType::String, 'social');
        $this->setting('social_instagram', 'https://instagram.com/thevtravel', SettingValueType::String, 'social');

        $footer = $this->apiSection('footer_brand');

        $this->assertSame('hello@thevtravel.com', $footer['data']['email']);
        $this->assertSame('support@thevtravel.com', $footer['data']['support_email']);
        $this->assertSame(
            ['instagram' => 'https://instagram.com/thevtravel', 'whatsapp' => 'https://wa.me/201000000000'],
            collect($footer['data']['social_media'])->pluck('url', 'platform')->sortKeys()->all(),
        );

        // The phone numbers were retired with the Contact Info settings tab.
        // The row above still exists — this is the chrome declining to
        // publish it, not the setting being deleted.
        $this->assertArrayNotHasKey('phones', $footer['data']);
        $this->assertDatabaseHas('settings', ['key' => 'contact_phones']);
    }

    public function test_an_unconfigured_whatsapp_link_is_served_as_nothing_at_all(): void
    {
        $this->setting('social_whatsapp', '', SettingValueType::String, 'social');

        // Every "Chat on WhatsApp" button on the site stays disabled while
        // the address is empty, rather than pointing somewhere wrong.
        $this->assertSame([], $this->apiSection('footer_brand')['data']['social_media']);
    }

    public function test_the_footer_serves_its_copy_and_each_of_its_notes(): void
    {
        $footer = $this->apiSection('footer_brand', 'fr');

        $this->assertStringContainsString("\n", $footer['body'], 'The tagline keeps the line break the design draws.');
        $this->assertNotEmpty($footer['data']['copyright']);
        $this->assertNotEmpty($footer['data']['payment_note']);
        $this->assertNotEmpty($footer['data']['booking_note']);
        $this->assertNotEmpty($footer['data']['reply_note']);
    }

    public function test_the_journeys_column_lists_destination_records_not_editorial_copy(): void
    {
        Destination::factory()->create(['slug' => 'luxor', 'name' => ['en' => 'Luxor', 'fr' => 'Louxor'], 'sort_order' => 1, 'status' => ContentStatus::Published]);
        Destination::factory()->create(['slug' => 'aswan', 'name' => ['en' => 'Aswan'], 'sort_order' => 2, 'status' => ContentStatus::Published]);
        Destination::factory()->create(['slug' => 'draft', 'name' => ['en' => 'Draft'], 'sort_order' => 3, 'status' => ContentStatus::Draft]);

        $column = $this->apiSection('footer_journeys', 'fr');

        $this->assertSame(
            [['slug' => 'luxor', 'name' => 'Louxor', 'journeys_path' => '/journeys?destination=luxor'],
                ['slug' => 'aswan', 'name' => 'Aswan', 'journeys_path' => '/journeys?destination=aswan']],
            $column['data']['destinations'],
        );

        // The column's own rows are its fixed links; the destinations sit
        // between them.
        $this->assertSame(['Tous les voyages', 'Plus de destinations'], array_column($column['items'], 'title'));
    }

    public function test_how_many_destinations_the_column_lists_is_set_in_the_admin(): void
    {
        foreach (range(1, 6) as $index) {
            Destination::factory()->create(['slug' => "place-{$index}", 'sort_order' => $index, 'status' => ContentStatus::Published]);
        }

        $this->assertCount(4, $this->apiSection('footer_journeys')['data']['destinations']);

        $section = $this->section('footer_journeys');
        $section->update(['data' => array_merge($section->data, ['destination_limit' => 2])]);

        $this->assertCount(2, $this->apiSection('footer_journeys')['data']['destinations']);

        $section->update(['data' => array_merge($section->data, ['destination_limit' => 0])]);

        $this->assertSame([], $this->apiSection('footer_journeys')['data']['destinations']);
    }

    public function test_a_missing_translation_falls_back_to_english(): void
    {
        $header = $this->section('header');
        $data = $header->data;
        $data['cta_text']['ru'] = '';
        $header->update(['data' => $data]);

        $this->assertSame('Explore journeys', $this->apiSection('header', 'ru')['data']['cta_text']);
    }

    public function test_an_unpublished_link_is_not_served(): void
    {
        $this->section('footer_help')->items()->ordered()->first()->update(['status' => ContentStatus::Draft]);

        $this->assertCount(2, $this->apiSection('footer_help')['items']);
    }
}
