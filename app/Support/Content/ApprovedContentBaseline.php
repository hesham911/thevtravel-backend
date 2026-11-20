<?php

namespace App\Support\Content;

use App\Content\PageContentData;
use App\Models\Faq;
use App\Models\FaqCategory;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Models\Setting;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use App\Support\Media\SvgSanitizer;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

final class ApprovedContentBaseline
{
    public const PAGES = ['home', 'about-us', 'contact-us', 'how-booking-works', 'faq', 'journeys', 'shared', 'privacy-policy', 'terms-and-conditions'];

    public const SETTINGS = ['site_name', 'site_tagline', 'contact_email', 'support_email', 'contact_phones', 'contact_address', 'contact_working_hours_from_day', 'contact_working_hours_to_day', 'contact_working_hours_from_time', 'contact_working_hours_to_time', 'contact_map_url', 'social_twitter', 'social_linkedin', 'social_instagram', 'social_facebook', 'social_youtube', 'social_whatsapp', 'social_tiktok'];

    public const PAGE_FIELDS = ['label', 'meta_title', 'meta_description', 'public_path', 'canonical_url', 'is_indexable', 'include_in_sitemap', 'status', 'sort_order'];

    public static function path(): string
    {
        return config('cms.approved_baseline_path', database_path('data/approved-content.json'));
    }

    /** @return array<string, mixed> */
    public function capture(): array
    {
        $pages = [];
        $registry = app(ContentDefinitionRegistry::class);
        foreach (self::PAGES as $key) {
            $page = Page::query()->where('key', $key)->firstOrFail();
            $sections = [];
            foreach ($registry->forPage($key)->orderedSections() as $definition) {
                $section = $page->sections()->where('section_key', $definition->sectionKey)->firstOrFail();
                $items = $section->items()->orderBy('sort_order')->orderBy('id')->get()->map(fn (PageSectionItem $item): array => [
                    'attributes' => $this->attributes($item, ['title', 'description', 'icon', 'link', 'data', 'status', 'sort_order']),
                    'media' => $this->media($item),
                ])->all();
                $sections[$definition->sectionKey] = [
                    'attributes' => $this->attributes($section, ['label', 'data', 'status', 'sort_order']),
                    'items' => $items,
                    'media' => $this->media($section),
                ];
            }
            $pages[$key] = ['attributes' => $this->attributes($page, self::PAGE_FIELDS), 'sections' => $sections, 'media' => $this->media($page)];
        }
        $slugs = array_column(PageContentData::page('faq')['faqs'], 'slug');

        return $this->sorted([
            'version' => 1,
            'pages' => $pages,
            'faq_categories' => FaqCategory::query()->whereIn('slug', array_column(PageContentData::page('faq')['categories'], 'slug'))->orderBy('slug')->get()->mapWithKeys(fn (FaqCategory $category): array => [$category->slug => ['attributes' => $this->attributes($category, ['name', 'icon', 'status', 'sort_order']), 'media' => $this->media($category)]])->all(),
            'faqs' => Faq::query()->whereIn('slug', $slugs)->orderBy('slug')->get()->mapWithKeys(fn (Faq $faq): array => [$faq->slug => ['attributes' => $this->attributes($faq, ['question', 'answer', 'status', 'sort_order']), 'categories' => $faq->categories->pluck('slug')->all()]])->all(),
            'settings' => Setting::query()->whereIn('key', self::SETTINGS)->orderBy('key')->pluck('value', 'key')->all(),
        ]);
    }

    /** @param list<string> $fields
     * @return array<string, mixed>
     */
    private function attributes(Page|PageSection|PageSectionItem|Faq|FaqCategory $model, array $fields): array
    {
        $attributes = [];
        foreach ($fields as $field) {
            $value = ! ($model instanceof PageSection) && $model->isTranslatableAttribute($field)
                ? $model->getTranslations($field) : $model->getAttribute($field);
            $attributes[$field] = $value instanceof \BackedEnum ? $value->value : $value;
        }

        return $attributes;
    }

    /** Export references only to matching source assets; never copy arbitrary uploads.
     * @return list<array{collection: string, source: string, sha256: string}>
     */
    private function media(Model&HasMedia $model): array
    {
        $assets = [];
        foreach ($model->media()->orderBy('collection_name')->orderBy('order_column')->get() as $media) {
            if (! $media instanceof Media) {
                throw new RuntimeException('Unsupported CMS media model.');
            }
            $assets[] = $this->sourceAsset($media);
        }

        return $assets;
    }

    /** @return array{collection: string, source: string, sha256: string} */
    private function sourceAsset(Media $media): array
    {
        $hash = is_file($media->getPath()) ? hash_file('sha256', $media->getPath()) : null;
        foreach (['pages', 'icons'] as $directory) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(database_path('seeders/assets/'.$directory), \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (! $file->isFile()) {
                    continue;
                }
                $sourceHash = hash_file('sha256', $file->getPathname());
                $sanitized = $file->getExtension() === 'svg' ? SvgSanitizer::sanitize(file_get_contents($file->getPathname())) : null;
                if ($hash !== null && ($sourceHash === $hash || ($sanitized !== null && hash('sha256', $sanitized) === $hash))) {
                    return ['collection' => $media->collection_name, 'source' => substr($file->getPathname(), strlen(database_path('seeders/assets/'))), 'sha256' => $sourceHash];
                }
            }
        }

        throw new RuntimeException("Media {$media->id} ({$media->file_name}) has no matching source-controlled page/icon asset. Review and copy the approved file into database/seeders/assets/pages before capturing.");
    }

    /** @param array<string|int, mixed> $data
     * @return array<string|int, mixed>
     */
    private function sorted(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data);
        }
        foreach ($data as &$value) {
            if (is_array($value)) {
                $value = $this->sorted($value);
            }
        }

        return $data;
    }
}
