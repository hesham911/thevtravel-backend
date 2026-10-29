<?php

namespace Tests\Feature\Cms;

use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use Database\Seeders\AboutUsSeeder;
use Database\Seeders\ContactUsSeeder;
use Database\Seeders\HowBookingWorksSeeder;
use Database\Seeders\JourneysPageSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A CMS card's icon is artwork in its `icon_image` collection, not an icon
 * name an admin picks — so every card the seeders create must come with the
 * file that stands for the icon it used to draw, or an existing page would
 * lose its marks.
 *
 * These pin that a fresh seed gives every such card its file, that the file
 * matches the icon the card carries, that a re-run neither duplicates media
 * nor replaces an admin's own upload, and that nothing is attached to the
 * lists whose rows never had an icon.
 */
class SeededCardIconsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every section whose cards take icon uploads, as page key => section
     * key, with the number of cards each one seeds.
     *
     * @var array<string, array{0: string, 1: int}>
     */
    private const ICON_SECTIONS = [
        'home / why travel' => ['home', 'why_travel', 4],
        'about / philosophy' => ['about-us', 'philosophy', 3],
        'about / route & horizon' => ['about-us', 'route_horizon', 4],
        'about / destinations' => ['about-us', 'destinations', 5],
        'about / values' => ['about-us', 'values', 4],
        'contact / methods' => ['contact-us', 'methods', 3],
        'contact / paths' => ['contact-us', 'paths', 3],
        'how booking works / steps' => ['how-booking-works', 'steps', 6],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
        $this->seedPages();
    }

    private function seedPages(): void
    {
        $this->seed(AboutUsSeeder::class);
        $this->seed(ContactUsSeeder::class);
        $this->seed(JourneysPageSeeder::class);
        $this->seed(HowBookingWorksSeeder::class);
    }

    private function section(string $pageKey, string $sectionKey): PageSection
    {
        $page = Page::query()->where('key', $pageKey)->firstOrFail();

        return PageSection::query()
            ->where('page_id', $page->id)
            ->where('section_key', $sectionKey)
            ->firstOrFail();
    }

    public function test_a_fresh_seed_gives_every_card_that_takes_an_icon_upload_its_artwork(): void
    {
        foreach (self::ICON_SECTIONS as $label => [$pageKey, $sectionKey, $expectedCards]) {
            $cards = $this->section($pageKey, $sectionKey)->items()->ordered()->get();

            $this->assertCount($expectedCards, $cards, "{$label}: wrong number of seeded cards.");

            foreach ($cards as $card) {
                $this->assertTrue(
                    $card->hasMedia('icon_image'),
                    "{$label}: card {$card->sort_order} was seeded without icon artwork."
                );
            }
        }
    }

    public function test_the_seeded_file_is_the_artwork_for_the_icon_the_card_carries(): void
    {
        $cards = $this->section('about-us', 'philosophy')->items()->ordered()->get();

        $this->assertSame(
            ['lock.svg', 'pin.svg', 'people-pin.svg'],
            $cards->map(fn (PageSectionItem $card): string => $card->getFirstMedia('icon_image')->file_name)->all(),
        );
        $this->assertSame(['lock', 'pin', 'people-pin'], $cards->pluck('icon')->all());
    }

    /**
     * The seeders write the slug a card starts with, but the artwork follows
     * the slug the card carries now — so a card whose icon was changed in the
     * dashboard before the select was taken away keeps the icon it shows.
     */
    public function test_the_artwork_follows_an_icon_an_admin_had_changed(): void
    {
        $card = $this->section('about-us', 'philosophy')->items()->ordered()->firstOrFail();

        $card->clearMediaCollection('icon_image');
        $card->update(['icon' => 'crown']);

        $this->seed(AboutUsSeeder::class);

        $this->assertSame('crown.svg', $card->fresh()->getFirstMedia('icon_image')->file_name);
    }

    public function test_re_running_the_seeders_adds_no_second_file_to_any_card(): void
    {
        $before = $this->iconMediaByCard();

        $this->seedPages();

        $this->assertSame($before, $this->iconMediaByCard());

        foreach ($this->allIconCards() as $card) {
            $this->assertCount(
                1,
                $card->getMedia('icon_image'),
                "Card {$card->id} ended up with more than one icon file."
            );
        }
    }

    public function test_re_running_the_seeders_never_replaces_an_admins_own_upload(): void
    {
        $card = $this->section('contact-us', 'paths')->items()->ordered()->firstOrFail();

        $card->clearMediaCollection('icon_image');
        $card
            ->addMediaFromString('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/></svg>')
            ->usingFileName('our-own-mark.svg')
            ->toMediaCollection('icon_image');

        $uploaded = $card->fresh()->getFirstMedia('icon_image');

        $this->seedPages();

        $kept = $card->fresh()->getFirstMedia('icon_image');

        $this->assertSame($uploaded->id, $kept->id);
        $this->assertSame('our-own-mark.svg', $kept->file_name);
        $this->assertCount(1, $card->fresh()->getMedia('icon_image'));
    }

    /**
     * The About page's numbered booking steps and the Contact page's own FAQ
     * rows draw no icon at all, and their sections take no upload — seeding
     * must leave them as empty-handed as it found them.
     */
    public function test_a_list_whose_rows_never_had_an_icon_is_given_none(): void
    {
        foreach ([['about-us', 'booking_steps'], ['contact-us', 'faq']] as [$pageKey, $sectionKey]) {
            foreach ($this->section($pageKey, $sectionKey)->items as $row) {
                $this->assertFalse(
                    $row->hasMedia('icon_image'),
                    "{$pageKey}/{$sectionKey}: row {$row->sort_order} was given icon artwork it has no use for."
                );
            }
        }
    }

    public function test_seeded_icons_are_served_through_the_public_content_api(): void
    {
        $response = $this->getJson('/api/public/pages/about-us');

        $response->assertOk();

        $cards = collect($response->json('data.sections'))
            ->firstWhere('section_key', 'philosophy')['items'];

        foreach ($cards as $card) {
            $this->assertNotNull($card['icon_image_url'], 'A seeded card icon is missing from the public API.');
            $this->assertStringContainsString('.svg', $card['icon_image_url']);
        }
    }

    /** @return array<int, int> card id => its icon media id. */
    private function iconMediaByCard(): array
    {
        return $this->allIconCards()
            ->mapWithKeys(fn (PageSectionItem $card): array => [
                $card->id => $card->getFirstMedia('icon_image')?->id,
            ])
            ->all();
    }

    /** @return Collection<int, PageSectionItem> */
    private function allIconCards(): Collection
    {
        $sectionIds = collect(self::ICON_SECTIONS)
            ->map(fn (array $section): int => $this->section($section[0], $section[1])->id)
            ->all();

        return PageSectionItem::query()
            ->whereIn('page_section_id', $sectionIds)
            ->with('media')
            ->get();
    }
}
