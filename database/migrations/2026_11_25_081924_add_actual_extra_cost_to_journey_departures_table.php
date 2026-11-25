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
        Schema::table('journey_departures', function (Blueprint $table) {
            $table->decimal('actual_extra_cost_egp', 12, 2)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('journey_departures', function (Blueprint $table) {
            throw new RuntimeException('Forward-only: retain recorded operational expenses.');
        });
    }
};
