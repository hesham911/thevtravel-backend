<?php

namespace App\Support\Content\Definitions;

/**
 * The structured extra fields a section's PageSectionItem rows may carry in
 * their `data` JSON (see ContentSectionDefinition::$itemFields). Each
 * constant names both the definition flag and the `data` key(s) it stands
 * for, so SectionItemsRepeater (the admin form) and PageSectionItemResource
 * (the public API) agree on the storage shape without a per-field schema.
 */
final class ContentItemFields
{
    /** Bilingual `data.subtitle` — a secondary heading under the row's title. */
    public const SUBTITLE = 'subtitle';

    /**
     * Bilingual `data.value` — the figure a stat card shows ("150+", "98%"),
     * kept apart from the row's `title` (the card's text label, e.g.
     * "Projects Delivered"). Bilingual because Arabic places the sign on the
     * other side ("+150").
     */
    public const VALUE = 'value';

    /**
     * An uploaded icon in the row's `icon_image` media collection (the small
     * clickable tab icon), separate from the row's larger `image`
     * illustration. Sections declaring it hide the generic `icon` text
     * input, which other sections keep using as a plain slug.
     */
    public const ICON_IMAGE = 'icon_image';

    /**
     * A second uploaded icon in the row's `icon_image_active` media
     * collection: the active/selected state of the icon whose default state
     * lives in `icon_image` (ContentItemFields::ICON_IMAGE, which sections
     * declaring this must declare too). Its own collection, so uploading one
     * state never touches the other, and rows saved before it existed simply
     * have none.
     */
    public const ICON_IMAGE_ACTIVE = 'icon_image_active';

    /**
     * The uploaded icon for a CMS card, in the row's `icon_image` media
     * collection. A card's mark used to be a slug from the frontend's own
     * icon set (ContentIcons) picked from a select, with an upload layered
     * over it; it is now the uploaded file alone — the select is gone, the
     * frontend draws `icon_image_url` and nothing else, and the page seeders
     * ship one file per card so no existing card is left blank. The `icon`
     * column keeps whatever slug a row was written with, as data rather than
     * as a fallback.
     *
     * A section declaring ICON_IMAGE instead owns the whole icon slot
     * including its active state, which is what the Home working-process
     * tabs want and what a CMS card does not.
     *
     * Paired with ICON_UPLOAD_DARK for the dark-theme variant.
     */
    public const ICON_UPLOAD = 'icon_upload';

    /**
     * The dark-theme counterpart of ICON_UPLOAD, in the row's
     * `icon_image_dark` collection. Optional even where the light icon is
     * set: a mark drawn in a theme-neutral colour needs only one file, and
     * the frontend then shows the light upload in both themes rather than
     * nothing in one of them. Sections declaring this must declare
     * ICON_UPLOAD too.
     */
    public const ICON_UPLOAD_DARK = 'icon_upload_dark';

    /**
     * A bullet list: bilingual `data.points_label` (the lead-in line, e.g.
     * "During this stage, we:") plus `data.points`, a list of bilingual
     * {en, ar} strings in display order.
     */
    public const POINTS = 'points';

    /**
     * A second upload in the row's `background_image` media collection: the
     * large slide background, independent of the row's `image` (which is
     * then the small foreground visual shown over it). Declared by slider
     * sections whose rows are full slides rather than cards; such rows have
     * no use for the generic `icon` text slug, so it is hidden for them.
     */
    public const BACKGROUND_IMAGE = 'background_image';
}
