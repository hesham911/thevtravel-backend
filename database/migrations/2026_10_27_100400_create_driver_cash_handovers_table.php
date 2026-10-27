<?php

use App\Enums\Transportation\CashHandoverEntryType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cash physically received by the company from a driver — and the reversals
 * that correct a mistaken entry.
 *
 * A handover is not a commission payment and never offsets one. It only ever
 * reduces what the driver owes the company; what the company owes the driver
 * is a separate balance paid through driver_settlement_entries. Conflating
 * the two is the single mistake this module is built to prevent.
 *
 * Deliberately NOT linked to a booking. A driver hands over a bundle of cash
 * covering several trips, in amounts that do not line up with individual
 * fares, and forcing an allocation would mean inventing one. Many handovers
 * per driver and partial handovers are both normal.
 *
 * This is also where a settlement's "cash received from the driver" is
 * posted, with `driver_monthly_statement_id` set. That keeps exactly one
 * path by which the company receivable goes down, so a settlement receipt
 * and a mid-month handover can never be counted as two different things.
 *
 * Append-only. `entry_type` is what distinguishes the two kinds of row:
 *
 *   handover — money received. Always a positive amount.
 *   reversal — undoes one earlier handover. Also a positive amount, pointing
 *              at the row it reverses; the balance adds handovers and
 *              subtracts reversals rather than storing a negative, so no
 *              query has to remember a sign convention.
 *
 * `reverses_handover_id` is unique: one handover can be reversed once, which
 * is a database guarantee rather than a check an action could race past.
 *
 * `idempotency_key` is unique and nullable: the Filament action sends one per
 * submitted form, so a double-clicked button or a replayed Livewire request
 * inserts the entry once and the duplicate is rejected by the index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_cash_handovers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('driver_id');
            $table->foreign('driver_id', 'dch_driver_foreign')
                ->references('id')
                ->on('drivers')
                ->restrictOnDelete();
            $table->string('entry_type', 16)->default(CashHandoverEntryType::Handover->value);
            $table->decimal('amount_usd', 10, 2);
            $table->char('currency', 3)->default('USD');
            $table->dateTime('handed_over_at');
            $table->foreignId('received_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('reverses_handover_id')->nullable()->unique('dch_reverses_unique');
            $table->foreign('reverses_handover_id', 'dch_reverses_foreign')
                ->references('id')
                ->on('driver_cash_handovers')
                ->restrictOnDelete();
            $table->foreignId('driver_monthly_statement_id')->nullable();
            $table->foreign('driver_monthly_statement_id', 'dch_statement_foreign')
                ->references('id')
                ->on('driver_monthly_statements')
                ->nullOnDelete();
            $table->string('reference', 120)->nullable();
            $table->string('idempotency_key', 80)->nullable()->unique('dch_idempotency_unique');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['driver_id', 'handed_over_at'], 'dch_driver_handed_index');
            $table->index(['driver_id', 'entry_type'], 'dch_driver_type_index');
            $table->index('handed_over_at', 'dch_handed_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_cash_handovers');
    }
};
