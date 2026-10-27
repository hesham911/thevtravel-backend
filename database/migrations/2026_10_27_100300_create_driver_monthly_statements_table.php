<?php

use App\Enums\Transportation\DriverStatementStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One driver's financial month: the period an administrator reviews and
 * settles, and the lock that stops a settled period being quietly rewritten.
 *
 * The statement holds no figures. Every number on it — completed trips,
 * commissions, collections, handovers, opening and closing balances — is
 * derived from the ledger tables at read time by
 * App\Services\Transportation\DriverLedger. Storing totals here would create
 * a second version of the truth that a later correction could contradict,
 * and the "October handover must not land in September" rule is a question
 * about each entry's own date, which only the ledger can answer.
 *
 * What the row does hold is the period's identity and its state:
 *
 *   open               — the default. Activity may be posted into it.
 *   partially_settled  — some settlement activity has happened, but at least
 *                        one of the two balances is still outstanding.
 *   settled            — both balances for the period are zero.
 *   closed             — an administrator has locked the period.
 *
 * Closed is NOT a synonym for paid. A period can be closed with money still
 * owed in either direction; what closing means is that no further entry may
 * be attributed to it. `closed_at` is the lock the posting actions check,
 * and corrections after closing are posted as explicit entries in the
 * current period that reference the closed one, rather than reopening it.
 *
 * (driver, year, month) is unique: a statement is looked up or created for a
 * period, never duplicated, and two administrators opening the same month at
 * the same moment both end up on the same row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_monthly_statements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('driver_id');
            $table->foreign('driver_id', 'dms_driver_foreign')
                ->references('id')
                ->on('drivers')
                ->restrictOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->string('status', 24)->default(DriverStatementStatus::Open->value);
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['driver_id', 'year', 'month'], 'dms_driver_period_unique');
            $table->index(['year', 'month'], 'dms_period_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_monthly_statements');
    }
};
