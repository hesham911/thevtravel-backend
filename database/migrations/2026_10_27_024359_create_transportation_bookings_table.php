<?php

use App\Enums\Transportation\TransportationBookingStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transportation (transfer) bookings: a guest asks for a car, the dispatcher
 * reviews it, agrees a price, assigns a driver and later marks the trip done.
 *
 * Three deliberate separations run through this table.
 *
 * 1. Guest-supplied vs administrative. Everything the public endpoint may
 *    write is a customer_* or trip field; price, status, driver, notes and
 *    the lifecycle timestamps are only ever written by a domain action in
 *    App\Actions\Transportation.
 *
 * 2. Lifecycle vs money. The status column says where the trip is
 *    operationally and nothing else. It is NOT a payment state: a completed
 *    booking is not evidence that the customer paid or that the driver handed
 *    cash over. Phase 2's collections and monthly settlements get their own
 *    tables and their own status, so nothing here has to be reinterpreted.
 *
 * 3. Current vs settled driver. `driver_id` is who is expected to drive and
 *    may change until the trip is completed; `completed_driver_id` is frozen
 *    at completion and is the driver a settlement must pay. The two
 *    commission columns are the matching snapshot: they stay null in this
 *    phase, and Phase 2 writes the percentage that applied at completion
 *    rather than reading a mutable global rate afterwards.
 *
 * What this table does and does not contribute to a settlement
 * -----------------------------------------------------------
 * A monthly settlement is NOT "commissions earned minus cash handed over".
 * Those two figures sit on opposite sides of the account and subtracting one
 * from the other conflates them. The money moves in this operation like
 * this: the customer pays the DRIVER before the trip, the office records
 * that collection, and the driver hands the cash over during the month —
 * so the driver is holding the company's money while the company owes the
 * driver a commission. They are two separate running balances:
 *
 *   company receivable from driver
 *       = recorded customer collections
 *       − cash handovers
 *       − settlement offsets applied to company receivables
 *
 *   driver payable
 *       = earned driver commissions
 *       − commission payments
 *       − settlement offsets applied to driver payables
 *
 *   net settlement = company receivable − driver payable
 *       (positive: the driver owes the company;
 *        negative: the company owes the driver)
 *
 * An offset reduces BOTH balances, exactly once each — which is why it is
 * subtracted on both lines and why it has to be recorded as its own entry
 * rather than inferred from the difference.
 *
 * All five quantities except the commission are Phase 2 records with tables
 * of their own, and none of them belongs on a booking: a collection is not
 * a property of the trip, and one handover covers many trips. The only
 * thing this table owes a settlement is the per-trip commission snapshot
 * above, together with `completed_driver_id` to say whose it is. Nothing
 * here may be read as evidence that a customer paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transportation_bookings', function (Blueprint $table): void {
            $table->id();
            // Quoted to the guest in the API acknowledgement and used by the
            // dispatcher on the phone. Opaque and random: it must not leak a
            // row id or a booking volume.
            $table->string('reference', 24)->unique();
            $table->string('status', 32)->default(TransportationBookingStatus::Pending->value);

            // ── Customer (guest supplied) ────────────────────────────────
            $table->string('customer_full_name');
            // The calling code and the national number are kept as entered so
            // the dashboard can show them back the way the guest typed them;
            // customer_phone_e164 is the normalized form everything else
            // uses — search, and the WhatsApp contact link.
            $table->string('customer_phone_country_code', 8);
            $table->string('customer_phone_number', 24);
            $table->string('customer_phone_e164', 32);
            $table->string('customer_email')->nullable();
            $table->text('customer_notes')->nullable();

            // ── Trip (guest supplied) ───────────────────────────────────
            $table->string('pickup_location', 500);
            $table->string('dropoff_location', 500);
            $table->text('address_details')->nullable();
            $table->dateTime('pickup_at');
            $table->string('trip_type', 16);
            $table->dateTime('return_at')->nullable();
            // Null on a return trip means "back to where we picked up" — the
            // default is resolved on read (see TransportationBooking) rather
            // than copied in, so editing the pickup keeps them consistent.
            $table->string('return_dropoff_location', 500)->nullable();
            $table->boolean('driver_waiting_requested')->default(false);
            $table->unsignedSmallInteger('estimated_waiting_minutes')->nullable();
            $table->unsignedTinyInteger('adults_count');
            $table->unsignedTinyInteger('children_count')->default(0);
            $table->unsignedTinyInteger('infants_count')->default(0);
            $table->unsignedTinyInteger('luggage_count')->nullable();

            // ── Administrative ──────────────────────────────────────────
            // The agreed fare. Always USD: the column records the currency
            // explicitly so a later multi-currency decision cannot
            // retroactively reinterpret stored amounts. No price is ever
            // calculated here — an operator types what was agreed.
            $table->decimal('confirmed_price_usd', 10, 2)->nullable();
            $table->char('price_currency', 3)->default('USD');
            $table->foreignId('driver_id')->nullable()->constrained('drivers')->nullOnDelete();
            $table->text('admin_notes')->nullable();

            // ── Lifecycle trail ────────────────────────────────────────
            $table->timestamp('in_review_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->foreignId('reviewed_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('confirmed_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('completed_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('cancelled_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();

            // ── Financial snapshot (Phase 2 fills these) ────────────────
            // Written once, at completion, and never recomputed: a settlement
            // run months later must reproduce exactly what the driver was
            // owed for this trip, which a global percentage that has since
            // changed could not.
            $table->foreignId('completed_driver_id')->nullable()->constrained('drivers')->nullOnDelete();
            $table->decimal('driver_commission_percentage', 5, 2)->nullable();
            $table->decimal('driver_commission_amount_usd', 10, 2)->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index('status');
            $table->index('pickup_at');
            $table->index(['status', 'pickup_at']);
            $table->index(['driver_id', 'pickup_at']);
            $table->index('customer_phone_e164');
            $table->index('completed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transportation_bookings');
    }
};
