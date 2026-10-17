<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional per-posting SEO overrides for GET /api/jobs/{slug}. A JobPosting
 * is a business record, not a CMS Page, so its SEO lives on its own row
 * rather than in a Page per job. Both columns follow the project's
 * translatable-SEO convention (blogs/pages.meta_title/meta_description):
 * nullable JSON read through Spatie HasTranslations.
 *
 * Blank is the expected state — JobDetailResource falls back to the job
 * title and a trimmed description — so no row is written to here.
 * Purely additive; down() drops only what up() added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_postings', function (Blueprint $table) {
            $table->json('meta_title')->nullable()->after('preferred_qualifications');
            $table->json('meta_description')->nullable()->after('meta_title');
        });
    }

    public function down(): void
    {
        Schema::table('job_postings', function (Blueprint $table) {
            $table->dropColumn(['meta_title', 'meta_description']);
        });
    }
};
