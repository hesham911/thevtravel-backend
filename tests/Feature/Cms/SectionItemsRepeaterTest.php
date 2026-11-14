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
use Database\Seeders\AboutUsSeeder;
use Database\Seeders\PageSectionSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A section's page_section_items rows (the About page's philosophy cards,
 * its process steps, the footer's link columns…) are managed inline on the
 * section's own edit form through SectionItemsRepeater — a relationship
 * Repeater over PageSection::items().
 *
 * These pin that the seeded cards load into it, that saving
 * updates/creates/soft-deletes/reorders real PageSectionItem rows, that a
 * row's shared settings stay outside the language tabs, that a row is only
 * offered the fields its design actually draws, and that the old global
 * "Section Items" page is off the sidebar.
 */
class SectionItemsRepeaterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
        $this->seed(PageSectionSeeder::class);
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

    private function contentManager(): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole('content_manager');

        return $admin;
    }

    private function section(string $pageKey, string $sectionKey): PageSection
    {
        $page = Page::query()->where('key', $pageKey)->firstOrFail();

        return PageSection::query()
            ->where('page_id', $page->id)
            ->where('section_key', $sectionKey)
            ->firstOrFail();
    }

    private function philosophy(): PageSection
    {
        return $this->section('about-us', 'philosophy');
    }

    /** @return list<PageSectionItem> The three seeded philosophy cards, in order. */
    private function seededCards(): array
    {
        $items = $this->philosophy()->items()->ordered()->get();

        $this->assertCount(3, $items);

        return $items->all();
    }

    /**
     * Submits the repeater the way the browser does: the whole `data.items`
     * array in display order, existing rows keyed `record-{id}` (their
     * current state carried over and overlaid with the given changes), new
     * rows under fresh keys.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function saveItems(Admin $admin, PageSection $section, array $items): void
    {
        $component = Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()]);

        $current = $component->get('data.items') ?? [];
        $state = [];

        foreach ($items as $index => $item) {
            $key = isset($item['__record']) ? "record-{$item['__record']}" : "new-{$index}";
            unset($item['__record']);

            $state[$key] = array_replace($current[$key] ?? [], $item);
        }

        $component->set('data.items', $state);

        $component->call('save')->assertHasNoFormErrors();
    }

    private function cardCount(): int
    {
        return $this->philosophy()->items()->count();
    }

    // ─── Loading ───────────────────────────────────────────────────────────────

    public function test_seeded_cards_load_into_the_repeater_in_every_content_language(): void
    {
        [$private, $local] = $this->seededCards();

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $this->philosophy()->getRouteKey()])
            ->assertOk()
            ->assertFormFieldExists('items');

        $items = $component->get('data.items');

        $this->assertSame(["record-{$private->id}", "record-{$local->id}"], array_slice(array_keys($items), 0, 2));
        $this->assertSame('Private by design', $items["record-{$private->id}"]['title']['en']);
        $this->assertSame('私密，始于设计', $items["record-{$private->id}"]['title']['zh']);
        $this->assertSame('Connaissance locale', $items["record-{$local->id}"]['title']['fr']);
        $this->assertSame(ContentStatus::Published->value, $items["record-{$private->id}"]['status']);
        // The row still carries the slug it was written with — the repeater
        // hydrates it from the model — but it is data now, with no field of
        // its own (see test_no_section_that_takes_icon_uploads_offers_an_icon_name_field).
        $this->assertSame('lock', $items["record-{$private->id}"]['icon']);
    }

    public function test_a_rows_text_is_written_one_language_at_a_time_and_its_settings_once(): void
    {
        [$private] = $this->seededCards();

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $this->philosophy()->getRouteKey()])
            ->assertOk();

        $row = "items.record-{$private->id}";

        foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            $tab = "{$row}.section_item_locales_{$locale}";

            $component->assertFormFieldExists("{$tab}.title.{$locale}")
                ->assertFormFieldExists("{$tab}.description.{$locale}");
        }

        // Shared settings: one field for the row, outside the language tabs.
        $component->assertFormFieldExists("{$row}.icon_image")
            ->assertFormFieldExists("{$row}.icon_image_dark")
            ->assertFormFieldExists("{$row}.status")
            // The card's mark is the uploaded file alone, so there is no
            // icon-name field beside it; and this design draws no link and no
            // photo, so neither would appear anywhere.
            ->assertFormFieldDoesNotExist("{$row}.icon")
            ->assertFormFieldDoesNotExist("{$row}.link")
            ->assertFormFieldDoesNotExist("{$row}.image")
            ->assertFormFieldDoesNotExist("{$row}.section_item_locales_ar.title.ar");
    }

    public function test_no_section_that_takes_icon_uploads_offers_an_icon_name_field(): void
    {
        $admin = $this->superAdmin();

        foreach (['philosophy', 'route_horizon', 'destinations', 'values'] as $sectionKey) {
            $section = $this->section('about-us', $sectionKey);
            $first = $section->items()->ordered()->firstOrFail();

            Livewire::actingAs($admin, 'admin')
                ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
                ->assertOk()
                ->assertFormFieldExists("items.record-{$first->id}.icon_image")
                ->assertFormFieldDoesNotExist("items.record-{$first->id}.icon");
        }
    }

    public function test_an_admin_replaces_a_cards_icon_by_uploading_over_it(): void
    {
        [$private, $local] = $this->seededCards();

        // Seeding gave the card the artwork for its `lock` icon; this is the
        // admin swapping it for their own.
        $this->assertSame('lock.svg', $private->getFirstMedia('icon_image')->file_name);

        // The file goes in with a `set` of its own: Livewire only runs a
        // value through its upload machinery when the path points straight
        // at the field, not when it is buried in a repeater's whole state.
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $this->philosophy()->getRouteKey()])
            ->set("data.items.record-{$private->id}.icon_image", [UploadedFile::fake()->image('our-own-mark.png')])
            ->call('save')
            ->assertHasNoFormErrors();

        $media = $private->fresh()->getMedia('icon_image');

        // A single-file collection: the upload replaces the seeded file
        // rather than joining it. Livewire stores a temporary upload under a
        // generated name, so what is pinned is that the seeded SVG is gone
        // and one PNG of the admin's stands in its place.
        $this->assertCount(1, $media);
        $this->assertSame('image/png', $media->first()->mime_type);
        $this->assertNotSame('lock.svg', $media->first()->file_name);
        // The neighbouring cards keep theirs — one card's upload is one
        // card's collection.
        $this->assertSame('pin.svg', $local->fresh()->getFirstMedia('icon_image')->file_name);
    }

    public function test_hiding_the_icon_name_field_leaves_the_stored_slug_alone(): void
    {
        [$private, $local, $human] = $this->seededCards();

        $this->assertSame('lock', $private->icon);

        $this->saveItems($this->superAdmin(), $this->philosophy(), [
            [
                '__record' => $private->id,
                'title' => ['en' => 'Private by design, still'],
                'status' => ContentStatus::Published->value,
            ],
            ['__record' => $local->id, 'status' => ContentStatus::Published->value],
            ['__record' => $human->id, 'status' => ContentStatus::Published->value],
        ]);

        // The field is hidden, not dehydrated: saving the row must not blank
        // the column the row was written with.
        $this->assertSame('lock', $private->fresh()->icon);
    }

    public function test_the_repeater_has_no_manual_sort_order_field_and_never_exposes_structural_section_fields(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $this->philosophy()->getRouteKey()])
            ->assertOk()
            ->assertFormFieldExists('items')
            ->assertFormFieldDoesNotExist('page_id')
            ->assertFormFieldDoesNotExist('section_key')
            ->assertFormFieldDoesNotExist('status')
            ->assertFormFieldDoesNotExist('sort_order');
    }

    // ─── Which sections get the repeater ───────────────────────────────────────

    public function test_a_section_whose_content_is_fields_does_not_render_the_items_repeater(): void
    {
        foreach (['hero', 'people', 'cta'] as $sectionKey) {
            Livewire::actingAs($this->superAdmin(), 'admin')
                ->test(EditPageSection::class, ['record' => $this->section('about-us', $sectionKey)->getRouteKey()])
                ->assertOk()
                ->assertFormFieldDoesNotExist('items');
        }
    }

    public function test_every_section_whose_content_is_a_list_renders_the_repeater(): void
    {
        $admin = $this->superAdmin();

        foreach (['philosophy', 'route_horizon', 'booking_steps', 'destinations', 'values'] as $sectionKey) {
            Livewire::actingAs($admin, 'admin')
                ->test(EditPageSection::class, ['record' => $this->section('about-us', $sectionKey)->getRouteKey()])
                ->assertOk()
                ->assertFormFieldExists('items');
        }
    }

    public function test_a_numbered_list_is_offered_no_icon_at_all(): void
    {
        $steps = $this->section('about-us', 'booking_steps');
        $first = $steps->items()->ordered()->first();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $steps->getRouteKey()])
            ->assertOk()
            // The badge over each step is its position, and the design draws
            // no icon — so neither is a field.
            ->assertFormFieldDoesNotExist("items.record-{$first->id}.icon");
    }

    // ─── Saving ────────────────────────────────────────────────────────────────

    public function test_editing_a_card_updates_the_same_row(): void
    {
        [$private, $local, $human] = $this->seededCards();

        $this->saveItems($this->superAdmin(), $this->philosophy(), [
            [
                '__record' => $private->id,
                'title' => ['en' => 'Private by design, always', 'zh' => '始终私密'],
                'description' => ['en' => 'Every choice is yours.'],
                'status' => ContentStatus::Published->value,
            ],
            ['__record' => $local->id, 'status' => ContentStatus::Published->value],
            ['__record' => $human->id, 'status' => ContentStatus::Published->value],
        ]);

        $this->assertSame(3, $this->cardCount());

        $private->refresh();
        $this->assertSame('Private by design, always', $private->getTranslation('title', 'en'));
        $this->assertSame('始终私密', $private->getTranslation('title', 'zh'));
        $this->assertSame('Every choice is yours.', $private->getTranslation('description', 'en'));
        $this->assertSame(1, $private->sort_order);
        // The description was given only English; the languages it was not
        // given keep what they had.
        $this->assertSame('Nous vivons et travaillons ici. Vous bénéficiez de relations de confiance et d’informations locales actualisées.', $local->fresh()->getTranslation('description', 'fr'));
    }

    public function test_adding_a_card_creates_a_page_section_item(): void
    {
        $cards = $this->seededCards();
        $section = $this->philosophy();
        $admin = $this->superAdmin();

        $this->saveItems($admin, $section, [
            ...array_map(fn (PageSectionItem $card): array => ['__record' => $card->id, 'status' => ContentStatus::Published->value], $cards),
            [
                'title' => ['en' => 'Honest advice', 'fr' => 'Des conseils honnêtes'],
                'description' => ['en' => 'We say what we would do ourselves.'],
                'status' => ContentStatus::Published->value,
            ],
        ]);

        $added = PageSectionItem::query()
            ->where('page_section_id', $section->id)
            ->whereJsonContains('title->en', 'Honest advice')
            ->firstOrFail();

        $this->assertSame(4, $added->sort_order);
        // A card added now has no icon name at all: its mark is whatever the
        // admin uploads into its `icon_image` collection.
        $this->assertNull($added->icon);
        $this->assertSame(ContentStatus::Published, $added->status);
        $this->assertSame($admin->id, $added->created_by_admin_id);
    }

    public function test_removing_a_card_soft_deletes_its_row(): void
    {
        [$private, $local, $human] = $this->seededCards();

        $this->saveItems($this->superAdmin(), $this->philosophy(), [
            ['__record' => $private->id, 'status' => ContentStatus::Published->value],
            ['__record' => $local->id, 'status' => ContentStatus::Published->value],
        ]);

        $this->assertNull(PageSectionItem::query()->find($human->id));
        $this->assertNotNull(PageSectionItem::withTrashed()->find($human->id)?->deleted_at, 'Removal must go through the model, i.e. SoftDeletes.');
        $this->assertNotNull(PageSectionItem::query()->find($private->id));
    }

    public function test_reordering_cards_rewrites_sort_order_from_the_repeater_order(): void
    {
        [$private, $local, $human] = $this->seededCards();
        $this->assertSame([1, 2, 3], [$private->sort_order, $local->sort_order, $human->sort_order]);

        $this->saveItems($this->superAdmin(), $this->philosophy(), [
            ['__record' => $human->id, 'status' => ContentStatus::Published->value],
            ['__record' => $private->id, 'status' => ContentStatus::Published->value],
            ['__record' => $local->id, 'status' => ContentStatus::Published->value],
        ]);

        $this->assertSame([1, 2, 3], [$human->fresh()->sort_order, $private->fresh()->sort_order, $local->fresh()->sort_order]);

        $this->assertSame(
            [$human->id, $private->id, $local->id],
            $this->philosophy()->items()->ordered()->pluck('id')->all(),
        );
    }

    public function test_saving_only_the_section_heading_leaves_every_card_untouched(): void
    {
        $section = $this->philosophy();
        $before = $section->items()->orderBy('id')->pluck('id')->all();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->fillForm(['data.title.en' => 'Considered in every detail'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Considered in every detail', $section->fresh()->data['title']['en']);
        $this->assertSame(3, $this->cardCount());
        $this->assertSame($before, $section->items()->orderBy('id')->pluck('id')->all());
    }

    public function test_content_manager_can_manage_cards_inline(): void
    {
        [$private, $local, $human] = $this->seededCards();

        $this->saveItems($this->contentManager(), $this->philosophy(), [
            ['__record' => $private->id, 'title' => ['en' => 'Private'], 'status' => ContentStatus::Published->value],
            ['__record' => $local->id, 'status' => ContentStatus::Draft->value],
            ['__record' => $human->id, 'status' => ContentStatus::Published->value],
        ]);

        $this->assertSame('Private', $private->fresh()->getTranslation('title', 'en'));
        $this->assertSame(ContentStatus::Draft, $local->fresh()->status);
    }

    // ─── Public API stays the same ─────────────────────────────────────────────

    public function test_the_public_page_keeps_returning_the_cards_after_an_inline_save(): void
    {
        [$private, $local, $human] = $this->seededCards();

        $this->saveItems($this->superAdmin(), $this->philosophy(), [
            ['__record' => $local->id, 'status' => ContentStatus::Published->value],
            ['__record' => $private->id, 'status' => ContentStatus::Published->value],
            ['__record' => $human->id, 'status' => ContentStatus::Draft->value],
        ]);

        $sections = collect($this->getJson('/api/public/pages/about-us/sections')->assertOk()->json('data.sections'))
            ->keyBy('section_key');

        $cards = $sections['philosophy']['items'];

        $this->assertCount(2, $cards, 'A card left in draft is not served.');
        $this->assertSame(['id', 'title', 'subtitle', 'value', 'description', 'points_label', 'points', 'icon', 'link', 'icon_image_url', 'icon_image_dark_url', 'icon_image_active_url', 'image_url', 'background_image_url'], array_keys($cards[0]));
        $this->assertSame([$local->id, $private->id], [$cards[0]['id'], $cards[1]['id']]);
        $this->assertSame('Local knowledge', $cards[0]['title']);
        $this->assertSame('pin', $cards[0]['icon']);
    }

    // ─── Navigation ────────────────────────────────────────────────────────────

    public function test_global_section_items_resource_is_hidden_from_navigation(): void
    {
        $this->actingAs($this->superAdmin(), 'admin');

        $this->assertFalse(PageSectionItemResource::shouldRegisterNavigation());
    }
}
