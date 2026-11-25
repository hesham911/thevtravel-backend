<?php

namespace Tests\Feature\Landing\PublicApi;

use App\Enums\ContactMessageStatus;
use App\Models\ContactMessage;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContactUsTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/contact';

    // ─── GET /api/contact ────────────────────────────────────────────────

    public function test_returns_page_content_and_contact_info(): void
    {
        $page = Page::factory()->create(['key' => 'contact-us']);
        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'content',
            'data' => ['title' => ['en' => "Let's Build Something Amazing Together.", 'fr' => 'عنوان عربي']],
        ]);
        Setting::factory()->inGroup('general')->create(['key' => 'contact_email', 'value' => 'mh3995945@gmail.com']);
        Setting::factory()->inGroup('general')->create(['key' => 'support_email', 'value' => 'support@thevtravel.com']);
        Setting::factory()->inGroup('social')->create(['key' => 'social_whatsapp', 'value' => 'https://wa.me/201202522520']);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.content.title', "Let's Build Something Amazing Together.")
            ->assertJsonPath('data.info.email', 'mh3995945@gmail.com')
            ->assertJsonPath('data.info.support_email', 'support@thevtravel.com')
            ->assertJsonPath('data.info.social.whatsapp', 'https://wa.me/201202522520');
    }

    /**
     * The phone numbers, office address, working hours and map link were
     * retired with the CMS's Contact Info tab — nothing on the site rendered
     * them. Their Setting rows survive; the endpoint simply stops publishing
     * them, so a frontend cannot start depending on them again.
     */
    public function test_the_retired_contact_fields_are_no_longer_published(): void
    {
        $page = Page::factory()->create(['key' => 'contact-us']);
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'content']);

        Setting::factory()->inGroup('contact')->create(['key' => 'contact_phone', 'value' => '+20 120 252 252']);
        Setting::factory()->inGroup('contact')->create(['key' => 'contact_address', 'value' => '129 Othman Ibn Affan St.']);
        Setting::factory()->inGroup('contact')->create(['key' => 'contact_map_url', 'value' => 'https://maps.example/x']);

        $info = $this->getJson($this->url)->assertOk()->json('data.info');

        foreach (['phone', 'phones', 'address', 'working_hours', 'map_url'] as $field) {
            $this->assertArrayNotHasKey($field, $info, "`{$field}` is still published.");
        }

        // The rows themselves are untouched by the release that stopped
        // reading them.
        $this->assertDatabaseHas('settings', ['key' => 'contact_address', 'value' => '129 Othman Ibn Affan St.']);
    }

    public function test_private_settings_are_excluded_from_contact_info(): void
    {
        Setting::factory()->inGroup('contact')->private()->create(['key' => 'contact_phone', 'value' => 'secret']);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)->assertJsonPath('data.info.phone', null);
    }

    public function test_does_not_require_authentication_for_get(): void
    {
        $this->getJson($this->url)->assertStatus(200);
    }

    // ─── POST /api/contact ───────────────────────────────────────────────

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'message' => 'I need help with a new project.',
        ], $overrides);
    }

    public function test_valid_submission_creates_a_contact_message(): void
    {
        $response = $this->postJson($this->url, $this->validPayload());

        $response->assertStatus(201)->assertJsonPath('success', true);

        $this->assertDatabaseHas('contact_messages', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ]);
    }

    public function test_message_defaults_to_new_status(): void
    {
        $this->postJson($this->url, $this->validPayload())->assertStatus(201);

        $message = ContactMessage::first();
        $this->assertSame(ContactMessageStatus::New, $message->status);
    }

    public function test_name_email_and_message_are_required(): void
    {
        $this->postJson($this->url, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'email', 'message']);
    }

    public function test_invalid_email_fails_validation(): void
    {
        $this->postJson($this->url, $this->validPayload(['email' => 'not-an-email']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_phone_is_optional(): void
    {
        $this->postJson($this->url, $this->validPayload(['phone' => '+201234567890']))
            ->assertStatus(201);

        $this->assertDatabaseHas('contact_messages', ['phone' => '+201234567890']);
    }

    public function test_does_not_require_authentication_for_post(): void
    {
        $this->postJson($this->url, $this->validPayload())->assertStatus(201);
    }

    // ─── POST /api/contact — localization ──────────────────────────────────

    public function test_english_success_message(): void
    {
        $this->postJson($this->url.'?lang=en', $this->validPayload())
            ->assertStatus(201)
            ->assertExactJson([
                'success' => true,
                'message' => 'Your message has been sent successfully.',
                'data' => null,
            ]);
    }

    public function test_supported_locale_success_message(): void
    {
        $this->postJson($this->url.'?lang=fr', $this->validPayload())
            ->assertStatus(201)
            ->assertExactJson([
                'success' => true,
                'message' => 'Your message has been sent successfully.',
                'data' => null,
            ]);
    }

    public function test_supported_locale_success_message_via_accept_language_header(): void
    {
        $this->postJson($this->url, $this->validPayload(), ['Accept-Language' => 'fr-FR,fr;q=0.9'])
            ->assertStatus(201)
            ->assertJsonPath('message', 'Your message has been sent successfully.');
    }

    public function test_english_validation_messages(): void
    {
        $this->postJson($this->url.'?lang=en', ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['name', 'email', 'message']])
            ->assertJsonPath('message', 'The name field is required. (and 2 more errors)')
            ->assertJsonPath('errors.name.0', 'The name field is required.')
            ->assertJsonPath('errors.email.0', 'The email field must be a valid email address.')
            ->assertJsonPath('errors.message.0', 'The message field is required.');
    }

    public function test_supported_locale_validation_messages(): void
    {
        $this->postJson($this->url.'?lang=fr', ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['name', 'email', 'message']])
            ->assertJsonPath('message', 'The name field is required. (and 2 more errors)')
            ->assertJsonPath('errors.name.0', 'The name field is required.')
            ->assertJsonPath('errors.email.0', 'The email field must be a valid email address.')
            ->assertJsonPath('errors.message.0', 'The message field is required.');
    }

    public function test_supported_locale_validation_messages_use_human_readable_field_names(): void
    {
        $response = $this->postJson($this->url.'?lang=fr', [
            'email' => 'not-an-email',
            'phone' => str_repeat('1', 51),
        ])->assertStatus(422);

        $messages = collect($response->json('errors'))->flatten()->all();

        $this->assertNotEmpty($messages);

        foreach ($messages as $message) {
            $this->assertMatchesRegularExpression('/\b(name|email|phone|message)\b/i', $message);
        }

        $this->assertSame('The phone field must not be greater than 50 characters.', $response->json('errors.phone.0'));
    }
}
