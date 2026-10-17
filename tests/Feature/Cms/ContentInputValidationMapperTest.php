<?php

namespace Tests\Feature\Cms;

use App\Support\Content\Enums\ContentInputType;
use App\Support\Content\Validation\ContentInputValidationMapper;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class ContentInputValidationMapperTest extends TestCase
{
    private ContentInputValidationMapper $mapper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mapper = new ContentInputValidationMapper;
    }

    public function test_email_rules_are_nullable_email(): void
    {
        $this->assertSame(['nullable', 'email'], $this->mapper->rulesFor(ContentInputType::Email));
    }

    /** Content links are navigation targets (relative, anchor, mailto:, tel:, absolute) — never `url`-validated. */
    public function test_url_and_video_url_rules_are_a_bounded_string_without_the_url_rule(): void
    {
        $this->assertSame(['nullable', 'string', 'max:2048'], $this->mapper->rulesFor(ContentInputType::Url));
        $this->assertSame(['nullable', 'string', 'max:2048'], $this->mapper->rulesFor(ContentInputType::VideoUrl));
    }

    public function test_integer_rules(): void
    {
        $this->assertSame(['nullable', 'integer'], $this->mapper->rulesFor(ContentInputType::Integer));
    }

    public function test_decimal_money_percentage_are_nullable_numeric(): void
    {
        $this->assertSame(['nullable', 'numeric'], $this->mapper->rulesFor(ContentInputType::Decimal));
        $this->assertSame(['nullable', 'numeric'], $this->mapper->rulesFor(ContentInputType::Money));
        $this->assertSame(['nullable', 'numeric'], $this->mapper->rulesFor(ContentInputType::Percentage));
    }

    public function test_short_text_rules(): void
    {
        $this->assertSame(['nullable', 'string', 'max:255'], $this->mapper->rulesFor(ContentInputType::ShortText));
    }

    public function test_boolean_rules(): void
    {
        $this->assertSame(['nullable', 'boolean'], $this->mapper->rulesFor(ContentInputType::Boolean));
    }

    public function test_image_rules_include_image_and_config_driven_constraints(): void
    {
        $rules = $this->mapper->rulesFor(ContentInputType::Image);

        $this->assertContains('nullable', $rules);
        $this->assertContains('image', $rules);
        $this->assertTrue((bool) array_filter($rules, fn (string $rule): bool => str_starts_with($rule, 'mimetypes:')));
        $this->assertTrue((bool) array_filter($rules, fn (string $rule): bool => str_starts_with($rule, 'max:')));
    }

    public function test_video_upload_rules_use_video_mime_config(): void
    {
        $rules = $this->mapper->rulesFor(ContentInputType::VideoUpload);

        $this->assertContains('nullable', $rules);
        $this->assertContains('file', $rules);
        $mimeRule = array_values(array_filter($rules, fn (string $rule): bool => str_starts_with($rule, 'mimetypes:')))[0] ?? null;
        $this->assertNotNull($mimeRule);
        $this->assertStringContainsString('video/mp4', $mimeRule);
    }

    public function test_audio_upload_rules_use_audio_mime_config(): void
    {
        $rules = $this->mapper->rulesFor(ContentInputType::AudioUpload);

        $mimeRule = array_values(array_filter($rules, fn (string $rule): bool => str_starts_with($rule, 'mimetypes:')))[0] ?? null;
        $this->assertNotNull($mimeRule);
        $this->assertStringContainsString('audio/', $mimeRule);
    }

    /**
     * Filament's RichEditor keeps a TipTap document ARRAY in Livewire state and
     * only casts it to an HTML string on dehydration, so the rules — which run
     * against raw Livewire state — must accept an array. `string` here rejected
     * valid editor state and blocked the save.
     */
    public function test_rich_text_rules_are_nullable_array(): void
    {
        $this->assertSame(['nullable', 'array'], $this->mapper->rulesFor(ContentInputType::RichText));
    }

    public function test_rich_text_rules_accept_a_tiptap_array_state(): void
    {
        $rules = ['body' => $this->mapper->rulesFor(ContentInputType::RichText)];

        $state = ['body' => [
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello']]],
            ],
        ]];

        $this->assertTrue(Validator::make($state, $rules)->passes());
    }

    public function test_rich_text_rules_reject_a_non_array_value(): void
    {
        $rules = ['body' => $this->mapper->rulesFor(ContentInputType::RichText)];

        $this->assertFalse(Validator::make(['body' => '<p>Hello</p>'], $rules)->passes());
        $this->assertFalse(Validator::make(['body' => 42], $rules)->passes());
    }

    public function test_rich_text_rules_still_allow_null(): void
    {
        $rules = ['body' => $this->mapper->rulesFor(ContentInputType::RichText)];

        $this->assertTrue(Validator::make(['body' => null], $rules)->passes());
    }

    /** LongText is a plain Textarea — its state is, and stays, a string. */
    public function test_long_text_rules_are_unchanged_and_remain_string_based(): void
    {
        $this->assertSame(['nullable', 'string'], $this->mapper->rulesFor(ContentInputType::LongText));

        $rules = ['body' => $this->mapper->rulesFor(ContentInputType::LongText)];

        $this->assertTrue(Validator::make(['body' => 'plain text'], $rules)->passes());
        $this->assertTrue(Validator::make(['body' => null], $rules)->passes());
        $this->assertFalse(Validator::make(['body' => ['not' => 'a string']], $rules)->passes());
    }

    public function test_no_required_rule_is_ever_present(): void
    {
        foreach (ContentInputType::cases() as $type) {
            $this->assertNotContains('required', $this->mapper->rulesFor($type), "Type {$type->value} must not declare required");
        }
    }
}
