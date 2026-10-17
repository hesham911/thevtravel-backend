<?php

namespace Tests\Feature\Landing\PublicApi;

use App\Enums\NewsletterStatus;
use App\Enums\SettingValueType;
use App\Mail\CompanyPortfolioMail;
use App\Models\Setting;
use App\Support\Settings\CompanyPortfolio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * POST /api/portfolio-request — the Future-Ready Insights email capture:
 * emails the portfolio PDF configured in Site Settings to the given address.
 */
class PortfolioRequestTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/portfolio-request';

    private string $storedPath = 'settings/01HZPORTFOLIO.pdf';

    /** Configures a portfolio exactly as the Settings page would. */
    private function configurePortfolio(string $contents = '%PDF-1.4 portfolio'): Setting
    {
        Storage::fake(CompanyPortfolio::DISK)->put($this->storedPath, $contents);

        return Setting::factory()->create([
            'key' => CompanyPortfolio::KEY,
            'value' => $this->storedPath,
            'value_type' => SettingValueType::File,
            'group' => 'general',
            'is_public' => false,
        ]);
    }

    /**
     * The mailable that was sent carries the bytes of the configured
     * portfolio, under a fixed name. A disk attachment is read through the
     * filesystem and attached as data, so the assertion is on the data — and
     * it runs inside the closure because a faked mailable only resolves its
     * attachments once it is built.
     */
    private function assertPortfolioAttachedFromStorage(): void
    {
        $expected = Storage::disk(CompanyPortfolio::DISK)->get($this->storedPath);

        Mail::assertSent(CompanyPortfolioMail::class, function (CompanyPortfolioMail $mail) use ($expected): bool {
            $mail->assertHasAttachedData(
                $expected,
                CompanyPortfolio::ATTACHMENT_NAME,
                ['mime' => CompanyPortfolio::MIME_TYPE],
            );

            return true;
        });
    }

    // ─── Happy path ──────────────────────────────────────────────────────────

    public function test_valid_email_sends_the_portfolio(): void
    {
        $this->configurePortfolio();
        Mail::fake();

        $this->postJson($this->url, ['email' => 'jane@example.com'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', __('api.portfolio.success'));

        Mail::assertSent(CompanyPortfolioMail::class, fn (CompanyPortfolioMail $mail): bool => $mail->hasTo('jane@example.com'));
    }

    public function test_the_sent_email_attaches_the_configured_pdf(): void
    {
        $this->configurePortfolio();
        Mail::fake();

        $this->postJson($this->url, ['email' => 'jane@example.com'])->assertOk();

        $this->assertPortfolioAttachedFromStorage();
    }

    /** The real message, built and transported: subject, filename, and bytes. */
    public function test_the_delivered_message_carries_the_pdf_bytes(): void
    {
        $this->configurePortfolio('%PDF-1.4 the real portfolio bytes');

        $this->postJson($this->url, ['email' => 'jane@example.com'])->assertOk();

        $messages = Mail::getSymfonyTransport()->messages();

        $this->assertCount(1, $messages);

        $sent = $messages[0]->getOriginalMessage();
        $attachments = $sent->getAttachments();

        $this->assertSame(__('api.portfolio.subject'), $sent->getSubject());
        $this->assertCount(1, $attachments);
        $this->assertSame(CompanyPortfolio::ATTACHMENT_NAME, $attachments[0]->getFilename());
        $this->assertSame('%PDF-1.4 the real portfolio bytes', $attachments[0]->getBody());
    }

    public function test_does_not_require_authentication(): void
    {
        $this->configurePortfolio();
        Mail::fake();

        $this->postJson($this->url, ['email' => 'jane@example.com'])->assertOk();
    }

    // ─── Validation ──────────────────────────────────────────────────────────

    public function test_invalid_email_returns_a_validation_error_and_sends_nothing(): void
    {
        $this->configurePortfolio();
        Mail::fake();

        $this->postJson($this->url, ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        Mail::assertNothingSent();
    }

    public function test_email_is_required(): void
    {
        $this->configurePortfolio();
        Mail::fake();

        $this->postJson($this->url, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        Mail::assertNothingSent();
    }

    // ─── Nothing configured ──────────────────────────────────────────────────

    public function test_missing_portfolio_returns_a_safe_error_and_sends_nothing(): void
    {
        Storage::fake(CompanyPortfolio::DISK);
        Mail::fake();

        $response = $this->postJson($this->url, ['email' => 'jane@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', __('api.portfolio.unavailable'));

        Mail::assertNothingSent();

        // The response reveals nothing about storage: no disk, key or path.
        $body = $response->getContent();
        $this->assertStringNotContainsString('settings/', $body);
        $this->assertStringNotContainsString(CompanyPortfolio::KEY, $body);
        $this->assertStringNotContainsString(CompanyPortfolio::DISK, $body);
        $this->assertStringNotContainsString(storage_path(), $body);
    }

    public function test_a_configured_file_that_is_gone_returns_the_same_safe_error(): void
    {
        Storage::fake(CompanyPortfolio::DISK);
        Mail::fake();

        Setting::factory()->create([
            'key' => CompanyPortfolio::KEY,
            'value' => 'settings/deleted.pdf',
            'value_type' => SettingValueType::File,
            'group' => 'general',
            'is_public' => false,
        ]);

        $this->postJson($this->url, ['email' => 'jane@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('message', __('api.portfolio.unavailable'));

        Mail::assertNothingSent();
    }

    public function test_the_unavailable_message_is_localized(): void
    {
        Storage::fake(CompanyPortfolio::DISK);
        Mail::fake();

        $this->postJson($this->url.'?lang=ar', ['email' => 'jane@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('message', __('api.portfolio.unavailable', locale: 'ar'));
    }

    // ─── The request cannot choose the file ──────────────────────────────────

    public function test_the_request_cannot_override_the_attachment(): void
    {
        $this->configurePortfolio();
        Storage::disk(CompanyPortfolio::DISK)->put('settings/secret.pdf', 'not for you');
        Mail::fake();

        $this->postJson($this->url, [
            'email' => 'jane@example.com',
            'path' => 'settings/secret.pdf',
            'attachment' => '/etc/passwd',
            'file' => 'settings/secret.pdf',
            'disk' => 'public',
            CompanyPortfolio::KEY => 'settings/secret.pdf',
        ])->assertOk();

        $this->assertPortfolioAttachedFromStorage();
    }

    public function test_the_request_cannot_create_or_change_the_portfolio_setting(): void
    {
        $setting = $this->configurePortfolio();
        Mail::fake();

        $this->postJson($this->url, [
            'email' => 'jane@example.com',
            'value' => 'settings/secret.pdf',
        ])->assertOk();

        $this->assertSame($this->storedPath, $setting->fresh()->value);
        $this->assertSame(1, Setting::query()->where('key', CompanyPortfolio::KEY)->count());
    }

    // ─── Sender ──────────────────────────────────────────────────────────────

    /**
     * The mailable must not name a sender of its own: no `from` on the
     * envelope and no `from` set on the mailable, so Laravel applies the
     * global `mail.from` from MAIL_FROM_ADDRESS / MAIL_FROM_NAME.
     */
    public function test_the_mailable_does_not_override_the_global_sender(): void
    {
        $mail = new CompanyPortfolioMail($this->storedPath);

        $this->assertNull($mail->envelope()->from);
        $this->assertSame([], $mail->from);
        $this->assertSame([], $mail->replyTo);
    }

    /** The delivered message carries whatever `mail.from` is configured. */
    public function test_the_delivered_message_uses_the_configured_global_sender(): void
    {
        // Set before the request, because the mailer reads mail.from once,
        // when it is first resolved.
        config([
            'mail.from.address' => 'no-reply@configured-sender.test',
            'mail.from.name' => 'Configured Sender',
        ]);

        $this->configurePortfolio();

        $this->postJson($this->url, ['email' => 'jane@example.com'])->assertOk();

        $sent = Mail::getSymfonyTransport()->messages()[0]->getOriginalMessage();
        $from = $sent->getFrom();

        $this->assertCount(1, $from);
        $this->assertSame('no-reply@configured-sender.test', $from[0]->getAddress());
        $this->assertSame('Configured Sender', $from[0]->getName());
    }

    // ─── Abuse protection ────────────────────────────────────────────────────

    /** The same public-form limiter the other landing form endpoints use. */
    public function test_the_endpoint_is_throttled_like_the_other_public_forms(): void
    {
        $middleware = Route::getRoutes()->getByName('landing.portfolio-request')->gatherMiddleware();

        $this->assertContains('throttle:landing-forms', $middleware);
    }

    // ─── The rest of Future-Ready Insights is untouched ──────────────────────

    public function test_newsletter_subscription_still_behaves_as_before(): void
    {
        Mail::fake();

        $this->postJson('/api/newsletter/subscribe', ['email' => 'jane@example.com'])
            ->assertStatus(201)
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('newsletter_subscribers', [
            'email' => 'jane@example.com',
            'status' => NewsletterStatus::Subscribed->value,
        ]);

        Mail::assertNothingSent();
    }

    public function test_requesting_the_portfolio_does_not_subscribe_the_address(): void
    {
        $this->configurePortfolio();
        Mail::fake();

        $this->postJson($this->url, ['email' => 'jane@example.com'])->assertOk();

        $this->assertDatabaseMissing('newsletter_subscribers', ['email' => 'jane@example.com']);
    }
}
