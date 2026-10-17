<?php

namespace Tests\Feature\Landing;

use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use Database\Seeders\HomeSeeder;
use Database\Seeders\PageSectionSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HomeSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
    }

    /** @return Collection<int, PageSectionItem> */
    private function partnerItems(): Collection
    {
        $page = Page::query()->where('key', 'home')->firstOrFail();
        $section = PageSection::query()->where('page_id', $page->id)->where('section_key', 'partners')->firstOrFail();

        return PageSectionItem::query()->where('page_section_id', $section->id)->ordered()->get();
    }

    private function itemCount(string $sectionKey): int
    {
        $page = Page::query()->where('key', 'home')->firstOrFail();
        $section = PageSection::query()->where('page_id', $page->id)->where('section_key', $sectionKey)->firstOrFail();

        return PageSectionItem::query()->where('page_section_id', $section->id)->count();
    }

    public function test_seeds_the_expected_item_counts_per_section(): void
    {
        $this->seed(PageSectionSeeder::class);
        $this->seed(HomeSeeder::class);

        $this->assertSame(2, $this->itemCount('partners'));
        $this->assertSame(1, $this->itemCount('technology_banner'));
        $this->assertSame(6, $this->itemCount('working_process'));
        $this->assertSame(2, $this->itemCount('technology_highlights'));
        $this->assertSame(8, $this->itemCount('payment_options'));
    }

    private function homeHero(): PageSection
    {
        $page = Page::query()->where('key', 'home')->firstOrFail();

        return PageSection::query()->where('page_id', $page->id)->where('section_key', 'hero')->firstOrFail();
    }

    private const DESCRIPTION = [
        'en' => 'We bridge the gap between ambitious vision and technical reality through smart, scalable digital solutions built for growth.',
        'ar' => 'نحن نسد الفجوة بين الرؤية الطموحة والواقع التقني من خلال حلول رقمية ذكية وقابلة للتوسع مبنية من أجل النمو.',
    ];

    public function test_hero_seeded_under_the_original_single_title_layout_is_converged(): void
    {
        $this->seed(PageSectionSeeder::class);
        $hero = $this->homeHero();
        $hero->data = [
            'title' => ['en' => 'Where Ideas Become Digital Impact', 'ar' => 'حيث تتحول الأفكار إلى تأثير رقمي'],
            'subtitle' => self::DESCRIPTION,
            'primary_cta_text' => ['en' => 'Admin CTA', 'ar' => 'زر المسؤول'],
        ];
        $hero->save();

        $this->seed(HomeSeeder::class);
        $hero->refresh();

        $this->assertSame('Where', $hero->data['subtitle']['en']);
        $this->assertSame('Ideas Become Digital Impact', $hero->data['title']['en']);
        $this->assertEquals(self::DESCRIPTION, $hero->data['body']);
        $this->assertSame('Admin CTA', $hero->data['primary_cta_text']['en']);
        $this->assertArrayNotHasKey('title_prefix', $hero->data);
    }

    public function test_hero_seeded_under_the_title_prefix_layout_is_converged(): void
    {
        $this->seed(PageSectionSeeder::class);
        $hero = $this->homeHero();
        $hero->data = [
            'title_prefix' => ['en' => 'Where', 'ar' => 'حيث'],
            'title' => ['en' => 'Ideas Become Digital Impact', 'ar' => 'تتحول الأفكار إلى تأثير رقمي'],
            'subtitle' => self::DESCRIPTION,
        ];
        $hero->save();

        $this->seed(HomeSeeder::class);
        $hero->refresh();

        $this->assertSame('Where', $hero->data['subtitle']['en']);
        $this->assertSame('حيث', $hero->data['subtitle']['ar']);
        $this->assertSame('Ideas Become Digital Impact', $hero->data['title']['en']);
        $this->assertEquals(self::DESCRIPTION, $hero->data['body']);
        $this->assertArrayNotHasKey('title_prefix', $hero->data);
    }

    public function test_admin_edited_hero_copy_is_left_untouched_by_the_legacy_transform(): void
    {
        $this->seed(PageSectionSeeder::class);
        $hero = $this->homeHero();
        $hero->data = [
            'title' => ['en' => 'Where Ideas Become Digital Impact', 'ar' => 'حيث تتحول الأفكار إلى تأثير رقمي'],
            'subtitle' => ['en' => 'An admin-written description', 'ar' => 'وصف كتبه المسؤول'],
        ];
        $hero->save();

        $this->seed(HomeSeeder::class);
        $hero->refresh();

        $this->assertSame('Where Ideas Become Digital Impact', $hero->data['title']['en']);
        $this->assertSame('An admin-written description', $hero->data['subtitle']['en']);
        $this->assertArrayNotHasKey('body', $hero->data);
    }

    // ── Partners (client logos) ───────────────────────────────────────────

    public function test_partner_items_get_placeholder_logos_in_their_image_collection(): void
    {
        $this->seed(PageSectionSeeder::class);
        $this->seed(HomeSeeder::class);

        $partners = $this->partnerItems();

        $this->assertSame(['Kanun Network', 'EEC (Euro Executive)'], $partners->map->getTranslation('title', 'en')->all());
        $this->assertSame(['كانون نتورك', 'EEC (يورو إكزكتيف)'], $partners->map->getTranslation('title', 'ar')->all());
        $this->assertSame(
            ['kanun-network-placeholder.svg', 'eec-placeholder.svg'],
            $partners->map(fn (PageSectionItem $item): string => $item->getFirstMedia('image')->file_name)->all()
        );
    }

    public function test_reseeding_does_not_duplicate_partner_items_or_their_media(): void
    {
        $this->seed(PageSectionSeeder::class);
        $this->seed(HomeSeeder::class);
        $this->seed(HomeSeeder::class);

        $partners = $this->partnerItems();

        $this->assertCount(2, $partners);
        $partners->each(fn (PageSectionItem $item) => $this->assertSame(1, $item->getMedia('image')->count()));
    }

    public function test_admin_uploaded_partner_logo_is_not_replaced_by_the_placeholder(): void
    {
        $this->seed(PageSectionSeeder::class);
        $this->seed(HomeSeeder::class);

        $kanun = $this->partnerItems()->first();
        $kanun->addMedia(UploadedFile::fake()->image('real-kanun-logo.png'))->toMediaCollection('image');

        $this->seed(HomeSeeder::class);

        $kanun->refresh();
        $this->assertSame(1, $kanun->getMedia('image')->count());
        $this->assertSame('real-kanun-logo.png', $kanun->getFirstMedia('image')->file_name);
    }

    public function test_public_home_page_partners_section_exposes_logo_urls(): void
    {
        $this->seed(PageSectionSeeder::class);
        $this->seed(HomeSeeder::class);

        $sections = $this->getJson('/api/public/pages/home?lang=en')->assertOk()->json('data.sections');
        $partners = collect($sections)->firstWhere('section_key', 'partners');

        $this->assertSame('Client Logos', $partners['title']);
        $this->assertCount(2, $partners['items']);

        foreach ($partners['items'] as $item) {
            $this->assertSame(['id', 'title', 'subtitle', 'value', 'description', 'points_label', 'points', 'icon', 'link', 'icon_image_url', 'icon_image_active_url', 'image_url', 'background_image_url'], array_keys($item));
            $this->assertStringStartsWith('http', $item['image_url']);
        }

        $this->assertSame('Kanun Network', $partners['items'][0]['title']);
        $this->assertStringEndsWith('/kanun-network-placeholder.svg', $partners['items'][0]['image_url']);
        $this->assertStringEndsWith('/eec-placeholder.svg', $partners['items'][1]['image_url']);

        $arSections = $this->getJson('/api/public/pages/home?lang=ar')->assertOk()->json('data.sections');
        $this->assertSame('كانون نتورك', collect($arSections)->firstWhere('section_key', 'partners')['items'][0]['title']);
    }

    // ── Page-level content / SEO for GET /api/public/pages/home ───────────

    public function test_seeds_home_page_content_and_seo_meta_in_both_locales(): void
    {
        $this->seed(PageSectionSeeder::class);
        $this->seed(HomeSeeder::class);

        $this->getJson('/api/public/pages/home?lang=en')
            ->assertOk()
            ->assertJsonPath('data.title', 'Home')
            ->assertJsonPath('data.content', 'Pulvent delivers technology and digital solutions that turn ambitious ideas into scalable digital impact.')
            ->assertJsonPath('data.meta_title', 'Pulvent | Technology & Digital Solutions')
            ->assertJsonPath('data.meta_description', 'Pulvent helps businesses turn ideas into scalable digital products through technology, design, data, and digital marketing solutions.')
            ->assertJsonPath('data.sections.0.section_key', 'hero');

        $this->getJson('/api/public/pages/home?lang=ar')
            ->assertOk()
            ->assertJsonPath('data.content', 'تقدم Pulvent حلولًا تقنية ورقمية تحول الأفكار الطموحة إلى تأثير رقمي قابل للنمو.')
            ->assertJsonPath('data.meta_title', 'Pulvent | حلول تقنية ورقمية')
            ->assertJsonPath('data.meta_description', 'تساعد Pulvent الشركات على تحويل الأفكار إلى منتجات رقمية قابلة للتوسع من خلال الحلول التقنية والتصميم والبيانات والتسويق الرقمي.');

        // The intro is NOT duplicated into the hero.
        $this->assertArrayNotHasKey('meta_title', $this->homeHero()->data);
        $this->assertArrayNotHasKey('content', $this->homeHero()->data);
    }

    public function test_page_meta_backfills_only_blank_locales_and_never_overwrites_admin_values(): void
    {
        $this->seed(PageSectionSeeder::class);

        $page = Page::query()->where('key', 'home')->firstOrFail();
        $page->setTranslation('meta_title', 'en', 'Admin Meta Title');
        $page->save();

        $this->seed(HomeSeeder::class);
        $this->seed(HomeSeeder::class);

        $page->refresh();

        $this->assertSame('Admin Meta Title', $page->getTranslation('meta_title', 'en'));
        $this->assertSame('Pulvent | حلول تقنية ورقمية', $page->getTranslation('meta_title', 'ar'));
        $this->assertSame('Pulvent helps businesses turn ideas into scalable digital products through technology, design, data, and digital marketing solutions.', $page->getTranslation('meta_description', 'en'));
    }

    public function test_is_idempotent(): void
    {
        $this->seed(PageSectionSeeder::class);
        $this->seed(HomeSeeder::class);
        $countBefore = PageSectionItem::count();

        $this->seed(HomeSeeder::class);
        $countAfter = PageSectionItem::count();

        $this->assertSame($countBefore, $countAfter);
    }
}
