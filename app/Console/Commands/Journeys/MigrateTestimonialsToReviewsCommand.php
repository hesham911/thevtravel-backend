<?php

namespace App\Console\Commands\Journeys;

use App\Enums\Journeys\JourneyReviewStatus;
use App\Models\Admin;
use App\Models\Journey;
use App\Models\JourneyReview;
use App\Models\Testimonial;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Brings the retired Testimonials across into Journey Reviews.
 *
 * Testimonials were site-wide: a name, a rating and a quote, belonging to
 * the company rather than to any one trip. Journey reviews belong to a
 * journey — that is what the Reviews tab is keyed on — so the journey
 * cannot be derived from the old record and has to be named here. Nothing
 * is guessed.
 *
 * What is carried over, and what is deliberately not:
 *
 *   the words and the rating   carried, with every language the testimonial
 *                              had. They become an admin-authored review,
 *                              which is what they always were: the company
 *                              publishing a quote, not a customer filling in
 *                              their own review page.
 *   the author's role          carried into the moderation notes rather than
 *                              invented as a field. A review has no such
 *                              column and adding one for three rows would be
 *                              the wrong trade.
 *   the avatar                 NOT carried. It is a portrait of the person,
 *                              and the only place a review shows photographs
 *                              is the Traveler Moments collage — which is
 *                              for pictures of the journey. A head-and-
 *                              shoulders photograph in that grid would look
 *                              like a mistake, because it would be one.
 *   verified                   never. These stand on no booking, so they are
 *                              not evidence that a journey ran.
 *
 * Nothing is deleted and nothing is published: the testimonial rows stay
 * exactly as they are, and the reviews land pending so somebody reads them
 * before they reach the site. Re-running skips anything already brought
 * across, so it is safe to run twice.
 */
class MigrateTestimonialsToReviewsCommand extends Command
{
    protected $signature = 'journeys:migrate-testimonials
                            {--journey= : Slug of the journey the reviews belong to}
                            {--status=pending : Status the migrated reviews are created with}
                            {--dry-run : Report what would happen and write nothing}';

    protected $description = 'Carry the retired Testimonials across into Journey Reviews';

    /** Written into the review so a second run recognises its own work. */
    private const SOURCE_NOTE = 'Migrated from testimonial #';

