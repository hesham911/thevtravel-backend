<?php

use App\Enums\Journeys\JourneyReviewStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a customer wrote about the journey they took.
 *
 * One review per booking, enforced by the unique index rather than by a
 * check in the action: a customer who submits the form twice, or whose
 * phone retries the request, must not end up with two reviews.
 *
 * The customer's own words and rating are written once and never edited by
 * anybody. Moderation changes `status` and the public photo selection; it
 * does not touch `rating`, `comment` or `submitted_at`, which is why those
 * are separated from every moderation column below.
 *
 * `journey_id` is copied from the booking at submission so the public
 * reviews query for a journey does not have to join through bookings, and
 * so a review stays attached to the journey it was actually written about.
 *
 * Verified is NOT a column here. It is a fact about the booking — whether
 * the journey was actually performed — and is answered by looking at the
 * booking (see JourneyReview::isVerified). Storing it beside a moderation
 * status is exactly how an approval ends up asserting a journey that never
 * ran.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journey_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('journey_booking_id')->unique('jr_booking_unique');
            $table->foreign('journey_booking_id', 'jr_booking_foreign')
                ->references('id')
                ->on('journey_bookings')
                ->restrictOnDelete();
            $table->foreignId('journey_id');
            $table->foreign('journey_id', 'jr_journey_foreign')
                ->references('id')
                ->on('journeys')
                ->restrictOnDelete();

            // ── The customer's own content. Never edited after submission ──
            $table->unsignedTinyInteger('rating');
            $table->text('comment')->nullable();
            $table->timestamp('submitted_at');
            // The locale the review was written in, so a moderator reading
            // it knows, and so a future translation has somewhere to start.
            $table->string('submitted_locale', 8)->nullable();
            // How the customer is shown publicly: a first name and an
            // initial, derived once at submission from the booking's own
            // name. The full name stays on the booking and is never served.
            $table->string('display_name', 64);
            // The customer agreeing that the photos they chose may be shown
            // publicly. Null means they never agreed, and no photo of theirs
            // may be published, whatever a moderator selects.
            $table->timestamp('photo_publication_consent_at')->nullable();

            // ── Moderation ─────────────────────────────────────────────
            $table->string('status', 16)->default(JourneyReviewStatus::Pending->value);
            $table->timestamp('published_at')->nullable();
            $table->timestamp('moderated_at')->nullable();
            $table->foreignId('moderated_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            // Why it was hidden or rejected — for the team, never served.
            $table->text('moderation_notes')->nullable();

            $table->timestamps();

            $table->index(['journey_id', 'status']);
            $table->index(['status', 'published_at']);
            $table->index('submitted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journey_reviews');
    }
};
