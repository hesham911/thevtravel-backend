<?php

namespace Tests\Feature\Cms;

use App\Models\PageSection;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use App\Support\Content\Enums\ContentInputType;
use App\Support\Content\Forms\ContentInputFactory;
use Database\Seeders\ContactUsSeeder;
use Database\Seeders\PageSectionSeeder;
use Filament\Forms\Components\TextInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Contact Us `get_in_touch` section carries the office map pin as plain
 * `latitude`/`longitude` decimals inside page_sections.data — no dedicated
 * columns — so both public contracts that read that section expose them.
 */
class ContactUsCoordinatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_writes_default_coordinates_into_contact_us_get_in_touch_data(): void
    {
        $this->seed(PageSectionSeeder::class);
        $this->seed(ContactUsSeeder::class);

        $section = PageSection::query()
            ->whereHas('page', fn ($query) => $query->where('key', 'contact-us'))
            ->where('section_key', 'get_in_touch')
            ->firstOrFail();

        $this->assertSame(30.0920, $section->data['latitude']);
        $this->assertSame(31.3372, $section->data['longitude']);
    }

    public function test_public_page_endpoint_exposes_coordinates_in_get_in_touch_section_data(): void
    {
        $this->seed(PageSectionSeeder::class);
        $this->seed(ContactUsSeeder::class);

        $this->getJson('/api/public/pages/contact-us')
            ->assertOk()
            ->assertJsonPath('data.sections.1.section_key', 'get_in_touch')
            ->assertJsonPath('data.sections.1.data.latitude', 30.0920)
            ->assertJsonPath('data.sections.1.data.longitude', 31.3372);
    }

    public function test_landing_contact_endpoint_exposes_the_same_coordinates(): void
    {
        $this->seed(PageSectionSeeder::class);
        $this->seed(ContactUsSeeder::class);

        $this->getJson('/api/contact')
            ->assertOk()
            ->assertJsonPath('data.content.latitude', 30.0920)
            ->assertJsonPath('data.content.longitude', 31.3372);
    }

    public function test_contact_us_definition_declares_decimal_coordinate_inputs_with_free_step(): void
    {
        $items = collect(app(ContentDefinitionRegistry::class)->forPage('contact-us')->orderedSections()[1]->orderedItems())
            ->keyBy('key');

        $factory = app(ContentInputFactory::class);

        foreach (['latitude', 'longitude'] as $key) {
            $item = $items->get($key);

            $this->assertNotNull($item, "contact-us get_in_touch section should declare `{$key}`");
            $this->assertSame(ContentInputType::Decimal, $item->type);
            $this->assertFalse($item->translatable);

            $field = $factory->make($item, 'data');

            $this->assertInstanceOf(TextInput::class, $field);
            $this->assertSame("data.{$key}", $field->getName());
            $this->assertSame('number', $field->getType());
            $this->assertSame('any', $field->getStep());
        }

        // Other static pages keep the shared four-field shape untouched.
        $privacyKeys = array_map(
            fn ($item) => $item->key,
            app(ContentDefinitionRegistry::class)->forPage('privacy-policy')->orderedSections()[0]->orderedItems(),
        );

        $this->assertSame(['title', 'body', 'meta_title', 'meta_description'], $privacyKeys);
    }
}
