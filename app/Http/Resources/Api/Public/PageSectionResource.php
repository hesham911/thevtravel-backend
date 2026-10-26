<?php

namespace App\Http\Resources\Api\Public;

use App\Enums\ContentStatus;
use App\Http\Resources\Api\Public\Landing\PageSectionItemResource;
use App\Models\Destination;
use App\Models\Setting;
use App\Services\Localization\ArrayLocalizer;
use App\Services\Media\MediaUploadService;
use App\Services\Pages\ContactDetails;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Support\Arr;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class PageSectionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();

        $localizedData = app(ArrayLocalizer::class)->localize($this->data ?? [], $locale);

        // The site's chrome is drawn from one request: the `shared` page's
        // sections carry the words, and the logos, addresses and social
        // links they display are Settings rows, merged in here rather than
        // kept as a second copy in the CMS.
        if ($this->isSharedSection('header')) {
            $localizedData = array_merge($localizedData, $this->logoUrls(), ['site_name' => $this->settingValue('site_name')]);
        }

        if ($this->isSharedSection('footer_brand')) {
            $localizedData = array_merge($localizedData, $this->logoUrls(), $this->contactDetails());
        }

        // The footer's Journeys column lists destinations between its own
        // links. They are Destination records, so the catalogue and the
        // footer can never disagree about what Egypt's destinations are, and
        // there is no editorial copy of a destination name to keep in step.
        if ($this->isSharedSection('footer_journeys')) {
            $localizedData['destinations'] = $this->destinationLinks(
                (int) ($localizedData['destination_limit'] ?? 4),
                $locale,
            );
        }

        // A section gains a key after its row was already seeded — rows are
        // never rewritten — so serve it as null until an admin saves a value.
        $subBody = $localizedData['sub_body'] ?? null;

        $title = $localizedData['title'] ?? null;
        $subtitle = $localizedData['subtitle'] ?? null;
        $body = $localizedData['body'] ?? null;

        // data.cta is the canonical CTA shape; the legacy flat
        // button_text/button_url keys are a read-only fallback, and so is the
        // flat cta_text/cta_url pair the Home sections store (they stay in
        // `data` too, so nothing a frontend already reads moves).
        $cta = $localizedData['cta'] ?? null;
        $buttonText = $cta['text'] ?? $localizedData['button_text'] ?? $localizedData['cta_text'] ?? null;
        $buttonUrl = $cta['url'] ?? $localizedData['button_url'] ?? $localizedData['cta_url'] ?? null;

        return [
            'id' => $this->id,
            'page_key' => $this->page?->key,
            'section_key' => $this->section_key,
            'title' => $title,
            'subtitle' => $subtitle,
            'body' => $body,
            'sub_body' => $subBody,
            'button_text' => $buttonText,
            'button_url' => $buttonUrl,
            'data' => Arr::except($localizedData, ['title', 'subtitle', 'body', 'sub_body', 'button_text', 'button_url']),
            // A section's repeatable, image-carrying rows live in
            // page_section_items, not in `data` — sections such as partners,
            // working_process and payment_options carry ALL of their real
            // content there. Serialized with the same PageSectionItemResource
            // the Landing endpoints already use, so both contracts agree.
            // The exception is Home "Client Reviews", whose items are the
            // published Testimonials — see items().
            'items' => $this->items(),
            'sort_order' => $this->sort_order,
            'media' => [
                'background' => $this->mediaPayload('background'),
                'image' => $this->mediaPayload('image'),
                'icon' => $this->mediaPayload('icon'),
                'gallery' => app(MediaUploadService::class)->collectionToPayload($this->resource, 'gallery'),
                'video' => $this->mediaPayload('video'),
            ],
        ];
    }

    /** A section's repeated content is its own page_section_items rows. */
    private function items(): ResourceCollection
    {
        return PageSectionItemResource::collection($this->whenLoaded('items'));
    }

    /**
     * The addresses, phone numbers and social links the footer and the
     * Contact page display, read from their single source of truth — the
     * public contact and social Settings the Site Settings page edits —
     * rather than a second CMS copy. Values an admin has not filled in come
     * back null rather than being invented, and every "Chat on WhatsApp"
     * button on the site is disabled while the WhatsApp link is empty.
     *
     * @return array<string, mixed>
     */
    private function contactDetails(): array
    {
        return app(ContactDetails::class)->publicData();
    }

    /**
     * The two logo files the site switches between. Null while none is
     * uploaded, which is deliberate: the frontend ships the brand artwork
     * for both themes and uses it until a logo is set here.
     *
     * @return array{logo_light_url: ?string, logo_dark_url: ?string}
     */
    private function logoUrls(): array
    {
        return [
            'logo_light_url' => $this->logoUrl('site_logo'),
            'logo_dark_url' => $this->logoUrl('site_logo_dark'),
        ];
    }

    private function logoUrl(string $key): ?string
    {
        return Setting::query()
            ->where('key', $key)
            ->where('is_public', true)
            ->first()
            ?->localizedImageUrl();
    }

    /**
     * The first N published destinations, named in the request locale, each
     * with the catalogue link filtered by its slug — a stable identifier, so
     * the link means the same thing in every language.
     *
     * @return list<array{slug: string, name: ?string, journeys_path: string}>
     */
    private function destinationLinks(int $limit, string $locale): array
    {
        if ($limit < 1) {
            return [];
        }

        return Destination::query()
            ->where('status', ContentStatus::Published)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn (Destination $destination): array => [
                'slug' => $destination->slug,
                'name' => $destination->getTranslation('name', $locale),
                'journeys_path' => '/journeys?destination='.$destination->slug,
            ])
            ->all();
    }

    private function settingValue(string $key): ?string
    {
        $value = Setting::query()
            ->where('key', $key)
            ->where('is_public', true)
            ->value('value');

        return filled($value) ? (string) $value : null;
    }

    private function isSharedSection(string $sectionKey): bool
    {
        return $this->section_key === $sectionKey && $this->page?->key === 'shared';
    }

    private function mediaPayload(string $collection): ?array
    {
        $media = $this->getFirstMedia($collection);

        if (! $media instanceof Media) {
            return null;
        }

        return app(MediaUploadService::class)->toPayload($media);
    }
}
