<?php

namespace App\Mail;

use App\Filament\Resources\BookingResource;
use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Tells the company that a visitor booked a call from the landing site.
 *
 * Internal, operational mail: it carries only what the visitor submitted
 * (see BookingRequest) plus the dashboard link for the new row, and it goes to
 * the address BookingNotificationRecipient resolves — never to the visitor.
 *
 * Sent synchronously, like the application's other mail (see
 * CompanyPortfolioMail and PasswordResetOtpNotification): nothing here is
 * queued.
 *
 * The sender is the application-wide `mail.from` address — this mailable sets
 * no `from` of its own.
 */
class NewBookingMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly Booking $booking) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('booking_notification.subject'),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.new-booking',
            with: [
                'booking' => $this->booking,
                'dashboardUrl' => $this->dashboardUrl(),
            ],
        );
    }

    /**
     * The booking's page in the admin dashboard, built from the Filament
     * resource that owns that route — so the path, the panel prefix and the
     * admin domain all stay wherever they are already configured and nothing
     * is hardcoded here.
     *
     * Null when no URL can be produced: this mail is built outside a panel
     * request, so it names the panel explicitly, and a missing panel or route
     * must not cost the company the notification itself. The template then
     * simply leaves the link out.
     */
    private function dashboardUrl(): ?string
    {
        try {
            return BookingResource::getUrl('view', ['record' => $this->booking], panel: 'admin');
        } catch (Throwable) {
            return null;
        }
    }
}
