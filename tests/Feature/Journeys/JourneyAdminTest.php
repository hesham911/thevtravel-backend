<?php

namespace Tests\Feature\Journeys;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Enums\JourneyContentGroup;
use App\Filament\Resources\JourneyResource\Pages\CreateJourney;
use App\Filament\Resources\JourneyResource\Pages\EditJourney;
use App\Filament\Resources\JourneyResource\Pages\ListJourneys;
use App\Models\Admin;
use App\Models\Destination;
use App\Models\Interest;
use App\Models\Journey;
use App\Models\JourneyContentItem;
use App\Models\JourneyGalleryImage;
use App\Models\JourneyPricingSetting;
use Database\Seeders\LuxorDayTripFromHurghadaSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Journeys in the admin panel: a six-language tabbed editor where every
 * language is its own field, shared settings are stored once, ordered
 * content and media persist, and publication state is gated on
 * content.publish exactly as blog posts are.
 */
class JourneyAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
    }

    private function admin(): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::SuperAdmin,
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole('super_admin');

        return $admin;
    }

    /**
     * An admin holding exactly these permissions and no role, so a test can
     * model someone who may rewrite a journey but not publish it.
     *
     * @param  array<int, string>  $permissions
     */
    private function adminWith(array $permissions): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
            'password' => Hash::make('password'),
        ]);
        $admin->givePermissionTo($permissions);

        return $admin;
    }

    private function edit(Journey $journey, ?Admin $admin = null): Testable
    {
        return Livewire::actingAs($admin ?? $this->admin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->getRouteKey()])
            ->assertOk();
    }

    // ── Listing and creation ───────────────────────────────────────────────

    public function test_the_list_screen_loads_and_can_be_searched_and_filtered(): void
    {
        $luxor = Destination::factory()->create(['slug' => 'luxor', 'name' => ['en' => 'Luxor']]);
        $wanted = Journey::factory()->create(['slug' => 'luxor-at-dawn', 'title' => ['en' => 'Luxor at dawn'], 'destination_id' => $luxor->id]);
        $other = Journey::factory()->create(['slug' => 'red-sea-day', 'title' => ['en' => 'Red Sea day']]);

        Livewire::actingAs($this->admin(), 'admin')
            ->test(ListJourneys::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$wanted, $other])
            ->searchTable('dawn')
            ->assertCanSeeTableRecords([$wanted])
            ->assertCanNotSeeTableRecords([$other]);
    }

    public function test_a_journey_is_created_with_its_slug_operating_costs_and_english_title(): void
    {
        $destination = Destination::factory()->create(['slug' => 'luxor']);
        $interest = Interest::factory()->create(['slug' => 'culture-history']);

        Livewire::actingAs($this->admin(), 'admin')
            ->test(CreateJourney::class)
            ->fillForm([
                'slug' => 'luxor-west-bank-at-dawn',
                'destination_id' => $destination->id,
                'interest_id' => $interest->id,
                'currency' => 'USD',
                'country_code' => 'eg',
                'guide_languages' => ['en', 'fr'],
                'status' => ContentStatus::Published->value,
                'title.en' => 'Luxor, west bank at dawn',
                // The cost-based pricing tab: what the day costs, in EGP,
                // as the owner enters it — named cost rows and a markup per
                // traveller count, with no code typed for either.
                'expense_editor' => [
                    ['label' => ['en' => 'Attraction permits'], 'cost_egp' => '2500.00', 'basis' => 'per_traveler', 'kind' => 'mandatory', 'applicability' => 'both', 'enabled' => true],
                    ['label' => ['en' => 'Lunch'], 'cost_egp' => '500.00', 'basis' => 'per_traveler', 'kind' => 'mandatory', 'applicability' => 'both', 'enabled' => true],
                    ['label' => ['en' => 'Tour guide'], 'cost_egp' => '3000.00', 'basis' => 'per_departure', 'kind' => 'mandatory', 'applicability' => 'both', 'enabled' => true],
                    ['label' => ['en' => 'Balloon ride'], 'cost_egp' => '4000.00', 'basis' => 'per_traveler', 'kind' => 'optional', 'selling_price_usd' => '120.00', 'applicability' => 'both', 'enabled' => true],
                ],
                'private_vehicle_cost_egp' => '6000.00',
                'microbus_cost_egp' => '9000.00',
                'passenger_markups' => [1 => '40.00', 2 => '35.00'],
                // Read-only now, and deliberately filled here: the form must
                // not write it, because the catalogue column no longer sets
                // any price.
                'base_adult_price' => '3200.00',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $journey = Journey::query()->where('slug', 'luxor-west-bank-at-dawn')->firstOrFail();

        $this->assertSame('Luxor, west bank at dawn', $journey->getTranslation('title', 'en'));
        // Not written from the form, although it was submitted.
        $this->assertNull($journey->base_adult_price);
        $this->assertSame(
            [['Attraction permits', '2500.00', 'per_traveler'], ['Lunch', '500.00', 'per_traveler'], ['Tour guide', '3000.00', 'per_departure']],
            array_map(fn (array $item): array => [$item['label']['en'], $item['cost_egp'], $item['basis']], $journey->operating_cost_items),
        );
        // A stable identity for every row, assigned without the owner being
        // asked for one.
        foreach ($journey->operating_cost_items as $item) {
            $this->assertMatchesRegularExpression('/^item_[a-z0-9]{12}$/', $item['key']);
        }
        $this->assertSame('6000.00', $journey->private_vehicle_cost_egp);
        $this->assertSame('9000.00', $journey->microbus_cost_egp);
        // Left unpriced, so 9–16 traveller bookings stay refused.
        $this->assertNull($journey->minibus_cost_egp);
        // The one row marked as a customer choice is stored as a choice, with
        // the charge the customer pays for it — and nowhere near the
        // mandatory costs the markup is calculated from.
        $this->assertCount(1, $journey->booking_options);
        $this->assertSame('Balloon ride', $journey->booking_options[0]['label']['en']);
        $this->assertSame('120.00', $journey->booking_options[0]['selling_price_usd']);
        $this->assertArrayNotHasKey('kind', $journey->operating_cost_items[0]);
        // Only the counts actually given a percentage are stored.
        $this->assertSame(['1' => '40.00', '2' => '35.00'], $journey->passenger_markups);
        // The superseded markup columns are no longer written from this
        // form: a journey is priced by its per-count markups.
        $this->assertNull($journey->private_markup_percentage);
        $this->assertNull($journey->group_markup_percentage);
        // Typed in lower case, stored as the ISO code.
        $this->assertSame('EG', $journey->country_code);
        $this->assertSame(['en', 'fr'], $journey->guide_languages);
        $this->assertSame(ContentStatus::Draft, $journey->status);
        $this->assertNull($journey->published_at);
    }

    public function test_a_journey_cannot_take_a_slug_another_one_already_has(): void
    {
        Journey::factory()->create(['slug' => 'taken']);

        Livewire::actingAs($this->admin(), 'admin')
            ->test(CreateJourney::class)
            ->fillForm(['slug' => 'taken', 'title.en' => 'Another journey'])
            ->call('create')
            ->assertHasFormErrors(['slug']);
    }

    public function test_the_english_title_is_required_but_the_other_languages_are_not(): void
    {
        Livewire::actingAs($this->admin(), 'admin')
            ->test(CreateJourney::class)
            ->fillForm(['slug' => 'no-title', 'title.fr' => 'Sans titre anglais'])
            ->call('create')
            ->assertHasFormErrors(['title.en']);
    }

    // ── Language tabs ──────────────────────────────────────────────────────

    public function test_the_editor_renders_one_field_per_content_language_and_no_arabic_field(): void
    {
        $component = $this->edit(Journey::factory()->create());

        // The English title is NOT among them. It is the journey's name, so
        // it is asked for once, in the identity panel at the top of the
        // form, and the English language tab points at it instead of
        // rendering a second input over the same state. Every other
        // language's title is still edited in its own tab.
        $component->assertFormFieldExists('title.en')
            ->assertFormFieldDoesNotExist('journey_locales_en.title.en');

        foreach (['fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            $component->assertFormFieldExists("journey_locales_{$locale}.title.{$locale}");
        }

        foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            $tab = "journey_locales_{$locale}";

            $component->assertFormFieldExists("{$tab}.short_description.{$locale}")
                ->assertFormFieldExists("{$tab}.duration_label.{$locale}")
                ->assertFormFieldExists("{$tab}.overview.{$locale}")
                ->assertFormFieldExists("{$tab}.image_alt.{$locale}")
                ->assertFormFieldExists("{$tab}.meta_description.{$locale}");
        }

        $component->assertFormFieldDoesNotExist('journey_locales_ar.title.ar');

        // Shared settings stay outside the tabs and are stored once.
        $component->assertFormFieldExists('slug')
            ->assertFormFieldExists('base_adult_price')
            ->assertFormFieldExists('guide_languages')
            ->assertFormFieldExists('cover')
            ->assertFormFieldExists('status');
    }

    public function test_saving_one_language_leaves_the_others_untouched(): void
    {
        $journey = Journey::factory()->create([
            'title' => [
                'en' => 'Luxor at dawn',
                'fr' => 'Louxor à l’aube',
                'de' => 'Luxor im Morgengrauen',
                'ru' => 'Луксор на рассвете',
                'zh' => '黎明的卢克索',
            ],
        ]);

        $this->edit($journey)
            ->fillForm(['title.zh' => '卢克索西岸的黎明'])
            ->call('save')
            ->assertHasNoFormErrors();

        $journey->refresh();

        $this->assertSame('卢克索西岸的黎明', $journey->getTranslation('title', 'zh'));
        $this->assertSame('Luxor at dawn', $journey->getTranslation('title', 'en'));
        $this->assertSame('Louxor à l’aube', $journey->getTranslation('title', 'fr'));
        $this->assertSame('Luxor im Morgengrauen', $journey->getTranslation('title', 'de'));
        $this->assertSame('Луксор на рассвете', $journey->getTranslation('title', 'ru'));
    }

    /**
     * Ukrainian is an ordinary content language: its tab writes the same
     * `attribute.uk` state every other language does, saving it leaves the
     * five languages written before it untouched, and nothing about it is
     * required — a journey that has never been translated into Ukrainian
     * still saves.
     */
    public function test_ukrainian_saves_through_its_own_tab_without_touching_the_other_languages(): void
    {
        $journey = Journey::factory()->create([
            'title' => [
                'en' => 'Luxor at dawn',
                'fr' => 'Louxor à l’aube',
                'de' => 'Luxor im Morgengrauen',
                'ru' => 'Луксор на рассвете',
                'zh' => '黎明的卢克索',
            ],
        ]);

        $this->edit($journey)
            ->fillForm([
                'title.uk' => 'Луксор на зорі',
                'short_description.uk' => 'Ранкове світло над західним берегом.',
                'meta_description.uk' => 'Приватна подорож західним берегом Луксора у ранковому світлі.',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $journey->refresh();

        $this->assertSame('Луксор на зорі', $journey->getTranslation('title', 'uk'));
        $this->assertSame('Ранкове світло над західним берегом.', $journey->getTranslation('short_description', 'uk'));
        $this->assertSame('Приватна подорож західним берегом Луксора у ранковому світлі.', $journey->getTranslation('meta_description', 'uk'));

        $this->assertSame('Luxor at dawn', $journey->getTranslation('title', 'en'));
        $this->assertSame('Louxor à l’aube', $journey->getTranslation('title', 'fr'));
        $this->assertSame('Luxor im Morgengrauen', $journey->getTranslation('title', 'de'));
        $this->assertSame('Луксор на рассвете', $journey->getTranslation('title', 'ru'));
        $this->assertSame('黎明的卢克索', $journey->getTranslation('title', 'zh'));
    }

    // ── Ordered content ────────────────────────────────────────────────────

    public function test_a_new_feature_card_saves_its_own_uploaded_icon_variants(): void
    {
        $journey = Journey::factory()->create();

        $this->edit($journey)
            ->fillForm([
                'features' => [[
                    'title' => ['en' => 'Custom feature'],
                    'icon_image' => [UploadedFile::fake()->image('feature.png', 32, 32)],
                    'icon_image_dark' => [UploadedFile::fake()->image('feature-dark.png', 32, 32)],
                ]],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $feature = $journey->features()->sole();

        $this->assertSame('Custom feature', $feature->getTranslation('title', 'en'));
        $this->assertSame('feature', $feature->getFirstMedia('icon_image')->name);
        $this->assertSame('feature-dark', $feature->getFirstMedia('icon_image_dark')->name);
        $this->assertNull($feature->icon);
        $this->assertFalse($journey->hasMedia('icon_image'));
    }

    public function test_each_content_list_is_its_own_repeater_and_stamps_its_own_group(): void
    {
        $journey = Journey::factory()->create();

        $this->edit($journey)
            ->fillForm([
                'features' => [['icon' => 'sun', 'title' => ['en' => 'Iconic sites'], 'description' => ['en' => 'Tombs and temples']]],
                'itineraryStops' => [['icon' => 'pin', 'time_label' => '07:00', 'title' => ['en' => 'Morning pick-up'], 'description' => ['en' => 'At your hotel']]],
                'includedItems' => [['icon' => 'car', 'title' => ['en' => 'Private vehicle'], 'description' => ['en' => 'With a driver']]],
                'goodToKnowItems' => [['icon' => 'hat', 'title' => ['en' => 'What to wear'], 'description' => ['en' => 'Comfortable shoes']]],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $groups = JourneyContentItem::query()
            ->where('journey_id', $journey->id)
            ->get()
            ->mapWithKeys(fn (JourneyContentItem $item): array => [$item->group->value => $item->getTranslation('title', 'en')]);

        $this->assertEqualsCanonicalizing([
            JourneyContentGroup::Feature->value => 'Iconic sites',
            JourneyContentGroup::ItineraryStop->value => 'Morning pick-up',
            JourneyContentGroup::Included->value => 'Private vehicle',
            JourneyContentGroup::GoodToKnow->value => 'What to wear',
        ], $groups->all());

        $this->assertSame('07:00', JourneyContentItem::query()
            ->where('group', JourneyContentGroup::ItineraryStop)->value('time_label'));
    }

    public function test_reordering_a_list_is_written_to_its_positions(): void
    {
        $journey = Journey::factory()->create();

        $this->edit($journey)
            ->fillForm([
                'itineraryStops' => [
                    ['time_label' => '07:00', 'title' => ['en' => 'Pick-up'], 'description' => ['en' => 'First']],
                    ['time_label' => '09:30', 'title' => ['en' => 'Valley of the Kings'], 'description' => ['en' => 'Second']],
                    ['time_label' => '12:00', 'title' => ['en' => 'Return'], 'description' => ['en' => 'Third']],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(
            ['Pick-up', 'Valley of the Kings', 'Return'],
            $journey->itineraryStops()->get()->map(fn ($s): string => $s->getTranslation('title', 'en'))->all(),
        );
        $this->assertSame([1, 2, 3], $journey->itineraryStops()->pluck('sort_order')->all());
    }

    /**
     * The single most important media guarantee: an admin editing text must
     * never lose an uploaded photo.
     */
    public function test_editing_text_keeps_every_uploaded_photo(): void
    {
        $journey = Journey::factory()->create();
        $journey->addMedia(UploadedFile::fake()->image('cover.jpg'))->toMediaCollection('cover');

        $photo = JourneyGalleryImage::factory()->create(['journey_id' => $journey->id, 'sort_order' => 1]);
        $photo->addMedia(UploadedFile::fake()->image('gallery.jpg'))->toMediaCollection('image');

        $coverId = $journey->getFirstMedia('cover')->id;
        $photoId = $photo->getFirstMedia('image')->id;

        $this->edit($journey)
            ->fillForm(['title.en' => 'A new title'])
            ->call('save')
            ->assertHasNoFormErrors();

        $journey->refresh();
        $photo->refresh();

        $this->assertSame('A new title', $journey->getTranslation('title', 'en'));
        $this->assertSame($coverId, $journey->getFirstMedia('cover')?->id);
        $this->assertSame($photoId, $photo->getFirstMedia('image')?->id);
        $this->assertCount(1, $journey->getMedia('cover'));
    }

    public function test_a_gallery_photo_carries_translated_alt_text(): void
    {
        $journey = Journey::factory()->create();

        $this->edit($journey)
            ->fillForm([
                'galleryImages' => [
                    ['alt' => ['en' => 'The Colossi of Memnon', 'fr' => 'Les colosses de Memnon']],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $photo = $journey->galleryImages()->firstOrFail();

        $this->assertSame('The Colossi of Memnon', $photo->getTranslation('alt', 'en'));
        $this->assertSame('Les colosses de Memnon', $photo->getTranslation('alt', 'fr'));
    }

    public function test_related_journeys_are_stored_in_the_order_they_were_arranged(): void
    {
        $journey = Journey::factory()->create(['slug' => 'main']);
        $first = Journey::factory()->create(['slug' => 'first']);
        $second = Journey::factory()->create(['slug' => 'second']);

        $this->edit($journey)
            ->fillForm([
                'relatedLinks' => [
                    ['related_journey_id' => $first->id],
                    ['related_journey_id' => $second->id],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(
            ['first', 'second'],
            $journey->relatedJourneys()->pluck('slug')->all(),
        );
    }

    // ── Publication gating ─────────────────────────────────────────────────

    public function test_an_editor_without_the_publish_permission_cannot_publish_a_journey(): void
    {
        $editor = $this->adminWith(['content.view', 'content.update']);

        $journey = Journey::factory()->draft()->create();

        $this->edit($journey, $editor)
            ->fillForm(['title.en' => 'Rewritten', 'status' => ContentStatus::Published->value])
            ->call('save')
            ->assertHasNoFormErrors();

        $journey->refresh();

        // The rewrite lands; the publication state does not.
        $this->assertSame('Rewritten', $journey->getTranslation('title', 'en'));
        $this->assertSame(ContentStatus::Draft, $journey->status);
    }

    public function test_an_editor_without_the_publish_permission_creates_drafts_only(): void
    {
        $editor = $this->adminWith(['content.view', 'content.create']);

        Livewire::actingAs($editor, 'admin')
            ->test(CreateJourney::class)
            ->fillForm([
                'slug' => 'new-journey',
                'title.en' => 'New journey',
                'status' => ContentStatus::Published->value,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $journey = Journey::query()->where('slug', 'new-journey')->firstOrFail();

        $this->assertSame(ContentStatus::Draft, $journey->status);
        $this->assertNull($journey->published_at);
    }

    public function test_an_admin_with_the_publish_permission_can_publish_from_the_header_action(): void
    {
        $this->seed(LuxorDayTripFromHurghadaSeeder::class);
        JourneyPricingSetting::current()->forceFill(['egp_per_usd' => '50'])->save();
        $journey = Journey::where('slug', 'luxor-day-trip-from-hurghada')->firstOrFail();
        $journey->update(array_intersect_key(Journey::factory()->withOperatingCosts()->raw(), array_flip(Journey::PRICING_COLUMNS)));

        $this->edit($journey)->callAction('publish');

        $journey->refresh();

        $this->assertSame(ContentStatus::Published, $journey->status);
        $this->assertNotNull($journey->published_at);
    }

    public function test_an_admin_without_content_permissions_cannot_reach_journeys_at_all(): void
    {
        $outsider = $this->adminWith(['contact_messages.view']);

        Livewire::actingAs($outsider, 'admin')
            ->test(ListJourneys::class)
            ->assertForbidden();
    }
}
