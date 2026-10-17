<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `team_members.name` becomes a spatie/translatable {"en","ar"} column like
 * `role`. A plain string left in a translatable column reads back as empty,
 * so every existing name is wrapped as {"en": "<name>"} before the column
 * type changes — no team member loses their name on deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Widen first: a wrapped 255-char name no longer fits a VARCHAR(255),
        // and MySQL refuses a JSON column while any row holds non-JSON text.
        Schema::table('team_members', function (Blueprint $table) {
            $table->text('name')->nullable()->change();
        });

        DB::table('team_members')
            ->select(['id', 'name'])
            ->orderBy('id')
            ->each(function (object $member): void {
                $decoded = json_decode((string) $member->name, true);

                if (is_array($decoded)) {
                    return;
                }

                DB::table('team_members')
                    ->where('id', $member->id)
                    ->update(['name' => json_encode(['en' => $member->name], JSON_UNESCAPED_UNICODE)]);
            });

        Schema::table('team_members', function (Blueprint $table) {
            $table->json('name')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('team_members', function (Blueprint $table) {
            $table->text('name')->nullable()->change();
        });

        DB::table('team_members')
            ->select(['id', 'name'])
            ->orderBy('id')
            ->each(function (object $member): void {
                $decoded = json_decode((string) $member->name, true);

                if (! is_array($decoded)) {
                    return;
                }

                DB::table('team_members')
                    ->where('id', $member->id)
                    ->update(['name' => $decoded['en'] ?? $decoded['ar'] ?? '']);
            });

        Schema::table('team_members', function (Blueprint $table) {
            $table->string('name')->change();
        });
    }
};
