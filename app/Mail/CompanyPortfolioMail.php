<?php

namespace App\Mail;

use App\Support\Settings\CompanyPortfolio;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Delivers the company portfolio PDF configured under Site Settings → General
 * to a visitor who asked for it from the Future-Ready Insights section.
 *
 * Sent synchronously, like the application's other mail (see
 * PasswordResetOtpNotification): nothing here is queued.
 *
 * The sender is the application-wide `mail.from` address — this mailable sets
 * no `from` of its own. The attachment is read through the storage disk, and
 * the recipient sees a fixed, neutral filename rather than the stored one, so
 * no internal path or storage detail ever leaves the application.
 */
class CompanyPortfolioMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  string  $portfolioPath  Path on CompanyPortfolio::DISK, always
     *                                 resolved from the setting by the caller
     *                                 and never taken from a request.
     */
    public function __construct(private readonly string $portfolioPath) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('api.portfolio.subject'),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.company-portfolio',
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromStorageDisk(CompanyPortfolio::DISK, $this->portfolioPath)
                ->as(CompanyPortfolio::ATTACHMENT_NAME)
                ->withMime(CompanyPortfolio::MIME_TYPE),
        ];
    }
}
