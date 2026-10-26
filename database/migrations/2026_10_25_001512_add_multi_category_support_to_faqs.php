<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A question may belong to several categories.
 *
 * The published FAQ page filters its questions by category chips, and some
 * questions legitimately answer more than one of them — "What's included in
 * the price?" belongs under both Journeys and During Your Trip. A single
 * `faq_category_id` could only ever put such a question under one chip, so
 * the relationship becomes a pivot and the column goes: one place that says
 * which categories a question belongs to, rather than a column and a pivot
 * that can disagree.
 *
 * Existing assignments are carried over before the column is dropped, so no
 * question loses its category.
 *
 * `icon` on a category is the slug of the mark its chip draws
 * (vtravel-design/components/AppIcon.vue), the same shared vocabulary the
 * journey catalogue's interests already use.
 *
 * `slug` on a question is its stable name: what the import matches a
 * question on, so re-running it never duplicates or overwrites one, and what
 * the page's accordion uses as the anchor a link can point at. It is
 * nullable because a question written in the dashboard needs no import key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faq_categories', function (Blueprint $table) {
            $table->string('icon')->nullable()->after('slug');
        });

        Schema::table('faqs', function (Blueprint $table) {
            $table->string('slug')->nullable()->unique()->after('id');
        });

        Schema::create('faq_faq_category', function (Blueprint $table) {
            $table->id();
            $table->foreignId('faq_id')->constrained('faqs')->cascadeOnDelete();
            $table->foreignId('faq_category_id')->constrained('faq_categories')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['faq_id', 'faq_category_id']);
        });

        DB::table('faqs')
            ->whereNotNull('faq_category_id')
            ->orderBy('id')
            ->each(function (object $faq): void {
                DB::table('faq_faq_category')->insertOrIgnore([
                    'faq_id' => $faq->id,
                    'faq_category_id' => $faq->faq_category_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });

        Schema::table('faqs', function (Blueprint $table) {
            $table->dropForeign(['faq_category_id']);
            $table->dropColumn('faq_category_id');
        });
    }

    public function down(): void
    {
        Schema::table('faqs', function (Blueprint $table) {
            $table->foreignId('faq_category_id')->nullable()->after('id')->constrained('faq_categories')->nullOnDelete();
        });

        // Back to one category per question: the lowest-numbered assignment
        // wins, which is the one the pivot received first.
        DB::table('faq_faq_category')
            ->orderBy('id')
            ->each(function (object $row): void {
                DB::table('faqs')
                    ->where('id', $row->faq_id)
                    ->whereNull('faq_category_id')
                    ->update(['faq_category_id' => $row->faq_category_id]);
            });

        Schema::dropIfExists('faq_faq_category');

        Schema::table('faqs', function (Blueprint $table) {
            $table->dropColumn('slug');
        });

        Schema::table('faq_categories', function (Blueprint $table) {
            $table->dropColumn('icon');
        });
    }
};
