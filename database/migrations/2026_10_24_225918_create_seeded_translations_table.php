<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A ledger of the translations a content import has already written.
 *
 * Without it an import cannot tell a translation an administrator
 * deliberately cleared from one that was never written: spatie's
 * setTranslation() drops the key entirely on an empty value, so both read
 * as a gap and the next run fills the cleared field back in.
 *
 * One row per subject + attribute + locale the import has had its turn at.
 * The rule becomes "write a language once, the first time", instead of
 * "write a language whenever it looks missing" — so clearing an optional
 * field is a decision that sticks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seeded_translations', function (Blueprint $table): void {
            $table->id();
            // Morph columns rather than a per-model table: journeys, their
            // content rows, gallery photos, destinations, interests and page
            // section items are all imported the same way.
            $table->string('subject_type');
            $table->unsignedBigInteger('subject_id');
            $table->string('attribute', 64);
            $table->string('locale', 8);
            $table->timestamps();

            $table->unique(['subject_type', 'subject_id', 'attribute', 'locale'], 'seeded_translations_unique');
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seeded_translations');
    }
};
