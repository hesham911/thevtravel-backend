<?php

namespace Tests\Feature\Landing;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use Database\Seeders\AboutUsSeeder;
use Database\Seeders\PageSectionSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

/**
 * AboutUsSeeder: the card rows and placeholder media it creates for
 * design/About Us.png, that re-running never duplicates rows or media nor
 * overwrites admin edits/uploads, and the guarded convergence of rows
 * seeded under the earlier layouts (one-line hero title, why_choose_us
 * paragraph in `subtitle`, stat figure in `title` with a text icon slug).
 */
class AboutUsSeederTest extends TestCase
{
    use RefreshDatabase;

    private const WHY_PARAGRAPH = [
        'en' => 'We combine technology, expertise, and a client-first mindset to deliver solutions that drive real business impact.',
        'ar' => 'نجمع بين التقنية والخبرة وعقلية تضع العميل أولاً لتقديم حلول تحقق تأثيرًا حقيقيًا في الأعمال.',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
    }

    private function section(string $sectionKey): PageSection
    {
        $page = Page::query()->where('key', 'about-us')->firstOrFail();

        return PageSection::query()->where('page_id', $page->id)->where('section_key', $sectionKey)->firstOrFail();
    }

    /** @return Collection<int, PageSectionItem> */
    private function items(string $sectionKey): Collection
    {
        return PageSectionItem::query()->where('page_section_id', $this->section($sectionKey)->id)->ordered()->get();
    }

    private function seedAll(): void
    {
        $this->seed(PageSectionSeeder::class);
        $this->seed(AboutUsSeeder::class);
    }

    // ── Rows ───────────────────────────────────────────────────────────────

    public function test_seeds_the_expected_item_counts_per_section(): void
    {
        $this->seedAll();

        $this->assertCount(2, $this->items('who_we_are'));
        $this->assertCount(4, $this->items('why_choose_us'));
        $this->assertCount(4, $this->items('stats'));
        $this->assertSame(0, $this->section('team')->items()->count(), 'Team cards come from team_members, never page_section_items.');
    }

    public function test_seeds_every_about_section_with_the_design_copy_in_both_locales(): void
    {
        $this->seedAll();

        $hero = $this->section('hero')->data;
        $this->assertSame('Meet Pulvent.', $hero['title']['en']);
        $this->assertSame('Technology. Creativity. Real Impact.', $hero['subtitle']['en']);
        $this->assertStringStartsWith('We bring technology, creativity', $hero['body']['en']);
        $this->assertNotEmpty($hero['title']['ar']);
        $this->assertNotEmpty($hero['subtitle']['ar']);
        $this->assertNotEmpty($hero['body']['ar']);

        $why = $this->section('why_choose_us')->data;
        $this->assertSame('Why Businesses Choose Pulvent', $why['title']['en']);
        $this->assertEquals(self::WHY_PARAGRAPH, $why['body']);
        $this->assertArrayNotHasKey('subtitle', $why);
        $this->assertSame("Let's Build Together", $why['cta_text']['en']);

        $this->assertSame('Meet the People Behind Pulvent', $this->section('team')->data['title']['en']);
        $this->assertNotEmpty($this->section('team')->data['title']['ar']);

        $this->assertSame(['Our Message', 'Our Vision'], $this->items('who_we_are')->map->getTranslation('title', 'en')->all());
        $this->assertSame(['رسالتنا', 'رؤيتنا'], $this->items('who_we_are')->map->getTranslation('title', 'ar')->all());
        $this->assertSame(
            ['Business-Focused', 'End-to-End Solutions', 'Reliable Technology', 'Long-Term Partnership'],
            $this->items('why_choose_us')->map->getTranslation('title', 'en')->all()
        );
    }

