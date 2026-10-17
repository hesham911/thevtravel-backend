<?php

namespace App\Http\Resources\Api\Public;

use App\Enums\ContentStatus;
use App\Http\Resources\Api\Public\Landing\HeroSlideResource;
use App\Http\Resources\Api\Public\Landing\PageSectionItemResource;
use App\Http\Resources\Api\Public\Landing\ProjectResource;
use App\Http\Resources\Api\Public\Landing\ServiceCategoryCardResource;
use App\Http\Resources\Api\Public\Landing\TeamMemberResource;
use App\Http\Resources\Api\Public\Landing\TestimonialResource;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\Project;
use App\Models\ServiceCategory;
use App\Models\TeamMember;
use App\Models\Testimonial;
use App\Services\Localization\ArrayLocalizer;
use App\Services\Media\MediaUploadService;
use App\Services\Pages\ContactDetails;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class PageSectionResource extends JsonResource
{
    /** How many featured Projects the Home "Our Work" section shows. */
    public const OUR_WORK_PROJECT_LIMIT = 4;

    /** @var Collection<int, ServiceCategory>|null Memoized category-card records. */
    private ?Collection $serviceCategoryCards = null;

    /**
     * Reuse category cards the caller already loaded — PageResource passes
     * the Services page's ServicesPageCatalog::$categories here so the
     * `categories` section never queries what the page already has.
     *
     * @param  Collection<int, ServiceCategory>  $cards
     */
    public function withServiceCategoryCards(Collection $cards): static
    {
        $this->serviceCategoryCards = $cards;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();

        $localizedData = app(ArrayLocalizer::class)->localize($this->data ?? [], $locale);

        if ($this->isHomeSection('get_in_touch')) {
            $localizedData = array_merge($localizedData, $this->contactDetails(true), $this->contactCoordinates());
        }

        // Future-Ready Insights gained `sub_body` after rows were already
        // seeded; those rows are never rewritten, so serve the key as null
        // until an admin saves the section with a value.
        $subBody = $localizedData['sub_body'] ?? null;

        if ($this->isContactSection('get_in_touch')) {
            $localizedData = array_merge($localizedData, $this->contactDetails());
            $localizedData['latitude'] = $this->numericValue($localizedData['latitude'] ?? null);
            $localizedData['longitude'] = $this->numericValue($localizedData['longitude'] ?? null);
        }

        // The Services page's editorial categories wrapper also reports the
        // default key. The page-level categories collection exposes the
        // actual cards and selected state, while GET
        // /api/public/pages/services selects this same first category when
        // called without `?category_key=` (see ServicesPageCatalog).
        if ($this->isServicesSection('categories')) {
            $localizedData['default_category_key'] = $this->serviceCategoryCards()->first()?->key;
        }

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
            // The exceptions are the Home hero (items = the service-category
            // slider) and Home "Our Services" (items = the service-category
            // cards with their nested services) — see items().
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

    /**
     * Four Home sections draw their `items` from a business module instead
     * of page_section_items, so a record created or edited in its own
     * dashboard shows up with no separate CMS copy to keep in sync:
     *
     *  - hero: the slider (same set, order and slide shape as `/api/home`'s
     *    `hero_slider`) — HeroSlideResource over the published Service
     *    Categories.
     *  - our_services: one card per category with its published services
     *    nested inside — ServiceCategoryCardResource.
     *  - our_work: the published Projects flagged "featured" in the Projects
     *    dashboard, in sort order, capped at OUR_WORK_PROJECT_LIMIT —
     *    ProjectResource (client_name = card heading, title = sub-heading,
     *    cover_url = artwork, route = "View Project").
     *  - testimonials: every published Testimonial in sort order —
     *    TestimonialResource (the "Client Reviews" cards).
     *
     * About Us does the same for one section:
     *
     *  - team: every published Team Member in sort order — TeamMemberResource
     *    (the "Meet the People Behind Pulvent" slider), so a person added or
     *    published in Team Members appears on About Us with no CMS copy.
     *
     * Services has one special editorial section:
     *
     *  - categories: an editorial wrapper only. Its category cards are the
     *    page-level `categories` key and the selected category's detailed
     *    services are the page-level, paginated `services` key (see
     *    ServicesPageCatalog / PageResource).
     *
     * Every other section keeps its own page_section_items rows. Each
     * module query eager-loads `media`, so serializing N cards costs one
     * media query, not N.
     */
    private function items(): ResourceCollection
    {
        if ($this->isAboutSection('team')) {
            return TeamMemberResource::collection(
                TeamMember::query()->published()->ordered()->with('media')->get()
            );
        }

        if ($this->isHomeSection('hero')) {
            return HeroSlideResource::collection(
                $this->publishedCategories()->get()
            );
        }

        if ($this->isHomeSection('our_services')) {
            return ServiceCategoryCardResource::collection($this->serviceCategoryCards());
        }

        if ($this->isServicesSection('categories')) {
            return PageSectionItemResource::collection(collect());
        }

        if ($this->isHomeSection('our_work')) {
            return ProjectResource::collection(
                Project::query()
                    ->published()
                    ->featured()
                    ->ordered()
                    ->with('media')
                    ->limit(self::OUR_WORK_PROJECT_LIMIT)
                    ->get()
            );
        }

        if ($this->isHomeSection('testimonials')) {
            return TestimonialResource::collection(
                Testimonial::query()->published()->ordered()->with('media')->get()
            );
        }

        return PageSectionItemResource::collection($this->whenLoaded('items'));
    }

    /**
     * The contact card's details for Home "Get In Touch", read from their
     * single source of truth rather than a second CMS copy: phone/email/
     * address from the public contact Settings (the same rows Contact Us's
     * `info` block and the Site Settings page use) and the map pin from the
     * Contact Us page's published `get_in_touch` section (where the Website
     * Content editor stores latitude/longitude). Values an admin has not
     * filled in come back null rather than being invented.
     *
     * @return array<string, mixed>
     */
    private function contactDetails(bool $includeLegacyPhone = false): array
    {
        $data = app(ContactDetails::class)->publicData();

        return $includeLegacyPhone
            ? [...$data, 'phone' => $data['phones'][0] ?? null]
            : $data;
    }

    /** @return array{latitude: ?float, longitude: ?float} */
    private function contactCoordinates(): array
    {
        $contactPage = Page::query()->where('key', 'contact-us')->first();

        $coordinates = $contactPage === null ? [] : (PageSection::query()
            ->where('page_id', $contactPage->id)
            ->where('section_key', 'get_in_touch')
            ->where('status', ContentStatus::Published)
            ->value('data') ?? []);

        if (is_string($coordinates)) {
            $coordinates = json_decode($coordinates, true) ?: [];
        }

        return [
            'latitude' => $this->numericValue($coordinates['latitude'] ?? null),
            'longitude' => $this->numericValue($coordinates['longitude'] ?? null),
        ];
    }

    private function numericValue(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * Published categories in dashboard order, with their `image` media
     * eager-loaded so serializing N categories is not N extra media queries.
     *
     * @return Builder<ServiceCategory>
     */
    private function publishedCategories(): Builder
    {
        return ServiceCategory::query()->published()->ordered()->with('media');
    }

    private function isHomeSection(string $sectionKey): bool
    {
        return $this->section_key === $sectionKey && $this->page?->key === 'home';
    }

    private function isAboutSection(string $sectionKey): bool
    {
        return $this->section_key === $sectionKey && $this->page?->key === 'about-us';
    }

    private function isServicesSection(string $sectionKey): bool
    {
        return $this->section_key === $sectionKey && $this->page?->key === 'services';
    }

    private function isContactSection(string $sectionKey): bool
    {
        return $this->section_key === $sectionKey && $this->page?->key === 'contact-us';
    }

    /**
     * The category cards' records: published categories in dashboard order,
     * each with its published services (in their own order) eager-loaded —
     * one categories query, one services query and one media query however
     * many cards there are. The Services page injects its already-loaded
     * collection; Home loads it here.
     *
     * @return Collection<int, ServiceCategory>
     */
    private function serviceCategoryCards(): Collection
    {
        return $this->serviceCategoryCards ??= $this->publishedCategories()
            ->with(['services' => fn ($query) => $query->published()->ordered()])
            ->get();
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
