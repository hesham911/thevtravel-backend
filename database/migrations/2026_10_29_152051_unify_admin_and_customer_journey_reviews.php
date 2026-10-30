<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lets one table hold both kinds of review, and separates the two things an
 * administrator publishes.
 *
 * Until now a review could only come from a booking: `journey_booking_id`
 * was mandatory, so a review an administrator writes for a journey that
 * predates the system had nowhere to live. Making the column nullable is
 * what unifies the two — admin-written reviews are ordinary rows in the
 * same table, with the same moderation, rather than a second review system.
 *
 * `created_by_admin_id` records which kind a row is. It is deliberately not
 * inferred from a missing booking: a review may be written by an
 * administrator ON BEHALF of a real booking (a customer who phoned instead
 * of scanning), and that is still an admin-written review. Nothing derives
 * "verified" from it either — that is read from the booking's own execution
 * record and from nothing else.
 *
 * `photos_public` splits publication in two. The review's `status` decides
 * whether the words appear on the Reviews tab; this decides whether the
 * photographs appear in Traveler Moments. They were one decision before,
 * which meant hiding a comment also pulled the photographs and publishing a
 * photograph forced the comment out with it. Defaulting to false keeps the
 * safer half of that coupling: an existing published review shows its words
 * exactly as before and shows no photograph until somebody says so.
 *
 * Additive and non-destructive: three columns and one loosened constraint,
 * no row deleted, no value rewritten, and `down()` restores the shape it
 * found — refusing to run if a row has since been written that the old
 * NOT NULL could not hold.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journey_reviews', function (Blueprint $table): void {
            // A review written in the dashboard has no booking behind it.
            $table->foreignId('journey_booking_id')->nullable()->change();

            $table->foreignId('created_by_admin_id')
                ->nullable()
                ->after('journey_id')
                ->constrained('admins')
                ->nullOnDelete();

            // The Traveler Moments switch, independent of `status`.
            $table->boolean('photos_public')->default(false)->after('published_at');
            $table->timestamp('photos_public_at')->nullable()->after('photos_public');
        });

        // Reviews already showing photographs keep showing them: before this
        // migration "published with an approved photo and consent on file"
        // was exactly the Traveler Moments condition, so carrying that over
        // changes nothing a visitor currently sees.
        DB::table('journey_reviews')
            ->whereIn('id', fn ($query) => $query
                ->select('journey_review_id')
                ->from('journey_review_photos')
                ->where('is_published', true))
            ->where('status', 'published')
            ->whereNotNull('photo_publication_consent_at')
            ->update(['photos_public' => true, 'photos_public_at' => now()]);
    }

    public function down(): void
    {
        if (DB::table('journey_reviews')->whereNull('journey_booking_id')->exists()) {
            throw new RuntimeException(
                'Cannot revert: reviews exist that have no booking, which the old schema cannot store. '
                .'Decide what should happen to them before rolling back.'
            );
        }

        Schema::table('journey_reviews', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('created_by_admin_id');
            $table->dropColumn(['photos_public', 'photos_public_at']);
            $table->foreignId('journey_booking_id')->nullable(false)->change();
        });
    }
};
