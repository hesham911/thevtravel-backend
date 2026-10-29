<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gives every media row the uuid it should always have had.
 *
 * Media Library stamps a uuid on creation (its HasUuid trait), so a row
 * reaches the table without one only when it was written around Eloquent —
 * a SQL import or a dump restored from another environment. Rows like that
 * are not merely untidy: Filament addresses media BY uuid, so a null one
 * breaks the admin panel in three escalating ways.
 *
 *  - A table's SpatieMediaLibraryImageColumn builds its state from
 *    `media.uuid` and only resolves a URL for a state item that is `filled()`
 *    (ImageColumn::formatState). A null uuid is not, so the column falls
 *    through to its fallback and renders `<img src="">` — the broken
 *    thumbnails reported here.
 *  - A form's SpatieMediaLibraryFileUpload keys its state by uuid too, so the
 *    upload shows an empty dropzone for a record that does have a file.
 *  - Worst, saving that form calls deleteAbandonedFiles(), which deletes
 *    every media whose uuid is not among the keys the form posted back. A
 *    null-uuid file is never among them, so one save of an untouched record
 *    would have DELETED its image.
 *
 * Writing the uuids is therefore the fix for all three at once, and it is
 * additive: only rows where the column is null are touched, no file is read,
 * moved or removed, and no other column changes. Running it again is a
 * no-op, so an environment that never had the problem is unaffected.
 *
 * It is deliberately not reversed. `down()` would have to null the column
 * again, which would reintroduce a data-loss bug; there is nothing to undo.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('media')
            ->whereNull('uuid')
            ->orderBy('id')
            // Chunked by id rather than by page: the predicate stops matching
            // as rows are filled, so a paginated walk would skip rows.
            ->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('media')
                        ->where('id', $row->id)
                        ->whereNull('uuid')
                        ->update(['uuid' => (string) Str::uuid()]);
                }
            });
    }

    public function down(): void
    {
        // Intentionally empty — see the class docblock.
    }
};
