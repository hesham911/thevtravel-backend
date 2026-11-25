<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->decimal('actual_egp_per_usd', 12, 4)->nullable();
            $table->timestamp('actual_costs_recorded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->dropColumn(['actual_egp_per_usd', 'actual_costs_recorded_at']);
        });
    }
};
