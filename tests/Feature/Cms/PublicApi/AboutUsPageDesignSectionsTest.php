<?php

namespace Tests\Feature\Cms\PublicApi;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Models\TeamMember;
use Database\Seeders\AboutUsSeeder;
use Database\Seeders\CmsSeeder;
use Database\Seeders\PageSectionSeeder;
use Database\Seeders\TeamMembersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * GET /api/public/pages/about-us against design/About Us.png: pins which
 * section_key each design block is and in what order, the title/subtitle/
 * body semantics per block, that every block is non-empty straight after
 * seeding in both locales, that the team slider is composed live from
 * team_members (never copied into the CMS) and that nothing queries per
 * card.
 */
class AboutUsPageDesignSectionsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/public/pages/about-us';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');

        $this->seed(CmsSeeder::class);
        $this->seed(PageSectionSeeder::class);
        $this->seed(TeamMembersSeeder::class);
        $this->seed(AboutUsSeeder::class);
    }

    /** @return array<string, mixed> The section payload for one section_key. */
    private function section(string $key, string $locale = 'en'): array
    {
        $response = $this->getJson(self::URL.'?lang='.$locale)->assertOk();

        $section = collect($response->json('data.sections'))->firstWhere('section_key', $key);

        $this->assertNotNull($section, "Section '{$key}' is missing from the About Us response.");

        return $section;
    }

    private function sectionModel(string $key): PageSection
    {
        $page = Page::query()->where('key', 'about-us')->firstOrFail();

        return PageSection::query()->where('page_id', $page->id)->where('section_key', $key)->firstOrFail();
    }

    // ── Section map ────────────────────────────────────────────────────────

    public function test_every_design_block_is_present_in_design_order(): void
    {
        $sections = collect($this->getJson(self::URL)->assertOk()->json('data.sections'));

        $this->assertSame(['hero', 'who_we_are', 'why_choose_us', 'stats', 'team'], $sections->pluck('section_key')->all());
        $this->assertSame($sections->count(), $sections->pluck('sort_order')->unique()->count(), 'About Us sections must not share a sort_order.');
        $this->assertSame(['about-us'], $sections->pluck('page_key')->unique()->all());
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

        $this->assertSame('Meet Pulvent.', $hero['title']);
        $this->assertSame('Technology. Creativity. Real Impact.', $hero['subtitle']);
        $this->assertSame('We bring technology, creativity, and expertise together to help businesses solve challenges, grow, and move forward.', $hero['body']);
        $this->assertSame([], $hero['items']);

        $ar = $this->section('hero', 'ar');
        $this->assertSame('تعرّف على بولفنت.', $ar['title']);
        $this->assertSame('تقنية. إبداع. تأثير حقيقي.', $ar['subtitle']);
        $this->assertNotEmpty($ar['body']);
    }

    // ── Who are we? ────────────────────────────────────────────────────────

    public function test_who_we_are_returns_heading_paragraph_image_and_the_message_and_vision_cards(): void
    {
        $section = $this->section('who_we_are');

        $this->assertSame('Who are we?', $section['title']);
        $this->assertNull($section['subtitle']);
        $this->assertStringStartsWith('Turning Challenges Into Digital Solutions.', $section['body']);

        $this->assertNotNull($section['media']['image']);
        $this->assertStringStartsWith('http', $section['media']['image']['url']);
        $this->assertStringContainsString('about-who-we-are-placeholder.svg', $section['media']['image']['url']);
        $this->assertSame('image', $section['media']['image']['collection']);

        $this->assertCount(2, $section['items']);
        $this->assertSame(['Our Message', 'Our Vision'], collect($section['items'])->pluck('title')->all());
        foreach ($section['items'] as $card) {
            $this->assertIsInt($card['id']);
            $this->assertNotEmpty($card['description']);
            $this->assertNull($card['image_url'], 'Message/Vision cards carry no image in the design.');
        }
        $this->assertStringStartsWith('To help businesses turn ideas', $section['items'][0]['description']);

        $ar = $this->section('who_we_are', 'ar');
        $this->assertSame('من نحن؟', $ar['title']);
        $this->assertSame(['رسالتنا', 'رؤيتنا'], collect($ar['items'])->pluck('title')->all());
        $this->assertNotEmpty($ar['items'][0]['description']);
    }

    // ── Why businesses choose us (why_choose_us) ───────────────────────────

    public function test_why_choose_us_puts_its_paragraph_in_body_not_subtitle_and_returns_four_illustrated_cards(): void
    {
        $section = $this->section('why_choose_us');

        $this->assertSame('Why Businesses Choose Pulvent', $section['title']);
        $this->assertNull($section['subtitle'], 'The description paragraph must not be published as a subtitle.');
        $this->assertSame('We combine technology, expertise, and a client-first mindset to deliver solutions that drive real business impact.', $section['body']);
        $this->assertSame("Let's Build Together", $section['button_text']);
        $this->assertArrayNotHasKey('subtitle', $section['data']);

        $this->assertCount(4, $section['items']);
        $this->assertSame(
            ['Business-Focused', 'End-to-End Solutions', 'Reliable Technology', 'Long-Term Partnership'],
            collect($section['items'])->pluck('title')->all()
        );

        foreach ($section['items'] as $card) {
            $this->assertNotEmpty($card['description'], "{$card['title']} has no description");
            $this->assertStringStartsWith('http', (string) $card['image_url'], "{$card['title']} has no illustration");
            $this->assertNull($card['value']);
        }
        $this->assertStringContainsString('about-why-business-focused-placeholder.svg', $section['items'][0]['image_url']);

        $ar = $this->section('why_choose_us', 'ar');
        $this->assertSame('لماذا تختار الشركات بولفنت', $ar['title']);
        $this->assertNull($ar['subtitle']);
        $this->assertNotEmpty($ar['body']);
        $this->assertSame('التركيز على الأعمال', $ar['items'][0]['title']);
    }

    public function test_why_choose_us_cards_are_cms_items_so_a_fifth_card_added_in_the_repeater_is_published(): void
    {
        $section = $this->sectionModel('why_choose_us');
        $fifth = PageSectionItem::factory()->create([
            'page_section_id' => $section->id,
            'title' => ['en' => 'Fifth reason', 'ar' => 'سبب خامس'],
            'sort_order' => 5,
        ]);
        $fifth->addMedia(UploadedFile::fake()->image('fifth.png'))->toMediaCollection('image');

        PageSectionItem::factory()->create([
            'page_section_id' => $section->id,
            'title' => ['en' => 'Draft reason', 'ar' => 'مسودة'],
            'sort_order' => 6,
            'status' => ContentStatus::Draft,
        ]);

        $items = collect($this->section('why_choose_us')['items']);

        $this->assertCount(5, $items);
        $this->assertSame('Fifth reason', $items->last()['title']);
        $this->assertStringContainsString('fifth.png', $items->last()['image_url']);
    }

    // ── Building Momentum (stats) ──────────────────────────────────────────

    public function test_stats_return_heading_paragraph_and_four_cards_with_value_label_and_icon(): void
    {
        $section = $this->section('stats');

        $this->assertSame('Building Momentum, One Project At a Time.', $section['title']);
        $this->assertNull($section['subtitle']);
        $this->assertStringStartsWith("We're a growing team", $section['body']);

        $this->assertCount(4, $section['items']);
        $this->assertSame(
            [['150+', 'Projects Delivered'], ['25+', 'Countries Served'], ['98%', 'Client Satisfaction'], ['8+', 'Month Growing']],
            collect($section['items'])->map(fn (array $card) => [$card['value'], $card['title']])->all()
        );

        foreach ($section['items'] as $card) {
            $this->assertNull($card['icon'], 'Stat icons are uploads, not text slugs.');
            $this->assertStringStartsWith('http', (string) $card['icon_image_url'], "{$card['title']} has no icon");
            $this->assertNull($card['image_url']);
            $this->assertEmpty($card['description'], 'A stat card is value + label only.');
        }
        $this->assertStringContainsString('about-stat-projects-icon-placeholder.svg', $section['items'][0]['icon_image_url']);

        $ar = $this->section('stats', 'ar');
        $this->assertSame('نبني الزخم، مشروعًا تلو الآخر.', $ar['title']);
        $this->assertSame('+150', $ar['items'][0]['value']);
        $this->assertSame('مشروع تم تسليمه', $ar['items'][0]['title']);
    }

    // ── Meet the people behind us (team) ───────────────────────────────────

    public function test_team_returns_the_cms_heading_and_the_published_team_members_in_order(): void
    {
        $section = $this->section('team');

        $this->assertSame('Meet the People Behind Pulvent', $section['title']);
        $this->assertNull($section['subtitle']);
        $this->assertNull($section['body']);
        $this->assertSame(0, $this->sectionModel('team')->items()->count(), 'Team members must never be copied into page_section_items.');

        $this->assertSame(['Eng. Amr', 'Sayed', 'Ahmed Hosam', 'Mahmoud Ali'], collect($section['items'])->pluck('name')->all());
        $this->assertSame(['CEO', 'Frontend Developer', 'Backend Developer', 'UI/UX Designer'], collect($section['items'])->pluck('role')->all());
        $this->assertSame(['id', 'name', 'role', 'social_links', 'photo_url'], array_keys($section['items'][0]));
        foreach ($section['items'] as $card) {
            $this->assertStringStartsWith('http', (string) $card['photo_url'], "{$card['name']} has no photo");
        }

        $this->assertSame('تعرّف على فريق بولفنت', $this->section('team', 'ar')['title']);
        $this->assertSame('الرئيس التنفيذي', $this->section('team', 'ar')['items'][0]['role']);
    }

    public function test_team_shows_only_published_non_deleted_members_in_sort_order(): void
    {
        TeamMember::query()->delete();

        TeamMember::factory()->create(['name' => 'Second', 'sort_order' => 2]);
        TeamMember::factory()->create(['name' => 'First', 'sort_order' => 1]);
        TeamMember::factory()->create(['name' => 'Third', 'sort_order' => 3]);
        TeamMember::factory()->draft()->create(['name' => 'Draft', 'sort_order' => 0]);
        TeamMember::factory()->create(['name' => 'Archived', 'sort_order' => 0, 'status' => ContentStatus::Archived]);
        TeamMember::factory()->create(['name' => 'Deleted', 'sort_order' => 0])->delete();

        $this->assertSame(['First', 'Second', 'Third'], collect($this->section('team')['items'])->pluck('name')->all());
    }

    public function test_publishing_or_editing_a_team_member_updates_about_us_without_touching_website_content(): void
    {
        $this->assertCount(4, $this->section('team')['items']);
        $sectionUpdatedAt = $this->sectionModel('team')->updated_at;

        $member = TeamMember::factory()->draft()->create(['name' => 'New hire', 'role' => ['en' => 'Designer', 'ar' => 'مصمم'], 'sort_order' => 99]);
        $this->assertCount(4, $this->section('team')['items']);

        $member->update(['status' => ContentStatus::Published]);
        $names = collect($this->section('team')['items'])->pluck('name')->all();
        $this->assertSame(['Eng. Amr', 'Sayed', 'Ahmed Hosam', 'Mahmoud Ali', 'New hire'], $names);

        $member->update(['role' => ['en' => 'Lead Designer', 'ar' => 'مصمم رئيسي']]);
        $this->assertSame('Lead Designer', collect($this->section('team')['items'])->last()['role']);

        $member->delete();
        $this->assertCount(4, $this->section('team')['items']);

        $this->assertEquals($sectionUpdatedAt, $this->sectionModel('team')->updated_at);
        $this->assertSame(0, $this->sectionModel('team')->items()->count());
    }

    public function test_team_member_photo_is_published_as_an_absolute_public_url(): void
    {
        $member = TeamMember::query()->where('name->en', 'Sayed')->firstOrFail();
        $media = $member->addMedia(UploadedFile::fake()->image('sayed.png'))->toMediaCollection('photo');

        $this->assertSame('filament_public', $media->disk);

        $card = collect($this->section('team')['items'])->firstWhere('name', 'Sayed');

        $this->assertStringStartsWith('http', $card['photo_url']);
        $this->assertStringContainsString('sayed.png', $card['photo_url']);
        $this->assertStringContainsString('team-amr-placeholder.svg', collect($this->section('team')['items'])->firstWhere('name', 'Eng. Amr')['photo_url']);
    }

    public function test_team_does_not_query_per_member(): void
    {
        TeamMember::query()->delete();
        $ids = [];
        foreach (range(1, 5) as $i) {
            $member = TeamMember::factory()->create(['sort_order' => $i]);
            $member->addMedia(UploadedFile::fake()->image("m{$i}.png"))->toMediaCollection('photo');
            $ids[] = $member->id;
        }
        $idList = implode(', ', $ids);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->assertCount(5, $this->section('team')['items']);

        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $from = fn (string $table) => $queries->filter(fn (string $sql) => str_contains($sql, "from `{$table}`") || str_contains($sql, "from \"{$table}\""));

        $this->assertCount(1, $from('team_members'));
        $this->assertCount(1, $from('media')->filter(fn (string $sql) => str_contains($sql, "`model_id` in ({$idList})") || str_contains($sql, "\"model_id\" in ({$idList})")));
    }

    public function test_section_item_media_is_eager_loaded_once_for_the_whole_page(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson(self::URL)->assertOk();

        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $from = fn (string $table) => $queries->filter(fn (string $sql) => str_contains($sql, "from `{$table}`") || str_contains($sql, "from \"{$table}\""));

        $this->assertCount(1, $from('page_section_items'));
        $this->assertCount(1, $from('team_members'));
        // Page banner, section media, item media and team photos — one each.
        $this->assertLessThanOrEqual(4, $from('media')->count(), 'Media must be eager-loaded per collection, never per row.');
    }
}
