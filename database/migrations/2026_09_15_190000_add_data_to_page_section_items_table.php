<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Structured, per-section extra content for a PageSectionItem row — mirrors
 * page_sections.data. The Home "Our Working Process" step needs a subtitle,
 * a bullet-list label and a list of bullet points on top of the generic
 * title/description/icon/link/image columns; rather than one column per new
 * field, those live as bilingual leaves inside this JSON blob (see
 * ContentSectionDefinition::$itemFields for which sections render them).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('page_section_items', function (Blueprint $table): void {
            $table->json('data')->nullable()->after('link');
        });
    }

    public function down(): void
    {
        Schema::table('page_section_items', function (Blueprint $table): void {
            $table->dropColumn('data');
        });
    }
};