    public function handle(): int
    {
        $slug = (string) $this->option('journey');

        if ($slug === '') {
            $this->error('A journey is required: a review belongs to one and it cannot be guessed from a testimonial.');
            $this->line('  php artisan journeys:migrate-testimonials --journey=<slug>');

            return self::FAILURE;
        }

        $journey = Journey::query()->where('slug', $slug)->first();

        if ($journey === null) {
            $this->error("No journey with the slug `{$slug}`.");

            return self::FAILURE;
        }

        $status = JourneyReviewStatus::tryFrom((string) $this->option('status'));

        if ($status === null) {
            $this->error('Unknown status. One of: '.implode(', ', array_column(JourneyReviewStatus::cases(), 'value')));

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $admin = $this->attributedAdmin();

        // Authorship is what `created_by_admin_id` records, and a null one
        // reads as "the customer wrote this" everywhere in the application:
        // the review would be mislabelled in the dashboard and locked
        // against editing by the policy. Better to stop than to produce one
        // — though a dry run writes nothing and so needs nobody to blame.
        if ($admin === null && ! $dryRun) {
            $this->error('No administrator to attribute the migrated reviews to; they would be indistinguishable from customers\' own.');

            return self::FAILURE;
        }

        $testimonials = Testimonial::query()->orderBy('sort_order')->orderBy('id')->get();

        if ($testimonials->isEmpty()) {
            $this->info('No testimonials to migrate.');

            return self::SUCCESS;
        }

        $migrated = 0;
        $skipped = 0;

        foreach ($testimonials as $testimonial) {
            if ($this->alreadyMigrated($testimonial)) {
                $this->line("  skipped  #{$testimonial->id} {$testimonial->author_name} — already migrated");
                $skipped++;

                continue;
            }

            if ($dryRun || $admin === null) {
                $this->line("  would migrate  #{$testimonial->id} {$testimonial->author_name} → {$journey->slug} ({$status->value})");
                $migrated++;

                continue;
            }

            $this->migrate($testimonial, $journey, $admin, $status);
            $this->line("  migrated  #{$testimonial->id} {$testimonial->author_name} → {$journey->slug} ({$status->value})");
            $migrated++;
        }

        $this->newLine();
        $this->info(($dryRun ? 'Would migrate ' : 'Migrated ').$migrated.', skipped '.$skipped.'.');
        $this->line('The testimonial rows themselves are untouched, and their avatars were not carried over.');

        return self::SUCCESS;
    }

    private function alreadyMigrated(Testimonial $testimonial): bool
    {
        return JourneyReview::query()
            ->where('moderation_notes', 'like', '%'.self::SOURCE_NOTE.$testimonial->getKey().'%')
            ->exists();
    }

    private function migrate(Testimonial $testimonial, Journey $journey, Admin $admin, JourneyReviewStatus $status): void
    {
        DB::transaction(function () use ($testimonial, $journey, $admin, $status): void {
            $review = new JourneyReview([
                'journey_id' => $journey->getKey(),
                // No booking: a testimonial stands on none, so the review
                // never reports itself as a verified journey.
                'journey_booking_id' => null,
                'created_by_admin_id' => $admin->getKey(),
                'rating' => max(1, min(5, (int) $testimonial->rating)),
                'comment' => $this->localisedComment($testimonial),
                'submitted_at' => $testimonial->created_at ?? now(),
                'submitted_locale' => config('app.locale'),
                'display_name' => mb_substr($testimonial->author_name, 0, 64),
            ]);

            $review->forceFill([
                'status' => $status,
                'published_at' => $status === JourneyReviewStatus::Published ? now() : null,
                'moderated_at' => now(),
                'moderated_by_admin_id' => $admin->getKey(),
                'moderation_notes' => $this->note($testimonial),
            ])->save();

            activity('journeys')
                ->performedOn($review)
                ->causedBy($admin)
                ->withProperties([
                    'journey_id' => $journey->getKey(),
                    'testimonial_id' => $testimonial->getKey(),
                    'status' => $status->value,
                    'authored_by' => 'admin',
                    'is_verified' => false,
                ])
                ->log('journey_review.migrated_from_testimonial');
        });
    }

    /**
     * The quote in the application's own locale, falling back to whatever
     * language the testimonial actually has. A review's comment is one
     * string, not a translated field, so the others are recorded in the note
     * rather than silently dropped.
     */
    private function localisedComment(Testimonial $testimonial): ?string
    {
        foreach ([config('app.locale'), 'en', 'ar'] as $locale) {
            $value = $testimonial->getTranslation('review', $locale, false);

            if (filled($value)) {
                return $value;
            }
        }

        return null;
    }

    private function note(Testimonial $testimonial): string
    {
        $parts = [self::SOURCE_NOTE.$testimonial->getKey()];

        $role = $testimonial->getTranslation('author_role', 'en', false);

        if (filled($role)) {
            $parts[] = 'Author role: '.$role;
        }

        // Every language the quote had, so nothing is lost by the move even
        // though the review itself holds one string.
        foreach (['en', 'ar'] as $locale) {
            $value = $testimonial->getTranslation('review', $locale, false);

            if (filled($value)) {
                $parts[] = strtoupper($locale).': '.$value;
            }
        }

        return implode("\n", $parts);
    }

    /** Whoever the migrated reviews are attributed to; null on an installation with no administrators at all. */
    private function attributedAdmin(): ?Admin
    {
        return Admin::query()->orderBy('id')->first();
    }
}
