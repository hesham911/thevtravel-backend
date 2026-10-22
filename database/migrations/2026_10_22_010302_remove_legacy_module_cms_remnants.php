<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clears the Website Content rows left behind by the removed Services,
 * Projects and Careers modules, in tables that are kept.
 *
 * `drop_legacy_module_tables` removed those modules' own tables; this
 * finishes the job inside `pages`, `page_sections` and `settings`. The three
 * pages are no longer declared in WebsiteContentDefinitions, so they are
 * invisible to Website Content and filtered out of the public page endpoint
 * — their rows are unreachable editorial copy for pages that no longer
 * exist. The two settings rows are the footer's "Solution" column heading,
 * whose links came from ServiceCategory, and the seeded quick-links list
 * that still points at /services, /projects and /careers.
 *
 * DESTRUCTIVE AND IRREVERSIBLE: these rows are deleted outright, and down()
 * deliberately does not pretend otherwise. Recovery is only possible from a
 * database backup taken before this migration ran.
 *
 * The tables themselves are shared and are NOT dropped. Deletion runs
 * child-before-parent — media, then section items, then sections, then the
 * page — because page_sections.page_id is ON DELETE RESTRICT. Nothing
 * cascades into another page's content: every statement is scoped to the ids
 * belonging to these three pages.
 *
 * Media rows attached to those sections go with them; the files behind them
 * stay on disk and need a separate storage sweep per environment.
 *
 * Every step is a no-op once applied, so this is safe on a fresh database
 * where these rows were never seeded.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const REMOVED_PAGE_KEYS = ['services', 'projects', 'jobs'];

    /**
     * The footer's "Solution" column heading. Its links were the published
     * Service Categories, so the whole column is gone and the heading has
     * nothing left to label.
     *
     * @var list<string>
     */
    private const REMOVED_SETTING_KEYS = ['footer_solutions_title'];

    /**
     * Frontend routes of the removed pages. A footer quick link pointing at
     * one of these now leads nowhere, so the entry is dropped — the rest of
     * the admin's list is preserved exactly as it is.
     *
     * @var list<string>
     */
    private const REMOVED_FRONTEND_PATHS = ['/services', '/projects', '/careers', '/jobs'];

    public function up(): void
    {
        $this->forgetRemovedPages();
        $this->forgetRemovedSettings();
        $this->pruneFooterQuickLinks();
    }

    /**
     * This migration destroys data; it cannot be undone. Recreating the rows
     * empty would report success while the content stayed gone and would
     * hide the fact that restoring the pre-migration backup is the only real
     * recovery path.
     */
    public function down(): void
    {
        throw new RuntimeException(
            'remove_legacy_module_cms_remnants cannot be rolled back: it permanently deleted the '
            .'services/projects/jobs Website Content pages, their sections, the footer solutions '
            .'heading and the footer quick links pointing at those pages. '
            .'Restore the database backup taken before this migration instead.'
        );
    }

    private function forgetRemovedPages(): void
    {
        if (! Schema::hasTable('pages') || ! Schema::hasTable('page_sections')) {
            return;
        }

        $pageIds = DB::table('pages')->whereIn('key', self::REMOVED_PAGE_KEYS)->pluck('id');

        if ($pageIds->isEmpty()) {
            return;
        }

        $sectionIds = DB::table('page_sections')->whereIn('page_id', $pageIds)->pluck('id');

        $itemIds = $sectionIds->isEmpty() || ! Schema::hasTable('page_section_items')
            ? collect()
            : DB::table('page_section_items')->whereIn('page_section_id', $sectionIds)->pluck('id');

        $this->forgetMediaFor('page_section_item', $itemIds);
        $this->forgetMediaFor('page_section', $sectionIds);
        $this->forgetMediaFor('page', $pageIds);

        if ($itemIds->isNotEmpty()) {
            DB::table('page_section_items')->whereIn('id', $itemIds)->delete();
        }

        if ($sectionIds->isNotEmpty()) {
            DB::table('page_sections')->whereIn('id', $sectionIds)->delete();
        }

        DB::table('pages')->whereIn('id', $pageIds)->delete();
    }

    /**
     * `media` is shared and kept: only the rows pointing at the records being
     * deleted go, matched by morph alias and id so no other model's media is
     * touched.
     *
     * @param  Collection<int, int>  $modelIds
     */
    private function forgetMediaFor(string $morphAlias, $modelIds): void
    {
        if ($modelIds->isEmpty() || ! Schema::hasTable('media')) {
            return;
        }

        DB::table('media')
            ->where('model_type', $morphAlias)
            ->whereIn('model_id', $modelIds)
            ->delete();
    }

    private function forgetRemovedSettings(): void
    {
        if (Schema::hasTable('settings')) {
            DB::table('settings')->whereIn('key', self::REMOVED_SETTING_KEYS)->delete();
        }
    }

    /**
     * `footer_quick_links` is a JSON list of {label: {en, ar}, url} entries
     * an admin can edit, so the row is kept and only the entries aimed at a
     * removed page are dropped. A value that is not the expected list — a
     * hand-edited string, say — is left untouched rather than guessed at.
     */
    private function pruneFooterQuickLinks(): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }

        $row = DB::table('settings')->where('key', 'footer_quick_links')->first();

        if ($row === null) {
            return;
        }

        $links = json_decode((string) $row->value, true);

        if (! is_array($links)) {
            return;
        }

        $kept = array_values(array_filter(
            $links,
            fn ($link): bool => ! is_array($link)
                || ! in_array(rtrim((string) ($link['url'] ?? ''), '/'), self::REMOVED_FRONTEND_PATHS, true),
        ));

        if (count($kept) === count($links)) {
            return;
        }

        DB::table('settings')
            ->where('key', 'footer_quick_links')
            ->update(['value' => json_encode($kept, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }
};
