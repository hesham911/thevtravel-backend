<?php

namespace Tests\Feature\Cms\PublicApi;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use Database\Seeders\BookingCallSeeder;
use Database\Seeders\PageSectionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * GET /api/public/pages/booking-call against design/Booking Call.png: pins
 * which section_key each design block is and in what order, the
 * title/subtitle/body semantics per block, the structured meeting duration
 * in `sales_meeting.data`, the CMS-owned "why" cards with their uploaded
 * icons, both locales, and that re-seeding never overwrites admin content
 * or admin-uploaded media. The calendar / time-slot UI the design shows is
 * NOT part of this page's CMS payload — it is the existing Booking module.
 */
class BookingCallPageDesignSectionsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/public/pages/booking-call';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');

        $this->seed(PageSectionSeeder::class);
        $this->seed(BookingCallSeeder::class);
    }

    /** @return array<string, mixed> The section payload for one section_key. */
    private function section(string $key, string $locale = 'en'): array
    {
        $response = $this->getJson(self::URL.'?lang='.$locale)->assertOk();

        $section = collect($response->json('data.sections'))->firstWhere('section_key', $key);

        $this->assertNotNull($section, "Section '{$key}' is missing from the Booking Call response.");

        return $section;
    }

    private function sectionModel(string $key): PageSection
    {
        $page = Page::query()->where('key', 'booking-call')->firstOrFail();

        return PageSection::query()->where('page_id', $page->id)->where('section_key', $key)->firstOrFail();
    }

    // ── Page & section map ─────────────────────────────────────────────────

    public function test_the_page_is_served_through_the_generic_pages_endpoint(): void
    {
        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.key', 'booking-call')
            ->assertJsonPath('data.meta_title', 'Book a Call | Pulvent')
            ->assertJsonPath('data.meta_description', 'Book a meeting with the Pulvent team to discuss your project, goals, and digital solution requirements.');

        $this->getJson(self::URL.'?lang=ar')
            ->assertOk()
            ->assertJsonPath('data.meta_title', 'احجز مكالمة | Pulvent')
            ->assertJsonPath('data.meta_description', 'احجز اجتماعًا مع فريق Pulvent لمناقشة مشروعك وأهدافك واحتياجاتك للحلول الرقمية.');

        $this->assertSame(1, Page::query()->where('key', 'booking-call')->count());
    }

    public function test_every_design_block_is_present_in_design_order(): void
    {
        $sections = collect($this->getJson(self::URL)->assertOk()->json('data.sections'));

        $this->assertSame(['hero', 'sales_meeting', 'why_talk_with_us'], $sections->pluck('section_key')->all());
        $this->assertSame($sections->count(), $sections->pluck('sort_order')->unique()->count(), 'Booking Call sections must not share a sort_order.');
        $this->assertSame(['booking-call'], $sections->pluck('page_key')->unique()->all());
    }

    public function test_every_section_keeps_the_generic_envelope(): void
    {
        foreach ($this->getJson(self::URL)->assertOk()->json('data.sections') as $section) {
            $this->assertSame(
                ['id', 'page_key', 'section_key', 'title', 'subtitle', 'body', 'sub_body', 'button_text', 'button_url', 'data', 'items', 'sort_order', 'media'],
                array_keys($section),
                "{$section['section_key']} changed the section envelope."
            );
        }
    }

    // ── Hero ───────────────────────────────────────────────────────────────

    public function test_hero_maps_the_two_headlines_onto_title_and_subtitle_with_the_paragraph_in_body(): void
    {
        $hero = $this->section('hero');

        $this->assertSame("Let's Talk About", $hero['title']);
        $this->assertSame('Your Project', $hero['subtitle']);
        $this->assertSame("Have an idea, a challenge, or a project in mind? Tell us what you're looking for, and let's turn it into a smart digital solution.", $hero['body']);
        $this->assertSame([], $hero['items']);
        $this->assertSame([], $hero['data'], 'The hero carries no structured extras.');

        $ar = $this->section('hero', 'ar');
        $this->assertSame('لنتحدث عن', $ar['title']);
        $this->assertSame('مشروعك', $ar['subtitle']);
        $this->assertNotEmpty($ar['body']);
    }

    // ── Meet with Our Sales Team ───────────────────────────────────────────

    public function test_sales_meeting_returns_heading_paragraph_and_a_structured_duration(): void
    {
        $section = $this->section('sales_meeting');

        $this->assertSame('Meet with Our Sales Team', $section['title']);
        $this->assertNull($section['subtitle']);
        $this->assertSame('Your meeting will be with one of our experienced Sales Representatives, who will understand your needs and help you move forward.', $section['body']);
        $this->assertSame([], $section['items'], 'The sales-meeting card has no repeated rows.');

        $this->assertSame(['duration_label', 'duration_minutes'], array_keys($section['data']));
        $this->assertSame('Meeting Duration', $section['data']['duration_label']);
        $this->assertSame(30, $section['data']['duration_minutes']);
        $this->assertIsInt($section['data']['duration_minutes']);

        $ar = $this->section('sales_meeting', 'ar');
        $this->assertSame('اجتمع مع فريق المبيعات لدينا', $ar['title']);
        $this->assertSame('مدة الاجتماع', $ar['data']['duration_label']);
        $this->assertSame(30, $ar['data']['duration_minutes']);
    }

    public function test_the_duration_is_stored_as_an_integer_not_a_formatted_string(): void
    {
        $data = $this->sectionModel('sales_meeting')->data;

        $this->assertSame(30, $data['duration_minutes']);
        $this->assertEquals(['en' => 'Meeting Duration', 'ar' => 'مدة الاجتماع'], $data['duration_label']);
        $this->assertStringNotContainsString('Minute', json_encode($data['duration_minutes']));
    }

    // ── Why talk with us (why_talk_with_us) ────────────────────────────────

    public function test_why_talk_with_us_returns_heading_paragraph_and_the_four_seeded_cards_with_icons(): void
    {
        $section = $this->section('why_talk_with_us');

        $this->assertSame('Why Talk With Pulvent?', $section['title']);
        $this->assertNull($section['subtitle']);
        $this->assertSame("We're committed to building a trusted partnership with you, based on transparency and value.", $section['body']);

        $this->assertCount(4, $section['items']);
        $this->assertSame(
            ['Data Privacy & Security', 'Free Consultation', 'Long-Term Trust & Partnership', 'Credibility & Transparency'],
            collect($section['items'])->pluck('title')->all()
        );

        foreach ($section['items'] as $card) {
            $this->assertIsInt($card['id']);
            $this->assertNotEmpty($card['title']);
            $this->assertNotEmpty($card['description']);
            $this->assertStringStartsWith('http', $card['icon_image_url']);
            $this->assertStringContainsString('-icon-placeholder.svg', $card['icon_image_url']);
            $this->assertNull($card['image_url'], 'Why cards carry only an icon in the design.');
            $this->assertNull($card['icon'], 'Why cards use the uploaded icon_image, not the text icon slug.');
        }

        $this->assertStringStartsWith('Your data is safe with us.', $section['items'][0]['description']);
        $this->assertStringContainsString('booking-why-data-privacy-icon-placeholder.svg', $section['items'][0]['icon_image_url']);

        $ar = $this->section('why_talk_with_us', 'ar');
        $this->assertSame('لماذا تتحدث مع بولفنت؟', $ar['title']);
        $this->assertSame('خصوصية البيانات والأمان', $ar['items'][0]['title']);
        $this->assertNotEmpty($ar['items'][0]['description']);
    }

    public function test_why_cards_are_cms_owned_page_section_items_in_the_public_icon_collection(): void
    {
        $section = $this->sectionModel('why_talk_with_us');
        $items = $section->items()->ordered()->get();

        $this->assertCount(4, $items);
        $this->assertSame([1, 2, 3, 4], $items->pluck('sort_order')->all());

        foreach ($items as $item) {
            $this->assertInstanceOf(PageSectionItem::class, $item);
            $this->assertSame(ContentStatus::Published, $item->status);
            $this->assertSame(1, $item->getMedia('icon_image')->count());
            $this->assertSame('filament_public', $item->getFirstMedia('icon_image')->disk);
            $this->assertNull($item->getFirstMedia('image'));
        }
    }

    public function test_only_published_cards_are_served_and_any_number_is_supported(): void
    {
        $section = $this->sectionModel('why_talk_with_us');
        $section->items()->ordered()->get()[1]->update(['status' => ContentStatus::Draft]);

        PageSectionItem::create([
            'page_section_id' => $section->id,
            'title' => ['en' => 'Fast Response', 'ar' => 'استجابة سريعة'],
            'description' => ['en' => 'We reply within one business day.', 'ar' => 'نرد خلال يوم عمل واحد.'],
            'sort_order' => 5,
            'status' => ContentStatus::Published,
        ]);

        $titles = collect($this->section('why_talk_with_us')['items'])->pluck('title')->all();

        $this->assertSame(
            ['Data Privacy & Security', 'Long-Term Trust & Partnership', 'Credibility & Transparency', 'Fast Response'],
            $titles
        );
    }

    // ── Seeding safety ─────────────────────────────────────────────────────

    public function test_reseeding_is_idempotent(): void
    {
        $section = $this->sectionModel('why_talk_with_us');
        $itemIds = $section->items()->ordered()->pluck('id')->all();
        $mediaIds = $section->items()->ordered()->get()->map(fn (PageSectionItem $item): int => $item->getFirstMedia('icon_image')->id)->all();

        $this->seed(PageSectionSeeder::class);
        $this->seed(BookingCallSeeder::class);
        $this->seed(PageSectionSeeder::class);
        $this->seed(BookingCallSeeder::class);

        $this->assertSame(1, Page::query()->where('key', 'booking-call')->count());
        $this->assertSame(3, PageSection::query()->where('page_id', $section->page_id)->count());
        $this->assertSame($itemIds, $section->items()->ordered()->pluck('id')->all());
        $this->assertSame(4, PageSectionItem::withTrashed()->where('page_section_id', $section->id)->count());
        $this->assertSame($mediaIds, $section->items()->ordered()->get()->map(fn (PageSectionItem $item): int => $item->getFirstMedia('icon_image')->id)->all());

        foreach ($section->items()->get() as $item) {
            $this->assertSame(1, $item->getMedia('icon_image')->count(), 'Re-seeding must never stack a second placeholder icon.');
        }
    }

    public function test_admin_edits_to_copy_duration_and_cards_survive_reseeding(): void
    {
        $hero = $this->sectionModel('hero');
        $hero->update(['data' => array_merge($hero->data, ['title' => ['en' => "Let's Discuss", 'ar' => 'لنناقش']])]);

        $meeting = $this->sectionModel('sales_meeting');
        $meeting->update(['data' => array_merge($meeting->data, [
            'duration_minutes' => 45,
            'duration_label' => ['en' => 'Call Length', 'ar' => 'مدة المكالمة'],
        ])]);

        $why = $this->sectionModel('why_talk_with_us');
        $card = $why->items()->ordered()->first();
        $card->update(['title' => ['en' => 'Privacy First', 'ar' => 'الخصوصية أولاً']]);

        $page = Page::query()->where('key', 'booking-call')->firstOrFail();
        $page->setTranslation('meta_title', 'en', 'Talk to Sales | Example Site')->save();

        $this->seed(PageSectionSeeder::class);
        $this->seed(BookingCallSeeder::class);

        $this->assertSame("Let's Discuss", $this->section('hero')['title']);
        $this->assertSame(45, $this->section('sales_meeting')['data']['duration_minutes']);
        $this->assertSame('Call Length', $this->section('sales_meeting')['data']['duration_label']);
        $this->assertSame('Privacy First', $this->section('why_talk_with_us')['items'][0]['title']);
        $this->assertSame('Talk to Sales | Example Site', $this->getJson(self::URL)->json('data.meta_title'));
        $this->assertSame('احجز مكالمة | Pulvent', $this->getJson(self::URL.'?lang=ar')->json('data.meta_title'), 'A blank locale is still filled by the seeder.');
    }

    public function test_an_admin_uploaded_icon_survives_reseeding(): void
    {
        $card = $this->sectionModel('why_talk_with_us')->items()->ordered()->first();
        $card->clearMediaCollection('icon_image');
        $card->addMedia(UploadedFile::fake()->image('privacy-icon.png', 64, 64))->toMediaCollection('icon_image');
        $uploadedId = $card->getFirstMedia('icon_image')->id;

        $this->seed(PageSectionSeeder::class);
        $this->seed(BookingCallSeeder::class);

        $card->refresh();
        $this->assertSame($uploadedId, $card->getFirstMedia('icon_image')->id);
        $this->assertSame(1, $card->getMedia('icon_image')->count());
        $this->assertStringContainsString($card->getFirstMedia('icon_image')->file_name, $this->section('why_talk_with_us')['items'][0]['icon_image_url']);
    }

    public function test_a_newly_added_definition_key_is_backfilled_without_touching_existing_values(): void
    {
        $meeting = $this->sectionModel('sales_meeting');
        $data = $meeting->data;
        unset($data['duration_label']);
        $data['duration_minutes'] = 60;
        $meeting->update(['data' => $data]);

        $this->seed(PageSectionSeeder::class);

        $section = $this->section('sales_meeting');
        $this->assertSame('Meeting Duration', $section['data']['duration_label'], 'A missing key is backfilled from the definition.');
        $this->assertSame(60, $section['data']['duration_minutes'], 'An existing value is never overwritten.');
    }

    // ── Boundaries ─────────────────────────────────────────────────────────

    public function test_the_page_is_not_served_while_unpublished(): void
    {
        Page::query()->where('key', 'booking-call')->update(['status' => ContentStatus::Draft]);

        $this->getJson(self::URL)->assertNotFound();
    }

    public function test_the_other_designed_pages_still_resolve_with_their_own_sections(): void
    {
        $expected = [
            'home' => 'hero',
            'about-us' => 'hero',
            'services' => 'hero',
            'projects' => 'hero',
            'contact-us' => 'hero',
            'jobs' => 'hero',
        ];

        foreach ($expected as $key => $firstSection) {
            $response = $this->getJson("/api/public/pages/{$key}")->assertOk();

            $this->assertSame($key, $response->json('data.key'));
            $this->assertSame($firstSection, $response->json('data.sections.0.section_key'));
            $this->assertNotContains('sales_meeting', collect($response->json('data.sections'))->pluck('section_key')->all());
            $this->assertNotContains('why_talk_with_us', collect($response->json('data.sections'))->pluck('section_key')->all());
        }
    }
}
