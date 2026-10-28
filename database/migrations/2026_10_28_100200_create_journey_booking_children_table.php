<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per child on a journey booking, because each child is priced on
 * their own age rather than counted into a band.
 *
 * No name, no passport, no document: the booking asks for an age and nothing
 * more about a child, and there is nowhere here to put anything else.
 *
 * What "age" means is recorded alongside it, which matters because the price
 * depends on the age on the journey date, not on the day the form was sent:
 *
 *   age_source = date_of_birth  a birth date was given and the age was
 *                               computed for the travel date exactly.
 *   age_source = stated         only an age was given. It is taken as the
 *                               child's age on the travel date — the API
 *                               says so in as many words — and recorded as
 *                               stated so nobody later mistakes it for a
 *                               figure the system derived.
 *
 * `age_band` and `price_amount` are the snapshot of what this child was
 * quoted. They are written once with the booking's original quote and are
 * never recalculated; a re-quote after an administrator moves the travel
 * date produces new figures on the booking, not new figures here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journey_booking_children', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('journey_booking_id');
            $table->foreign('journey_booking_id', 'jbc_booking_foreign')
                ->references('id')
                ->on('journey_bookings')
                ->cascadeOnDelete();
            $table->unsignedTinyInteger('age');
            $table->date('date_of_birth')->nullable();
            $table->string('age_source', 16);
            $table->string('age_band', 16);
            // Null when the journey carries no price at all; never 0.00,
            // which would read as "this child travels free".
            $table->decimal('price_amount', 10, 2)->nullable();
            $table->unsignedTinyInteger('position')->default(0);
            $table->timestamps();

            $table->index(['journey_booking_id', 'position'], 'jbc_booking_position_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journey_booking_children');
    }
};
