<?php

namespace Database\Seeders\Concerns;

use Spatie\MediaLibrary\HasMedia;

/**
 * Generated, clearly-labelled dev placeholder images for seeded records
 * whose public API needs a real media URL (client logos, category slides…).
 * Attached only while the collection is empty, so an admin upload is never
 * replaced and re-running the seeder never stacks duplicate media.
 */
trait SeedsPlaceholderImages
{
    protected function seedPlaceholderImage(HasMedia $model, string $label, string $fileName, string $collection = 'image'): void
    {
        if ($model->hasMedia($collection)) {
            return;
        }

        $model
            ->addMediaFromString($this->placeholderSvg($label))
            ->usingName($label)
            ->usingFileName($fileName)
            ->toMediaCollection($collection);
    }

    /** Same as seedPlaceholderImage() but a small square icon mark, for icon collections. */
    protected function seedPlaceholderIcon(HasMedia $model, string $label, string $fileName, string $collection): void
    {
        if ($model->hasMedia($collection)) {
            return;
        }

        $model
            ->addMediaFromString($this->placeholderIconSvg($label))
            ->usingName($label)
            ->usingFileName($fileName)
            ->toMediaCollection($collection);
    }

    /** A labelled 128×128 SVG icon placeholder (the label's initials). */
    protected function placeholderIconSvg(string $label): string
    {
        $initials = collect(preg_split('/[^A-Za-z0-9]+/', $label) ?: [])
            ->filter()
            ->map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))
            ->take(2)
            ->implode('');
        $initials = htmlspecialchars($initials, ENT_QUOTES | ENT_XML1, 'UTF-8');

        return <<<SVG
        <?xml version="1.0" encoding="UTF-8"?>
        <svg xmlns="http://www.w3.org/2000/svg" width="128" height="128" viewBox="0 0 128 128">
            <rect width="128" height="128" rx="24" fill="#312e81"/>
            <text x="64" y="80" fill="#f9fafb" font-family="Arial, Helvetica, sans-serif" font-size="44" font-weight="bold" text-anchor="middle">{$initials}</text>
        </svg>
        SVG;
    }

    /** A labelled 4:3 SVG so the placeholder is obviously not final art. */
    protected function placeholderSvg(string $label): string
    {
        $label = htmlspecialchars($label, ENT_QUOTES | ENT_XML1, 'UTF-8');

        return <<<SVG
        <?xml version="1.0" encoding="UTF-8"?>
        <svg xmlns="http://www.w3.org/2000/svg" width="800" height="600" viewBox="0 0 800 600">
            <rect width="800" height="600" fill="#1f2937"/>
            <text x="400" y="290" fill="#f9fafb" font-family="Arial, Helvetica, sans-serif" font-size="40" font-weight="bold" text-anchor="middle">{$label}</text>
            <text x="400" y="340" fill="#9ca3af" font-family="Arial, Helvetica, sans-serif" font-size="22" text-anchor="middle">Dev placeholder image</text>
        </svg>
        SVG;
    }
}
