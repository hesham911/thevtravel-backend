<?php

namespace Database\Seeders;

use App\Models\Faq;
use App\Models\FaqCategory;
use App\Models\Page;
use App\Models\Setting;
use App\Support\Content\ApprovedContentBaseline;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;

class ApprovedContentSeeder extends Seeder
{
    /** A captured baseline takes precedence on a fresh install, never over existing editorial content. */
    public function run(): void
    {
        if (! is_file(ApprovedContentBaseline::path())) {
            return;
        }
        $baseline = json_decode(file_get_contents(ApprovedContentBaseline::path()), true, flags: JSON_THROW_ON_ERROR);
        foreach (ApprovedContentBaseline::PAGES as $key) {
            $data = $baseline['pages'][$key] ?? null;
            if ($data === null || Page::withTrashed()->where('key', $key)->exists()) {
                continue;
            }
            $page = Page::create(['key' => $key, ...$data['attributes']]);
            $this->attach($page, $data['media']);
            foreach ($data['sections'] as $sectionKey => $sectionData) {
                $section = $page->sections()->create(['section_key' => $sectionKey, ...$sectionData['attributes']]);
                $this->attach($section, $sectionData['media']);
                foreach ($sectionData['items'] as $itemData) {
                    $item = $section->items()->create($itemData['attributes']);
                    $this->attach($item, $itemData['media']);
                }
            }
        }
        foreach ($baseline['faq_categories'] ?? [] as $slug => $data) {
            if (! FaqCategory::withTrashed()->where('slug', $slug)->exists()) {
                $category = FaqCategory::create(['slug' => $slug, ...$data['attributes']]);
                $this->attach($category, $data['media']);
            }
        }
        foreach ($baseline['faqs'] ?? [] as $slug => $data) {
            if (! Faq::withTrashed()->where('slug', $slug)->exists()) {
                $faq = Faq::create(['slug' => $slug, ...$data['attributes']]);
                $faq->categories()->sync(FaqCategory::query()->whereIn('slug', $data['categories'])->pluck('id'));
            }
        }
        foreach ($baseline['settings'] ?? [] as $key => $value) {
            if (in_array($key, ApprovedContentBaseline::SETTINGS, true)) {
                Setting::firstOrCreate(['key' => $key], ['value' => $value]);
            }
        }
    }

    /** @param list<array{collection: string, source: string, sha256: string}> $assets */
    private function attach(Model&HasMedia $model, array $assets): void
    {
        foreach ($assets as $asset) {
            $source = realpath(database_path('seeders/assets/'.$asset['source']));
            $root = realpath(database_path('seeders/assets'));
            if ($source === false || ! str_starts_with($source, $root.DIRECTORY_SEPARATOR) || hash_file('sha256', $source) !== $asset['sha256']) {
                throw new RuntimeException('Approved CMS asset missing or changed: '.$asset['source']);
            }
            $model->addMedia($source)->preservingOriginal()->toMediaCollection($asset['collection']);
        }
    }
}
