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
use App\Models\ServiceCategory;
use Database\Seeders\HomeSeeder;
use Database\Seeders\PageSectionSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A section's page_section_items rows (Home "Client Logos", process steps,
 * About stats…) are managed inline on the section's own edit form through
 * SectionItemsRepeater — a relationship Repeater over PageSection::items().
 * These pin that the seeded partner rows load into it with their media,
 * that saving updates/creates/soft-deletes/reorders real PageSectionItem
 * rows, that the Home hero (ServiceCategory-driven) never shows it, and that
 * the old global "Section Items" page is off the sidebar.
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

    /** @return array{0: PageSectionItem, 1: PageSectionItem} Seeded Kanun Network + EEC, in order. */
    private function seededPartners(): array
    {
        $items = $this->section('home', 'partners')->items()->ordered()->get();

        $this->assertCount(2, $items);

        return [$items[0], $items[1]];
    }

    /**
     * Submits the repeater the way the browser does: the whole `data.items`
     * array in display order, existing rows keyed `record-{id}` (their
     * current state — including the hydrated image media — carried over and
     * overlaid with the given changes), new rows under fresh keys. A given
     * `image` is uploaded through Livewire's temporary-upload path, replacing
     * whatever the row had.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function saveItems(Admin $admin, PageSection $section, array $items): void
    {
        $component = Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()]);

        $current = $component->get('data.items') ?? [];
        $state = [];
        $uploads = [];

        foreach ($items as $index => $item) {
            $key = isset($item['__record']) ? "record-{$item['__record']}" : "new-{$index}";
            unset($item['__record']);

            if (array_key_exists('image', $item)) {
                $uploads["items.{$key}.image"] = $item['image'];
                $item['image'] = [];
            }

            $state[$key] = array_replace($current[$key] ?? [], $item);
        }

        $component->set('data.items', $state);

        if ($uploads !== []) {
            $component->fillForm($uploads);
        }

        $component->call('save')->assertHasNoFormErrors();
    }

    private function partnerCount(): int
    {
        return $this->section('home', 'partners')->items()->count();
    }

    // ─── Loading ───────────────────────────────────────────────────────────────

    public function test_seeded_partner_rows_load_into_the_client_logos_repeater_with_their_logos(): void
    {
        [$kanun, $eec] = $this->seededPartners();
        $section = $this->section('home', 'partners');

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->assertOk()
            ->assertFormFieldExists('items')
            ->assertFormFieldExists('data.title.en');

        $items = $component->get('data.items');

        $this->assertSame(["record-{$kanun->id}", "record-{$eec->id}"], array_keys($items));
        $this->assertSame('Kanun Network', $items["record-{$kanun->id}"]['title']['en']);
        $this->assertSame('كانون نتورك', $items["record-{$kanun->id}"]['title']['ar']);
        $this->assertSame('EEC (Euro Executive)', $items["record-{$eec->id}"]['title']['en']);
        $this->assertSame(ContentStatus::Published->value, $items["record-{$kanun->id}"]['status']);

        // Each row's image state is its own media collection, hydrated from the seeded placeholder.
        $this->assertNotEmpty($items["record-{$kanun->id}"]['image']);
        $this->assertNotEmpty($items["record-{$eec->id}"]['image']);
    }

    public function test_repeater_has_no_manual_sort_order_field_and_never_exposes_structural_section_fields(): void
    {
        $section = $this->section('home', 'partners');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->assertOk()
            ->assertFormFieldExists('items')
            ->assertFormFieldDoesNotExist('page_id')
            ->assertFormFieldDoesNotExist('section_key')
            ->assertFormFieldDoesNotExist('status')
            ->assertFormFieldDoesNotExist('sort_order');
    }

    // ─── Which sections get the repeater ───────────────────────────────────────

    public function test_home_hero_does_not_render_the_items_repeater(): void
    {
        $section = $this->section('home', 'hero');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->assertOk()
            ->assertFormFieldDoesNotExist('items');
    }

    public function test_every_page_section_items_backed_section_renders_the_repeater(): void
    {
        $admin = $this->superAdmin();

        $expected = [
            'home' => ['partners', 'technology_banner', 'working_process', 'technology_highlights', 'payment_options'],
            'about-us' => ['who_we_are', 'why_choose_us', 'stats'],
        ];

        foreach ($expected as $pageKey => $sectionKeys) {
            foreach ($sectionKeys as $sectionKey) {
                Livewire::actingAs($admin, 'admin')
                    ->test(EditPageSection::class, ['record' => $this->section($pageKey, $sectionKey)->getRouteKey()])
                    ->assertOk()
                    ->assertFormFieldExists('items');
            }
        }
    }

    public function test_sections_without_item_rows_do_not_render_the_repeater(): void
    {
        $admin = $this->superAdmin();

        foreach (['our_services', 'our_work', 'insights', 'cta_banner'] as $sectionKey) {
            Livewire::actingAs($admin, 'admin')
                ->test(EditPageSection::class, ['record' => $this->section('home', $sectionKey)->getRouteKey()])
                ->assertOk()
                ->assertFormFieldDoesNotExist('items');
        }
    }

    // ─── Saving ────────────────────────────────────────────────────────────────

    public function test_editing_a_partner_updates_the_same_row_and_keeps_its_logo(): void
    {
        [$kanun, $eec] = $this->seededPartners();
        $kanunLogoId = $kanun->getFirstMedia('image')->id;

        $this->saveItems($this->superAdmin(), $this->section('home', 'partners'), [
            [
                '__record' => $kanun->id,
                'title' => ['en' => 'Kanun Network Ltd', 'ar' => 'كانون نتورك المحدودة'],
                'description' => ['en' => 'Legal tech partner', 'ar' => 'شريك تقني قانوني'],
                'link' => 'https://kanun.example',
                'icon' => 'kanun',
                'status' => ContentStatus::Published->value,
            ],
            [
                '__record' => $eec->id,
                'title' => ['en' => 'EEC (Euro Executive)', 'ar' => 'EEC (يورو إكزكتيف)'],
                'status' => ContentStatus::Published->value,
            ],
        ]);

        $this->assertSame(2, $this->partnerCount());

        $kanun->refresh();
        $this->assertSame('Kanun Network Ltd', $kanun->getTranslation('title', 'en'));
        $this->assertSame('كانون نتورك المحدودة', $kanun->getTranslation('title', 'ar'));
        $this->assertSame('Legal tech partner', $kanun->getTranslation('description', 'en'));
        $this->assertSame('https://kanun.example', $kanun->link);
        $this->assertSame('kanun', $kanun->icon);
        $this->assertSame(1, $kanun->sort_order);
        $this->assertSame($kanunLogoId, $kanun->getFirstMedia('image')?->id, 'Editing text must not drop or recreate the logo media.');

        $eec->refresh();
        $this->assertSame(2, $eec->sort_order);
        $this->assertNotNull($eec->getFirstMedia('image'));
    }

    public function test_adding_a_partner_creates_a_page_section_item_with_its_own_logo(): void
    {
        [$kanun, $eec] = $this->seededPartners();
        $section = $this->section('home', 'partners');
        $admin = $this->superAdmin();

        $this->saveItems($admin, $section, [
            ['__record' => $kanun->id, 'title' => ['en' => 'Kanun Network', 'ar' => 'كانون نتورك'], 'status' => ContentStatus::Published->value],
            ['__record' => $eec->id, 'title' => ['en' => 'EEC (Euro Executive)', 'ar' => 'EEC (يورو إكزكتيف)'], 'status' => ContentStatus::Published->value],
            [
                'title' => ['en' => 'Acme Corp', 'ar' => 'أكمي'],
                'link' => 'https://acme.example',
                'status' => ContentStatus::Published->value,
                'image' => [UploadedFile::fake()->image('acme-logo.png', 200, 100)],
            ],
        ]);

        $acme = PageSectionItem::query()
            ->where('page_section_id', $section->id)
            ->whereJsonContains('title->en', 'Acme Corp')
            ->firstOrFail();

        $this->assertSame(3, $acme->sort_order);
        $this->assertSame('https://acme.example', $acme->link);
        $this->assertSame(ContentStatus::Published, $acme->status);
        $this->assertSame($admin->id, $acme->created_by_admin_id);
        $this->assertSame(1, $acme->getMedia('image')->count(), 'A new row must own its uploaded logo in the `image` collection.');
        $this->assertSame('image', $acme->getFirstMedia('image')->collection_name);
        $this->assertNotNull($kanun->fresh()->getFirstMedia('image'));
    }

    public function test_replacing_a_partner_logo_swaps_only_that_rows_media(): void
    {
        [$kanun, $eec] = $this->seededPartners();
        $oldKanunLogoId = $kanun->getFirstMedia('image')->id;
        $eecLogoId = $eec->getFirstMedia('image')->id;

        $this->saveItems($this->superAdmin(), $this->section('home', 'partners'), [
            [
                '__record' => $kanun->id,
                'title' => ['en' => 'Kanun Network', 'ar' => 'كانون نتورك'],
                'status' => ContentStatus::Published->value,
                'image' => [UploadedFile::fake()->image('kanun-new-logo.png', 200, 100)],
            ],
            ['__record' => $eec->id, 'title' => ['en' => 'EEC (Euro Executive)', 'ar' => 'EEC (يورو إكزكتيف)'], 'status' => ContentStatus::Published->value],
        ]);

        $kanun->refresh();
        $this->assertSame(1, $kanun->getMedia('image')->count(), 'Single-file collection keeps exactly one logo.');
        $this->assertNotSame($oldKanunLogoId, $kanun->getFirstMedia('image')->id);
        $this->assertStringEndsWith('.png', $kanun->getFirstMedia('image')->file_name, 'The seeded placeholder was an .svg — the upload must have replaced it.');
        $this->assertSame($eecLogoId, $eec->fresh()->getFirstMedia('image')->id);
    }

    public function test_removing_a_partner_soft_deletes_its_row(): void
    {
        [$kanun, $eec] = $this->seededPartners();

        $this->saveItems($this->superAdmin(), $this->section('home', 'partners'), [
            ['__record' => $kanun->id, 'title' => ['en' => 'Kanun Network', 'ar' => 'كانون نتورك'], 'status' => ContentStatus::Published->value],
        ]);

        $this->assertNull(PageSectionItem::query()->find($eec->id));
        $this->assertNotNull(PageSectionItem::withTrashed()->find($eec->id)?->deleted_at, 'Removal must go through the model, i.e. SoftDeletes.');
        $this->assertNotNull(PageSectionItem::query()->find($kanun->id));
        $this->assertNotNull($kanun->fresh()->getFirstMedia('image'));
    }

    public function test_reordering_partners_rewrites_sort_order_from_the_repeater_order(): void
    {
        [$kanun, $eec] = $this->seededPartners();
        $this->assertSame([1, 2], [$kanun->sort_order, $eec->sort_order]);

        $this->saveItems($this->superAdmin(), $this->section('home', 'partners'), [
            ['__record' => $eec->id, 'title' => ['en' => 'EEC (Euro Executive)', 'ar' => 'EEC (يورو إكزكتيف)'], 'status' => ContentStatus::Published->value],
            ['__record' => $kanun->id, 'title' => ['en' => 'Kanun Network', 'ar' => 'كانون نتورك'], 'status' => ContentStatus::Published->value],
        ]);

        $this->assertSame(1, $eec->fresh()->sort_order);
        $this->assertSame(2, $kanun->fresh()->sort_order);

        $this->assertSame(
            [$eec->id, $kanun->id],
            $this->section('home', 'partners')->items()->ordered()->pluck('id')->all(),
        );
    }

    public function test_saving_only_the_section_title_leaves_every_item_and_its_media_untouched(): void
    {
        [$kanun, $eec] = $this->seededPartners();
        $section = $this->section('home', 'partners');
        $before = $section->items()->orderBy('id')->pluck('id')->all();
        $mediaBefore = [$kanun->getFirstMedia('image')->id, $eec->getFirstMedia('image')->id];

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->fillForm(['data.title.en' => 'Our Clients'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Our Clients', $section->fresh()->data['title']['en']);
        $this->assertSame(2, $this->partnerCount());
        $this->assertSame($before, $section->items()->orderBy('id')->pluck('id')->all());
        $this->assertSame($mediaBefore, [$kanun->fresh()->getFirstMedia('image')->id, $eec->fresh()->getFirstMedia('image')->id]);
    }

    public function test_content_manager_can_manage_partners_inline(): void
    {
        [$kanun, $eec] = $this->seededPartners();

        $this->saveItems($this->contentManager(), $this->section('home', 'partners'), [
            ['__record' => $kanun->id, 'title' => ['en' => 'Kanun', 'ar' => 'كانون'], 'status' => ContentStatus::Published->value],
            ['__record' => $eec->id, 'title' => ['en' => 'EEC', 'ar' => 'EEC'], 'status' => ContentStatus::Draft->value],
        ]);

        $this->assertSame('Kanun', $kanun->fresh()->getTranslation('title', 'en'));
        $this->assertSame(ContentStatus::Draft, $eec->fresh()->status);
    }

    // ─── Public API stays the same ─────────────────────────────────────────────

    public function test_public_home_page_keeps_returning_partner_items_after_an_inline_save(): void
    {
        [$kanun, $eec] = $this->seededPartners();
        ServiceCategory::factory()->create();

        $this->saveItems($this->superAdmin(), $this->section('home', 'partners'), [
            ['__record' => $eec->id, 'title' => ['en' => 'EEC (Euro Executive)', 'ar' => 'EEC (يورو إكزكتيف)'], 'link' => 'https://eec.example', 'status' => ContentStatus::Published->value],
            ['__record' => $kanun->id, 'title' => ['en' => 'Kanun Network', 'ar' => 'كانون نتورك'], 'status' => ContentStatus::Published->value],
            [
                'title' => ['en' => 'Acme Corp', 'ar' => 'أكمي'],
                'status' => ContentStatus::Published->value,
                'image' => [UploadedFile::fake()->image('acme-logo.png', 200, 100)],
            ],
        ]);

        $response = $this->getJson('/api/public/pages/home')->assertOk();

        $sections = collect($response->json('data.sections'))->keyBy('section_key');

        $partners = $sections['partners']['items'];
        $this->assertCount(3, $partners);
        $this->assertSame(['id', 'title', 'subtitle', 'value', 'description', 'points_label', 'points', 'icon', 'link', 'icon_image_url', 'icon_image_active_url', 'image_url', 'background_image_url'], array_keys($partners[0]));
        $this->assertSame([$eec->id, $kanun->id], [$partners[0]['id'], $partners[1]['id']]);
        $this->assertSame('EEC (Euro Executive)', $partners[0]['title']);
        $this->assertSame('https://eec.example', $partners[0]['link']);
        $this->assertSame('Acme Corp', $partners[2]['title']);

        foreach ($partners as $partner) {
            $this->assertNotEmpty($partner['image_url'], "Partner #{$partner['id']} must expose its own logo URL.");
        }

        // The hero is still the ServiceCategory slider, not page_section_items.
        $this->assertCount(1, $sections['hero']['items']);
        $this->assertArrayHasKey('route', $sections['hero']['items'][0]);
    }

    // ─── Navigation ────────────────────────────────────────────────────────────

    public function test_global_section_items_resource_is_hidden_from_navigation(): void
    {
        $this->actingAs($this->superAdmin(), 'admin');

        $this->assertFalse(PageSectionItemResource::shouldRegisterNavigation());
    }
}
