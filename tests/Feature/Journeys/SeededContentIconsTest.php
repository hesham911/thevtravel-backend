<?php

namespace Tests\Feature\Journeys;

use App\Models\FaqCategory;
use App\Models\Interest;
use App\Models\JourneyContentItem;
use App\Support\Media\ContentIcon;
use Database\Seeders\CmsSeeder;
use Database\Seeders\FaqSeeder;
use Database\Seeders\JourneySeeder;
use Database\Seeders\PageSectionSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * An interest chip's, an FAQ chip's and a journey card's icon is artwork in
 * the record's `icon_image` collection, not an icon name an admin picks from
 * a select — so every such record the seeders create must come with the file
 * that stands for the icon it used to draw, or the catalogue, the FAQ page
 * and a journey's detail tabs would all lose their marks.
 *
 * The same rules SeededCardIconsTest pins for a CMS card, for the three
 * record types that followed it: a fresh seed gives every record with a slug
 * its file, the file matches the slug the record carries, a re-run neither
 * duplicates media nor replaces an admin's own upload, a record the data
 * gives no slug keeps no icon, and what is attached reaches the public API.
 */
class SeededContentIconsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');

        $this->seed(RolesPermissionsSeeder::class);
        $this->seed(CmsSeeder::class);
        $this->seed(PageSectionSeeder::class);
        $this->seed(JourneySeeder::class);
        $this->seed(FaqSeeder::class);
    }

    public function test_every_seeded_interest_chip_carries_the_artwork_for_its_icon(): void
    {
        $interests = Interest::query()->get();

        $this->assertNotEmpty($interests, 'The journey seeder wrote no interests to check.');

        foreach ($interests as $interest) {
            $this->assertSame(
                $interest->icon.'.svg',
                $interest->getFirstMedia(ContentIcon::LIGHT_COLLECTION)?->file_name,
                "Interest \"{$interest->slug}\" is missing the artwork for its icon."
            );
        }
    }

    public function test_every_seeded_faq_chip_carries_the_artwork_for_its_icon(): void
    {
        $categories = FaqCategory::query()->whereNotNull('icon')->get();

        $this->assertNotEmpty($categories, 'The FAQ seeder wrote no categories to check.');

        foreach ($categories as $category) {
            $this->assertSame(
                $category->icon.'.svg',
                $category->getFirstMedia(ContentIcon::LIGHT_COLLECTION)?->file_name,
                "FAQ category \"{$category->slug}\" is missing the artwork for its icon."
            );
        }
    }

    /**
     * A journey's card lists. The itinerary stops are the control: the
     * catalogue data gives them no icon, so they must end up with none —
     * an empty square is the honest state, never an unrelated icon.
     */
    public function test_a_journey_card_with_an_icon_gets_its_artwork_and_one_without_gets_none(): void
    {
        $withIcon = JourneyContentItem::query()->whereNotNull('icon')->get();
        $withoutIcon = JourneyContentItem::query()->whereNull('icon')->get();

        $this->assertNotEmpty($withIcon, 'The journey seeder wrote no illustrated cards to check.');
        $this->assertNotEmpty($withoutIcon, 'The journey seeder wrote no card without an icon to check.');

        foreach ($withIcon as $card) {
            $this->assertSame(
                $card->icon.'.svg',
                $card->getFirstMedia(ContentIcon::LIGHT_COLLECTION)?->file_name,
                "Journey card #{$card->id} is missing the artwork for its icon."
            );
        }

        foreach ($withoutIcon as $card) {
            $this->assertFalse(
                $card->hasMedia(ContentIcon::LIGHT_COLLECTION),
                "Journey card #{$card->id} was given icon artwork it has no use for."
            );
        }
    }

    /**
     * The slug used is the one the record carries NOW, not the one the
     * seeder would write — so a chip whose icon an admin changed before the
     * select was taken away keeps the icon it shows today.
     */
    public function test_the_artwork_follows_an_icon_an_admin_had_changed(): void
    {
        $interest = Interest::query()->firstOrFail();
        $interest->clearMediaCollection(ContentIcon::LIGHT_COLLECTION);
        $interest->update(['icon' => 'crown']);

        $this->seed(JourneySeeder::class);

        $this->assertSame('crown.svg', $interest->fresh()->getFirstMedia(ContentIcon::LIGHT_COLLECTION)->file_name);
    }

    public function test_re_running_the_seeders_neither_duplicates_nor_moves_any_icon(): void
    {
        $before = $this->iconMediaIds();

        $this->seed(JourneySeeder::class);
        $this->seed(FaqSeeder::class);

        $this->assertSame($before, $this->iconMediaIds());

        foreach ($this->iconBearingRecords() as $record) {
            $this->assertCount(
                $record->icon === null ? 0 : 1,
                $record->getMedia(ContentIcon::LIGHT_COLLECTION),
                get_class($record)." #{$record->id} has an unexpected number of icon files."
            );
        }
    }

    public function test_an_admins_own_upload_is_never_replaced_by_a_re_run(): void
    {
        $interest = Interest::query()->firstOrFail();
        $interest->clearMediaCollection(ContentIcon::LIGHT_COLLECTION);
        $interest
            ->addMediaFromString('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/></svg>')
            ->usingFileName('our-own-mark.svg')
            ->toMediaCollection(ContentIcon::LIGHT_COLLECTION);

        $uploaded = $interest->fresh()->getFirstMedia(ContentIcon::LIGHT_COLLECTION);

        $this->seed(JourneySeeder::class);

        $kept = $interest->fresh()->getFirstMedia(ContentIcon::LIGHT_COLLECTION);

        $this->assertSame($uploaded->id, $kept->id);
        $this->assertSame('our-own-mark.svg', $kept->file_name);
        $this->assertCount(1, $interest->fresh()->getMedia(ContentIcon::LIGHT_COLLECTION));
    }

    public function test_seeded_icons_are_served_through_the_public_catalogue_and_faq_endpoints(): void
    {
        $filters = $this->getJson('/api/public/journeys/filters')->assertOk()->json('data.interests');

        $this->assertNotEmpty($filters);

        foreach ($filters as $interest) {
            $this->assertNotNull($interest['icon_image_url'], "Interest \"{$interest['slug']}\" has no icon in the API.");
            $this->assertStringContainsString('.svg', $interest['icon_image_url']);
            // The dark file is optional: one mark reads in both themes.
            $this->assertNull($interest['icon_image_dark_url']);
        }

        $categories = $this->getJson('/api/public/faq-categories')->assertOk()->json('data');

        $this->assertNotEmpty($categories);

        foreach ($categories as $category) {
            $this->assertNotNull($category['icon_image_url'], "FAQ category \"{$category['slug']}\" has no icon in the API.");
            $this->assertStringContainsString('.svg', $category['icon_image_url']);
        }
    }

    /** @return array<string, int> "Model#id" => its icon media id. */
    private function iconMediaIds(): array
    {
        $ids = [];

        foreach ($this->iconBearingRecords() as $record) {
            $media = $record->getFirstMedia(ContentIcon::LIGHT_COLLECTION);

            if ($media !== null) {
                $ids[get_class($record).'#'.$record->id] = $media->id;
            }
        }

        return $ids;
    }

    /** @return list<Interest|FaqCategory|JourneyContentItem> */
    private function iconBearingRecords(): array
    {
        return [
            ...Interest::query()->with('media')->get()->all(),
            ...FaqCategory::query()->with('media')->get()->all(),
            ...JourneyContentItem::query()->with('media')->get()->all(),
        ];
    }
}
