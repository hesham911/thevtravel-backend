<?php

use App\Enums\ContentStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Journey catalogue: the journeys the public site lists on /journeys,
 * details at /journeys/{slug} and features on the home page, plus the two
 * small lookups its catalogue filters are built from.
 *
 * Translatable text lives in JSON columns ({"en": …, "fr": …}) read through
 * spatie/laravel-translatable, exactly as pages, blogs and testimonials
 * already store theirs. Everything shared across languages — prices, ids,
 * ordering, icon slugs, media, status, relations — is stored once as an
 * ordinary column.
 *
 * Booking requests, transfers, payments and reviews are deliberately not
 * modelled here: they are separate modules, and a journey carries no
 * rating or review counter of its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('destinations', function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->unique();
            $table->json('name');
            // The home page's "Popular destinations" cards: which destinations
            // appear there and in what order. A destination has no landing
            // page of its own — the card links to /journeys filtered by it.
            $table->json('image_alt')->nullable();
            $table->boolean('is_featured_on_home')->default(false);
            $table->unsignedInteger('home_sort_order')->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('status')->default(ContentStatus::Published->value);
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'sort_order']);
            $table->index(['is_featured_on_home', 'home_sort_order']);
        });

        Schema::create('interests', function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->unique();
            $table->json('name');
            // One of the frontend's own AppIcon slugs (landmark, sailboat,
            // mountain, snorkel, relax, people) — the filter chips render it.
            $table->string('icon', 64)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('status')->default(ContentStatus::Published->value);
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'sort_order']);
        });

        Schema::create('journeys', function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->unique();
            $table->foreignId('destination_id')->nullable()->constrained('destinations')->nullOnDelete();
            $table->foreignId('interest_id')->nullable()->constrained('interests')->nullOnDelete();

            // ── Shared, stored once ──────────────────────────────────────
            // The country the journey takes place in, as ISO 3166-1 alpha-2.
            // The booking dialog opens on it; it is not a price or a currency.
            $table->char('country_code', 2)->nullable();
            // One base adult price. The age bands that derive a child's or an
            // infant's price from it are policy, not data — see AgeBandPricing.
            $table->decimal('base_adult_price', 10, 2)->nullable();
            $table->char('currency', 3)->default('USD');
            // ISO 639-1 codes of the languages a guide leads this journey in.
            // Deliberately separate from the website's content languages: a
            // journey may be guided in a language the site is not served in.
            $table->json('guide_languages')->nullable();
            // Free-form chips under the card's description, as an ordered list
            // of {locale: value} maps. Not a taxonomy: nothing filters on them.
            $table->json('tags')->nullable();
            // CSS object-position for the cover image ("center", "50% 30%").
            $table->string('image_position', 50)->nullable();
            // An optional video beside the itinerary. The poster is a media
            // collection; only an http(s) URL makes the frontend render a
            // video card at all.
            $table->string('itinerary_video_url', 2048)->nullable();
            $table->boolean('is_featured')->default(false);
            $table->unsignedInteger('featured_sort_order')->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('status')->default(ContentStatus::Draft->value);
            $table->timestamp('published_at')->nullable();

            // ── Translatable ─────────────────────────────────────────────
            $table->json('title');
            $table->json('short_description')->nullable();
            // "Luxor, Egypt" — the line under the detail title, which may be
            // more specific than the destination the catalogue filters on.
            $table->json('location_label')->nullable();
            $table->json('duration_label')->nullable();
            // "Private for you and your companions".
            $table->json('group_label')->nullable();
            $table->json('badge')->nullable();
            $table->json('image_alt')->nullable();
            $table->json('overview')->nullable();
            $table->json('itinerary_heading')->nullable();
            $table->json('itinerary_intro')->nullable();
            $table->json('itinerary_media_title')->nullable();
            $table->json('included_heading')->nullable();
            $table->json('included_intro')->nullable();
            $table->json('gallery_intro')->nullable();
            $table->json('good_to_know_heading')->nullable();
            $table->json('good_to_know_intro')->nullable();

            // ── SEO, matching the pages table's own fields ───────────────
            $table->json('meta_title')->nullable();
            $table->json('meta_description')->nullable();
            $table->string('canonical_url', 2048)->nullable();
            $table->boolean('is_indexable')->default(true);
            $table->boolean('include_in_sitemap')->default(true);

            $table->foreignId('created_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'sort_order']);
            $table->index(['status', 'base_adult_price']);
            $table->index(['status', 'is_featured', 'featured_sort_order'], 'journeys_featured_index');
            $table->index(['destination_id', 'status']);
            $table->index(['interest_id', 'status']);
        });

        // The four ordered card lists a journey detail page renders. One table
        // because every one of them is the same shape — an icon, a title and a
        // line of text in display order — with the itinerary adding a time
        // label. `group` says which list a row belongs to.
        Schema::create('journey_content_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('journey_id')->constrained('journeys')->cascadeOnDelete();
            $table->string('group', 32);
            $table->string('icon', 64)->nullable();
            // "07:00" — the itinerary stop's time, shown verbatim.
            $table->string('time_label', 32)->nullable();
            $table->json('title')->nullable();
            $table->json('description')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['journey_id', 'group', 'sort_order'], 'journey_content_items_group_index');
        });

        // One row per official gallery photo: its own single-file media
        // collection plus its own translated alt text, so reordering or
        // removing one photo never touches another's upload.
        Schema::create('journey_gallery_images', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('journey_id')->constrained('journeys')->cascadeOnDelete();
            $table->json('alt')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['journey_id', 'sort_order']);
        });

        // "You might also like": an ordered list of other journeys, chosen per
        // journey. Self-referencing and one-directional — A pointing at B does
        // not make B point back at A.
        Schema::create('journey_related', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('journey_id')->constrained('journeys')->cascadeOnDelete();
            $table->foreignId('related_journey_id')->constrained('journeys')->cascadeOnDelete();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['journey_id', 'related_journey_id'], 'journey_related_unique');
            $table->index(['journey_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journey_related');
        Schema::dropIfExists('journey_gallery_images');
        Schema::dropIfExists('journey_content_items');
        Schema::dropIfExists('journeys');
        Schema::dropIfExists('interests');
        Schema::dropIfExists('destinations');
    }
};
