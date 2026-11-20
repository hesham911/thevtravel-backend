<?php

namespace App\Console\Commands;

use App\Support\Content\ApprovedContentBaseline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

class CmsBaseline extends Command
{
    protected $signature = 'cms:baseline {--capture : Explicitly capture reviewed public CMS defaults into the source baseline} {--check : Compare this database with the source baseline}';

    protected $description = 'Capture or verify the allowlisted public CMS baseline; excludes journeys, customers, operational settings and arbitrary uploads';

    public function handle(ApprovedContentBaseline $baseline): int
    {
        if ((bool) $this->option('capture') === (bool) $this->option('check')) {
            $this->error('Choose exactly one of --capture or --check. Capture only after reviewing the local content and source assets.');

            return self::FAILURE;
        }
        try {
            $actual = $baseline->capture();
            if ($this->option('capture')) {
                File::replace($baseline::path(), json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
                $this->info('Public CMS baseline captured. Review the source diff before using it for a fresh installation.');

                return self::SUCCESS;
            }
            $expected = json_decode(File::get($baseline::path()), true, flags: JSON_THROW_ON_ERROR);
            if ($expected !== $actual) {
                $this->error('CMS baseline differs. Review content/media; do not capture an unreviewed database just to make this check pass.');

                return self::FAILURE;
            }
            $this->info('CMS baseline matches.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
