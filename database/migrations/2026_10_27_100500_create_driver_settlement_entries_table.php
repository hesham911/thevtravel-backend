<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The settlement ledger: offsets between the two balances, commission
 * payments made to a driver, and the reversals that correct either.
 *
 * Cash received FROM a driver is not here — it is a handover (see
 * driver_cash_handovers), so that the company receivable has one reducer and
 * cannot be reduced twice for the same cash.
 *
 * Two kinds of entry, and the difference between them is the whole point of
 * keeping the balances apart:
 *
 *   offset             — reduces BOTH balances by the same amount, once.
 *                        The driver is holding company cash and the company
 *                        owes them commission, so the two are set against
 *                        each other instead of money moving in both
 *                        directions. Capped by the smaller of the two
 *                        balances, checked under a row lock.
 *   commission_payment — the company pays the driver commission. Reduces the
 *                        driver payable only; the driver still owes whatever
 *                        cash they are holding.
 *
 * Each has a reversal type that subtracts it back out. As with handovers,
 * amounts are always positive and the reversal is a separate row rather than
 * a negative, and `reverses_entry_id` is unique so one entry can be reversed
 * at most once.
 *
 * Append-only: nothing updates or deletes a row here. A mistake is corrected
 * by a reversal, which keeps both the mistake and the correction on the
 * record — that is what makes the trail auditable, and it is also how a
 * correction to an already-closed period is made without touching that
 * period's own entries.
 *
 * `driver_monthly_statement_id` says which review the entry was made during
 * and is nullable: a correction posted after a period was closed belongs to
 * the current period or to none, not to the locked one.
 *
 * `idempotency_key` is unique and nullable, for the same reason as on
 * handovers: a resubmitted settlement form must post once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_settlement_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('driver_id');
            $table->foreign('driver_id', 'dse_driver_foreign')
                ->references('id')
                ->on('drivers')
                ->restrictOnDelete();
            $table->string('entry_type', 32);
            $table->decimal('amount_usd', 10, 2);
            $table->char('currency', 3)->default('USD');
            $table->dateTime('settled_at');
            $table->foreignId('recorded_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('reverses_entry_id')->nullable()->unique('dse_reverses_unique');
            $table->foreign('reverses_entry_id', 'dse_reverses_foreign')
                ->references('id')
                ->on('driver_settlement_entries')
                ->restrictOnDelete();
            $table->foreignId('driver_monthly_statement_id')->nullable();
            $table->foreign('driver_monthly_statement_id', 'dse_statement_foreign')
                ->references('id')
                ->on('driver_monthly_statements')
                ->nullOnDelete();
            $table->string('reference', 120)->nullable();
            $table->string('idempotency_key', 80)->nullable()->unique('dse_idempotency_unique');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['driver_id', 'settled_at'], 'dse_driver_settled_index');
            $table->index(['driver_id', 'entry_type'], 'dse_driver_type_index');
            $table->index('settled_at', 'dse_settled_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_settlement_entries');
    }
};
