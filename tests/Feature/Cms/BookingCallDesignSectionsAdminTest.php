<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Filament\Pages\WebsiteContentPage;
use App\Filament\Pages\WebsiteContentPageSettingsPage;
use App\Filament\Pages\WebsiteContentSectionsPage;
use App\Filament\Resources\PageSectionItemResource;
use App\Filament\Resources\PageSectionResource\Pages\EditPageSection;
use App\Models\Admin;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use Database\Seeders\BookingCallSeeder;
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
 * Website Content → Booking Call → {section} → Edit for every block of
 * design/Booking Call.png: each field the design needs is an actual
 * rendered Filament input, the meeting duration is a bounded integer input
 * saved as a real integer, and the "why" cards are edited inline in the
 * items repeater (with their own icon uploads) — any number of them.
 */
class BookingCallDesignSectionsAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
        $this->seed(PageSectionSeeder::class);
        $this->seed(BookingCallSeeder::class);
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
        $page = Page::query()->where('key', 'booking-call')->firstOrFail();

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
        return collect($this->getJson('/api/public/pages/booking-call?lang='.$locale)->assertOk()->json('data.sections'))
            ->firstWhere('section_key', $sectionKey);
    }

    // ── Navigation ─────────────────────────────────────────────────────────

    public function test_website_content_shows_a_booking_call_card(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPage::class)
            ->assertOk();

        $this->assertContains('booking-call', collect($component->instance()->getCards())->pluck('key')->all());
    }

    public function test_website_content_lists_every_booking_call_section_in_design_order(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'booking-call'])
            ->assertOk();

        $this->assertSame(
            ['hero', 'sales_meeting', 'why_talk_with_us'],
            $component->instance()->getSections()->pluck('section_key')->all()
        );
    }

    public function test_page_settings_loads_the_seeded_seo_meta_and_saves_admin_edits(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => 'booking-call'])
            ->assertOk()
            ->assertFormSet([
                'meta_title.en' => 'Book a Call | Pulvent',
                'meta_title.ar' => 'احجز مكالمة | Pulvent',
                'meta_description.en' => 'Book a meeting with the Pulvent team to discuss your project, goals, and digital solution requirements.',
            ]);

        $component->set('data.meta_title.en', 'Talk to Sales | Example Site')
            ->set('data.meta_description.ar', 'وصف محدّث')
            ->call('save')
            ->assertHasNoErrors();

        $page = Page::query()->where('key', 'booking-call')->firstOrFail();
        $this->assertSame('Talk to Sales | Example Site', $page->getTranslation('meta_title', 'en'));
        $this->assertSame('وصف محدّث', $page->getTranslation('meta_description', 'ar'));

        $this->seed(BookingCallSeeder::class);

        $this->getJson('/api/public/pages/booking-call?lang=en')->assertJsonPath('data.meta_title', 'Talk to Sales | Example Site');
        $this->getJson('/api/public/pages/booking-call?lang=ar')->assertJsonPath('data.meta_description', 'وصف محدّث');
    }

    // ── Hero ───────────────────────────────────────────────────────────────

    public function test_hero_edits_title_subtitle_and_body_only(): void
    {
        $this->edit('hero')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.title.ar')
            ->assertFormFieldExists('data.subtitle.en')
            ->assertFormFieldExists('data.subtitle.ar')
            ->assertFormFieldExists('data.body.en')
            ->assertFormFieldExists('data.body.ar')
            ->assertFormFieldDoesNotExist('background')
            ->assertFormFieldDoesNotExist('image')
            ->assertFormFieldDoesNotExist('items')
            ->assertFormSet([
                'data.title.en' => "Let's Talk About",
                'data.subtitle.en' => 'Your Project',
                'data.title.ar' => 'لنتحدث عن',
                'data.subtitle.ar' => 'مشروعك',
            ]);
    }

    public function test_saving_the_hero_publishes_title_subtitle_and_body(): void
    {
        $this->edit('hero')
            ->fillForm([
                'data.title.en' => "Let's Discuss",
                'data.subtitle.en' => 'Your Idea',
                'data.body.en' => 'Updated hero paragraph.',
                'data.subtitle.ar' => 'فكرتك',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $hero = $this->apiSection('hero');
        $this->assertSame("Let's Discuss", $hero['title']);
        $this->assertSame('Your Idea', $hero['subtitle']);
        $this->assertSame('Updated hero paragraph.', $hero['body']);
        $this->assertSame('فكرتك', $this->apiSection('hero', 'ar')['subtitle']);
    }

    // ── Meet with Our Sales Team ───────────────────────────────────────────

    public function test_sales_meeting_edits_title_body_duration_label_and_duration_minutes(): void
    {
        $component = $this->edit('sales_meeting')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.title.ar')
            ->assertFormFieldExists('data.body.en')
            ->assertFormFieldExists('data.body.ar')
            ->assertFormFieldExists('data.duration_label.en')
            ->assertFormFieldExists('data.duration_label.ar')
            ->assertFormFieldExists('data.duration_minutes')
            ->assertFormFieldDoesNotExist('data.subtitle.en')
            ->assertFormFieldDoesNotExist('items')
            ->assertFormFieldDoesNotExist('image')
            ->assertFormSet([
                'data.title.en' => 'Meet with Our Sales Team',
                'data.duration_label.en' => 'Meeting Duration',
                'data.duration_label.ar' => 'مدة الاجتماع',
                'data.duration_minutes' => 30,
            ]);

        $html = $component->html();
        $this->assertStringContainsString('Duration Minutes', $html);
        $this->assertStringContainsString('Duration Label (English)', $html);
        $this->assertStringContainsString('inputmode="numeric"', $html);
        $this->assertStringContainsString('min="1"', $html);
    }

    public function test_changing_the_duration_persists_an_integer_and_publishes_it(): void
    {
        $this->edit('sales_meeting')
            ->fillForm([
                'data.duration_minutes' => '45',
                'data.duration_label.en' => 'Call Length',
                'data.duration_label.ar' => 'مدة المكالمة',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $data = $this->section('sales_meeting')->data;
        $this->assertSame(45, $data['duration_minutes']);
        $this->assertIsInt($data['duration_minutes']);

        $api = $this->apiSection('sales_meeting');
        $this->assertSame(45, $api['data']['duration_minutes']);
        $this->assertSame('Call Length', $api['data']['duration_label']);
        $this->assertSame('مدة المكالمة', $this->apiSection('sales_meeting', 'ar')['data']['duration_label']);
        $this->assertSame(45, $this->apiSection('sales_meeting', 'ar')['data']['duration_minutes']);
    }

    public function test_the_duration_rejects_zero_negative_and_fractional_values(): void
    {
        foreach (['0', '-15', '12.5', 'thirty'] as $invalid) {
            $this->edit('sales_meeting')
                ->fillForm(['data.duration_minutes' => $invalid])
                ->call('save')
                ->assertHasFormErrors(['data.duration_minutes']);
        }

        $this->assertSame(30, $this->section('sales_meeting')->data['duration_minutes'], 'A rejected value must not be saved.');
    }

    // ── Why talk with us (why_talk_with_us) ────────────────────────────────

    public function test_why_talk_edits_title_body_and_icon_cards_inline_without_a_subtitle(): void
    {
        $component = $this->edit('why_talk_with_us')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.title.ar')
            ->assertFormFieldExists('data.body.en')
            ->assertFormFieldExists('data.body.ar')
            ->assertFormFieldDoesNotExist('data.subtitle.en')
            ->assertFormFieldDoesNotExist('data.subtitle.ar')
            ->assertFormFieldDoesNotExist('image')
            ->assertFormFieldExists('items')
            ->assertFormSet([
                'data.title.en' => 'Why Talk With Pulvent?',
                'data.body.en' => "We're committed to building a trusted partnership with you, based on transparency and value.",
            ]);

        $items = array_values($component->get('data.items'));
        $this->assertCount(4, $items);
        $this->assertSame('Data Privacy & Security', $items[0]['title']['en']);
        $this->assertSame('خصوصية البيانات والأمان', $items[0]['title']['ar']);
        $this->assertStringStartsWith('Your data is safe with us.', $items[0]['description']['en']);
        $this->assertNotEmpty($items[0]['icon_image'], 'The seeded icon must be loaded into the icon upload.');
        $this->assertSame(ContentStatus::Published->value, $items[0]['status']);

        $card = $this->section('why_talk_with_us')->items()->ordered()->first();
        $html = $component->html();
        $this->assertStringContainsString(__('admin.cms.field_icon_image'), $html);
        $this->assertStringNotContainsString('wire:model="data.items.record-'.$card->id.'.icon"', $html, 'The text icon slug must not render for the Why cards.');
        $component->assertFormFieldDoesNotExist('data.value.en');
    }

    public function test_editing_a_card_updates_the_same_row_and_keeps_its_icon(): void
    {
        $card = $this->section('why_talk_with_us')->items()->ordered()->get()[1];
        $iconId = $card->getFirstMedia('icon_image')->id;
        $component = $this->edit('why_talk_with_us');
        $items = $component->get('data.items');
        $items["record-{$card->id}"]['title'] = ['en' => 'Free First Call', 'ar' => 'مكالمة أولى مجانية'];
        $items["record-{$card->id}"]['description']['en'] = 'Updated card copy.';

        $component->set('data.items', $items)->call('save')->assertHasNoFormErrors();

        $card->refresh();
        $this->assertSame('Free First Call', $card->getTranslation('title', 'en'));
        $this->assertSame('Updated card copy.', $card->getTranslation('description', 'en'));
        $this->assertSame($iconId, $card->getFirstMedia('icon_image')->id, 'Editing copy must not drop the icon.');
        $this->assertSame(4, $this->section('why_talk_with_us')->items()->count());

        $api = $this->apiSection('why_talk_with_us');
        $this->assertSame('Free First Call', $api['items'][1]['title']);
        $this->assertSame('مكالمة أولى مجانية', $this->apiSection('why_talk_with_us', 'ar')['items'][1]['title']);
    }

    public function test_admin_can_add_a_fifth_card_with_its_icon_and_reorder(): void
    {
        $section = $this->section('why_talk_with_us');
        $cards = $section->items()->ordered()->get();
        $component = $this->edit('why_talk_with_us');
        $items = $component->get('data.items');

        $last = $items["record-{$cards[3]->id}"];
        unset($items["record-{$cards[3]->id}"]);
        $items = ["record-{$cards[3]->id}" => $last] + $items;
        $items['new-1'] = [
            'title' => ['en' => 'Fast Response', 'ar' => 'استجابة سريعة'],
            'description' => ['en' => 'We reply within one business day.', 'ar' => 'نرد خلال يوم عمل واحد.'],
            'link' => null,
            'status' => ContentStatus::Published->value,
            'icon_image' => [],
            'image' => [],
        ];

        $component->set('data.items', $items)
            ->fillForm(['items.new-1.icon_image' => UploadedFile::fake()->image('fast-response.png', 64, 64)])
            ->call('save')
            ->assertHasNoFormErrors();

        $ordered = $section->items()->ordered()->get();
        $this->assertCount(5, $ordered);
        $this->assertSame('Credibility & Transparency', $ordered[0]->getTranslation('title', 'en'));
        $this->assertSame('Data Privacy & Security', $ordered[1]->getTranslation('title', 'en'));
        $this->assertSame('Fast Response', $ordered[4]->getTranslation('title', 'en'));
        $this->assertSame([1, 2, 3, 4, 5], $ordered->pluck('sort_order')->all());
        $this->assertSame('filament_public', $ordered[4]->getFirstMedia('icon_image')->disk);

        $api = $this->apiSection('why_talk_with_us');
        $this->assertSame('Credibility & Transparency', $api['items'][0]['title']);
        $this->assertSame('Fast Response', $api['items'][4]['title']);
        $this->assertStringContainsString($ordered[4]->getFirstMedia('icon_image')->file_name, $api['items'][4]['icon_image_url']);
    }

    public function test_admin_can_remove_a_card(): void
    {
        $section = $this->section('why_talk_with_us');
        $removed = $section->items()->ordered()->get()[2];
        $component = $this->edit('why_talk_with_us');
        $items = $component->get('data.items');
        unset($items["record-{$removed->id}"]);

        $component->set('data.items', $items)->call('save')->assertHasNoFormErrors();

        $this->assertSame(3, $section->items()->count());
        $this->assertSoftDeleted($removed);
        $this->assertSame(
            ['Data Privacy & Security', 'Free Consultation', 'Credibility & Transparency'],
            collect($this->apiSection('why_talk_with_us')['items'])->pluck('title')->all()
        );
    }

    public function test_replacing_a_card_icon_uploads_to_the_public_icon_image_collection(): void
    {
        $card = $this->section('why_talk_with_us')->items()->ordered()->first();
        $placeholderId = $card->getFirstMedia('icon_image')->id;
        $other = $this->section('why_talk_with_us')->items()->ordered()->get()[1];
        $otherIconId = $other->getFirstMedia('icon_image')->id;

        $this->edit('why_talk_with_us')
            ->fillForm(["items.record-{$card->id}.icon_image" => UploadedFile::fake()->image('privacy-icon.png', 64, 64)])
            ->call('save')
            ->assertHasNoFormErrors();

        $card->refresh();
        $this->assertNotSame($placeholderId, $card->getFirstMedia('icon_image')->id);
        $this->assertSame(1, $card->getMedia('icon_image')->count());
        $this->assertSame('filament_public', $card->getFirstMedia('icon_image')->disk);
        $this->assertNull($card->getFirstMedia('image'));
        $this->assertStringEndsWith('.png', $card->getFirstMedia('icon_image')->file_name, 'The seeded placeholder was an .svg — the upload must have replaced it.');
        $this->assertSame($otherIconId, $other->fresh()->getFirstMedia('icon_image')->id, 'Other cards keep their own icon.');

        $url = $this->apiSection('why_talk_with_us')['items'][0]['icon_image_url'];
        $this->assertStringContainsString($card->getFirstMedia('icon_image')->file_name, $url);
        Storage::disk('filament_public')->assertExists($card->getFirstMedia('icon_image')->getPathRelativeToRoot());
    }

    // ── Guard rails ────────────────────────────────────────────────────────

    public function test_global_section_items_page_stays_off_the_sidebar(): void
    {
        $this->assertFalse(PageSectionItemResource::shouldRegisterNavigation());
    }

    public function test_structural_fields_are_never_exposed_on_booking_call_forms(): void
    {
        foreach (['hero', 'sales_meeting', 'why_talk_with_us'] as $key) {
            $this->edit($key)
                ->assertFormFieldDoesNotExist('page_id')
                ->assertFormFieldDoesNotExist('section_key')
                ->assertFormFieldDoesNotExist('status')
                ->assertFormFieldDoesNotExist('sort_order');
        }

        $this->assertSame(0, PageSectionItem::query()->where('page_section_id', $this->section('hero')->id)->count());
        $this->assertSame(0, PageSectionItem::query()->where('page_section_id', $this->section('sales_meeting')->id)->count());
    }
}