    public function test_stats_store_the_figure_in_data_value_and_the_label_in_title(): void
    {
        $this->seedAll();

        $stats = $this->items('stats');

        $this->assertSame(['150+', '25+', '98%', '8+'], $stats->map(fn (PageSectionItem $s) => $s->data['value']['en'])->all());
        $this->assertSame(['+150', '+25', '98%', '+8'], $stats->map(fn (PageSectionItem $s) => $s->data['value']['ar'])->all());
        $this->assertSame(
            ['Projects Delivered', 'Countries Served', 'Client Satisfaction', 'Month Growing'],
            $stats->map->getTranslation('title', 'en')->all()
        );
        $this->assertSame('مشروع تم تسليمه', $stats[0]->getTranslation('title', 'ar'));

        foreach ($stats as $stat) {
            $this->assertNull($stat->icon, 'Stat icons are uploads, not text slugs.');
            $this->assertSame([], $stat->getTranslations('description'));
            $this->assertSame(ContentStatus::Published, $stat->status);
        }
    }

    // ── Placeholder media ─────────────────────────────────────────────────

    public function test_attaches_placeholder_media_to_every_collection_the_design_needs(): void
    {
        $this->seedAll();

        $whoImage = $this->section('who_we_are')->getFirstMedia('image');
        $this->assertNotNull($whoImage);
        $this->assertSame('about-who-we-are-placeholder.svg', $whoImage->file_name);
        $this->assertSame('filament_public', $whoImage->disk);

        foreach ($this->items('why_choose_us') as $card) {
            $image = $card->getFirstMedia('image');
            $this->assertNotNull($image, "{$card->getTranslation('title', 'en')} has no illustration");
            $this->assertSame('filament_public', $image->disk);
            $this->assertNull($card->getFirstMedia('icon_image'));
        }

        foreach ($this->items('stats') as $stat) {
            $icon = $stat->getFirstMedia('icon_image');
            $this->assertNotNull($icon, "{$stat->getTranslation('title', 'en')} has no icon");
            $this->assertSame('filament_public', $icon->disk);
            $this->assertNull($stat->getFirstMedia('image'));
        }

        $this->assertNull($this->section('hero')->getFirstMedia('background'));
    }

    public function test_is_idempotent_for_rows_and_media(): void
    {
        $this->seedAll();
        $itemsBefore = PageSectionItem::count();
        $mediaBefore = Media::count();
        $idsBefore = PageSectionItem::query()->orderBy('id')->pluck('id')->all();

        $this->seed(AboutUsSeeder::class);
        $this->seed(PageSectionSeeder::class);
        $this->seed(AboutUsSeeder::class);

        $this->assertSame($itemsBefore, PageSectionItem::count());
        $this->assertSame($mediaBefore, Media::count());
        $this->assertSame($idsBefore, PageSectionItem::query()->orderBy('id')->pluck('id')->all());
        $this->assertCount(1, $this->section('who_we_are')->getMedia('image'));
    }

    public function test_admin_edited_card_copy_and_uploads_survive_a_reseed(): void
    {
        $this->seedAll();

        $card = $this->items('why_choose_us')->first();
        $card->update(['title' => ['en' => 'Admin card', 'ar' => 'بطاقة المسؤول']]);
        $card->clearMediaCollection('image');
        $upload = $card->addMedia(UploadedFile::fake()->image('real-card.png'))->toMediaCollection('image');

        $stat = $this->items('stats')->first();
        $stat->update(['title' => ['en' => 'Happy Clients', 'ar' => 'عملاء سعداء'], 'data' => ['value' => ['en' => '500+', 'ar' => '+500']]]);
        $stat->clearMediaCollection('icon_image');
        $iconUpload = $stat->addMedia(UploadedFile::fake()->image('real-icon.png'))->toMediaCollection('icon_image');

        $who = $this->section('who_we_are');
        $who->clearMediaCollection('image');
        $whoUpload = $who->addMedia(UploadedFile::fake()->image('real-who.png'))->toMediaCollection('image');

        $this->seed(AboutUsSeeder::class);

        $card->refresh();
        $this->assertSame('Admin card', $card->getTranslation('title', 'en'));
        $this->assertSame($upload->id, $card->getFirstMedia('image')->id);
        $this->assertCount(1, $card->getMedia('image'));

        $stat->refresh();
        $this->assertSame('Happy Clients', $stat->getTranslation('title', 'en'));
        $this->assertSame('500+', $stat->data['value']['en']);
        $this->assertSame($iconUpload->id, $stat->getFirstMedia('icon_image')->id);

        $this->assertSame($whoUpload->id, $this->section('who_we_are')->getFirstMedia('image')->id);
        $this->assertCount(1, $this->section('who_we_are')->getMedia('image'));
    }

