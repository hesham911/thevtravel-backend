<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persists an admin's preferred panel locale so the choice survives logging
 * out, session expiry and moving to another device — the switcher alone only
 * ever held it for the life of one session.
 *
 * Additive and idempotent: the column carries the same default the admin panel
 * already falls back to, so every existing row keeps behaving exactly as it did
 * before without any backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admins', function (Blueprint $table) {
            if (! Schema::hasColumn('admins', 'locale')) {
                $table->string('locale', 5)->default('ar')->after('last_name');
            }
        });
    }

    public function down(): void
    {
        Schema::table('admins', function (Blueprint $table) {
            if (Schema::hasColumn('admins', 'locale')) {
                $table->dropColumn('locale');
            }
        });
    }
};
