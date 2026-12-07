<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Removes two orphaned columns left behind by a half-applied migration.
 *
 * What happened
 * -------------
 * The sharing-authorization migration first used the names
 * `departure_sharing_authorized_at` and
 * `departure_sharing_authorized_by_admin_id`. MySQL rejected the generated
 * foreign-key identifier for the second one (error 1059: identifier longer
 * than 64 characters) AFTER both columns had already been added, and a
 * `Schema::table` call is not transactional for DDL, so the two columns
 * stayed behind. The migration was then corrected to the shorter
 * `shared_departure_*` names, which is what the application uses.
 *
 * The leftovers carry no foreign key, no index and no data. Nothing in the
 * codebase reads or writes them. They are, however, two columns in a
 * financial table that look like they mean something, which is exactly the
 * kind of residue that misleads somebody later.
 *
 * Why this is a guarded drop rather than a plain one
 * --------------------------------------------------
 * A database migrated from clean never had these columns, so this must be a
 * no-op there rather than an error. It is also refused outright if either
 * column somehow holds a value: that would mean something really did write
 * to them, and dropping them would destroy a record of an authorization.
 *
 * Irreversible by design: `down()` does not recreate them, because
 * recreating a mistake is not a rollback.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const ORPHANED = [
        'departure_sharing_authorized_at',
        'departure_sharing_authorized_by_admin_id',
    ];

    public function up(): void
    {
        $present = array_values(array_filter(
            self::ORPHANED,
            fn (string $column): bool => Schema::hasColumn('journey_bookings', $column)
        ));

        if ($present === []) {
            return;
        }

        $occupied = DB::table('journey_bookings')
            ->where(function ($query) use ($present): void {
                foreach ($present as $column) {
                    $query->orWhereNotNull($column);
                }
            })
            ->count();

        if ($occupied > 0) {
            throw new RuntimeException(
                "Refusing to drop the orphaned departure sharing columns: $occupied journey booking(s) hold a "
                .'value in them. They were expected to be unused residue from a half-applied migration; a value '
                .'means something wrote an authorization there, which must be moved to the shared_departure_* '
                .'columns deliberately first. Nothing has been changed.'
            );
        }

        Schema::table('journey_bookings', function (Blueprint $table) use ($present): void {
            $table->dropColumn($present);
        });
    }

    public function down(): void
    {
        // Deliberately empty: see the class docblock.
    }
};
