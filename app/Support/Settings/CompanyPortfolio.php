<?php

namespace App\Support\Settings;

use App\Models\Setting;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * The company portfolio PDF configured under Site Settings → General.
 *
 * Single source of truth for the three places that have to agree on where
 * that one file lives: the Settings page that uploads it, the public
 * portfolio-request endpoint that looks it up, and the mailable that attaches
 * it. Nothing else may name the key, the disk or the directory, so the stored
 * path is never hardcoded or accepted from a request.
 *
 * Unlike the logo settings — images the frontend has to render, and which
 * therefore live on the public disk — the portfolio is delivered by email
 * only. It is written to the private `local` disk and its row is NOT public,
 * so neither the file nor its storage path is ever served by the public
 * settings API.
 */
class CompanyPortfolio
{
    public const KEY = 'company_portfolio_pdf';

    /** Private disk — the file is reachable only through an email attachment. */
    public const DISK = 'local';

    public const DIRECTORY = 'settings';

    /** The filename the recipient sees, independent of the stored filename. */
    public const ATTACHMENT_NAME = 'company-portfolio.pdf';

    public const MIME_TYPE = 'application/pdf';

    /** The disk the portfolio is stored on. */
    public static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /**
     * The stored path of the configured portfolio, or null when no portfolio
     * is configured or the configured file is no longer on disk — a caller
     * can treat null as "nothing to send" without touching storage itself.
     */
    public static function storedPath(): ?string
    {
        $path = Setting::query()->where('key', self::KEY)->value('value');

        if (! is_string($path) || blank($path)) {
            return null;
        }

        return self::disk()->exists($path) ? $path : null;
    }
}
