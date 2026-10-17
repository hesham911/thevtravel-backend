<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Restores page-level SEO and publication metadata that Phase 3H dropped.
 *
 * Phase 3H moved meta_title/meta_description into the `content` section's
 * `data` blob, which works for the static pages that own such a section
 * (privacy-policy, terms-and-conditions, contact-us) but leaves the
 * section-driven pages (home, about-us, services) with no page-level SEO
 * source at all — GET /api/public/pages/home could only ever answer null.
 *
 * Column types follow the existing project convention for translatable SEO
 * fields (see blogs.meta_title/meta_description): nullable JSON read through
 * Spatie HasTranslations. `published_at` mirrors blogs.published_at.
 *
 * Purely additive: every column is nullable, no existing row is written to,
 * and down() drops only what up() added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pages', function (Blueprint $table) {
            $table->json('meta_title')->nullable()->after('label');
            $table->json('meta_description')->nullable()->after('meta_title');
            $table->timestamp('published_at')->nullable()->after('status');

            $table->index('published_at');
        });
    }

    public function down(): void
    {
        Schema::table('pages', function (Blueprint $table) {
            $table->dropIndex(['published_at']);
            $table->dropColumn(['meta_title', 'meta_description', 'published_at']);
        });
    }
};
