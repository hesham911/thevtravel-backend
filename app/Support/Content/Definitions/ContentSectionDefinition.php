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
     * @param  array<string, string>|null  $itemIconOptions  slug => label of the
     *                                                       icons this section's child rows may choose
     *                                                       from. Null — the default — leaves the row's
     *                                                       icon a free-text slug, as the sections
     *                                                       written before the frontend's icon
     *                                                       vocabulary was published have it; an empty
     *                                                       array hides the icon input altogether, for a
     *                                                       list whose design has no icons (the About
     *                                                       page's numbered booking steps, the footer's
     *                                                       link columns).
     * @param  bool  $itemsUseLink  Whether each row carries a navigation target.
     *                              False for a list that is pure copy — a question
     *                              and its answer — so the row's form is not
     *                              offering a link nothing renders.
     * @param  bool  $itemsUseImage  Whether each row carries a photo of its own.
     *                               False for a list the design draws with an icon,
     *                               so an administrator is never offered an upload
     *                               whose image would appear nowhere.
     * @param  bool|null  $localeTabs  Whether THIS section's editor uses the
     *                                 language-tab layout, overriding its page's
     *                                 own setting. Null — the normal case —
     *                                 means "whatever the page does". It exists
     *                                 for a page whose sections were written at
     *                                 different times: the Home page's older
     *                                 sections keep their side-by-side
     *                                 English/Arabic fields while the journey
     *                                 sections added to it use the five-language
     *                                 tabs, without either having to move.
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
        public readonly ?array $itemIconOptions = null,
        public readonly bool $itemsUseLink = true,
        public readonly bool $itemsUseImage = true,
        public readonly ?bool $localeTabs = null,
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
            itemIconOptions: $attributes['item_icon_options'] ?? null,
            itemsUseLink: (bool) ($attributes['item_link'] ?? true),
            itemsUseImage: (bool) ($attributes['item_image'] ?? true),
            localeTabs: array_key_exists('locale_tabs', $attributes) ? (bool) $attributes['locale_tabs'] : null,
        );
    }

    /** This section's layout: its own setting where it has one, otherwise its page's. */
    public function usesLocaleTabs(bool $pageDefault): bool
    {
        return $this->localeTabs ?? $pageDefault;
    }

    /** Whether this section's rows pick their icon from a list instead of typing a slug. */
    public function hasItemIconOptions(): bool
    {
        return is_array($this->itemIconOptions) && $this->itemIconOptions !== [];
    }

    /** Whether this section's rows have an icon at all. */
    public function itemsHaveIcon(): bool
    {
        return $this->itemIconOptions !== [];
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
