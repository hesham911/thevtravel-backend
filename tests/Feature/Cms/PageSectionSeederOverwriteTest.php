<?php

namespace Tests\Feature\Cms;

use App\Models\Page;
use App\Models\PageSection;
use App\Support\Localization\PublicLocales;
use Database\Seeders\PageSectionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PageSectionSeederOverwriteTest extends TestCase
{
    use RefreshDatabase;

    private function homeHero(): PageSection
    {
        $page = Page::query()->where('key', 'home')->firstOrFail();

        return PageSection::query()->where('page_id', $page->id)->where('section_key', 'journeys_hero')->firstOrFail();
    }

    /**
     * Every language content is authored in, sorted — the set a freshly
     * seeded translatable field must carry, and nothing else.
     *
     * @return list<string>
     */
    private function contentLocales(): array
    {
        $locales = PublicLocales::content();
        sort($locales);

        return $locales;
    }

    public function test_seeder_creates_default_data_for_missing_sections(): void
    {
        $this->seed(PageSectionSeeder::class);

        $hero = $this->homeHero();

        $this->assertSame('Private journeys across Egypt', $hero->data['subtitle']['en']);
        $this->assertSame('Journeys across Egypt', $hero->data['title']['en']);
        $this->assertSame('Timeless places. Personal pace.', $hero->data['body']['en']);
        $this->assertStringStartsWith('Handpicked private journeys', $hero->data['sub_body']['en']);
        // Content is written in every public content language and no other;
        // the starter kit's Arabic pairs are not what this page carries. The
        // set is asserted against PublicLocales rather than a literal list so
        // that adding a language is a one-line change there, not here. The
        // column is JSON, which does not preserve key order, so the set is
        // what matters.
        $this->assertSame($this->contentLocales(), collect(array_keys($hero->data['title']))->sort()->values()->all());
    }

    public function test_seeder_backfills_only_keys_missing_from_an_existing_section(): void
    {
        $this->seed(PageSectionSeeder::class);

        // Simulate a row seeded before `body` existed, with an admin edit on `title`.
        $hero = $this->homeHero();
        $data = $hero->data;
        unset($data['body']);
        $data['title'] = ['en' => 'Admin Edited Title'];
        $hero->data = $data;
        $hero->save();

        $this->seed(PageSectionSeeder::class);

        $hero->refresh();

        $this->assertSame('Timeless places. Personal pace.', $hero->data['body']['en']);
        $this->assertSame('Admin Edited Title', $hero->data['title']['en']);
    }

    public function test_seeder_does_not_overwrite_admin_edited_data(): void
    {
        $this->seed(PageSectionSeeder::class);

        $hero = $this->homeHero();
        $hero->data = ['title' => ['en' => 'Admin Edited Title'], 'image_alt' => ['en' => 'Admin alt text']];
        $hero->save();

        $this->seed(PageSectionSeeder::class);

        $hero->refresh();

        $this->assertSame('Admin Edited Title', $hero->data['title']['en']);
        $this->assertSame('Admin alt text', $hero->data['image_alt']['en']);
    }

    public function test_seeder_refreshes_structural_sort_order_without_touching_content(): void
    {
        $this->seed(PageSectionSeeder::class);

        $hero = $this->homeHero();
        $hero->data = array_merge($hero->data, ['title' => ['en' => 'Still Mine']]);
        $hero->save();

        $this->seed(PageSectionSeeder::class);

        $hero->refresh();

        $this->assertSame(1, $hero->sort_order);
        $this->assertSame('Still Mine', $hero->data['title']['en']);
    }

    /**
     * A section key this design reuses from the starter kit — `hero`,
     * `content` — may still hold the starter's own copy. That is replaced
     * once, because seed-once would otherwise leave an agency's words, and
     * its privacy policy, published under this site's name.
     */
    public function test_seeder_preserves_edited_content_even_when_it_contains_legacy_arabic(): void
    {
        $this->seed(PageSectionSeeder::class);

        $page = Page::query()->where('key', 'privacy-policy')->firstOrFail();
        $content = PageSection::query()->where('page_id', $page->id)->where('section_key', 'content')->firstOrFail();

        $content->forceFill(['data' => [
            'title' => ['en' => 'Privacy Policy', 'ar' => 'سياسة الخصوصية'],
            'body' => ['en' => '<p>Someone else\'s policy.</p>', 'ar' => '<p>سياسة شخص آخر.</p>'],
        ]])->save();

        $this->seed(PageSectionSeeder::class);

        $content->refresh();

        $this->assertSame('<p>Someone else\'s policy.</p>', $content->data['body']['en']);
        $this->assertArrayHasKey('ar', $content->data['body']);
        $this->assertContains('uk', array_keys($content->data['body']));
    }

    public function test_seeder_leaves_content_written_in_the_language_tabs_alone(): void
    {
        $this->seed(PageSectionSeeder::class);

        $page = Page::query()->where('key', 'privacy-policy')->firstOrFail();
        $content = PageSection::query()->where('page_id', $page->id)->where('section_key', 'content')->firstOrFail();

        $data = $content->data;
        $data['body']['en'] = '<p>Our approved policy.</p>';
        $content->forceFill(['data' => $data])->save();

        $this->seed(PageSectionSeeder::class);

        $this->assertSame('<p>Our approved policy.</p>', $content->fresh()->data['body']['en']);
    }

    public function test_seeder_is_idempotent_on_section_count(): void
    {
        $this->seed(PageSectionSeeder::class);
        $countAfterFirstRun = PageSection::query()->count();

        $this->seed(PageSectionSeeder::class);
        $countAfterSecondRun = PageSection::query()->count();

        $this->assertSame($countAfterFirstRun, $countAfterSecondRun);
    }
}
