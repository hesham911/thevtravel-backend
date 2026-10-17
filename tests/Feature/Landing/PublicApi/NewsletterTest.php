<?php

namespace Tests\Feature\Landing\PublicApi;

use App\Enums\NewsletterStatus;
use App\Models\NewsletterSubscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NewsletterTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/newsletter/subscribe';

    public function test_valid_email_creates_a_subscriber(): void
    {
        $response = $this->postJson($this->url, ['email' => 'jane@example.com']);

        $response->assertStatus(201)->assertJsonPath('success', true);

        $this->assertDatabaseHas('newsletter_subscribers', [
            'email' => 'jane@example.com',
            'status' => NewsletterStatus::Subscribed->value,
        ]);
    }

    public function test_invalid_email_fails_validation(): void
    {
        $this->postJson($this->url, ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_email_is_required(): void
    {
        $this->postJson($this->url, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_subscribing_twice_does_not_create_a_duplicate_row(): void
    {
        $this->postJson($this->url, ['email' => 'jane@example.com'])->assertStatus(201);
        $this->postJson($this->url, ['email' => 'jane@example.com'])->assertStatus(201);

        $this->assertSame(1, NewsletterSubscriber::where('email', 'jane@example.com')->count());
    }

    public function test_resubscribing_an_unsubscribed_email_reactivates_it(): void
    {
        NewsletterSubscriber::factory()->unsubscribed()->create(['email' => 'jane@example.com']);

        $this->postJson($this->url, ['email' => 'jane@example.com'])->assertStatus(201);

        $subscriber = NewsletterSubscriber::where('email', 'jane@example.com')->first();
        $this->assertSame(NewsletterStatus::Subscribed, $subscriber->status);
        $this->assertNull($subscriber->unsubscribed_at);
    }

    public function test_does_not_require_authentication(): void
    {
        $this->postJson($this->url, ['email' => 'jane@example.com'])->assertStatus(201);
    }
}
