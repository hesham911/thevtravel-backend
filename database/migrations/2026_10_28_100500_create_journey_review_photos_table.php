<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which of a booking's photos belong to its review, and which of those the
 * company may actually show.
 *
 * The photos themselves are the booking's media (the `booking_photos`
 * collection on JourneyBooking); this table only says what was chosen and by
 * whom. Three facts are kept apart on purpose, because collapsing any two of
 * them is how private photographs of people end up on a public page:
 *
 *   selected_by_customer   the customer picked this photo as a favourite.
 *                          A preference, and evidence of what they chose —
 *                          never permission to publish it.
 *   selected_by_admin      a moderator added it to the review afterwards,
 *                          which is how a review submitted before the
 *                          photos were uploaded still ends up with photos.
 *   is_published           a moderator has approved this particular photo
 *                          for public display. Only these are ever served,
 *                          and only while the review itself is published
 *                          and the customer has consented to publication.
 *
 * A row is kept even after a moderator unpublishes it, so the customer's
 * original selection stays answerable later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journey_review_photos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('journey_review_id');
            $table->foreign('journey_review_id', 'jrp_review_foreign')
                ->references('id')
                ->on('journey_reviews')
                ->cascadeOnDelete();
            // The media row holding the photo. Restricted on delete: a photo
            // attached to a review is not removed from under it.
            $table->foreignId('media_id');
            $table->foreign('media_id', 'jrp_media_foreign')
                ->references('id')
                ->on('media')
                ->cascadeOnDelete();

            $table->boolean('selected_by_customer')->default(false);
            $table->boolean('selected_by_admin')->default(false);
            $table->boolean('is_published')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->foreignId('published_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['journey_review_id', 'media_id'], 'jrp_review_media_unique');
            $table->index(['journey_review_id', 'is_published'], 'jrp_review_published_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journey_review_photos');
    }
};
