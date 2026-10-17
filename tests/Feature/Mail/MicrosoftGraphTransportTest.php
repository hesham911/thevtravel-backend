<?php

namespace Tests\Feature\Mail;

use App\Mail\Transport\MicrosoftGraphTransport;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * The `microsoft-graph` mailer: delivery through Graph's sendMail with an
 * app-only token, from the mailbox named by the message's From address.
 *
 * Every Graph and login call is faked — nothing here reaches Microsoft.
 */
class MicrosoftGraphTransportTest extends TestCase
{
    private const TOKEN_URL = 'https://login.microsoftonline.com/tenant-1/oauth2/v2.0/token';

    private const SEND_MAIL_URL = 'https://graph.microsoft.com/v1.0/users/notifications@example.com/sendMail';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'services.microsoft_graph' => [
                'tenant_id' => 'tenant-1',
                'client_id' => 'client-1',
                'client_secret' => 'secret-1',
            ],
        ]);
    }

    public function test_it_sends_the_message_from_the_from_address_mailbox_with_an_app_only_token(): void
    {
        $this->fakeMicrosoft();

        $this->sendHtml(function (Message $message): void {
            $message->from('notifications@example.com', 'Notifications')
                ->to('amr.zayed@example.com', 'Amr')
                ->cc('copy@example.com')
                ->bcc('hidden@example.com')
                ->replyTo('sales.bookings@example.com')
                ->subject('Test Email');
        }, '<h2>Microsoft Graph is working</h2>');

        Http::assertSent(fn (Request $request): bool => $request->url() === self::TOKEN_URL
            && $request['grant_type'] === 'client_credentials'
            && $request['client_id'] === 'client-1'
            && $request['client_secret'] === 'secret-1'
            && $request['scope'] === 'https://graph.microsoft.com/.default');

        Http::assertSent(fn (Request $request): bool => $request->url() === self::SEND_MAIL_URL
            && $request->hasHeader('Authorization', 'Bearer token-123')
            && $request['saveToSentItems'] === true
            && $request['message']['subject'] === 'Test Email'
            && $request['message']['body'] === ['contentType' => 'HTML', 'content' => '<h2>Microsoft Graph is working</h2>']
            && $request['message']['from'] === ['emailAddress' => ['address' => 'notifications@example.com', 'name' => 'Notifications']]
            && $request['message']['toRecipients'] === [['emailAddress' => ['address' => 'amr.zayed@example.com', 'name' => 'Amr']]]
            && $request['message']['ccRecipients'] === [['emailAddress' => ['address' => 'copy@example.com']]]
            && $request['message']['bccRecipients'] === [['emailAddress' => ['address' => 'hidden@example.com']]]
            && $request['message']['replyTo'] === [['emailAddress' => ['address' => 'sales.bookings@example.com']]]
            && ! isset($request['message']['attachments']));
    }

    public function test_a_different_from_address_sends_from_that_mailbox(): void
    {
        $this->fakeMicrosoft();

        $this->sendHtml(function (Message $message): void {
            $message->from('sales.bookings@example.com')->to('amr.zayed@example.com')->subject('Booking');
        });

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://graph.microsoft.com/v1.0/users/sales.bookings@example.com/sendMail');
    }

    public function test_a_message_without_html_is_sent_as_text(): void
    {
        $this->fakeMicrosoft();

        Mail::mailer('microsoft-graph')->raw('Plain body', function (Message $message): void {
            $message->from('notifications@example.com')->to('amr.zayed@example.com')->subject('Plain');
        });

        Http::assertSent(fn (Request $request): bool => $request->url() === self::SEND_MAIL_URL
            && $request['message']['body'] === ['contentType' => 'Text', 'content' => 'Plain body']);
    }

    public function test_attachments_are_sent_as_base64_file_attachments(): void
    {
        $this->fakeMicrosoft();

        $this->sendHtml(function (Message $message): void {
            $message->from('notifications@example.com')
                ->to('amr.zayed@example.com')
                ->subject('Portfolio')
                ->attachData('%PDF-fake', 'company-portfolio.pdf', ['mime' => 'application/pdf']);
        });

        Http::assertSent(fn (Request $request): bool => $request->url() === self::SEND_MAIL_URL
            && $request['message']['attachments'] === [[
                '@odata.type' => '#microsoft.graph.fileAttachment',
                'name' => 'company-portfolio.pdf',
                'contentType' => 'application/pdf',
                'contentBytes' => base64_encode('%PDF-fake'),
            ]]);
    }

    public function test_attachments_over_the_graph_limit_are_refused_before_any_request_is_made(): void
    {
        $this->fakeMicrosoft();

        try {
            $this->sendHtml(function (Message $message): void {
                $message->from('notifications@example.com')
                    ->to('amr.zayed@example.com')
                    ->subject('Too big')
                    ->attachData(str_repeat('a', MicrosoftGraphTransport::MAX_ATTACHMENT_BYTES + 1), 'big.pdf', ['mime' => 'application/pdf']);
            });

            $this->fail('A message with oversized attachments must not be sent.');
        } catch (TransportException $exception) {
            $this->assertStringContainsString('3 MB', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_the_access_token_is_reused_across_messages(): void
    {
        $this->fakeMicrosoft();

        foreach (range(1, 2) as $ignored) {
            $this->sendHtml(function (Message $message): void {
                $message->from('notifications@example.com')->to('amr.zayed@example.com')->subject('Again');
            });
        }

        $tokenRequests = Http::recorded(fn ($request): bool => $request->url() === self::TOKEN_URL);

        $this->assertCount(1, $tokenRequests);
        Http::assertSentCount(3);
    }

    public function test_a_failed_token_request_throws_and_sends_nothing(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response([
                'error' => 'invalid_client',
                'error_description' => 'Invalid client secret provided.',
            ], 401),
        ]);

        try {
            $this->sendHtml(function (Message $message): void {
                $message->from('notifications@example.com')->to('amr.zayed@example.com')->subject('No token');
            });

            $this->fail('A failed token request must stop the send.');
        } catch (TransportException $exception) {
            $this->assertStringContainsString('invalid_client', $exception->getMessage());
            $this->assertStringContainsString('Invalid client secret provided.', $exception->getMessage());
            $this->assertStringNotContainsString('secret-1', $exception->getMessage());
        }

        Http::assertNotSent(fn (Request $request): bool => $request->url() === self::SEND_MAIL_URL);
    }

    public function test_a_graph_rejection_throws_with_the_graph_error(): void
    {
        $this->fakeMicrosoft(sendMail: Http::response([
            'error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access to OData is disabled.'],
        ], 403));

        try {
            $this->sendHtml(function (Message $message): void {
                $message->from('notifications@example.com')->to('amr.zayed@example.com')->subject('Denied');
            });

            $this->fail('A Graph rejection must surface as a transport error.');
        } catch (TransportException $exception) {
            $this->assertStringContainsString('notifications@example.com', $exception->getMessage());
            $this->assertStringContainsString('HTTP 403', $exception->getMessage());
            $this->assertStringContainsString('ErrorAccessDenied', $exception->getMessage());
        }
    }

    public function test_an_unauthorized_response_drops_the_cached_token(): void
    {
        $this->fakeMicrosoft(sendMail: Http::response(['error' => ['code' => 'InvalidAuthenticationToken']], 401));

        try {
            $this->sendHtml(function (Message $message): void {
                $message->from('notifications@example.com')->to('amr.zayed@example.com')->subject('Revoked');
            });
        } catch (TransportException) {
            // Expected: the point is what the failure leaves in the cache.
        }

        $this->assertFalse(Cache::has('microsoft-graph.mail.token.tenant-1.client-1'));
    }

    public function test_the_mailer_cannot_be_used_without_its_credentials(): void
    {
        config(['services.microsoft_graph.client_secret' => null]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('MICROSOFT_CLIENT_SECRET');

        Mail::mailer('microsoft-graph');
    }

    /**
     * @param  PromiseInterface|Response|null  $sendMail
     */
    private function fakeMicrosoft(mixed $sendMail = null): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'token-123', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => $sendMail ?? Http::response('', 202),
        ]);
    }

    /**
     * @param  callable(Message): void  $configure
     */
    private function sendHtml(callable $configure, string $html = '<p>Hello</p>'): void
    {
        Mail::mailer('microsoft-graph')->html($html, $configure);
    }
}
