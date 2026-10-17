<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

class PasswordResetOtpNotification extends Notification
{
    use Queueable;

    public function __construct(
        public string $otp,
        public int $expiresInMinutes,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('otp.mail.subject'))
            ->greeting(__('otp.mail.greeting'))
            ->line(__('otp.mail.intro'))
            ->line(new HtmlString('<strong style="font-size:24px;letter-spacing:4px;">'.$this->otp.'</strong>'))
            ->line(__('otp.mail.expiry', ['minutes' => $this->expiresInMinutes]))
            ->line(__('otp.mail.ignore'));
    }
}
