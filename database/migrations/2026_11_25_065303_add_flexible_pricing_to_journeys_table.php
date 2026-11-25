<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('journeys', function (Blueprint $table) {
            $table->json('expense_components')->nullable();
            $table->json('booking_options')->nullable();
            $table->boolean('option_required')->default(false);
            $table->json('activity_policy')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('journeys', function (Blueprint $table) {
            throw new RuntimeException('Forward-only: retain expense configuration and booking snapshot compatibility.');
        });
    }
};