    // ── Page-level SEO meta ───────────────────────────────────────────────

    public function test_seeds_about_page_seo_meta_in_both_locales(): void
    {
        $this->seedAll();

        $this->getJson('/api/public/pages/about-us?lang=en')
            ->assertOk()
            ->assertJsonPath('data.key', 'about-us')
            ->assertJsonPath('data.meta_title', 'About Pulvent | Technology, Creativity & Digital Impact')
            ->assertJsonPath('data.meta_description', 'Learn about Pulvent, our vision, our team, and how we combine technology, creativity, and expertise to help businesses grow and create real digital impact.');

        $this->getJson('/api/public/pages/about-us?lang=ar')
            ->assertOk()
            ->assertJsonPath('data.meta_title', 'عن Pulvent | التقنية والإبداع والتأثير الرقمي')
            ->assertJsonPath('data.meta_description', 'تعرّف على Pulvent ورؤيتنا وفريقنا وكيف نجمع بين التقنية والإبداع والخبرة لمساعدة الشركات على النمو وصناعة تأثير رقمي حقيقي.');

        // Stored on the pages row, not as a `content` section.
        $this->assertSame(['hero', 'who_we_are', 'why_choose_us', 'stats', 'team'], $this->aboutPage()->sections()->orderBy('sort_order')->pluck('section_key')->all());
        $this->assertSame(1, Page::query()->where('key', 'about-us')->count());
    }

    public function test_page_meta_backfills_only_blank_locales_and_never_overwrites_admin_values(): void
    {
        $this->seed(PageSectionSeeder::class);

        $page = $this->aboutPage();
        $page->setTranslation('meta_title', 'en', 'Admin About Title');
        $page->setTranslation('meta_description', 'ar', 'وصف كتبه المسؤول');
        $page->save();

        $this->seed(AboutUsSeeder::class);
        $this->seed(AboutUsSeeder::class);
        $page->refresh();

        $this->assertSame('Admin About Title', $page->getTranslation('meta_title', 'en'));
        $this->assertSame('عن Pulvent | التقنية والإبداع والتأثير الرقمي', $page->getTranslation('meta_title', 'ar'));
        $this->assertSame('Learn about Pulvent, our vision, our team, and how we combine technology, creativity, and expertise to help businesses grow and create real digital impact.', $page->getTranslation('meta_description', 'en'));
        $this->assertSame('وصف كتبه المسؤول', $page->getTranslation('meta_description', 'ar'));

        $this->getJson('/api/public/pages/about-us?lang=en')->assertJsonPath('data.meta_title', 'Admin About Title');
        $this->getJson('/api/public/pages/about-us?lang=ar')->assertJsonPath('data.meta_description', 'وصف كتبه المسؤول');
    }

    public function test_reseeding_does_not_rewrite_the_page_row_once_meta_is_filled(): void
    {
        $this->seedAll();
        $updatedAt = $this->aboutPage()->updated_at;

        $this->travel(1)->hours();
        $this->seed(AboutUsSeeder::class);

        $this->assertEquals($updatedAt, $this->aboutPage()->updated_at);
    }

    private function aboutPage(): Page
    {
        return Page::query()->where('key', 'about-us')->firstOrFail();
    }

    // ── Legacy convergence ────────────────────────────────────────────────

