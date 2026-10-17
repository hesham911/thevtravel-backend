<?php

namespace App\Mail\Transport;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;
use Symfony\Component\Mime\Part\DataPart;

/**
 * Delivers mail through Microsoft Graph (`POST /users/{mailbox}/sendMail`)
 * with an app-only token (client credentials), so no user ever signs in and
 * MFA on the mailboxes is irrelevant.
 *
 * The mailbox the message is sent from is the message's own From address, so
 * the application-wide `mail.from` (or a mailable's own `from`) decides which
 * Microsoft 365 mailbox sends. Which mailboxes the app may actually send as is
 * enforced by Microsoft (restrict `Mail.Send` to specific mailboxes); this
 * class only forwards the From address it is given.
 *
 * Graph caps a `sendMail` request at roughly 4 MB, and attachments added in
 * the same request at roughly 3 MB, so a message whose attachments exceed
 * MAX_ATTACHMENT_BYTES is refused with a clear error instead of being
 * rejected by Graph with an opaque one.
 */
class MicrosoftGraphTransport extends AbstractTransport
{
    private const TOKEN_URL = 'https://login.microsoftonline.com/%s/oauth2/v2.0/token';

    private const SEND_MAIL_URL = 'https://graph.microsoft.com/v1.0/users/%s/sendMail';

    private const SCOPE = 'https://graph.microsoft.com/.default';

    public const MAX_ATTACHMENT_BYTES = 3 * 1024 * 1024;

    /** Seconds shaved off the token's lifetime so it is never used at its edge. */
    private const TOKEN_EXPIRY_MARGIN = 300;

    public function __construct(
        private readonly string $tenantId,
        private readonly string $clientId,
        private readonly string $clientSecret,
    ) {
        parent::__construct();
    }

    public function __toString(): string
    {
        return 'microsoft-graph';
    }

    protected function doSend(SentMessage $message): void
    {
        $email = MessageConverter::toEmail($message->getOriginalMessage());
        $from = $this->senderAddress($email);
        $payload = [
            'message' => $this->graphMessage($email, $from),
            'saveToSentItems' => true,
        ];

        $response = Http::withToken($this->accessToken())
            ->acceptJson()
            ->post(sprintf(self::SEND_MAIL_URL, $this->mailboxPath($from)), $payload);

        if ($response->successful()) {
            return;
        }

        if ($response->status() === 401) {
            Cache::forget($this->tokenCacheKey());
        }

        throw new TransportException(sprintf(
            'Microsoft Graph refused the message from [%s] (HTTP %d, %s): %s',
            $from->getAddress(),
            $response->status(),
            $response->json('error.code') ?? 'unknown error',
            $response->json('error.message') ?? 'no details returned',
        ));
    }

    private function senderAddress(Email $email): Address
    {
        $from = $email->getFrom()[0] ?? null;

        if (! $from instanceof Address) {
            throw new TransportException('The message has no From address, so there is no mailbox to send it from.');
        }

        return $from;
    }

    /**
     * The mailbox as a URL path segment, with `@` left as is — the form
     * Microsoft documents for `/users/{id | userPrincipalName}`.
     */
    private function mailboxPath(Address $mailbox): string
    {
        return str_replace('%40', '@', rawurlencode($mailbox->getAddress()));
    }

    /**
     * @return array<string, mixed>
     */
    private function graphMessage(Email $email, Address $from): array
    {
        $html = $email->getHtmlBody();

        $message = [
            'subject' => (string) $email->getSubject(),
            'body' => [
                'contentType' => $html !== null ? 'HTML' : 'Text',
                'content' => (string) ($html ?? $email->getTextBody()),
            ],
            'from' => $this->recipient($from),
            'toRecipients' => $this->recipients($email->getTo()),
            'ccRecipients' => $this->recipients($email->getCc()),
            'bccRecipients' => $this->recipients($email->getBcc()),
            'replyTo' => $this->recipients($email->getReplyTo()),
        ];

        $attachments = $this->attachments($email);

        if ($attachments !== []) {
            $message['attachments'] = $attachments;
        }

        return $message;
    }

    /**
     * @param  array<int, Address>  $addresses
     * @return array<int, array{emailAddress: array{address: string, name?: string}}>
     */
    private function recipients(array $addresses): array
    {
        return array_map($this->recipient(...), array_values($addresses));
    }

    /**
     * @return array{emailAddress: array{address: string, name?: string}}
     */
    private function recipient(Address $address): array
    {
        $emailAddress = ['address' => $address->getAddress()];

        if ($address->getName() !== '') {
            $emailAddress['name'] = $address->getName();
        }

        return ['emailAddress' => $emailAddress];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function attachments(Email $email): array
    {
        $attachments = [];
        $totalBytes = 0;

        foreach ($email->getAttachments() as $part) {
            $content = $part->getBody();
            $totalBytes += strlen($content);

            if ($totalBytes > self::MAX_ATTACHMENT_BYTES) {
                throw new TransportException(sprintf(
                    'The attachments exceed the %d MB that fit in a single Microsoft Graph sendMail request; the message was not sent.',
                    self::MAX_ATTACHMENT_BYTES / 1024 / 1024,
                ));
            }

            $attachments[] = $this->attachment($part, $content);
        }

        return $attachments;
    }

    /**
     * @return array<string, mixed>
     */
    private function attachment(DataPart $part, string $content): array
    {
        $attachment = [
            '@odata.type' => '#microsoft.graph.fileAttachment',
            'name' => $part->getFilename() ?? 'attachment',
            'contentType' => $part->getMediaType().'/'.$part->getMediaSubtype(),
            'contentBytes' => base64_encode($content),
        ];

        if ($part->getDisposition() === 'inline' && $part->hasContentId()) {
            $attachment['isInline'] = true;
            $attachment['contentId'] = $part->getContentId();
        }

        return $attachment;
    }

    /**
     * The app-only access token, cached until shortly before it expires so
     * that a request does not pay for a second round trip to Microsoft.
     */
    private function accessToken(): string
    {
        $cached = Cache::get($this->tokenCacheKey());

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = Http::asForm()->post(sprintf(self::TOKEN_URL, rawurlencode($this->tenantId)), [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'scope' => self::SCOPE,
            'grant_type' => 'client_credentials',
        ]);

        $token = $response->json('access_token');

        if ($response->failed() || ! is_string($token) || $token === '') {
            throw new TransportException(sprintf(
                'Could not obtain a Microsoft Graph access token (HTTP %d, %s): %s',
                $response->status(),
                $response->json('error') ?? 'unknown error',
                $response->json('error_description') ?? 'no details returned',
            ));
        }

        $lifetime = (int) $response->json('expires_in', 3600) - self::TOKEN_EXPIRY_MARGIN;

        Cache::put($this->tokenCacheKey(), $token, max($lifetime, 60));

        return $token;
    }

    private function tokenCacheKey(): string
    {
        return 'microsoft-graph.mail.token.'.$this->tenantId.'.'.$this->clientId;
    }
}
