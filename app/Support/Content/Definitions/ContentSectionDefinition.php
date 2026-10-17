<?php

namespace App\Support\Content\Definitions;

/**
 * Describes one section of a page: its item definitions and the default
 * data a seeder should write the first time the section row is created.
 */
class ContentSectionDefinition
{
    /**
     * @param  list<ContentItemDefinition>  $items
     * @param  array<string, mixed>  $defaultData
     * @param  bool  $usesSectionItems  Whether the section's repeated content
     *                                  is a list of related child rows (each
     *                                  with its own media) managed inline on the
     *                                  section's edit form, rather than a JSON
     *                                  repeater inside `data`.
     * @param  list<string>  $itemFields  Extra structured fields each child row
     *                                    (PageSectionItem) carries in its `data`
     *                                    JSON on top of the generic
     *                                    title/description/icon/link/image —
     *                                    see ContentItemFields for the known
     *                                    keys. Only meaningful with
     *                                    `usesSectionItems`.
     */
    public function __construct(
        public readonly string $sectionKey,
        public readonly string $labelEn,
        public readonly string $labelAr,
        public readonly array $items = [],
        public readonly array $defaultData = [],
        public readonly int $sortOrder = 0,
        public readonly bool $usesSectionItems = false,
        public readonly array $itemFields = [],
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function make(array $attributes): self
    {
        return new self(
            sectionKey: $attributes['section_key'],
            labelEn: $attributes['label_en'],
            labelAr: $attributes['label_ar'],
            items: $attributes['items'] ?? [],
            defaultData: $attributes['default_data'] ?? [],
            sortOrder: $attributes['sort_order'] ?? 0,
            usesSectionItems: (bool) ($attributes['section_items'] ?? false),
            itemFields: array_values($attributes['item_fields'] ?? []),
        );
    }

    public function hasItemField(string $field): bool
    {
        return in_array($field, $this->itemFields, true);
    }

    /** @return list<ContentItemDefinition> */
    public function orderedItems(): array
    {
        $items = $this->items;

        usort($items, fn (ContentItemDefinition $a, ContentItemDefinition $b): int => $a->sortOrder <=> $b->sortOrder);

        return $items;
    }
}
