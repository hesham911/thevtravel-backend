<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\ModerateJourneyReview;
use App\Actions\Journeys\SetReviewPhotoSelection;
use App\Actions\Journeys\SetReviewPhotoVisibility;
use App\Actions\Journeys\SubmitJourneyReview;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyReviewStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\JourneyBooking;
use App\Models\JourneyReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * The customer review page, its token, and what a moderator may do with
 * what arrives through it.
 *
 * Two themes run through these cases. The token is the only credential, so
 * every way a link can fail answers alike; and a photograph of a customer
 * is never published because somebody chose it — only because a moderator
 * approved that photograph, on a review whose customer consented.
 */
class JourneyReviewTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        Storage::fake('local');
    }

    private function confirmedBooking(): JourneyBooking
    {
        return JourneyBooking::factory()->confirmed()->create([
            'journey_id' => $this->publishedJourney()->getKey(),
            'customer_full_name' => 'Sarah Mitchell',
        ]);
    }

    private function addPhoto(JourneyBooking $booking, string $name = 'day.jpg'): Media
    {
        return $booking
            ->addMedia(UploadedFile::fake()->image($name, 600, 400))
            ->toMediaCollection(JourneyBooking::PHOTO_COLLECTION);
    }

    // ── Access ─────────────────────────────────────────────────────────

    public function test_the_review_page_opens_with_the_token_and_shows_no_private_detail(): void
    {
        $booking = $this->confirmedBooking();

        $response = $this->getJson('/api/public/journey-reviews/'.$booking->review_token);

        $response->assertOk()
            ->assertJsonPath('data.travel_date', $booking->travel_date->toDateString())
            ->assertJsonPath('data.review', null);

        // None of this belongs to a stranger holding a forwarded link.
        $body = $response->getContent();
        $this->assertStringNotContainsString($booking->customer_phone_e164, $body);
        $this->assertStringNotContainsString($booking->reference, $body);
        $this->assertStringNotContainsString((string) $booking->final_price_amount, $body);
        $response->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_every_unusable_link_answers_the_same_way(): void
    {
        $pending = JourneyBooking::factory()->create();
        $cancelled = JourneyBooking::factory()->cancelled()->create();
        $revoked = JourneyBooking::factory()->confirmed()->create([
            'review_access_revoked_at' => now(),
        ]);

        foreach ([
            'not-a-token',
            str_repeat('a', 64),
            $pending->review_token,
            $cancelled->review_token,
            $revoked->review_token,
        ] as $token) {
            $this->getJson('/api/public/journey-reviews/'.$token)
                ->assertNotFound()
                ->assertJsonPath('success', false);
        }
    }

    public function test_a_review_may_be_written_before_the_journey_is_marked_completed(): void
    {
        $booking = $this->confirmedBooking();

        $this->postJson('/api/public/journey-reviews/'.$booking->review_token, [
            'rating' => 5,
            'comment' => 'A quiet morning we will not forget soon.',
        ])->assertCreated();

        $this->assertSame(5, $booking->review()->firstOrFail()->rating);
    }

    // ── Submission ─────────────────────────────────────────────────────

    public function test_a_submitted_review_is_pending_and_names_the_customer_the_way_the_site_does(): void
    {
        $booking = $this->confirmedBooking();

        $this->postJson('/api/public/journey-reviews/'.$booking->review_token, [
            'rating' => 4,
            'comment' => 'The guide made the whole morning.',
            'locale' => 'en',
        ])->assertCreated();

        $review = $booking->review()->firstOrFail();

        $this->assertSame(JourneyReviewStatus::Pending, $review->status);
        $this->assertSame('Sarah M.', $review->display_name);
        $this->assertNull($review->published_at);
    }

    public function test_a_submitted_review_knows_its_own_status_without_being_reloaded(): void
    {
        $booking = $this->confirmedBooking();

        ['review' => $review] = app(SubmitJourneyReview::class)->handle($booking, [
            'rating' => 5,
            'comment' => 'A quiet morning we will not forget soon.',
        ]);

        // The model the action hands back is the one a caller reads. A
        // status left to the column's default would be null here, and
        // anything asking whether the review is public would fail on it.
        $this->assertSame(JourneyReviewStatus::Pending, $review->status);
        $this->assertFalse($review->isPublic());
    }

    public function test_a_repeated_submission_does_not_create_a_second_review(): void
    {
        $booking = $this->confirmedBooking();
        $payload = ['rating' => 5, 'comment' => 'A quiet morning we will not forget.'];

        $this->postJson('/api/public/journey-reviews/'.$booking->review_token, $payload)->assertCreated();

        $second = $this->postJson('/api/public/journey-reviews/'.$booking->review_token, [
            'rating' => 1,
            'comment' => 'Trying to overwrite the first one.',
        ]);

        $second->assertOk();
        $this->assertSame(1, JourneyReview::query()->where('journey_booking_id', $booking->getKey())->count());
        // The first words stand; a resubmission cannot rewrite them.
        $this->assertSame(5, $booking->review()->firstOrFail()->rating);
    }

    public function test_a_review_can_be_submitted_when_the_booking_has_no_photos(): void
    {
        $booking = $this->confirmedBooking();

        $this->getJson('/api/public/journey-reviews/'.$booking->review_token)
            ->assertOk()
            ->assertJsonPath('data.photos', []);

        $this->postJson('/api/public/journey-reviews/'.$booking->review_token, [
            'rating' => 5,
            'comment' => 'Photos or not, the day was wonderful.',
        ])->assertCreated();
    }

    public function test_a_rating_is_required_and_a_bare_word_is_not_a_comment(): void
    {
        $booking = $this->confirmedBooking();

        $this->postJson('/api/public/journey-reviews/'.$booking->review_token, ['comment' => 'Lovely morning out.'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('rating');

        $this->postJson('/api/public/journey-reviews/'.$booking->review_token, ['rating' => 5, 'comment' => 'Great'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('comment');
    }

    public function test_only_the_bookings_own_photos_can_be_chosen(): void
    {
        $booking = $this->confirmedBooking();
        $mine = $this->addPhoto($booking);
        $someoneElses = $this->addPhoto($this->confirmedBooking(), 'theirs.jpg');

        $this->postJson('/api/public/journey-reviews/'.$booking->review_token, [
            'rating' => 5,
            'comment' => 'The light on the way back was unforgettable.',
            'photo_media_ids' => [$mine->getKey(), $someoneElses->getKey()],
            'photo_publication_consent' => true,
        ])->assertCreated();

        $chosen = $booking->review()->firstOrFail()->photos;

        $this->assertCount(1, $chosen);
        $this->assertSame($mine->getKey(), (int) $chosen->first()->media_id);
    }

    public function test_choosing_a_photo_is_not_publishing_it(): void
    {
        $booking = $this->confirmedBooking();
        $photo = $this->addPhoto($booking);

        $this->postJson('/api/public/journey-reviews/'.$booking->review_token, [
            'rating' => 5,
            'comment' => 'The light on the way back was unforgettable.',
            'photo_media_ids' => [$photo->getKey()],
            'photo_publication_consent' => true,
        ])->assertCreated();

        $reviewPhoto = $booking->review()->firstOrFail()->photos()->firstOrFail();

        $this->assertTrue($reviewPhoto->selected_by_customer);
        $this->assertFalse($reviewPhoto->is_published);
    }

    // ── Photo access ───────────────────────────────────────────────────

    public function test_a_booking_photo_is_served_only_through_its_own_review_link(): void
    {
        $booking = $this->confirmedBooking();
        $other = $this->confirmedBooking();
        $photo = $this->addPhoto($booking);

        $this->get('/api/public/journey-reviews/'.$booking->review_token.'/photos/'.$photo->getKey())
            ->assertOk();

        // Another booking's token must not open this photo.
        $this->get('/api/public/journey-reviews/'.$other->review_token.'/photos/'.$photo->getKey())
            ->assertNotFound();

        // And the public route refuses it while it is not published.
        $this->get('/api/public/journey-review-photos/'.$photo->getKey())
            ->assertNotFound();
    }

    // ── Moderation ─────────────────────────────────────────────────────

    public function test_a_review_is_not_public_until_a_moderator_publishes_it(): void
    {
        $admin = $this->journeyAdmin();
        $booking = $this->confirmedBooking();
        $review = JourneyReview::factory()->create([
            'journey_booking_id' => $booking->getKey(),
            'journey_id' => $booking->journey_id,
        ]);

        $slug = $booking->journey->slug;

        $this->getJson("/api/public/journeys/{$slug}/reviews")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        app(ModerateJourneyReview::class)->handle($review, $admin, JourneyReviewStatus::Published);

        $this->getJson("/api/public/journeys/{$slug}/reviews")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.rating', $review->rating);
    }

    public function test_publishing_never_rewrites_what_the_customer_wrote(): void
    {
        $review = JourneyReview::factory()->create(['rating' => 3, 'comment' => 'It was fine.']);

        app(ModerateJourneyReview::class)->handle($review, $this->journeyAdmin(), JourneyReviewStatus::Published);

        $review->refresh();
        $this->assertSame(3, $review->rating);
        $this->assertSame('It was fine.', $review->comment);
    }

    public function test_publication_is_not_verification(): void
    {
        // A confirmed journey that has not been performed. The review may
        // be published, but nothing calls it a verified journey.
        $booking = $this->confirmedBooking();
        $review = JourneyReview::factory()->create([
            'journey_booking_id' => $booking->getKey(),
            'journey_id' => $booking->journey_id,
        ]);

        app(ModerateJourneyReview::class)->handle($review, $this->journeyAdmin(), JourneyReviewStatus::Published);

        $this->assertTrue($review->refresh()->isPublic());
        $this->assertFalse($review->isVerified());

        $this->getJson('/api/public/journeys/'.$booking->journey->slug.'/reviews')
            ->assertJsonPath('data.0.is_verified', false);

        // Performing the journey is what makes it verified.
        $booking->forceFill([
            'status' => JourneyBookingStatus::Completed,
            'completed_at' => now(),
        ])->save();

        $this->assertTrue($review->fresh()->isVerified());
    }

    public function test_a_moderator_can_attach_photos_to_a_review_submitted_before_they_existed(): void
    {
        $admin = $this->journeyAdmin();
        $booking = $this->confirmedBooking();

        // The customer wrote first; the photos were uploaded afterwards.
        $this->postJson('/api/public/journey-reviews/'.$booking->review_token, [
            'rating' => 5,
            'comment' => 'We will remember the morning for a long time.',
            'photo_publication_consent' => true,
        ])->assertCreated();

        $review = $booking->review()->firstOrFail();
        // Consent is only meaningful where something was chosen, so a
        // review submitted with no photos carries none yet.
        $this->assertFalse($review->hasPhotoPublicationConsent());

        $photo = $this->addPhoto($booking);

        // Without consent on file, publishing is refused outright.
        try {
            app(SetReviewPhotoSelection::class)->handle($review, $admin, [$photo->getKey()], [$photo->getKey()]);
            $this->fail('A photo was published without the customer’s consent.');
        } catch (JourneyBookingException) {
            // Expected.
        }

        // Attaching without publishing is allowed: the team can prepare.
        app(SetReviewPhotoSelection::class)->handle($review, $admin, [$photo->getKey()]);

        $this->assertSame(1, $review->refresh()->photos()->count());
        $this->assertFalse($review->photos()->firstOrFail()->is_published);
    }

    public function test_traveler_moments_shows_only_approved_photos_of_published_reviews(): void
    {
        $admin = $this->journeyAdmin();
        $booking = $this->confirmedBooking();
        $photo = $this->addPhoto($booking);
        $slug = $booking->journey->slug;

        $this->postJson('/api/public/journey-reviews/'.$booking->review_token, [
            'rating' => 5,
            'comment' => 'The light on the way back was unforgettable.',
            'photo_media_ids' => [$photo->getKey()],
            'photo_publication_consent' => true,
        ])->assertCreated();

        $review = $booking->review()->firstOrFail();

        // Pending, with a chosen but unapproved photo: nothing public yet.
        $this->getJson("/api/public/journeys/{$slug}/traveler-moments")
            ->assertOk()
            ->assertJsonCount(0, 'data.moments');

        app(ModerateJourneyReview::class)->handle($review, $admin, JourneyReviewStatus::Published);

        // Published, but no photo approved: still not a moment, because a
        // card with no photograph in it is not a card this design has.
        $this->getJson("/api/public/journeys/{$slug}/traveler-moments")
            ->assertJsonCount(0, 'data.moments');

        app(SetReviewPhotoSelection::class)->handle($review->refresh(), $admin, [$photo->getKey()], [$photo->getKey()]);

        // Approved photo by photo, but the gallery itself has not been
        // opened: releasing the photographs is its own decision, separate
        // from publishing the words.
        $this->getJson("/api/public/journeys/{$slug}/traveler-moments")
            ->assertJsonCount(0, 'data.moments');
        $this->get('/api/public/journey-review-photos/'.$photo->getKey())->assertNotFound();

        app(SetReviewPhotoVisibility::class)->handle($review->refresh(), $admin, true);

        $this->getJson("/api/public/journeys/{$slug}/traveler-moments")
            ->assertJsonCount(1, 'data.moments')
            ->assertJsonCount(1, 'data.moments.0.photos');

        // And now, and only now, the photo itself is publicly readable.
        $this->get('/api/public/journey-review-photos/'.$photo->getKey())->assertOk();
    }

    public function test_the_journey_summary_counts_published_reviews_only(): void
    {
        $journey = $this->publishedJourney();

        JourneyReview::factory()->published()->count(2)->create([
            'journey_id' => $journey->getKey(),
            'rating' => 5,
        ]);
        JourneyReview::factory()->create(['journey_id' => $journey->getKey(), 'rating' => 1]);
        JourneyReview::factory()->rejected()->create(['journey_id' => $journey->getKey(), 'rating' => 1]);

        $this->getJson('/api/public/journeys/'.$journey->slug)
            ->assertOk()
            ->assertJsonPath('data.reviews.count', 2)
            ->assertJsonPath('data.reviews.average_rating', '5.0');
    }

    public function test_moderation_needs_the_permission(): void
    {
        $review = JourneyReview::factory()->create();
        $viewer = $this->adminWith('journey_reviews.view');

        $this->expectException(JourneyBookingException::class);

        app(ModerateJourneyReview::class)->handle($review, $viewer, JourneyReviewStatus::Published);
    }
}
