<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\CreateAdminJourneyReview;
use App\Actions\Journeys\ModerateJourneyReview;
use App\Actions\Journeys\SetReviewPhotoSelection;
use App\Actions\Journeys\SetReviewPhotoVisibility;
use App\Enums\Journeys\JourneyReviewStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Filament\Resources\JourneyReviewResource\Pages\CreateJourneyReview;
use App\Filament\Resources\JourneyReviewResource\Pages\EditJourneyReview;
use App\Filament\Resources\JourneyReviewResource\Pages\ViewJourneyReview;
use App\Models\Admin;
use App\Models\JourneyBooking;
use App\Models\JourneyReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * One review system, two kinds of author.
 *
 * A review the company writes up itself — for a journey that ran before the
 * QR link existed — is an ordinary JourneyReview with no booking behind it,
 * moderated exactly like a customer's. These pin the three things that must
 * not blur as a result:
 *
 *   authorship   recorded on the row, not guessed from a missing booking.
 *   verified     read from a completed booking and from nothing else, so a
 *                write-up is never labelled as a journey that happened.
 *   publication  two decisions — the words on the Reviews tab, the
 *                photographs in Traveler Moments — settable independently
 *                in all four combinations.
 */
class AdminJourneyReviewTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        Storage::fake('local');
    }

    /** @param  array<string, mixed>  $overrides */
    private function writeUp(Admin $admin, array $overrides = []): JourneyReview
    {
        return app(CreateAdminJourneyReview::class)->handle($admin, [
            'journey_id' => $this->publishedJourney()->getKey(),
            'display_name' => 'Hala R.',
            'rating' => 5,
            'comment' => 'They remembered every detail we mentioned on the phone.',
            ...$overrides,
        ]);
    }

    private function addAdminPhoto(JourneyReview $review, string $name = 'moment.jpg'): Media
    {
        return $review
            ->addMedia(UploadedFile::fake()->image($name, 600, 400))
            ->toMediaCollection(JourneyReview::ADMIN_PHOTO_COLLECTION);
    }

    // ── Writing one up ──────────────────────────────────────────────────

    public function test_an_admin_writes_a_review_with_no_booking_behind_it(): void
    {
        $review = $this->writeUp($this->journeyAdmin());

        $this->assertNull($review->journey_booking_id);
        $this->assertTrue($review->isAdminAuthored());
        $this->assertFalse($review->isCustomerAuthored());
        $this->assertSame(5, $review->rating);
        $this->assertSame('Hala R.', $review->display_name);
    }

    /**
     * The claim that must never be made loosely: a write-up with no booking
     * is evidence of nothing, and approving it does not turn it into a
     * journey that happened.
     */
    public function test_a_write_up_is_never_verified_however_it_is_approved(): void
    {
        $admin = $this->journeyAdmin();
        $review = $this->writeUp($admin);

        $this->assertFalse($review->isVerified());

        app(ModerateJourneyReview::class)->handle($review, $admin, JourneyReviewStatus::Published);

        $this->assertFalse($review->refresh()->isVerified());
    }

    public function test_a_write_up_may_name_a_booking_of_that_same_journey(): void
    {
        $journey = $this->publishedJourney();
        $booking = JourneyBooking::factory()->completed()->create(['journey_id' => $journey->getKey()]);

        $review = $this->writeUp($this->journeyAdmin(), [
            'journey_id' => $journey->getKey(),
            'journey_booking_id' => $booking->getKey(),
        ]);

        $this->assertSame((int) $booking->getKey(), (int) $review->journey_booking_id);
        // Verified now, because the booking it names actually ran — not
        // because an administrator wrote it.
        $this->assertTrue($review->isVerified());
        $this->assertTrue($review->isAdminAuthored());
    }

    public function test_a_booking_from_another_journey_is_refused(): void
    {
        $other = JourneyBooking::factory()->confirmed()->create();

        $this->expectException(JourneyBookingException::class);

        $this->writeUp($this->journeyAdmin(), ['journey_booking_id' => $other->getKey()]);
    }

    public function test_a_rating_outside_one_to_five_is_refused(): void
    {
        $this->expectException(JourneyBookingException::class);

        $this->writeUp($this->journeyAdmin(), ['rating' => 6]);
    }

    public function test_a_write_up_is_not_published_merely_by_being_written(): void
    {
        $review = $this->writeUp($this->journeyAdmin());

        $this->assertSame(JourneyReviewStatus::Pending, $review->status);
        $this->assertFalse($review->isPublic());
        $this->assertFalse($review->showsPhotosPublicly());
    }

    public function test_an_admin_without_the_moderate_permission_cannot_write_one(): void
    {
        $this->expectException(JourneyBookingException::class);

        $this->writeUp($this->journeyAdmin(['journey_reviews.view']));
    }

    // ── The two publication switches ────────────────────────────────────

    /**
     * All four combinations, which is the whole point of splitting them.
     */
    public function test_words_and_photographs_are_released_independently(): void
    {
        $admin = $this->journeyAdmin();
        $review = $this->writeUp($admin);
        $photo = $this->addAdminPhoto($review);

        app(SetReviewPhotoSelection::class)->handle($review->refresh(), $admin, [$photo->getKey()], [$photo->getKey()]);

        // Both hidden.
        $this->assertFalse($review->refresh()->isPublic());
        $this->assertFalse($review->showsPhotosPublicly());

        // Words only.
        app(ModerateJourneyReview::class)->handle($review, $admin, JourneyReviewStatus::Published);
        $this->assertTrue($review->refresh()->isPublic());
        $this->assertFalse($review->showsPhotosPublicly());

        // Both.
        app(SetReviewPhotoVisibility::class)->handle($review->refresh(), $admin, true);
        $this->assertTrue($review->refresh()->isPublic());
        $this->assertTrue($review->showsPhotosPublicly());

        // Photographs only — hiding the comment must not pull them.
        app(ModerateJourneyReview::class)->handle($review, $admin, JourneyReviewStatus::Hidden);
        $this->assertFalse($review->refresh()->isPublic());
        $this->assertTrue($review->showsPhotosPublicly());
        $this->assertCount(1, $review->publishablePhotos());
    }

    public function test_a_hidden_review_still_contributes_its_photographs_to_the_gallery(): void
    {
        $admin = $this->journeyAdmin();
        $journey = $this->publishedJourney();
        $review = $this->writeUp($admin, ['journey_id' => $journey->getKey()]);
        $photo = $this->addAdminPhoto($review);

        app(SetReviewPhotoSelection::class)->handle($review->refresh(), $admin, [$photo->getKey()], [$photo->getKey()]);
        app(SetReviewPhotoVisibility::class)->handle($review->refresh(), $admin, true);
        app(ModerateJourneyReview::class)->handle($review->refresh(), $admin, JourneyReviewStatus::Hidden);

        $this->getJson("/api/public/journeys/{$journey->slug}/traveler-moments")
            ->assertOk()
            ->assertJsonCount(1, 'data.moments');

        // …while its words stay off the Reviews tab.
        $this->getJson("/api/public/journeys/{$journey->slug}/reviews")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_a_write_up_with_no_photographs_never_becomes_an_empty_gallery_card(): void
    {
        $admin = $this->journeyAdmin();
        $journey = $this->publishedJourney();
        $review = $this->writeUp($admin, ['journey_id' => $journey->getKey()]);

        app(ModerateJourneyReview::class)->handle($review, $admin, JourneyReviewStatus::Published);
        app(SetReviewPhotoVisibility::class)->handle($review->refresh(), $admin, true);

        $this->getJson("/api/public/journeys/{$journey->slug}/traveler-moments")
            ->assertOk()
            ->assertJsonCount(0, 'data.moments');
    }

    // ── Photographs ─────────────────────────────────────────────────────

    public function test_an_admin_attaches_several_of_their_own_photographs(): void
    {
        $admin = $this->journeyAdmin();
        $review = $this->writeUp($admin);

        $first = $this->addAdminPhoto($review, 'one.jpg');
        $second = $this->addAdminPhoto($review, 'two.jpg');

        app(SetReviewPhotoSelection::class)->handle(
            $review->refresh(),
            $admin,
            [$first->getKey(), $second->getKey()],
            [$first->getKey(), $second->getKey()],
        );
        app(SetReviewPhotoVisibility::class)->handle($review->refresh(), $admin, true);

        $this->assertCount(2, $review->refresh()->publishablePhotos());
    }

    /**
     * A write-up's photographs are the company's own, so there is no
     * customer to ask. A booking's photographs are a different matter and
     * keep their consent gate — the next test.
     */
    public function test_a_write_up_needs_no_customer_consent_for_its_own_photographs(): void
    {
        $admin = $this->journeyAdmin();
        $review = $this->writeUp($admin);
        $photo = $this->addAdminPhoto($review);

        $this->assertFalse($review->hasPhotoPublicationConsent());

        app(SetReviewPhotoSelection::class)->handle($review->refresh(), $admin, [$photo->getKey()], [$photo->getKey()]);
        app(SetReviewPhotoVisibility::class)->handle($review->refresh(), $admin, true);

        $this->assertTrue($review->refresh()->showsPhotosPublicly());
    }

    public function test_a_bookings_photographs_still_need_the_customers_consent(): void
    {
        $admin = $this->journeyAdmin();
        $journey = $this->publishedJourney();
        $booking = JourneyBooking::factory()->completed()->create(['journey_id' => $journey->getKey()]);

        $review = $this->writeUp($admin, [
            'journey_id' => $journey->getKey(),
            'journey_booking_id' => $booking->getKey(),
        ]);

        $this->assertFalse($review->hasPhotoPublicationConsent());

        $this->expectException(JourneyBookingException::class);

        app(SetReviewPhotoVisibility::class)->handle($review, $admin, true);
    }

    public function test_an_admin_replaces_the_photographs_after_the_review_was_written(): void
    {
        $admin = $this->journeyAdmin();
        $review = $this->writeUp($admin);

        $first = $this->addAdminPhoto($review, 'first.jpg');
        app(SetReviewPhotoSelection::class)->handle($review->refresh(), $admin, [$first->getKey()], [$first->getKey()]);
        app(SetReviewPhotoVisibility::class)->handle($review->refresh(), $admin, true);

        $this->assertSame(
            ['first.jpg'],
            $review->refresh()->publishablePhotos()->map(fn ($photo): string => $photo->media->file_name)->all(),
        );

        $second = $this->addAdminPhoto($review, 'second.jpg');
        app(SetReviewPhotoSelection::class)->handle($review->refresh(), $admin, [$second->getKey()], [$second->getKey()]);

        $this->assertSame(
            ['second.jpg'],
            $review->refresh()->publishablePhotos()->map(fn ($photo): string => $photo->media->file_name)->all(),
        );
    }

    /** A write-up's photographs are private until released, like every other. */
    public function test_an_unreleased_photograph_is_not_fetchable(): void
    {
        $admin = $this->journeyAdmin();
        $review = $this->writeUp($admin);
        $photo = $this->addAdminPhoto($review);

        app(SetReviewPhotoSelection::class)->handle($review->refresh(), $admin, [$photo->getKey()], [$photo->getKey()]);

        $this->get('/api/public/journey-review-photos/'.$photo->getKey())->assertNotFound();

        app(SetReviewPhotoVisibility::class)->handle($review->refresh(), $admin, true);

        $this->get('/api/public/journey-review-photos/'.$photo->getKey())->assertOk();
    }

    // ── The dashboard pages themselves ──────────────────────────────────

    public function test_the_moderator_writes_a_review_through_the_filament_form(): void
    {
        $journey = $this->publishedJourney();

        Livewire::actingAs($this->journeyAdmin(), 'admin')
            ->test(CreateJourneyReview::class)
            ->assertOk()
            ->fillForm([
                'journey_id' => $journey->getKey(),
                'display_name' => 'Nadia K.',
                'rating' => 4,
                'comment' => 'Phoned us afterwards to say the guide made the trip.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $review = JourneyReview::query()->where('display_name', 'Nadia K.')->firstOrFail();

        $this->assertTrue($review->isAdminAuthored());
        $this->assertNull($review->journey_booking_id);
        $this->assertSame(4, $review->rating);
        $this->assertSame(JourneyReviewStatus::Pending, $review->status);
    }

    public function test_the_form_refuses_a_review_with_no_journey(): void
    {
        Livewire::actingAs($this->journeyAdmin(), 'admin')
            ->test(CreateJourneyReview::class)
            ->fillForm(['display_name' => 'No Journey', 'rating' => 5])
            ->call('create')
            ->assertHasFormErrors(['journey_id']);
    }

    /** A customer's own words have no edit page, whatever URL is typed. */
    public function test_the_edit_page_refuses_a_customers_review(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->create(['journey_id' => $this->publishedJourney()->getKey()]);
        $this->postJson('/api/public/journey-reviews/'.$booking->review_token, [
            'rating' => 5,
            'comment' => 'These are my own words about the day.',
        ])->assertCreated();

        $review = $booking->review()->firstOrFail();

        Livewire::actingAs($this->journeyAdmin(), 'admin')
            ->test(EditJourneyReview::class, ['record' => $review->getRouteKey()])
            ->assertForbidden();
    }

    public function test_the_moderator_edits_a_review_the_company_wrote(): void
    {
        $review = $this->writeUp($this->journeyAdmin());

        Livewire::actingAs($this->journeyAdmin(), 'admin')
            ->test(EditJourneyReview::class, ['record' => $review->getRouteKey()])
            ->assertOk()
            ->fillForm(['comment' => 'Tightened up for the website.'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Tightened up for the website.', $review->refresh()->comment);
    }

    /** The two switches are two buttons, offered on their own merits. */
    public function test_the_view_page_offers_both_publication_decisions(): void
    {
        $admin = $this->journeyAdmin();
        $review = $this->writeUp($admin);
        $photo = $this->addAdminPhoto($review);
        app(SetReviewPhotoSelection::class)->handle($review->refresh(), $admin, [$photo->getKey()], [$photo->getKey()]);

        Livewire::actingAs($admin, 'admin')
            ->test(ViewJourneyReview::class, ['record' => $review->getRouteKey()])
            ->assertOk()
            ->assertActionVisible('publishReview')
            ->assertActionVisible('releaseReviewPhotos')
            // Already withheld, so only the opposite action is offered.
            ->assertActionHidden('withholdReviewPhotos');
    }

    // ── A customer's words stay theirs ──────────────────────────────────

    public function test_only_a_write_up_is_editable(): void
    {
        $admin = $this->journeyAdmin();
        $writeUp = $this->writeUp($admin);

        $booking = JourneyBooking::factory()->confirmed()->create(['journey_id' => $this->publishedJourney()->getKey()]);
        $this->postJson('/api/public/journey-reviews/'.$booking->review_token, [
            'rating' => 4,
            'comment' => 'Their own words.',
        ])->assertCreated();
        $customerReview = $booking->review()->firstOrFail();

        $this->assertTrue($admin->can('update', $writeUp));
        $this->assertFalse($admin->can('update', $customerReview));
    }
}
