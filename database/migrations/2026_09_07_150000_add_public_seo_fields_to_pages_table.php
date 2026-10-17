<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the per-page crawler-facing SEO surface: where a page lives on the
 * public site, what canonical URL it claims, and whether it may be indexed
 * or listed in the sitemap.
 *
 * `public_path` is a translatable JSON column read through Spatie
 * HasTranslations — the same convention meta_title/meta_description already
 * use — because the same page has a different path per locale
 * (e.g. {"en": "/en/about-us", "ar": "/ar/about-us"}).
 *
 * The two booleans default to true so every existing row keeps the
 * permissive behaviour a site has before anyone configures SEO: nothing is
 * hidden from search engines by the mere act of migrating.
 *
 * Purely additive. No existing column is altered, no row is written to, and
 * down() drops only what up() added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pages', function (Blueprint $table) {
            $table->json('public_path')->nullable()->after('meta_description');
            $table->string('canonical_url')->nullable()->after('public_path');
            $table->boolean('is_indexable')->default(true)->after('canonical_url');
            $table->boolean('include_in_sitemap')->default(true)->after('is_indexable');
        });
    }

    public function down(): void
    {
        Schema::table('pages', function (Blueprint $table) {
            $table->dropColumn(['public_path', 'canonical_url', 'is_indexable', 'include_in_sitemap']);
        });
    }
};
