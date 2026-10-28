<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The tour guides a journey booking can be assigned to.
 *
 * Managed only from the dashboard: there is no guide portal, no guide
 * authentication and no guide-facing API, exactly as with drivers. A guide
 * is paid one negotiated lump sum per booking, agreed in conversation, so
 * nothing about money lives here — the agreed cost and its payment belong to
 * the booking that incurred them (see journey_bookings), which is what makes
 * a guide's history a list of bookings rather than a second ledger.
 *
 * `is_active` is the assignment switch, mirroring drivers: an inactive guide
 * stays on every booking they have already worked (history must not change)
 * and can no longer be assigned to a new one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tour_guides', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('phone_number')->nullable();
            $table->string('whatsapp_number')->nullable();
            $table->string('email')->nullable();
            // The languages this guide can work in, as the frontend's own
            // language codes. An array rather than a relation: the list is
            // short, fixed and never queried across guides.
            $table->json('languages')->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('internal_notes')->nullable();
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index('is_active');
            $table->index('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tour_guides');
    }
};
