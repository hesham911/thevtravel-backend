<?php

use App\Enums\Journeys\JourneyBookingStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Journey bookings: a guest asks for a journey on a date, an administrator
 * talks it through on WhatsApp, agrees a price, assigns a driver and a tour
 * guide, confirms it, and later records what actually happened.
 *
 * The separations that run through transportation_bookings run through this
 * table too, and one more besides.
 *
 * 1. Guest-supplied vs administrative. Everything the public endpoint may
 *    write is a customer_* or travel field. Price, status, assignments,
 *    notes, the review token and every lifecycle timestamp are written only
 *    by a domain action in App\Actions\Journeys.
 *
 * 2. Lifecycle vs money. `status` says where the journey is operationally.
 *    It is not a payment state. Four independent facts are tracked, and no
 *    one of them may be inferred from another:
 *
 *      status                  did the journey happen
 *      customer collection     did the driver take the customer's cash
 *                              (its own table, journey_customer_collections)
 *      tour_guide_paid_at      did the company pay the guide
 *      driver settlement       has the driver been squared up
 *                              (the shared driver ledger)
 *
 * 3. Current vs settled driver. `driver_id` is who is expected to drive and
 *    may change until completion; `completed_driver_id` is frozen at
 *    completion and is the driver the settlement owes. The compensation
 *    snapshot beside it is frozen at the same moment, so a later change to
 *    the agreement cannot rewrite what was earned.
 *
 * 4. Quoted vs agreed price. `original_*` is the backend's own calculation
 *    at the moment the request arrived, kept immutable for ever. `final_*`
 *    is what the two sides agreed. An administrator may move the second one
 *    before confirmation, and only with a reason, which is recorded here
 *    together with who did it and when. The difference is derived from the
 *    two, never stored as a third editable number.
 *
 * Currency
 * --------
 * USD, always — the same single currency the transportation module books,
 * collects and settles in. The column records what the amounts beside it
 * are so a stored figure says what it is; it is not a choice. Nothing in
 * this application converts between currencies, holds an exchange rate, or
 * segregates a settlement by currency, and the customer price, the guide's
 * fee and the driver's compensation are therefore always directly
 * comparable.
 *
 * What this table contributes to a driver's settlement is exactly the
 * compensation snapshot and `completed_driver_id`, the same way a
 * transportation booking does. The cash the customer handed over is not a
 * property of the booking and has its own table; the cash the driver later
 * hands to the company is not either, and already has one — the shared
 * driver_cash_handovers. There is one driver ledger, and this is a second
 * source feeding it, not a second system.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journey_bookings', function (Blueprint $table): void {
            $table->id();
            // Quoted back to the guest and used on WhatsApp. Opaque and
            // random: it must not leak a row id or a booking volume.
            $table->string('reference', 24)->unique();
            $table->string('status', 32)->default(JourneyBookingStatus::Pending->value);
            // 'public' (a guest submitted it) or 'admin' (an administrator
            // entered it for someone). Both paths run through the same
            // action, the same pricing and the same validation; this only
            // records where the request came from.
            $table->string('source', 16);

            $table->foreignId('journey_id');
            $table->foreign('journey_id', 'jb_journey_foreign')
                ->references('id')
                ->on('journeys')
                ->restrictOnDelete();

            // ── Customer (guest supplied) ────────────────────────────────
            $table->string('customer_full_name');
            $table->string('customer_phone_country_code', 8);
            $table->string('customer_phone_number', 24);
            $table->string('customer_phone_e164', 32);
            $table->string('customer_email')->nullable();
            $table->text('customer_notes')->nullable();

            // ── Travel ──────────────────────────────────────────────────
            // The date the guest asked for, never changed afterwards, and
            // the date now agreed. An administrator may move the second one
            // until the booking is confirmed; keeping the first one makes a
            // later "but we asked for the 4th" answerable.
            $table->date('requested_travel_date');
            $table->date('travel_date');
            $table->unsignedTinyInteger('adults_count');
            // Children are rows in journey_booking_children, one per child,
            // because each one is priced on its own age. The count is kept
            // here as well so a list screen does not have to join.
            $table->unsignedTinyInteger('children_count')->default(0);

            // ── Price: the backend's own calculation, immutable ─────────
            // Written once, at creation, from the journey's base adult price
            // and the age-band policy. Never recalculated: the quote the
            // customer was given is a historical fact.
            //
            // Null when the journey carries no price at all — the catalogue's
            // "price on request" case. A null here is the honest record that
            // nothing was quoted; it is never written as 0.00, which would
            // read as a free journey. Such a booking cannot be confirmed
            // until an administrator agrees a final price.
            $table->decimal('original_price_amount', 10, 2)->nullable();
            $table->decimal('original_base_adult_price', 10, 2)->nullable();
            // The travel date the ages were evaluated against, so a reader
            // can tell what "age 12" meant on this quote.
            $table->date('original_priced_for_date');
            // The per-traveller lines the total was built from, as data.
            $table->json('original_price_breakdown');

            // ── Price: what was agreed ──────────────────────────────────
            // Null until confirmation, when it is set — to the quote unless
            // an administrator has overridden it with a reason.
            $table->decimal('final_price_amount', 10, 2)->nullable();
            $table->text('price_override_reason')->nullable();
            $table->foreignId('price_overridden_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('price_overridden_at')->nullable();

            // Always USD (see above). Recorded rather than assumed, the
            // same way transportation_bookings records its own.
            $table->char('currency', 3)->default('USD');

            // ── Tour guide ──────────────────────────────────────────────
            $table->foreignId('tour_guide_id')->nullable();
            $table->foreign('tour_guide_id', 'jb_tour_guide_foreign')
                ->references('id')
                ->on('tour_guides')
                ->restrictOnDelete();
            // The lump sum agreed with the guide for this journey, covering
            // everything they arrange. The company does not itemise how it
            // is spent, so there is one number and no expense ledger.
            $table->decimal('tour_guide_fee_amount', 10, 2)->nullable();
            $table->text('tour_guide_agreement_notes')->nullable();
            // The payment itself: recorded by hand, once, before the
            // journey. Never written by confirming a booking.
            $table->decimal('tour_guide_paid_amount', 10, 2)->nullable();
            $table->timestamp('tour_guide_paid_at')->nullable();
            $table->string('tour_guide_payment_reference')->nullable();
            $table->text('tour_guide_payment_notes')->nullable();
            $table->foreignId('tour_guide_paid_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();

            // ── Driver ──────────────────────────────────────────────────
            $table->foreignId('driver_id')->nullable()->constrained('drivers')->nullOnDelete();
            // Negotiated per journey. The transportation module's global
            // commission percentage is never substituted here.
            $table->string('driver_compensation_type', 16)->nullable();
            // The agreed input: a flat amount for Fixed, a percentage of the
            // final price for Percentage. Only one of the two is ever set.
            $table->decimal('driver_compensation_amount', 10, 2)->nullable();
            $table->decimal('driver_compensation_percentage', 5, 2)->nullable();

            // ── Financial snapshot, frozen at completion ────────────────
            $table->foreignId('completed_driver_id')->nullable()->constrained('drivers')->nullOnDelete();
            // What the driver earned on this journey, computed once at
            // completion from the agreement and the final price. The driver
            // ledger reads this column and nothing else.
            $table->decimal('driver_compensation_earned_amount', 10, 2)->nullable();

            // ── Customer review access ──────────────────────────────────
            // The unguessable token behind the QR code and the WhatsApp
            // link. Unique, random, and the only identifier that reaches the
            // customer's browser — the row id never does.
            $table->string('review_token', 64)->unique();
            // An administrator can withdraw the link (a mistaken booking, a
            // customer who asked for their data to be left alone) without
            // destroying anything already submitted.
            $table->timestamp('review_access_revoked_at')->nullable();

            // ── Administrative ──────────────────────────────────────────
            $table->text('admin_notes')->nullable();

            // ── Lifecycle trail ────────────────────────────────────────
            $table->timestamp('in_review_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            // Whether the cancellation was at least the free-cancellation
            // notice ahead of the journey, decided and frozen at the moment
            // of cancellation. Stored rather than derived because the travel
            // date it was measured against is itself editable earlier in the
            // booking's life.
            $table->boolean('cancelled_with_free_notice')->nullable();
            $table->foreignId('reviewed_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('confirmed_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('completed_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('cancelled_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            $table->index('status');
            $table->index('travel_date');
            $table->index(['status', 'travel_date']);
            $table->index(['journey_id', 'status']);
            $table->index(['driver_id', 'travel_date']);
            $table->index(['tour_guide_id', 'travel_date']);
            $table->index('customer_phone_e164');
            $table->index('completed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journey_bookings');
    }
};
