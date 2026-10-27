<?php

use App\Enums\Transportation\RefundFundingSource;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money given back to a customer after their fare had already been
 * collected — the minimum correction workflow a cancellation after
 * collection needs.
 *
 * Cancellation itself stays free of charge and generates no commission. What
 * it cannot do is make the collected cash vanish: somebody is holding that
 * money and the books have to say who, so the collection row is never
 * deleted or edited and a refund is recorded here instead, as its own
 * append-only entry.
 *
 * `funded_by` is the column that decides whether the company's receivable
 * from the driver goes down:
 *
 *   driver_cash — the driver handed the customer back cash they were holding
 *                 on the company's behalf. The driver no longer owes it, so
 *                 the receivable is reduced.
 *   company     — the company refunded the customer itself (transfer, card,
 *                 whatever). The driver is still holding the original cash
 *                 and still owes it, so the receivable is NOT reduced.
 *                 Reducing it here as well would discharge the obligation
 *                 twice for one refund.
 *
 * Refund processing is entirely manual and entirely outside this system.
 * What is stored is the administrative record of a refund that has already
 * happened, never an instruction to make one.
 *
 * `driver_id` is copied from the collection rather than joined at read time
 * so the balance queries stay single-table, and so the attribution survives
 * exactly as it was recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transportation_collection_refunds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transportation_customer_collection_id');
            $table->foreign('transportation_customer_collection_id', 'tcr_collection_foreign')
                ->references('id')
                ->on('transportation_customer_collections')
                ->restrictOnDelete();
            $table->foreignId('driver_id');
            $table->foreign('driver_id', 'tcr_driver_foreign')
                ->references('id')
                ->on('drivers')
                ->restrictOnDelete();
            $table->decimal('amount_usd', 10, 2);
            $table->char('currency', 3)->default('USD');
            $table->string('funded_by', 16)->default(RefundFundingSource::DriverCash->value);
            $table->dateTime('refunded_at');
            $table->foreignId('recorded_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('reference', 120)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['driver_id', 'refunded_at'], 'tcr_driver_refunded_index');
            $table->index(['driver_id', 'funded_by'], 'tcr_driver_funding_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transportation_collection_refunds');
    }
};
