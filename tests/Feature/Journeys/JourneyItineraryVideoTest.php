<?php

namespace Tests\Feature\Journeys;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Filament\Resources\JourneyResource\Pages\EditJourney;
use App\Models\Admin;
use App\Models\Journey;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The itinerary video field in the admin panel.
 *
 * The address an editor types here becomes the `src` of an `<iframe>` on the
 * public site, so the refusal has to happen while the editor is still looking
 * at the form. Saving a link that cannot play and finding out on the website
 * is the failure this field exists to prevent.
 */
class JourneyItineraryVideoTest extends TestCase
{
    use RefreshDatabase;

    private const YOUTUBE_ID = 'dQw4w9WgXcQ';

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

    private function edit(Journey $journey): Testable
    {
        return Livewire::actingAs($this->admin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->getRouteKey()])
            ->assertOk();
    }

    #[DataProvider('acceptedProvider')]
    public function test_a_supported_link_saves(string $url, string $stored): void
    {
        $journey = Journey::factory()->create(['itinerary_video_url' => null]);

        $this->edit($journey)
            ->fillForm(['itinerary_video_url' => $url])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($stored, $journey->refresh()->itinerary_video_url);
    }

    public static function acceptedProvider(): array
    {
        $id = self::YOUTUBE_ID;

        return [
            'a watch link' => ["https://www.youtube.com/watch?v={$id}", "https://www.youtube.com/watch?v={$id}"],
            'a short link' => ["https://youtu.be/{$id}", "https://youtu.be/{$id}"],
            'a shorts link' => ["https://www.youtube.com/shorts/{$id}", "https://www.youtube.com/shorts/{$id}"],
            'an embed link' => ["https://www.youtube.com/embed/{$id}", "https://www.youtube.com/embed/{$id}"],
            'a vimeo link' => ['https://vimeo.com/76979871', 'https://vimeo.com/76979871'],
            'a vimeo player link' => ['https://player.vimeo.com/video/76979871', 'https://player.vimeo.com/video/76979871'],
            // A pasted address often carries a space; it is trimmed, not refused.
            'a link with stray whitespace' => ["  https://youtu.be/{$id} ", "https://youtu.be/{$id}"],
        ];
    }

    #[DataProvider('refusedProvider')]
    public function test_an_unsupported_link_is_refused_and_nothing_is_stored(string $url): void
    {
        $journey = Journey::factory()->create(['itinerary_video_url' => null]);

        $this->edit($journey)
            ->fillForm(['itinerary_video_url' => $url])
            ->call('save')
            ->assertHasFormErrors(['itinerary_video_url']);

        $this->assertNull($journey->refresh()->itinerary_video_url);
    }

    public static function refusedProvider(): array
    {
        $id = self::YOUTUBE_ID;

        return [
            'another video site' => ['https://www.dailymotion.com/video/x8abcde'],
            'a direct mp4' => ['https://cdn.example.com/journeys/luxor.mp4'],
            'a lookalike host' => ["https://youtube.com.example.com/watch?v={$id}"],
            'credentials in the authority' => ["https://www.youtube.com@example.com/watch?v={$id}"],
            'a javascript scheme' => ['javascript:alert(1)'],
            'prose rather than an address' => ['not a url'],
            'a provider page with no video' => ['https://www.youtube.com/feed/subscriptions'],
            'an id of the wrong length' => ['https://www.youtube.com/watch?v=tooshort'],
        ];
    }

    public function test_the_field_stays_optional(): void
    {
        $journey = Journey::factory()->create(['itinerary_video_url' => null]);

        $this->edit($journey)
            ->fillForm(['itinerary_video_url' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($journey->refresh()->itinerary_video_url);
    }

    public function test_clearing_a_saved_link_is_allowed(): void
    {
        $journey = Journey::factory()->create([
            'itinerary_video_url' => 'https://youtu.be/'.self::YOUTUBE_ID,
        ]);

        $this->edit($journey)
            ->fillForm(['itinerary_video_url' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($journey->refresh()->itinerary_video_url);
    }

    public function test_saving_an_unrelated_field_does_not_require_a_video(): void
    {
        // The guard against the rule firing on untouched records: an editor who
        // only fixes a typo must not be asked for a video address.
        $journey = Journey::factory()->create(['itinerary_video_url' => null]);

        $this->edit($journey)
            ->fillForm(['title.en' => 'Luxor at dawn'])
            ->call('save')
            ->assertHasNoFormErrors();

        $journey->refresh();

        $this->assertSame('Luxor at dawn', $journey->getTranslation('title', 'en'));
        $this->assertNull($journey->itinerary_video_url);
    }

    public function test_the_public_payload_keeps_its_shape(): void
    {
        // The frontend reads type/src/poster/title. The field's new validation
        // must not have changed what the API hands it.
        $journey = Journey::factory()->create([
            'status' => ContentStatus::Published,
            'published_at' => now()->subDay(),
            'itinerary_video_url' => 'https://youtu.be/'.self::YOUTUBE_ID,
            'itinerary_media_title' => ['en' => 'A morning on the west bank'],
        ]);

        $media = $this->getJson("/api/public/journeys/{$journey->slug}")
            ->assertOk()
            ->json('data.itinerary.media');

        $this->assertSame(
            ['type', 'src', 'poster', 'title'],
            array_keys($media),
            'the public media payload changed shape',
        );
        $this->assertSame('video', $media['type']);
        $this->assertSame('https://youtu.be/'.self::YOUTUBE_ID, $media['src']);
        $this->assertNull($media['poster']);
        $this->assertSame('A morning on the west bank', $media['title']);
    }

    public function test_a_journey_with_no_video_and_no_poster_reports_no_media(): void
    {
        $journey = Journey::factory()->create([
            'status' => ContentStatus::Published,
            'published_at' => now()->subDay(),
            'itinerary_video_url' => null,
        ]);

        $this->getJson("/api/public/journeys/{$journey->slug}")
            ->assertOk()
            ->assertJsonPath('data.itinerary.media', null);
    }
}