    public function test_hero_seeded_as_one_headline_is_split_into_title_and_subtitle(): void
    {
        $this->seed(PageSectionSeeder::class);
        $hero = $this->section('hero');
        $hero->data = [
            'title' => ['en' => 'Meet Pulvent. Technology. Creativity. Real Impact.', 'ar' => 'تعرّف على بولفنت. تقنية. إبداع. تأثير حقيقي.'],
            'body' => ['en' => 'Admin body', 'ar' => 'نص المسؤول'],
        ];
        $hero->save();

        $this->seed(AboutUsSeeder::class);
        $hero->refresh();

        $this->assertSame('Meet Pulvent.', $hero->data['title']['en']);
        $this->assertSame('تعرّف على بولفنت.', $hero->data['title']['ar']);
        $this->assertSame('Technology. Creativity. Real Impact.', $hero->data['subtitle']['en']);
        $this->assertSame('تقنية. إبداع. تأثير حقيقي.', $hero->data['subtitle']['ar']);
        $this->assertSame('Admin body', $hero->data['body']['en']);
    }

    public function test_hero_split_still_happens_after_page_section_seeder_backfilled_the_default_subtitle(): void
    {
        $this->seed(PageSectionSeeder::class);
        $hero = $this->section('hero');
        $hero->data = [
            'title' => ['en' => 'Meet Pulvent. Technology. Creativity. Real Impact.', 'ar' => 'تعرّف على بولفنت. تقنية. إبداع. تأثير حقيقي.'],
            'body' => ['en' => 'Admin body', 'ar' => 'نص المسؤول'],
        ];
        $hero->save();

        // DatabaseSeeder order: PageSectionSeeder (backfills `subtitle`) then AboutUsSeeder.
        $this->seed(PageSectionSeeder::class);
        $this->assertSame('Technology. Creativity. Real Impact.', $hero->fresh()->data['subtitle']['en']);
        $this->seed(AboutUsSeeder::class);
        $hero->refresh();

        $this->assertSame('Meet Pulvent.', $hero->data['title']['en']);
        $this->assertSame('Technology. Creativity. Real Impact.', $hero->data['subtitle']['en']);
        $this->assertSame('Admin body', $hero->data['body']['en']);
    }

    public function test_legacy_hero_title_is_kept_when_the_admin_wrote_their_own_subtitle(): void
    {
        $this->seed(PageSectionSeeder::class);
        $hero = $this->section('hero');
        $hero->data = [
            'title' => ['en' => 'Meet Pulvent. Technology. Creativity. Real Impact.', 'ar' => 'تعرّف على بولفنت. تقنية. إبداع. تأثير حقيقي.'],
            'subtitle' => ['en' => 'Admin subtitle', 'ar' => 'عنوان فرعي'],
        ];
        $hero->save();

        $this->seed(AboutUsSeeder::class);
        $hero->refresh();

        $this->assertSame('Meet Pulvent. Technology. Creativity. Real Impact.', $hero->data['title']['en']);
        $this->assertSame('Admin subtitle', $hero->data['subtitle']['en']);
    }

    public function test_admin_edited_hero_title_is_left_untouched(): void
    {
        $this->seed(PageSectionSeeder::class);
        $hero = $this->section('hero');
        $hero->data = ['title' => ['en' => 'Our own headline', 'ar' => 'عنواننا']];
        $hero->save();

        $this->seed(AboutUsSeeder::class);
        $hero->refresh();

        $this->assertSame('Our own headline', $hero->data['title']['en']);
        $this->assertArrayNotHasKey('subtitle', $hero->data);
    }

    public function test_why_choose_us_seeded_paragraph_moves_from_subtitle_to_body(): void
    {
        $this->seed(PageSectionSeeder::class);
        $section = $this->section('why_choose_us');
        $section->data = [
            'title' => ['en' => 'Why Businesses Choose Pulvent', 'ar' => 'لماذا تختار الشركات بولفنت'],
            'subtitle' => self::WHY_PARAGRAPH,
            'cta_text' => ['en' => 'Admin CTA', 'ar' => 'زر المسؤول'],
        ];
        $section->save();

        $this->seed(AboutUsSeeder::class);
        $section->refresh();

        $this->assertArrayNotHasKey('subtitle', $section->data);
        $this->assertEquals(self::WHY_PARAGRAPH, $section->data['body']);
        $this->assertSame('Admin CTA', $section->data['cta_text']['en']);
    }

