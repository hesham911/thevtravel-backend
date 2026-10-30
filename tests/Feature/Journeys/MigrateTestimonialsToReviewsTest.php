<?php

namespace Tests\Feature\Journeys;

use App\Enums\Journeys\JourneyReviewStatus;
use App\Models\Journey;
use App\Models\JourneyReview;
use App\Models\Testimonial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * Bringing the retired Testimonials across into Journey Reviews.
 *
 * The move is a one-way copy: the testimonial rows are left exactly as they
 * are, and the reviews land pending so a person reads them before they
 * reach the site. The things most easily got wrong, and pinned here:
 *
 *   the journey must be named   a testimonial was site-wide, a review is
 *                               not, and inventing the association would
 *                               put somebody's quote on a trip they never
 *                               mentioned.
 *   never verified              they stand on no booking.
 *   no avatars                  a portrait is not a Traveler Moment.
 *   safe to run twice           a second run recognises its own work.
 */
class MigrateTestimonialsToReviewsTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        Storage::fake('filament_public');
    }

    private function testimonial(array $overrides = []): Testimonial
    {
        return Testimonial::factory()->create([
            'author_name' => 'Yusra A.',
            'rating' => 5,
            ...$overrides,
        ]);
    }

    public function test_it_refuses_to_run_without_a_journey(): void
    {
        $this->testimonial();

        $this->artisan('journeys:migrate-testimonials')->assertFailed();

        $this->assertSame(0, JourneyReview::query()->count());
    }

    public function test_it_refuses_a_journey_that_does_not_exist(): void
    {
        $this->testimonial();

        $this->artisan('journeys:migrate-testimonials', ['--journey' => 'no-such-journey'])->assertFailed();

        $this->assertSame(0, JourneyReview::query()->count());
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $journey = $this->publishedJourney();
        $this->testimonial();

        $this->artisan('journeys:migrate-testimonials', [
            '--journey' => $journey->slug,
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertSame(0, JourneyReview::query()->count());
    }

    public function test_it_carries_the_words_and_the_rating_onto_the_named_journey(): void
    {
        $journey = $this->publishedJourney();
        $this->journeyAdmin();
        $testimonial = $this->testimonial(['rating' => 4]);

        $this->artisan('journeys:migrate-testimonials', ['--journey' => $journey->slug])->assertSuccessful();

        $review = JourneyReview::query()->sole();

        $this->assertSame((int) $journey->getKey(), (int) $review->journey_id);
        $this->assertSame('Yusra A.', $review->display_name);
        $this->assertSame(4, $review->rating);
        $this->assertSame($testimonial->getTranslation('review', 'en'), $review->comment);
    }

    public function test_a_migrated_review_is_admin_authored_pending_and_never_verified(): void
    {
        $journey = $this->publishedJourney();
        $this->journeyAdmin();
        $this->testimonial();

        $this->artisan('journeys:migrate-testimonials', ['--journey' => $journey->slug])->assertSuccessful();

        $review = JourneyReview::query()->sole();

        $this->assertTrue($review->isAdminAuthored());
        $this->assertSame(JourneyReviewStatus::Pending, $review->status);
        $this->assertNull($review->journey_booking_id);
        $this->assertFalse($review->isVerified());
        $this->assertFalse($review->showsPhotosPublicly());
    }

    /** A head-and-shoulders portrait has no place in the journey collage. */
    public function test_the_avatar_is_not_carried_into_traveler_moments(): void
    {
        $journey = $this->publishedJourney();
        $this->journeyAdmin();
        $testimonial = $this->testimonial();
        $testimonial->addMedia(UploadedFile::fake()->image('portrait.jpg'))->toMediaCollection('avatar');

        $this->artisan('journeys:migrate-testimonials', ['--journey' => $journey->slug])->assertSuccessful();

        $this->assertSame(0, JourneyReview::query()->sole()->photos()->count());
        // …and the avatar is still on the testimonial.
        $this->assertNotNull($testimonial->fresh()->getFirstMedia('avatar'));
    }

    public function test_the_source_records_are_left_exactly_as_they_were(): void
    {
        $journey = $this->publishedJourney();
        $this->journeyAdmin();
        $testimonial = $this->testimonial();
        $before = $testimonial->only(['author_name', 'rating', 'sort_order', 'status']);
        $beforeReview = $testimonial->getTranslations('review');
        $beforeUpdatedAt = $testimonial->updated_at;

        $this->artisan('journeys:migrate-testimonials', ['--journey' => $journey->slug])->assertSuccessful();

        $after = $testimonial->fresh();

        $this->assertNotNull($after);
        $this->assertSame($before, $after->only(['author_name', 'rating', 'sort_order', 'status']));
        $this->assertEquals($beforeReview, $after->getTranslations('review'));
        // Not even touched: a copy must not bump the row it copied from.
        $this->assertEquals($beforeUpdatedAt, $after->updated_at);
    }

    public function test_it_refuses_to_run_with_no_administrator_to_attribute_to(): void
    {
        $journey = $this->publishedJourney();
        $this->testimonial();

        $this->artisan('journeys:migrate-testimonials', ['--journey' => $journey->slug])->assertFailed();

        $this->assertSame(0, JourneyReview::query()->count());
    }

    public function test_running_it_twice_migrates_nothing_a_second_time(): void
    {
        $journey = $this->publishedJourney();
        $this->journeyAdmin();
        $this->testimonial();
        $this->testimonial(['author_name' => 'Second Voice']);

        $this->artisan('journeys:migrate-testimonials', ['--journey' => $journey->slug])->assertSuccessful();
        $this->assertSame(2, JourneyReview::query()->count());

        $this->artisan('journeys:migrate-testimonials', ['--journey' => $journey->slug])->assertSuccessful();
        $this->assertSame(2, JourneyReview::query()->count());
    }

    /**
     * A review holds one string, a testimonial held one per language. The
     * others are kept in the moderation note rather than dropped on the
     * floor, along with the author's role and where the row came from.
     */
    public function test_what_a_review_cannot_hold_is_recorded_rather_than_lost(): void
    {
        $journey = $this->publishedJourney();
        $this->journeyAdmin();
        $testimonial = $this->testimonial();

        $this->artisan('journeys:migrate-testimonials', ['--journey' => $journey->slug])->assertSuccessful();

        $notes = JourneyReview::query()->sole()->moderation_notes;

        $this->assertStringContainsString('Migrated from testimonial #'.$testimonial->getKey(), $notes);
        $this->assertStringContainsString('AR: ', $notes);
    }

    public function test_the_status_may_be_chosen_but_defaults_to_pending(): void
    {
        $journey = $this->publishedJourney();
        $this->journeyAdmin();
        $this->testimonial();

        $this->artisan('journeys:migrate-testimonials', [
            '--journey' => $journey->slug,
            '--status' => 'published',
        ])->assertSuccessful();

        $review = JourneyReview::query()->sole();

        $this->assertSame(JourneyReviewStatus::Published, $review->status);
        $this->assertNotNull($review->published_at);
        // Still not verified: publishing says the company will show it, not
        // that the journey ran.
        $this->assertFalse($review->isVerified());
    }

    public function test_an_unknown_status_is_refused(): void
    {
        $journey = $this->publishedJourney();
        $this->testimonial();

        $this->artisan('journeys:migrate-testimonials', [
            '--journey' => $journey->slug,
            '--status' => 'whenever',
        ])->assertFailed();

        $this->assertSame(0, JourneyReview::query()->count());
    }
}
