<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Filament\Resources\PageSectionItemResource;
use App\Filament\Resources\PageSectionResource\Pages\EditPageSection;
use App\Models\Admin;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use Database\Seeders\HomeSeeder;
use Database\Seeders\PageSectionSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Website Content → Home → {section} → Edit for the lower design blocks:
 * every field the design needs is an actual rendered Filament input (not
 * just an API key), the working-process/technology cards' structured extras
 * (subtitle, bullet label, bullets) are edited inline in the items repeater
 * and persisted on the PageSectionItem row's `data`, and the business-
 * module sections (Our Work, Client Reviews) never grow a CMS copy of their
 * records.
 */
class HomeDesignSectionsAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
        $this->seed(PageSectionSeeder::class);
        $this->seed(HomeSeeder::class);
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
        $page = Page::query()->where('key', 'home')->firstOrFail();

        return PageSection::query()->where('page_id', $page->id)->where('section_key', $sectionKey)->firstOrFail();
    }

    private function edit(string $sectionKey): Testable
    {
        return Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $this->section($sectionKey)->getRouteKey()])
            ->assertOk();
    }

    // ── Rendered inputs per section ────────────────────────────────────────

    public function test_our_work_edits_heading_description_and_the_explore_more_button_only(): void
    {
        $this->edit('our_work')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.title.ar')
            ->assertFormFieldExists('data.body.en')
            ->assertFormFieldExists('data.body.ar')
            ->assertFormFieldDoesNotExist('data.subtitle.en')
            ->assertFormFieldExists('data.cta_text.en')
            ->assertFormFieldExists('data.cta_text.ar')
            ->assertFormFieldExists('data.cta_url')
            ->assertFormFieldDoesNotExist('items')
            ->assertFormSet(['data.cta_text.en' => 'Explore More', 'data.cta_url' => '/projects']);
    }

    public function test_working_process_edits_heading_and_structured_steps_inline(): void
    {
        $component = $this->edit('working_process')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.body.en')
            ->assertFormFieldDoesNotExist('data.subtitle.en')
            ->assertFormFieldExists('items');

        $items = $component->get('data.items');

        $this->assertCount(6, $items);

        $first = array_values($items)[0];
        $this->assertSame('Discovery & Strategy', $first['title']['en']);
        $this->assertSame('Understanding Your Vision', $first['data']['subtitle']['en']);
        $this->assertSame('During this stage, we:', $first['data']['points_label']['en']);
        $this->assertCount(3, $first['data']['points']);
        $this->assertSame('Define project goals & requirements', array_values($first['data']['points'])[0]['en']);
        $this->assertNotEmpty($first['icon_image'], 'The seeded tab icon must be loaded into the icon upload.');
        $this->assertNotEmpty($first['image'], 'The seeded step illustration must be loaded into the row.');
        $this->assertNotSame(array_values($first['icon_image']), array_values($first['image']), 'Icon and illustration are separate media.');
    }

    public function test_working_process_rows_upload_their_icon_instead_of_typing_a_slug(): void
    {
        $step = $this->section('working_process')->items()->ordered()->first();
        $key = "record-{$step->id}";

        $component = $this->edit('working_process');
        $html = $component->html();

        $this->assertStringContainsString(__('admin.cms.field_icon_image_inactive'), $html);
        $this->assertStringContainsString(__('admin.cms.field_icon_image_active'), $html);
        $this->assertStringContainsString(__('admin.cms.field_content_image'), $html);
        $this->assertStringNotContainsString('wire:model="data.items.'.$key.'.icon"', $html, 'The text icon input must not render for Working Process.');

        // The generic icon slug still renders for a section that uses it.
        $partnersHtml = $this->edit('partners')->html();
        $partner = $this->section('partners')->items()->ordered()->first();
        $this->assertStringContainsString('data.items.record-'.$partner->id.'.icon"', $partnersHtml);
        $this->assertStringNotContainsString(__('admin.cms.field_icon_image'), $partnersHtml);
        $this->assertStringNotContainsString(__('admin.cms.field_icon_image_active'), $partnersHtml);
    }

    public function test_working_process_rows_edit_an_inactive_and_an_active_tab_icon_side_by_side(): void
    {
        $step = $this->section('working_process')->items()->ordered()->first();
        $key = "record-{$step->id}";

        // A row seeded before the active state existed: it keeps its icon and
        // simply has no active one, so the new slot opens empty.
        $this->assertNotNull($step->getFirstMedia('icon_image'));
        $this->assertNull($step->getFirstMedia('icon_image_active'));

        $component = $this->edit('working_process')
            ->assertFormFieldExists("items.{$key}.icon_image")
            ->assertFormFieldExists("items.{$key}.icon_image_active");

        $first = array_values($component->get('data.items'))[0];
        $this->assertNotEmpty($first['icon_image'], 'The seeded tab icon must stay loaded into the inactive upload.');
        $this->assertEmpty($first['icon_image_active'], 'An old row has no active icon until an admin uploads one.');
    }

    public function test_working_process_icon_states_are_uploaded_and_replaced_independently(): void
    {
        $step = $this->section('working_process')->items()->ordered()->first();
        $inactiveId = $step->getFirstMedia('icon_image')->id;
        $key = "record-{$step->id}";

        // Uploading the active state must leave the stored inactive icon alone.
        $this->edit('working_process')
            ->fillForm(["items.{$key}.icon_image_active" => UploadedFile::fake()->image('step-icon-active.png', 64, 64)])
            ->call('save')
            ->assertHasNoFormErrors();

        $step->refresh();
        $active = $step->getFirstMedia('icon_image_active');
        $this->assertNotNull($active);
        $this->assertSame('filament_public', $active->disk);
        $this->assertStringEndsWith('.png', $active->file_name);
        $this->assertSame(1, $step->getMedia('icon_image_active')->count());
        $this->assertSame($inactiveId, $step->getFirstMedia('icon_image')->id, 'Saving the active icon must not overwrite the inactive one.');

        // And replacing the inactive state must leave the active one alone.
        $this->edit('working_process')
            ->fillForm(["items.{$key}.icon_image" => UploadedFile::fake()->image('step-icon-inactive.png', 64, 64)])
            ->call('save')
            ->assertHasNoFormErrors();

        $step->refresh();
        $this->assertNotSame($inactiveId, $step->getFirstMedia('icon_image')->id);
        $this->assertStringEndsWith('.png', $step->getFirstMedia('icon_image')->file_name);
        $this->assertSame(1, $step->getMedia('icon_image')->count());
        $this->assertSame($active->id, $step->getFirstMedia('icon_image_active')->id, 'Replacing the inactive icon must not touch the active one.');
        $this->assertNotSame($step->getFirstMedia('icon_image')->id, $step->getFirstMedia('icon_image_active')->id);
    }

    public function test_replacing_a_working_process_icon_keeps_its_illustration_and_vice_versa(): void
    {
        $step = $this->section('working_process')->items()->ordered()->first();
        $illustrationId = $step->getFirstMedia('image')->id;
        $seededIconId = $step->getFirstMedia('icon_image')->id;
        $key = "record-{$step->id}";

        $this->edit('working_process')
            ->fillForm(["items.{$key}.icon_image" => UploadedFile::fake()->image('new-icon.png', 64, 64)])
            ->call('save')
            ->assertHasNoFormErrors();

        $step->refresh();
        $this->assertNotSame($seededIconId, $step->getFirstMedia('icon_image')->id);
        $this->assertStringEndsWith('.png', $step->getFirstMedia('icon_image')->file_name, 'The seeded placeholder was an .svg — the upload must have replaced it.');
        $this->assertSame('filament_public', $step->getFirstMedia('icon_image')->disk);
        $this->assertSame($illustrationId, $step->getFirstMedia('image')->id, 'Replacing the icon must not touch the illustration.');
        $this->assertSame(1, $step->getMedia('icon_image')->count());

        $iconId = $step->getFirstMedia('icon_image')->id;

        $this->edit('working_process')
            ->fillForm(["items.{$key}.image" => UploadedFile::fake()->image('new-illustration.png', 800, 600)])
            ->call('save')
            ->assertHasNoFormErrors();

        $step->refresh();
        $this->assertNotSame($illustrationId, $step->getFirstMedia('image')->id);
        $this->assertStringEndsWith('.png', $step->getFirstMedia('image')->file_name);
        $this->assertSame($iconId, $step->getFirstMedia('icon_image')->id, 'Replacing the illustration must not touch the icon.');

        $api = collect($this->getJson('/api/public/pages/home')->assertOk()->json('data.sections'))->firstWhere('section_key', 'working_process');
        $this->assertStringContainsString($step->getFirstMedia('icon_image')->file_name, $api['items'][0]['icon_image_url']);
        $this->assertStringContainsString($step->getFirstMedia('image')->file_name, $api['items'][0]['image_url']);
        $this->assertNotSame($api['items'][0]['icon_image_url'], $api['items'][0]['image_url']);
    }

    public function test_technology_highlights_edits_heading_button_label_and_cards_with_bullets_inline(): void
    {
        $component = $this->edit('technology_highlights')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.body.en')
            ->assertFormFieldDoesNotExist('data.subtitle.en')
            ->assertFormFieldExists('data.cta_text.en')
            ->assertFormFieldExists('items');

        $first = array_values($component->get('data.items'))[0];

        $this->assertSame('Web & Mobile Development', $first['title']['en']);
        $this->assertSame('/contact-us', $first['link']);
        $this->assertCount(3, $first['data']['points']);
        $this->assertArrayNotHasKey('subtitle', $first['data'], 'Technology cards declare only the points field.');
    }

    public function test_payment_options_edits_heading_description_background_and_logo_items(): void
    {
        $component = $this->edit('payment_options')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.body.en')
            ->assertFormFieldExists('data.body.ar')
            ->assertFormFieldExists('background')
            ->assertFormFieldExists('items');

        $this->assertNotEmpty($component->get('data.background'), 'The seeded background must be loaded into the upload field.');
        $this->assertCount(8, $component->get('data.items'));
        $this->assertNotEmpty(array_values($component->get('data.items'))[0]['image']);
    }

    public function test_insights_edits_title_description_sub_description_image_and_button_label(): void
    {
        $component = $this->edit('insights')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.title.ar')
            ->assertFormFieldExists('data.body.en')
            ->assertFormFieldExists('data.body.ar')
            ->assertFormFieldExists('data.sub_body.en')
            ->assertFormFieldExists('data.sub_body.ar')
            ->assertFormFieldExists('image')
            ->assertFormFieldExists('data.cta_text.en')
            ->assertFormFieldDoesNotExist('items');

        $this->assertNotEmpty($component->get('data.image'));
    }

    /**
     * `sub_body` was added after the section was first seeded: a row without
     * it must still open with its existing copy intact, and saving a value
     * must add the key without touching `body` or any other stored field.
     */
    public function test_insights_saving_sub_description_preserves_existing_body(): void
    {
        $section = $this->section('insights');
        $this->assertArrayNotHasKey('sub_body', $section->data);
        $originalData = $section->data;

        $this->edit('insights')
            ->assertFormSet([
                'data.body.en' => $originalData['body']['en'],
                'data.body.ar' => $originalData['body']['ar'],
                'data.sub_body.en' => null,
                'data.sub_body.ar' => null,
            ])
            ->fillForm([
                'data.sub_body.en' => 'Practical guidance you can act on this quarter.',
                'data.sub_body.ar' => 'إرشادات عملية يمكنك تطبيقها هذا الربع.',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $section->refresh();

        $this->assertSame('Practical guidance you can act on this quarter.', $section->data['sub_body']['en']);
        $this->assertSame('إرشادات عملية يمكنك تطبيقها هذا الربع.', $section->data['sub_body']['ar']);
        $this->assertSame($originalData['body'], $section->data['body']);
        $this->assertSame($originalData['title'], $section->data['title']);
        $this->assertSame($originalData['cta_text'], $section->data['cta_text']);
    }

    public function test_client_reviews_edits_only_its_heading_and_description(): void
    {
        $this->edit('testimonials')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.title.ar')
            ->assertFormFieldExists('data.body.en')
            ->assertFormFieldExists('data.body.ar')
            ->assertFormFieldDoesNotExist('data.subtitle.en')
            ->assertFormFieldDoesNotExist('items')
            ->assertFormFieldDoesNotExist('data.review.en');
    }

    public function test_get_in_touch_edits_title_and_button_and_points_to_the_contact_sources(): void
    {
        $this->edit('get_in_touch')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.title.ar')
            ->assertFormFieldExists('data.cta_text.en')
            ->assertFormFieldExists('data.cta_url')
            ->assertFormFieldDoesNotExist('data.phone')
            ->assertFormFieldDoesNotExist('data.latitude')
            ->assertSee(__('admin.cms.get_in_touch_helper'));
    }

    public function test_cta_banner_edits_title_description_image_and_button(): void
    {
        $component = $this->edit('cta_banner')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.body.en')
            ->assertFormFieldExists('image')
            ->assertFormFieldExists('data.cta_text.en')
            ->assertFormFieldExists('data.cta_text.ar')
            ->assertFormFieldExists('data.cta_url')
            ->assertFormSet(['data.cta_text.en' => 'Explore Careers', 'data.cta_url' => '/careers']);

        $this->assertNotEmpty($component->get('data.image'));
    }

    public function test_sections_without_structured_item_fields_do_not_render_them(): void
    {
        $component = $this->edit('partners');
        $partner = array_values($component->get('data.items'))[0];

        $this->assertEmpty($partner['data'] ?? null);
        $component->assertFormFieldDoesNotExist('data.subtitle.en')
            ->assertFormFieldDoesNotExist('data.points');
    }

    // ── Saving structured step content ─────────────────────────────────────

    public function test_saving_a_working_process_step_persists_subtitle_label_and_reordered_bullets(): void
    {
        $step = $this->section('working_process')->items()->ordered()->first();
        $illustrationId = $step->getFirstMedia('image')->id;

        $component = $this->edit('working_process');
        $items = $component->get('data.items');
        $key = "record-{$step->id}";

        $items[$key]['data']['subtitle'] = ['en' => 'Knowing Your Goals', 'ar' => 'معرفة أهدافك'];
        $items[$key]['data']['points_label'] = ['en' => 'In this phase we:', 'ar' => 'في هذه المرحلة:'];
        $items[$key]['data']['points'] = [
            'p1' => ['en' => 'Plan the right product strategy', 'ar' => 'التخطيط لاستراتيجية المنتج الصحيحة'],
            'p2' => ['en' => 'Define project goals & requirements', 'ar' => 'تحديد أهداف ومتطلبات المشروع'],
        ];

        $component->set('data.items', $items)->call('save')->assertHasNoFormErrors();

        $step->refresh();
        $this->assertSame('Knowing Your Goals', $step->data['subtitle']['en']);
        $this->assertSame('In this phase we:', $step->data['points_label']['en']);
        $this->assertSame(
            ['Plan the right product strategy', 'Define project goals & requirements'],
            array_column($step->data['points'], 'en'),
        );
        $this->assertSame($illustrationId, $step->getFirstMedia('image')?->id, 'Editing copy must not drop the illustration.');

        $api = collect($this->getJson('/api/public/pages/home')->assertOk()->json('data.sections'))->firstWhere('section_key', 'working_process');
        $this->assertSame('Knowing Your Goals', $api['items'][0]['subtitle']);
        $this->assertSame(['Plan the right product strategy', 'Define project goals & requirements'], $api['items'][0]['points']);
    }

    public function test_admin_can_add_reorder_and_delete_process_steps_inline(): void
    {
        $section = $this->section('working_process');
        $steps = $section->items()->ordered()->get();
        $component = $this->edit('working_process');
        $items = $component->get('data.items');

        // Drop the last step, move the second to the front, append a new one.
        unset($items["record-{$steps[5]->id}"]);
        $second = $items["record-{$steps[1]->id}"];
        unset($items["record-{$steps[1]->id}"]);
        $items = ["record-{$steps[1]->id}" => $second] + $items;
        $items['new-1'] = [
            'title' => ['en' => 'Handover', 'ar' => 'التسليم'],
            'description' => ['en' => 'Final handover.', 'ar' => 'التسليم النهائي.'],
            'link' => null,
            'status' => ContentStatus::Published->value,
            'data' => [
                'subtitle' => ['en' => 'Wrapping up', 'ar' => 'الختام'],
                'points_label' => ['en' => 'We:', 'ar' => 'نقوم بـ:'],
                'points' => ['a' => ['en' => 'Deliver assets', 'ar' => 'تسليم الملفات']],
            ],
        ];

        $component->set('data.items', $items)->call('save')->assertHasNoFormErrors();

        $ordered = $section->items()->ordered()->get();
        $this->assertCount(6, $ordered);
        $this->assertSame('Design & Prototyping', $ordered[0]->getTranslation('title', 'en'));
        $this->assertSame('Discovery & Strategy', $ordered[1]->getTranslation('title', 'en'));
        $this->assertSame('Handover', $ordered[5]->getTranslation('title', 'en'));
        $this->assertSame(['Deliver assets'], array_column($ordered[5]->data['points'], 'en'));
        $this->assertSoftDeleted('page_section_items', ['id' => $steps[5]->id]);
    }

    // ── Payment methods: add + reorder from the section ────────────────────

    public function test_admin_can_add_a_payment_method_with_its_logo_and_reorder_from_the_section(): void
    {
        $section = $this->section('payment_options');
        $methods = $section->items()->ordered()->get();
        $component = $this->edit('payment_options');
        $items = $component->get('data.items');

        $last = $items["record-{$methods[7]->id}"];
        unset($items["record-{$methods[7]->id}"]);
        $items = ["record-{$methods[7]->id}" => $last] + $items;
        $items['new-1'] = [
            'title' => ['en' => 'Vodafone Cash', 'ar' => 'فودافون كاش'],
            'description' => ['en' => null, 'ar' => null],
            'icon' => 'vodafone_cash',
            'link' => null,
            'status' => ContentStatus::Published->value,
            'image' => [],
        ];

        $component->set('data.items', $items)
            ->fillForm(['items.new-1.image' => UploadedFile::fake()->image('vodafone.png', 120, 80)])
            ->call('save')
            ->assertHasNoFormErrors();

        $ordered = $section->items()->ordered()->get();
        $this->assertCount(9, $ordered);
        $this->assertSame('Cash / Wallet', $ordered[0]->getTranslation('title', 'en'));
        $this->assertSame('Visa', $ordered[1]->getTranslation('title', 'en'));
        $this->assertSame('Vodafone Cash', $ordered[8]->getTranslation('title', 'en'));
        $this->assertSame('filament_public', $ordered[8]->getFirstMedia('image')->disk);

        $api = collect($this->getJson('/api/public/pages/home')->assertOk()->json('data.sections'))->firstWhere('section_key', 'payment_options');
        $this->assertSame('Cash / Wallet', $api['items'][0]['title']);
        $this->assertSame('Vodafone Cash', $api['items'][8]['title']);
        $this->assertNotNull($api['items'][8]['image_url']);
    }

    // ── Guard rails ────────────────────────────────────────────────────────

    public function test_global_section_items_page_stays_off_the_sidebar(): void
    {
        $this->assertFalse(PageSectionItemResource::shouldRegisterNavigation());
    }

    public function test_business_module_sections_have_no_page_section_item_rows_after_seeding(): void
    {
        foreach (['our_work', 'testimonials', 'get_in_touch'] as $key) {
            $this->assertSame(0, PageSectionItem::query()->where('page_section_id', $this->section($key)->id)->count(), "{$key} must not own CMS item rows.");
        }
    }
}
