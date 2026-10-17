<?php

namespace App\Console\Commands\Media;

use Illuminate\Console\Command;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Move media rows that still name the `public` disk onto `filament_public`.
 *
 * Both disks are the SAME directory, so this rewrites a column and moves no
 * bytes. It exists because the disk a row names decides the URL Filament shows
 * in its upload preview: a row left on `public` reports an absolute main-domain
 * URL, which is cross-origin from the admin subdomain and is blocked by the
 * browser. Rows written after the disk default changed are already correct;
 * this is only for rows that predate it.
 *
 * Deliberately NOT wired into any deploy pipeline or migration — updating
 * existing media is an operator decision, not something a deploy should do
 * silently. Run it when you want it, on the environment you mean.
 *
 * Safe to re-run: rows already on `filament_public` are not selected, and rows
 * on any OTHER disk — the private `local` disk, S3 — are never touched, so
 * private attachments cannot be made public by accident.
 */
class AlignMediaPreviewDiskCommand extends Command
{
    protected $signature = 'media:align-preview-disk {--dry-run : Report what would change without writing}';

    protected $description = 'Point existing public media rows at the same-origin admin preview disk';

    public function handle(): int
    {
        $query = Media::query()->where('disk', 'public');
        $count = (clone $query)->count();

        if ($count === 0) {
            $this->info('Nothing to do: no media rows are on the "public" disk.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->info("{$count} media row(s) would move from \"public\" to \"filament_public\".");

            return self::SUCCESS;
        }

        // Conversions follow the original unless a row names its own
        // conversions disk, so a row that explicitly pinned conversions to
        // `public` is realigned too — otherwise its thumbnails would keep
        // reporting the cross-origin URL the originals no longer use.
        $query->update(['disk' => 'filament_public']);

        Media::query()
            ->where('conversions_disk', 'public')
            ->update(['conversions_disk' => 'filament_public']);

        $this->info("Moved {$count} media row(s) to the \"filament_public\" disk.");

        return self::SUCCESS;
    }
}
