<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Filament\Pages\WebsiteContentPageSettingsPage;
use App\Filament\Pages\WebsiteContentSectionsPage;
use App\Filament\Resources\PageSectionItemResource;
use App\Filament\Resources\PageSectionResource\Pages\EditPageSection;
use App\Models\Admin;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Models\TeamMember;
use Database\Seeders\AboutUsSeeder;
use Database\Seeders\PageSectionSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Database\Seeders\TeamMembersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Website Content → About Us → {section} → Edit for every block of
 * design/About Us.png: each field the design needs is an actual rendered
 * Filament input, the Message/Vision, "why" and stat cards are edited
 * inline in the items repeater (with their own image / icon uploads and
 * the stat figure in the row's `data.value`), and the Team section never
 * grows a CMS copy of the Team Members.
 */
class AboutUsDesignSectionsAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
        $this->seed(PageSectionSeeder::class);
        $this->seed(TeamMembersSeeder::class);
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
        return collect($this->getJson('/api/public/pages/about-us?lang='.$locale)->assertOk()->json('data.sections'))
            ->firstWhere('section_key', $sectionKey);
    }

    // ── Navigation ─────────────────────────────────────────────────────────

    public function test_website_content_lists_every_about_section_in_design_order(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'about-us'])
            ->assertOk();

        $this->assertSame(
            ['hero', 'who_we_are', 'why_choose_us', 'stats', 'team'],
            $component->instance()->getSections()->pluck('section_key')->all()
        );
    }

    public function test_page_settings_loads_the_seeded_seo_meta_and_saves_admin_edits(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => 'about-us'])
            ->assertOk()
            ->assertFormSet([
                'meta_title.en' => 'About Pulvent | Technology, Creativity & Digital Impact',
                'meta_title.ar' => 'عن Pulvent | التقنية والإبداع والتأثير الرقمي',
                'meta_description.en' => 'Learn about Pulvent, our vision, our team, and how we combine technology, creativity, and expertise to help businesses grow and create real digital impact.',
            ]);

        $component->set('data.meta_title.en', 'About Us | Example Site')
            ->set('data.meta_description.ar', 'وصف محدّث')
            ->call('save')
            ->assertHasNoErrors();

        $page = Page::query()->where('key', 'about-us')->firstOrFail();
        $this->assertSame('About Us | Example Site', $page->getTranslation('meta_title', 'en'));
        $this->assertSame('وصف محدّث', $page->getTranslation('meta_description', 'ar'));

        $this->seed(AboutUsSeeder::class);

        $this->getJson('/api/public/pages/about-us?lang=en')->assertJsonPath('data.meta_title', 'About Us | Example Site');
        $this->getJson('/api/public/pages/about-us?lang=ar')->assertJsonPath('data.meta_description', 'وصف محدّث');
    }

    // ── Hero ───────────────────────────────────────────────────────────────

    public function test_hero_edits_title_subtitle_body_and_background(): void
    {
        $this->edit('hero')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.title.ar')
            ->assertFormFieldExists('data.subtitle.en')
            ->assertFormFieldExists('data.subtitle.ar')
            ->assertFormFieldExists('data.body.en')
            ->assertFormFieldExists('data.body.ar')
            ->assertFormFieldExists('background')
            ->assertFormFieldDoesNotExist('items')
            ->assertFormSet([
                'data.title.en' => 'Meet Pulvent.',
                'data.subtitle.en' => 'Technology. Creativity. Real Impact.',
                'data.title.ar' => 'تعرّف على بولفنت.',
            ]);
    }

    public function test_saving_the_hero_subtitle_publishes_it_as_the_section_subtitle(): void
    {
        $this->edit('hero')
            ->fillForm(['data.subtitle.en' => 'Design. Code. Growth.', 'data.subtitle.ar' => 'تصميم. برمجة. نمو.'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Design. Code. Growth.', $this->apiSection('hero')['subtitle']);
        $this->assertSame('تصميم. برمجة. نمو.', $this->apiSection('hero', 'ar')['subtitle']);
        $this->assertSame('Meet Pulvent.', $this->apiSection('hero')['title']);
    }

    // ── Who We Are ─────────────────────────────────────────────────────────

    public function test_who_we_are_edits_title_body_image_and_the_message_and_vision_cards_inline(): void
    {
        $component = $this->edit('who_we_are')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.title.ar')
            ->assertFormFieldExists('data.body.en')
            ->assertFormFieldExists('data.body.ar')
            ->assertFormFieldExists('image')
            ->assertFormFieldDoesNotExist('data.subtitle.en')
            ->assertFormFieldDoesNotExist('background')
            ->assertFormFieldExists('items');

        $this->assertNotEmpty($component->get('data.image'), 'The seeded illustration must be loaded into the image upload.');

        $items = array_values($component->get('data.items'));
        $this->assertCount(2, $items);
        $this->assertSame('Our Message', $items[0]['title']['en']);
        $this->assertSame('رسالتنا', $items[0]['title']['ar']);
        $this->assertStringStartsWith('To help businesses', $items[0]['description']['en']);
        $this->assertSame('Our Vision', $items[1]['title']['en']);
        $this->assertSame(ContentStatus::Published->value, $items[0]['status']);

        $component->assertFormFieldDoesNotExist('data.value.en');
    }

    public function test_replacing_the_who_we_are_image_updates_the_api_and_keeps_a_single_file(): void
    {
        $section = $this->section('who_we_are');
        $placeholderId = $section->getFirstMedia('image')->id;

        $this->edit('who_we_are')
            ->fillForm(['image' => UploadedFile::fake()->image('example-logo.png', 800, 600)])
            ->call('save')
            ->assertHasNoFormErrors();

        $section->refresh();
        $this->assertNotSame($placeholderId, $section->getFirstMedia('image')->id);
        $this->assertSame(1, $section->getMedia('image')->count());
        $this->assertSame('filament_public', $section->getFirstMedia('image')->disk);
        $this->assertStringContainsString($section->getFirstMedia('image')->file_name, $this->apiSection('who_we_are')['media']['image']['url']);
    }

    public function test_editing_the_vision_card_updates_the_same_row(): void
    {
        $vision = $this->section('who_we_are')->items()->ordered()->get()[1];
        $component = $this->edit('who_we_are');
        $items = $component->get('data.items');
        $items["record-{$vision->id}"]['title'] = ['en' => 'Our Purpose', 'ar' => 'غايتنا'];
        $items["record-{$vision->id}"]['description']['en'] = 'Updated vision copy.';

        $component->set('data.items', $items)->call('save')->assertHasNoFormErrors();

        $vision->refresh();
        $this->assertSame('Our Purpose', $vision->getTranslation('title', 'en'));
        $this->assertSame('Updated vision copy.', $vision->getTranslation('description', 'en'));
        $this->assertSame(2, $this->section('who_we_are')->items()->count());
        $this->assertSame('Our Purpose', $this->apiSection('who_we_are')['items'][1]['title']);
    }

    // ── Why Choose Us ──────────────────────────────────────────────────────

    public function test_why_choose_us_edits_title_body_button_and_illustrated_cards_without_a_subtitle(): void
    {
        $component = $this->edit('why_choose_us')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.title.ar')
            ->assertFormFieldExists('data.body.en')
            ->assertFormFieldExists('data.body.ar')
            ->assertFormFieldDoesNotExist('data.subtitle.en')
            ->assertFormFieldDoesNotExist('data.subtitle.ar')
            ->assertFormFieldExists('data.cta_text.en')
            ->assertFormFieldDoesNotExist('image')
            ->assertFormFieldExists('items')
            ->assertFormSet(['data.body.en' => 'We combine technology, expertise, and a client-first mindset to deliver solutions that drive real business impact.']);

        $items = array_values($component->get('data.items'));
        $this->assertCount(4, $items);
        $this->assertSame('Business-Focused', $items[0]['title']['en']);
        $this->assertNotEmpty($items[0]['description']['en']);
        $this->assertNotEmpty($items[0]['image'], 'Each card loads its own illustration.');
        $this->assertArrayNotHasKey('icon_image', $items[0]);
    }

    public function test_admin_can_add_a_fifth_why_card_with_its_image_and_reorder(): void
    {
        $section = $this->section('why_choose_us');
        $cards = $section->items()->ordered()->get();
        $component = $this->edit('why_choose_us');
        $items = $component->get('data.items');

        $last = $items["record-{$cards[3]->id}"];
        unset($items["record-{$cards[3]->id}"]);
        $items = ["record-{$cards[3]->id}" => $last] + $items;
        $items['new-1'] = [
            'title' => ['en' => 'Transparent Pricing', 'ar' => 'تسعير شفاف'],
            'description' => ['en' => 'No surprises.', 'ar' => 'بلا مفاجآت.'],
            'icon' => null,
            'link' => null,
            'status' => ContentStatus::Published->value,
            'image' => [],
        ];

        $component->set('data.items', $items)
            ->fillForm(['items.new-1.image' => UploadedFile::fake()->image('pricing.png', 400, 300)])
            ->call('save')
            ->assertHasNoFormErrors();

        $ordered = $section->items()->ordered()->get();
        $this->assertCount(5, $ordered);
        $this->assertSame('Long-Term Partnership', $ordered[0]->getTranslation('title', 'en'));
        $this->assertSame('Business-Focused', $ordered[1]->getTranslation('title', 'en'));
        $this->assertSame('Transparent Pricing', $ordered[4]->getTranslation('title', 'en'));
        $this->assertSame('filament_public', $ordered[4]->getFirstMedia('image')->disk);

        $api = $this->apiSection('why_choose_us');
        $this->assertSame('Long-Term Partnership', $api['items'][0]['title']);
        $this->assertSame('Transparent Pricing', $api['items'][4]['title']);
        $this->assertStringContainsString($ordered[4]->getFirstMedia('image')->file_name, $api['items'][4]['image_url']);
    }

    public function test_replacing_a_why_card_image_keeps_a_single_file_on_that_row(): void
    {
        $card = $this->section('why_choose_us')->items()->ordered()->first();
        $placeholderId = $card->getFirstMedia('image')->id;
        $other = $this->section('why_choose_us')->items()->ordered()->get()[1];
        $otherImageId = $other->getFirstMedia('image')->id;

        $this->edit('why_choose_us')
            ->fillForm(["items.record-{$card->id}.image" => UploadedFile::fake()->image('business.png', 400, 300)])
            ->call('save')
            ->assertHasNoFormErrors();

        $card->refresh();
        $this->assertNotSame($placeholderId, $card->getFirstMedia('image')->id);
        $this->assertSame(1, $card->getMedia('image')->count());
        $this->assertSame($otherImageId, $other->fresh()->getFirstMedia('image')->id, 'Other cards keep their own image.');
    }

    // ── Stats ──────────────────────────────────────────────────────────────

    public function test_stats_edit_title_body_and_cards_with_value_label_and_icon_upload(): void
    {
        $component = $this->edit('stats')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.title.ar')
            ->assertFormFieldExists('data.body.en')
            ->assertFormFieldExists('data.body.ar')
            ->assertFormFieldDoesNotExist('data.subtitle.en')
            ->assertFormFieldExists('items');

        $items = array_values($component->get('data.items'));
        $this->assertCount(4, $items);

        $first = $items[0];
        $this->assertSame('Projects Delivered', $first['title']['en']);
        $this->assertSame('مشروع تم تسليمه', $first['title']['ar']);
        $this->assertSame('150+', $first['data']['value']['en']);
        $this->assertSame('+150', $first['data']['value']['ar']);
        $this->assertNotEmpty($first['icon_image'], 'The seeded icon must be loaded into the icon upload.');

        $stat = $this->section('stats')->items()->ordered()->first();
        $html = $component->html();
        $this->assertStringContainsString(__('admin.cms.field_value_en'), $html);
        $this->assertStringContainsString(__('admin.cms.field_value_ar'), $html);
        $this->assertStringContainsString(__('admin.cms.field_icon_image'), $html);
        $this->assertStringNotContainsString('wire:model="data.items.record-'.$stat->id.'.icon"', $html, 'The text icon slug must not render for Stats.');
    }

    public function test_saving_a_stat_value_and_label_persists_to_data_value_and_title(): void
    {
        $stat = $this->section('stats')->items()->ordered()->first();
        $iconId = $stat->getFirstMedia('icon_image')->id;
        $component = $this->edit('stats');
        $items = $component->get('data.items');
        $key = "record-{$stat->id}";

        $items[$key]['data']['value'] = ['en' => '200+', 'ar' => '+200'];
        $items[$key]['title'] = ['en' => 'Projects Shipped', 'ar' => 'مشروع مُسلَّم'];

        $component->set('data.items', $items)->call('save')->assertHasNoFormErrors();

        $stat->refresh();
        $this->assertSame('200+', $stat->data['value']['en']);
        $this->assertSame('Projects Shipped', $stat->getTranslation('title', 'en'));
        $this->assertNull($stat->icon);
        $this->assertSame($iconId, $stat->getFirstMedia('icon_image')->id, 'Editing copy must not drop the icon.');

        $api = $this->apiSection('stats');
        $this->assertSame('200+', $api['items'][0]['value']);
        $this->assertSame('Projects Shipped', $api['items'][0]['title']);
        $this->assertSame('+200', $this->apiSection('stats', 'ar')['items'][0]['value']);
    }

    public function test_replacing_a_stat_icon_uploads_to_the_icon_image_collection(): void
    {
        $stat = $this->section('stats')->items()->ordered()->first();
        $placeholderId = $stat->getFirstMedia('icon_image')->id;

        $this->edit('stats')
            ->fillForm(["items.record-{$stat->id}.icon_image" => UploadedFile::fake()->image('projects-icon.png', 64, 64)])
            ->call('save')
            ->assertHasNoFormErrors();

        $stat->refresh();
        $this->assertNotSame($placeholderId, $stat->getFirstMedia('icon_image')->id);
        $this->assertSame(1, $stat->getMedia('icon_image')->count());
        $this->assertSame('filament_public', $stat->getFirstMedia('icon_image')->disk);
        $this->assertNull($stat->getFirstMedia('image'));
        $this->assertStringEndsWith('.png', $stat->getFirstMedia('icon_image')->file_name, 'The seeded placeholder was an .svg — the upload must have replaced it.');
        $this->assertStringContainsString($stat->getFirstMedia('icon_image')->file_name, $this->apiSection('stats')['items'][0]['icon_image_url']);
    }

    public function test_admin_can_add_and_reorder_stat_cards_inline(): void
    {
        $section = $this->section('stats');
        $stats = $section->items()->ordered()->get();
        $component = $this->edit('stats');
        $items = $component->get('data.items');

        $last = $items["record-{$stats[3]->id}"];
        unset($items["record-{$stats[3]->id}"]);
        $items = ["record-{$stats[3]->id}" => $last] + $items;
        $items['new-1'] = [
            'title' => ['en' => 'Team Members', 'ar' => 'عضو فريق'],
            'description' => ['en' => null, 'ar' => null],
            'link' => null,
            'status' => ContentStatus::Published->value,
            'data' => ['value' => ['en' => '12+', 'ar' => '+12']],
            'icon_image' => [],
            'image' => [],
        ];

        $component->set('data.items', $items)->call('save')->assertHasNoFormErrors();

        $ordered = $section->items()->ordered()->get();
        $this->assertCount(5, $ordered);
        $this->assertSame('Month Growing', $ordered[0]->getTranslation('title', 'en'));
        $this->assertSame('Projects Delivered', $ordered[1]->getTranslation('title', 'en'));
        $this->assertSame('Team Members', $ordered[4]->getTranslation('title', 'en'));
        $this->assertSame('12+', $ordered[4]->data['value']['en']);

        $api = $this->apiSection('stats');
        $this->assertSame(['8+', '150+', '25+', '98%', '12+'], array_column($api['items'], 'value'));
    }

    // ── Team ───────────────────────────────────────────────────────────────

    public function test_team_edits_only_its_heading_and_points_to_the_team_members_module(): void
    {
        $this->edit('team')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.title.ar')
            ->assertFormFieldDoesNotExist('data.body.en')
            ->assertFormFieldDoesNotExist('data.subtitle.en')
            ->assertFormFieldDoesNotExist('items')
            ->assertFormFieldDoesNotExist('image')
            ->assertFormSet(['data.title.en' => 'Meet the People Behind Pulvent'])
            ->assertSee(__('admin.cms.about_team_helper'));
    }

    public function test_saving_the_team_heading_does_not_create_cms_copies_of_the_members(): void
    {
        $this->edit('team')
            ->fillForm(['data.title.en' => 'Our People', 'data.title.ar' => 'فريقنا'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(0, $this->section('team')->items()->count());
        $this->assertSame(4, TeamMember::count());

        $api = $this->apiSection('team');
        $this->assertSame('Our People', $api['title']);
        $this->assertCount(4, $api['items']);
    }

    // ── Guard rails ────────────────────────────────────────────────────────

    public function test_global_section_items_page_stays_off_the_sidebar(): void
    {
        $this->assertFalse(PageSectionItemResource::shouldRegisterNavigation());
    }

    public function test_structural_fields_are_never_exposed_on_about_forms(): void
    {
        foreach (['hero', 'who_we_are', 'why_choose_us', 'stats', 'team'] as $key) {
            $this->edit($key)
                ->assertFormFieldDoesNotExist('page_id')
                ->assertFormFieldDoesNotExist('section_key')
                ->assertFormFieldDoesNotExist('status')
                ->assertFormFieldDoesNotExist('sort_order');
        }

        $this->assertSame(0, PageSectionItem::query()->where('page_section_id', $this->section('team')->id)->count());
    }
}