    public function test_why_choose_us_legacy_subtitle_never_overwrites_an_admin_edited_body(): void
    {
        $this->seed(PageSectionSeeder::class);
        $section = $this->section('why_choose_us');
        $section->data = [
            'subtitle' => self::WHY_PARAGRAPH,
            'body' => ['en' => 'Admin paragraph', 'ar' => 'فقرة المسؤول'],
        ];
        $section->save();

        $this->seed(AboutUsSeeder::class);
        $section->refresh();

        $this->assertArrayNotHasKey('subtitle', $section->data);
        $this->assertSame('Admin paragraph', $section->data['body']['en']);
    }

    public function test_admin_written_why_choose_us_subtitle_is_kept(): void
    {
        $this->seed(PageSectionSeeder::class);
        $section = $this->section('why_choose_us');
        $section->data = ['subtitle' => ['en' => 'A real second headline', 'ar' => 'عنوان ثانٍ حقيقي']];
        $section->save();

        $this->seed(AboutUsSeeder::class);
        $section->refresh();

        $this->assertSame('A real second headline', $section->data['subtitle']['en']);
    }

    public function test_stats_seeded_under_the_title_equals_figure_layout_are_converged(): void
    {
        $this->seed(PageSectionSeeder::class);
        $section = $this->section('stats');
        $legacy = [
            ['title' => ['en' => '150+', 'ar' => '+150'], 'description' => ['en' => 'Projects Delivered', 'ar' => 'مشروع تم تسليمه'], 'icon' => 'projects'],
            ['title' => ['en' => '25+', 'ar' => '+25'], 'description' => ['en' => 'Countries Served', 'ar' => 'دولة نخدمها'], 'icon' => 'countries'],
            ['title' => ['en' => '98%', 'ar' => '98%'], 'description' => ['en' => 'Client Satisfaction', 'ar' => 'رضا العملاء'], 'icon' => 'satisfaction'],
            ['title' => ['en' => '8+', 'ar' => '+8'], 'description' => ['en' => 'Month Growing', 'ar' => 'شهر من النمو'], 'icon' => 'growth'],
        ];
        $ids = [];
        foreach ($legacy as $index => $row) {
            $ids[] = PageSectionItem::create($row + ['page_section_id' => $section->id, 'sort_order' => $index + 1, 'status' => ContentStatus::Published])->id;
        }

        $this->seed(AboutUsSeeder::class);

        $stats = $this->items('stats');
        $this->assertSame($ids, $stats->pluck('id')->all(), 'Legacy rows are converged in place, not replaced.');
        $this->assertSame('Projects Delivered', $stats[0]->getTranslation('title', 'en'));
        $this->assertSame('150+', $stats[0]->data['value']['en']);
        $this->assertSame('+150', $stats[0]->data['value']['ar']);
        $this->assertSame([], $stats[0]->getTranslations('description'));
        $this->assertNull($stats[0]->icon);
        $this->assertNotNull($stats[0]->getFirstMedia('icon_image'));
        $this->assertSame('8+', $stats[3]->data['value']['en']);
    }

    public function test_admin_edited_legacy_stat_row_is_left_untouched(): void
    {
        $this->seed(PageSectionSeeder::class);
        $section = $this->section('stats');
        $edited = PageSectionItem::create([
            'page_section_id' => $section->id,
            'sort_order' => 1,
            'status' => ContentStatus::Published,
            'title' => ['en' => '999+', 'ar' => '+999'],
            'description' => ['en' => 'Projects Delivered', 'ar' => 'مشروع تم تسليمه'],
            'icon' => 'projects',
        ]);

        $this->seed(AboutUsSeeder::class);
        $edited->refresh();

        $this->assertSame('999+', $edited->getTranslation('title', 'en'));
        $this->assertSame('Projects Delivered', $edited->getTranslation('description', 'en'));
        $this->assertNull($edited->data['value'] ?? null);
        $this->assertCount(4, $this->items('stats'));
    }
}
