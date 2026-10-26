<?php

namespace App\Support\Content\Import;

use App\Support\Localization\PublicLocales;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Writes a content import's translations once, and only once.
 *
 * The problem it solves: an import that fills in "whatever is missing"
 * cannot respect an administrator clearing an optional field.
 * spatie/laravel-translatable removes a locale's key entirely when its
 * value is set to an empty string, so a field someone deliberately emptied
 * is indistinguishable from one that was never written — and the next
 * `db:seed` puts the old copy back.
 *
 * So the question this class asks is not "does this row have a German
 * subtitle?" but "has the import already offered this row a German
 * subtitle?". The answer is recorded in `seeded_translations` the first
 * time, and from then on the field belongs to whoever edits it: rewritten,
 * translated further, or cleared, the import leaves it alone.
 *
 * Rows that predate the ledger are adopted rather than rewritten — a
 * locale that already has a value is marked as seeded on the first run
 * without touching it, so existing imported content converges on the same
 * rule instead of being overwritten once.
 */
class SeededTranslations
{
    /**
     * Fills in the languages this row has not been offered yet, and records
     * that it has now been offered them. Returns true when the model was
     * changed and needs saving.
     *
     * @param  array<string, string>  $translations  locale => value
     */
    public function fillOnce(Model $model, string $attribute, array $translations): bool
    {
        if (! $model->exists) {
            return false;
        }

        $alreadyOffered = $this->offeredLocales($model, $attribute);
        $changed = false;
        $toMark = [];

        foreach (PublicLocales::content() as $locale) {
            if (! array_key_exists($locale, $translations) || in_array($locale, $alreadyOffered, true)) {
                continue;
            }

            // A value that is already there was written before this ledger
            // existed (or by an admin). Record the offer, change nothing.
            if ($model->hasTranslation($attribute, $locale)) {
                $toMark[] = $locale;

                continue;
            }

            $model->setTranslation($attribute, $locale, $translations[$locale]);
            $toMark[] = $locale;
            $changed = true;
        }

        $this->mark($model, $attribute, $toMark);

        return $changed;
    }

    /**
     * Records every language of a freshly created row as offered, so the
     * import never returns to a field it wrote at creation time.
     *
     * @param  array<string, array<string, string>>  $attributes  attribute => [locale => value]
     */
    public function markCreated(Model $model, array $attributes): void
    {
        foreach ($attributes as $attribute => $translations) {
            $this->mark($model, $attribute, array_values(array_intersect(
                PublicLocales::content(),
                array_keys($translations),
            )));
        }
    }

    /** @return list<string> */
    private function offeredLocales(Model $model, string $attribute): array
    {
        return DB::table('seeded_translations')
            ->where('subject_type', $model->getMorphClass())
            ->where('subject_id', $model->getKey())
            ->where('attribute', $attribute)
            ->pluck('locale')
            ->all();
    }

    /** @param  list<string>  $locales */
    private function mark(Model $model, string $attribute, array $locales): void
    {
        if ($locales === []) {
            return;
        }

        $now = now();

        DB::table('seeded_translations')->insertOrIgnore(array_map(
            fn (string $locale): array => [
                'subject_type' => $model->getMorphClass(),
                'subject_id' => $model->getKey(),
                'attribute' => $attribute,
                'locale' => $locale,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            $locales,
        ));
    }
}
