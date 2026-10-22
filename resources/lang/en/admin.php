<?php

return [

    'access_management' => [
        'title' => 'Access Management',
        'navigation_label' => 'Permissions',
        'navigation_group' => 'Platform Settings',
        'roles_section' => 'Admin Roles',
        'admins_section' => 'Manage Admins',
        'create_role' => '+ Create New Role',
        'create_role_heading' => 'Create New Role',
        'edit_role' => 'Edit',
        'edit_role_heading' => 'Edit Role',
        'delete_role' => 'Delete',
        'delete_role_heading' => 'Delete Role',
        'delete_role_description' => 'Are you sure you want to delete this role? This action cannot be undone.',
        'delete_role_confirm' => 'Yes, delete',
        'save' => 'Save',
        'arabic_role_name' => 'Role Name in Arabic',
        'english_role_name' => 'Role Name in English',
        'permissions' => 'Permissions',
        'no_permissions' => 'No permissions assigned.',
        'no_roles' => 'No roles defined.',
        'column_name' => 'Name',
        'column_email' => 'Email',
        'column_role' => 'Role',
        'column_status' => 'Status',
        'status_active' => 'Active',
        'status_suspended' => 'Suspended',
        'status_blocked' => 'Blocked',
        'status_pending' => 'Pending',
        'status_inactive' => 'Inactive',
        'cannot_delete_super_admin' => 'Cannot delete Super Admin role',
        'cannot_delete_super_admin_body' => 'The Super Admin role is protected and cannot be deleted.',
        'cannot_delete_role_with_admins' => 'Cannot delete this role',
        'cannot_delete_role_with_admins_body' => 'There are admins assigned to this role. Please reassign their roles first.',
        'role_created' => 'Role created successfully',
        'role_updated' => 'Role updated successfully',
        'role_deleted' => 'Role deleted successfully',

        // Admin/Employee management
        'create_admin' => '+ Add New Admin',
        'create_admin_heading' => 'Add New Admin',
        'edit_admin' => 'Edit',
        'edit_admin_heading' => 'Edit Admin',
        'delete_admin' => 'Delete',
        'delete_admin_heading' => 'Delete Admin',
        'delete_admin_description' => 'Are you sure you want to delete this admin? This is a soft delete and can be restored later.',
        'delete_admin_confirm' => 'Yes, delete',
        'suspend_admin' => 'Suspend',
        'activate_admin' => 'Activate',
        'suspend_admin_heading' => 'Suspend Admin',
        'activate_admin_heading' => 'Activate Admin',
        'suspend_admin_description' => 'Are you sure you want to suspend this admin? They will lose access to the panel.',
        'activate_admin_description' => 'Are you sure you want to activate this admin? They will regain access to the panel.',
        'suspend_admin_confirm' => 'Yes, suspend',
        'activate_admin_confirm' => 'Yes, activate',

        // Form fields
        'field_email' => 'Email',
        'field_password' => 'Password',
        'field_password_confirmation' => 'Confirm Password',
        'field_type' => 'Type',
        'field_status' => 'Status',
        'field_role' => 'Role',

        // Type options
        'type_admin' => 'Admin',
        'type_super_admin' => 'Super Admin',

        // Notifications
        'admin_created' => 'Admin created successfully',
        'admin_updated' => 'Admin updated successfully',
        'admin_deleted' => 'Admin deleted successfully',
        'admin_suspended' => 'Admin suspended successfully',
        'admin_activated' => 'Admin activated successfully',

        // Safety blocks
        'unauthorized' => 'You do not have permission to perform this action',
        'cannot_self_suspend' => 'You cannot suspend your own account',
        'cannot_self_delete' => 'You cannot delete your own account',
        'cannot_delete_protected_admin' => 'This protected admin account cannot be deleted',
        'cannot_remove_super_admin_role' => 'The Super Admin role cannot be removed from the root account.',
        'cannot_change_root_admin_email' => 'The email address of the root account cannot be changed.',
        'cannot_change_root_admin_type' => 'The type of the root account cannot be changed.',
    ],

    'locale_switcher' => [
        'switch_to' => 'العربية',
    ],

    'profile' => [
        'title' => 'My Profile',
        'navigation_label' => 'Profile',

        'section_basic_info' => 'Basic Information',
        'section_change_password' => 'Change Password',
        'section_phone_numbers' => 'Phone Numbers',

        'field_first_name' => 'First Name',
        'field_last_name' => 'Last Name',
        'field_email' => 'Email',
        'field_job_title' => 'Job Title',
        'field_locale' => 'Language',
        'field_current_password' => 'Current Password',
        'field_new_password' => 'New Password',
        'field_new_password_confirmation' => 'Confirm New Password',
        'field_phone' => 'Phone Number',
        'field_phone_hint' => 'Enter in E.164 format, e.g. +20XXXXXXXXXX',
        'field_is_primary' => 'Primary',
        'field_phone_status' => 'Status',

        'email_password_hint' => 'Enter your current password to confirm the email change.',
        'phone_add' => 'Add Phone Number',
        'phone_limit_reached' => 'Phone number limit reached',
        'phone_already_exists' => 'Phone number already in use',
        'phone_invalid' => 'Invalid phone number',

        'saved' => 'Profile saved successfully.',
        'email_changed_verification_note' => 'Your email has been updated. A verification email has been sent to the new address.',
        'cannot_change_root_email' => 'The root account email address cannot be changed.',
    ],

    'cms' => [
        'navigation_group_content_management' => 'Content Management',
        'navigation_group_settings' => 'Settings',
        'navigation_group_support' => 'Support',
        'navigation_group_marketing' => 'Marketing Settings',

        // Shared fields
        'field_title_en' => 'Title (English)',
        'field_title_ar' => 'Title (Arabic)',
        'field_name_en' => 'Name (English)',
        'field_name_ar' => 'Name (Arabic)',
        'field_slug' => 'Slug',
        'field_content_en' => 'Content (English)',
        'field_content_ar' => 'Content (Arabic)',
        'field_description_en' => 'Description (English)',
        'field_description_ar' => 'Description (Arabic)',
        'field_excerpt_en' => 'Excerpt (English)',
        'field_excerpt_ar' => 'Excerpt (Arabic)',
        'field_meta_title_en' => 'Meta Title (English)',
        'field_meta_title_ar' => 'Meta Title (Arabic)',
        'field_meta_description_en' => 'Meta Description (English)',
        'field_meta_description_ar' => 'Meta Description (Arabic)',
        'field_status' => 'Status',
        'field_published_at' => 'Published At',
        'field_sort_order' => 'Sort Order',
        'field_category' => 'Category',

        // Status values
        'status_draft' => 'Draft',
        'status_published' => 'Published',
        'status_archived' => 'Archived',

        // Tabs
        'tab_english' => 'English',
        'tab_arabic' => 'Arabic',
        'tab_content' => 'Content',
        'tab_seo' => 'SEO',

        // Section labels
        'section_basic' => 'Basic Information',
        'section_content' => 'Page Content',
        'section_seo' => 'SEO & Meta',
        'section_cover_image' => 'Cover Image',
        'section_publish' => 'Publishing',

        // Actions
        'action_publish' => 'Publish',
        'action_archive' => 'Archive',
        'action_restore' => 'Restore to Draft',
        'action_published' => 'Published',
        'action_archived' => 'Archived',
        'action_restored' => 'Restored to Draft',
        'publication_state_unauthorized' => 'You do not have permission to change the publication state of this content',

        // Blog categories resource
        'blog_categories_navigation_label' => 'Blog Categories',
        'blog_categories_model_label' => 'Blog Category',
        'blog_categories_plural_model_label' => 'Blog Categories',

        // Blogs resource
        'blogs_navigation_label' => 'Blog Posts',
        'blogs_model_label' => 'Blog Post',
        'blogs_plural_model_label' => 'Blog Posts',

        // FAQ categories resource
        'faq_categories_navigation_label' => 'FAQ Categories',
        'faq_categories_model_label' => 'FAQ Category',
        'faq_categories_plural_model_label' => 'FAQ Categories',

        // FAQs resource
        'faqs_navigation_label' => 'FAQs',
        'faqs_model_label' => 'FAQ',
        'faqs_plural_model_label' => 'FAQs',
        'field_question_en' => 'Question (English)',
        'field_question_ar' => 'Question (Arabic)',
        'field_answer_en' => 'Answer (English)',
        'field_answer_ar' => 'Answer (Arabic)',

        // Page sections resource
        'page_sections_navigation_label' => 'Page Sections',
        'page_sections_model_label' => 'Page Section',
        'page_sections_plural_model_label' => 'Page Sections',
        'field_page' => 'Page',
        'field_section_key' => 'Section Key',
        'field_section_label' => 'Label',
        'field_updated_at' => 'Updated At',
        'field_description_en' => 'Description (English)',
        'field_description_ar' => 'Description (Arabic)',

        'page_section_editing_label' => 'You are editing: :page — :section',

        // Page section items resource
        'page_section_items_navigation_label' => 'Section Items',
        'page_section_items_model_label' => 'Section Item',
        'page_section_items_plural_model_label' => 'Section Items',
        'field_page_section' => 'Page Section',
        'field_icon' => 'Icon',
        'field_link' => 'Link URL',
        'field_image' => 'Image',
        // Inline items repeater on the section edit form (SectionItemsRepeater)
        'section_items_label' => ':section — Items',
        'section_items_add' => 'Add Item',
        // Structured per-row extras (ContentItemFields) for sections that declare them
        'field_icon_image' => 'Icon Image',
        'field_icon_image_helper' => 'The small clickable tab icon shown in the step row.',
        'field_icon_image_inactive' => 'Icon Image inactive',
        'field_icon_image_inactive_helper' => 'The default (unselected) state of the small clickable tab icon shown in the step row.',
        'field_icon_image_active' => 'Icon Image Active',
        'field_icon_image_active_helper' => 'The active (selected) state of the same tab icon. Leave empty to keep using the inactive icon.',
        'field_content_image' => 'Content Image / Illustration',
        'field_slide_foreground_image' => 'Slider Foreground Image',
        'field_slide_foreground_image_helper' => 'The small image or visual element shown over the slide background.',
        'field_slide_background_image' => 'Slider Background Image',
        'field_slide_background_image_helper' => 'The large image shown as the background of this slide in the Technology Banner slider.',
        'field_subtitle_en' => 'Subtitle (English)',
        'field_subtitle_ar' => 'Subtitle (Arabic)',
        'field_points_label_en' => 'Bullet List Label (English)',
        'field_points_label_ar' => 'Bullet List Label (Arabic)',
        'field_value_en' => 'Value (English)',
        'field_value_ar' => 'Value (Arabic)',
        'field_value_helper' => 'The figure the card shows, e.g. 150+ or 98%.',
        'field_points' => 'Bullet Points',
        'field_points_add' => 'Add Bullet Point',
        'field_point_en' => 'Point (English)',
        'field_point_ar' => 'Point (Arabic)',
        // Language-tab layout: the tab already names the language, so these
        // labels carry none (see LocaleTabs / SectionItemsRepeater).
        'field_title' => 'Title',
        'field_description' => 'Description',
        'field_subtitle' => 'Subtitle',
        'field_value' => 'Value',
        'field_points_label' => 'Bullet List Label',
        'field_point' => 'Point',
        // Home → Get In Touch: contact details are read from their single source of truth
        // About Us → Team: the people cards are read from Team Members
        'get_in_touch_helper' => 'Phone, email and address come from Site Settings → Contact; the map pin coordinates come from Website Content → Contact Us → Get In Touch. Edit them there and Home picks them up automatically.',

        // Service categories resource
        // Category images — one upload per place the category appears on the site

        // Services resource
        // Service images — one upload per place the service appears on the site

        // Projects resource
        'field_cover' => 'Cover Image',

        // Team members resource

        // Testimonials resource
        'testimonials_navigation_label' => 'Testimonials',
        'testimonials_model_label' => 'Testimonial',
        'testimonials_plural_model_label' => 'Testimonials',
        'field_author_name' => 'Author Name',
        'field_author_role_en' => 'Author Role (English)',
        'field_author_role_ar' => 'Author Role (Arabic)',
        'field_review_en' => 'Review (English)',
        'field_review_ar' => 'Review (Arabic)',
        'field_review_en_max_error' => 'The English review may not be greater than 140 characters.',
        'field_review_en_charset_error' => 'The English review must contain English characters only.',
        'field_review_ar_max_error' => 'The Arabic review may not be greater than 140 characters.',
        'field_review_ar_charset_error' => 'The Arabic review must contain Arabic characters only.',
        'field_rating' => 'Rating',
        'field_avatar' => 'Avatar',

        // Newsletter subscribers resource
        'newsletter_subscribers_navigation_label' => 'Newsletter Subscribers',
        'newsletter_subscribers_model_label' => 'Newsletter Subscriber',
        'newsletter_subscribers_plural_model_label' => 'Newsletter Subscribers',
        'field_email' => 'Email',
        'field_subscribed_at' => 'Subscribed At',

        // Job postings resource

        // Job applications resource
        'field_full_name' => 'Full Name',
        'field_phone_number' => 'Phone Number',

        // Bookings resource
        'bookings_navigation_label' => 'Bookings',
        'bookings_model_label' => 'Booking',
        'bookings_plural_model_label' => 'Bookings',
        'field_scheduled_at' => 'Scheduled At',
        'field_duration_minutes' => 'Duration (Minutes)',
        'field_notes' => 'Notes',
        'field_confirmed_by' => 'Confirmed By',
        'booking_status_pending' => 'Pending',
        'booking_status_confirmed' => 'Confirmed',
        'booking_status_cancelled' => 'Cancelled',
        'booking_status_completed' => 'Completed',

        // Settings page
        'settings_navigation_label' => 'Site Settings',
        'settings_title' => 'Site Settings',
        'settings_group_general' => 'General',
        'settings_group_home' => 'Home Page',
        'settings_group_contact' => 'Contact Info',
        'settings_group_booking' => 'Booking Call',
        'settings_group_footer' => 'Footer',
        'settings_group_social' => 'Social Media',
        'settings_field_key' => 'Key',
        'settings_field_value' => 'Value',
        'settings_field_description' => 'Description',
        'settings_saved' => 'Settings saved successfully.',
        'settings_no_settings' => 'No public settings configured.',

        // Legacy (no longer defined) page sections
        'legacy_section_title' => 'Section no longer available',
        'legacy_section_body' => 'This section is no longer part of the active content definition and cannot be edited.',

        // Generic multi-image (gallery) upload helper
        'gallery_helper' => 'Drag to reorder. Accepted: JPEG, PNG, WebP, SVG. Max 5MB each.',
        'settings_phone_number' => 'Phone number',
        'settings_add_phone' => 'Add phone number',
        'settings_office_address_en' => 'Office Address (English)',
        'settings_office_address_ar' => 'Office Address (Arabic)',
        'settings_site_tagline_en' => 'Site Tagline (English)',
        'settings_site_tagline_ar' => 'Site Tagline (Arabic)',
        'settings_footer_copyright_en' => 'Copyright Notice (English)',
        'settings_footer_copyright_ar' => 'Copyright Notice (Arabic)',
        'settings_site_logo_en' => 'Primary Logo (English)',
        'settings_site_logo_ar' => 'Primary Logo (Arabic)',
        'settings_secondary_logo_en' => 'Secondary Logo (English)',
        'settings_secondary_logo_ar' => 'Secondary Logo (Arabic)',
        'weekdays' => [
            'sunday' => 'Sunday',
            'monday' => 'Monday',
            'tuesday' => 'Tuesday',
            'wednesday' => 'Wednesday',
            'thursday' => 'Thursday',
            'friday' => 'Friday',
            'saturday' => 'Saturday',
        ],

        // Setting key labels
        'settings_keys' => [
            // General
            'site_name' => 'Site Name',
            'site_logo' => 'Site Logo',
            'secondary_logo' => 'Secondary Logo',
            'company_portfolio_pdf' => 'Company Portfolio PDF',
            'site_tagline' => 'Site Tagline',
            'contact_email' => 'Contact Email',
            'support_email' => 'Support Email',

            // Home page
            'hero_title' => 'Hero Title',
            'hero_subtitle' => 'Hero Subtitle',
            'hero_description' => 'Hero Description',
            'hero_primary_cta_text' => 'Primary Button Text',
            'hero_secondary_cta_text' => 'Secondary Button Text',
            'how_it_works_title' => 'How It Works — Section Title',
            'features_title' => 'Features — Section Title',
            'testimonials_title' => 'Testimonials — Section Title',
            'cta_banner_title' => 'CTA Banner — Title',
            'cta_banner_description' => 'CTA Banner — Description',
            'faq_title' => 'FAQ — Section Title',

            // Footer
            'footer_contact_email' => 'Footer Contact Email',
            'footer_copyright' => 'Copyright Notice',
            'footer_description' => 'Footer Description (JSON: {"en", "ar"})',
            'footer_customer_services_title' => 'Customer Services — Column Heading',
            'footer_quick_links_title' => 'Quick Links — Column Heading (JSON: {"en", "ar"})',
            'footer_quick_links' => 'Quick Links (JSON list of {"label": {"en", "ar"}, "url"})',
            'footer_solutions_title' => 'Solutions — Column Heading (JSON: {"en", "ar"})',
            'footer_cta_title' => 'Call to Action — Heading (JSON: {"en", "ar"})',
            'footer_cta_description' => 'Call to Action — Description (JSON: {"en", "ar"})',
            'footer_cta_button_text' => 'Call to Action — Button Text (JSON: {"en", "ar"})',
            'footer_cta_button_url' => 'Call to Action — Button URL',

            // Contact
            'contact_phones' => 'Phone Numbers',
            'contact_address' => 'Office Address',
            'contact_working_hours_from_day' => 'Working Hours — From Day',
            'contact_working_hours_to_day' => 'Working Hours — To Day',
            'contact_working_hours_from_time' => 'Working Hours — From Time',
            'contact_working_hours_to_time' => 'Working Hours — To Time',
            'contact_map_url' => 'Google Maps Link',

            // Booking
            'booking_working_days' => 'Working Days (0=Sun ... 6=Sat, comma-separated)',
            'booking_start_time' => 'Day Start Time (HH:MM)',
            'booking_end_time' => 'Day End Time (HH:MM, last bookable slot)',
            'booking_slot_interval_minutes' => 'Slot Interval (Minutes)',
            'booking_meeting_duration_minutes' => 'Meeting Duration (Minutes)',

            // Social
            'social_twitter' => 'Twitter / X URL',
            'social_linkedin' => 'LinkedIn URL',
            'social_instagram' => 'Instagram URL',
            'social_facebook' => 'Facebook URL',
            'social_youtube' => 'YouTube URL',
            'social_whatsapp' => 'WhatsApp URL',
            'social_tiktok' => 'TikTok URL',
        ],

        // Website Content (curated admin UX)
        'website_content_navigation_label' => 'Website Content',
        'website_content_title' => 'Website Content',
        'website_content_description' => 'Choose the page or content area you want to edit. Pages cannot be added or removed here.',
        'website_content_card_home' => 'Home Page',
        'website_content_card_about_us' => 'About Us Page',
        'website_content_card_privacy_policy' => 'Privacy Policy',
        'website_content_card_terms_and_conditions' => 'Terms & Conditions',
        'website_content_card_contact_us' => 'Contact Us',
        'website_content_card_footer' => 'Footer',
        'website_content_type_sections' => 'Section-based page',
        'website_content_type_global' => 'Global footer',
        'website_content_action_edit' => 'Edit content',
        'website_content_action_manage_sections' => 'Manage sections',
        'website_content_not_seeded' => 'Page content is not seeded',
        'website_content_footer_helper' => 'Footer content (contact email, copyright, links) is managed under the Footer tab of Site Settings.',
        'website_content_sections_title' => 'Manage Sections',
        'website_content_card_crawler_files' => 'robots.txt & Sitemap',
        'website_content_action_seo_settings' => 'SEO settings',
        'locale_en' => 'English',
        'locale_ar' => 'Arabic',
        'locale_fr' => 'French',
        'locale_de' => 'German',
        'locale_ru' => 'Russian',
        'locale_zh' => 'Chinese (Simplified)',
        'page_seo_settings_title' => 'Page SEO Settings',
        'page_seo_settings_description' => 'Search-engine metadata for this page. These values are returned by the public API and used to build the sitemap.',
        'page_seo_field_meta_title' => 'Meta Title',
        'page_seo_field_meta_description' => 'Meta Description',
        'page_seo_field_public_path' => 'Public Path',
        'page_seo_field_public_path_helper' => "The page's path on the public site in this language (for example /en/about-us). Used for the sitemap, hreflang alternates and the default canonical URL. Changing it does not move the page on the frontend by itself.",
        'page_seo_field_public_path_format_error' => 'Must start with / and contain no spaces (for example /en/about-us).',
        'page_seo_field_public_path_taken' => 'Another page already uses this path.',
        'page_seo_field_canonical_url' => 'Canonical URL',
        'page_seo_field_canonical_url_helper' => "Leave empty to use the page's own public URL automatically.",
        'page_seo_field_is_indexable' => 'Allow search engines to index this page',
        'page_seo_field_is_indexable_helper' => 'Turning this off asks search engines not to index the page and removes it from the sitemap.',
        'page_seo_field_include_in_sitemap' => 'Include in sitemap.xml',
        'page_seo_field_include_in_sitemap_helper' => 'Turning this off removes the page from the sitemap without changing its indexing setting.',
        'page_seo_saved' => 'SEO settings saved',
        'page_seo_unauthorized' => 'Unauthorized',
        'page_seo_missing_page' => 'This page has no content record yet, so its SEO settings cannot be saved.',
        'sitemap_robots_settings_title' => 'robots.txt',
        'sitemap_robots_settings_description' => "Controls the public /robots.txt file. The sitemap itself needs no editing here — it is generated automatically from each page's SEO settings.",
        'sitemap_robots_field_body' => 'robots.txt rules',
        'sitemap_robots_field_body_helper' => 'The "Sitemap:" line is added automatically — do not include it here.',
        'sitemap_robots_field_confirm_disallow_all' => 'I understand this blocks all search engines from crawling the entire site.',
        'sitemap_robots_preview_label' => 'Final robots.txt preview',
        'sitemap_robots_saved' => 'robots.txt updated',
        'sitemap_robots_unauthorized' => 'Unauthorized',
        'sitemap_robots_danger_warning' => 'This blocks ALL search engines from the ENTIRE site. Tick the confirmation box to save anyway.',
        'website_content_sections_back' => 'Back to Website Content',
        'website_content_breadcrumb_sections' => 'Sections',
        'website_content_sections_empty' => 'No sections found',
        'website_content_field_section_key' => 'Section Key',
        'website_content_field_sort_order' => 'Sort Order',
        'website_content_field_status' => 'Status',

        // Contact messages resource
        'contact_messages_navigation_label' => 'Messages',
        'contact_messages_model_label' => 'Message',
        'contact_messages_plural_model_label' => 'Messages',
        'field_contact_name' => 'Name',
        'field_contact_email' => 'Email',
        'field_contact_phone' => 'Phone',
        'field_contact_subject' => 'Subject',
        'field_contact_message' => 'Message',
        'field_contact_status' => 'Status',
        'field_admin_reply' => 'Admin Reply',
        'field_replied_at' => 'Replied At',
        'contact_status_new' => 'New',
        'contact_status_in_review' => 'In Review',
        'contact_status_replied' => 'Replied',
        'contact_status_closed' => 'Closed',
        'contact_status_spam' => 'Spam',
        'contact_message_updated' => 'Message updated successfully.',
    ],

    'marketing_pixels' => [
        'navigation_label' => 'Pixel Settings',
        'title' => 'Pixel Settings',
        'description' => 'Configure the Meta, X, and TikTok tracking pixels used for marketing campaigns.',
        'field_pixel_id' => 'Pixel ID',
        'field_is_public' => 'Enabled',
        'field_is_public_helper' => 'When enabled, the ID is published to the site and the pixel is installed. Switching it off does not delete the stored ID.',
        'saved' => 'Pixel settings saved successfully.',
        'unauthorized' => 'You do not have permission to update marketing settings.',
        'tabs' => [
            'meta' => 'Meta (Facebook)',
        ],
        'sections' => [
            'meta_pixel' => 'Meta Pixel',
            'conversions_api' => 'Conversions API',
            'testing' => 'Testing',
        ],
        'fields' => [
            'meta_capi_enabled' => 'Enable Conversions API',
            'meta_capi_current_access_token' => 'Current Access Token',
            'meta_capi_replace_access_token' => 'Replace Access Token',
            'meta_capi_test_mode' => 'Test Mode',
            'meta_capi_test_event_code' => 'Test Event Code',
        ],
        'platforms' => [
            'facebook' => 'Meta (Facebook)',
            'x' => 'X (Twitter)',
            'tiktok' => 'TikTok',
        ],
        'helpers' => [
            'facebook' => 'The Meta pixel ID from Meta Events Manager.',
            'x' => 'The X pixel ID from X Ads Manager.',
            'tiktok' => 'The TikTok pixel ID from TikTok Ads Events Manager.',
            'meta_capi_current_access_token' => 'Stored securely. Only the final four characters are shown.',
            'meta_capi_replace_access_token' => 'Paste a new token to replace the stored token. Leave blank to keep the current token.',
        ],
        'states' => [
            'meta_capi_access_token_not_configured' => 'Not configured',
            'meta_capi_access_token_ending_unavailable' => 'Stored securely. The ending will appear after the token is replaced.',
        ],
        'formats' => [
            'facebook' => 'Digits only, 6 to 32 characters. Example: 123456789012345',
            'x' => 'Letters and digits, 4 to 16 characters. Example: o1a2b',
            'tiktok' => 'Letters and digits, 8 to 64 characters. Example: C4A1B2C3D4E5F6G7H8I9',
        ],
        'validation' => [
            'invalid_format' => 'The :platform pixel ID format is not valid. Check the format shown under the field, and do not include spaces inside the ID.',
        ],
    ],

    'analytics_settings' => [
        'navigation_label' => 'Google Analytics Settings',
        'title' => 'Google Analytics Settings',
        'description' => 'Google Analytics (GA4) integration. The measurement ID is shared with the frontend through the public analytics endpoint; the API secret stays on the server for sending events.',
        'saved' => 'Analytics settings saved successfully.',
        'unauthorized' => 'You do not have permission to change these settings.',
        'secret_not_configured' => 'Not configured',
        'secret_configured' => 'Configured (ending :ending)',

        'fields' => [
            'ga_enabled' => [
                'label' => 'Google Analytics Enabled',
                'helper' => 'Whether the frontend should initialise Google Analytics at all.',
            ],
            'ga_measurement_id' => [
                'label' => 'Measurement ID',
                'helper' => 'The GA4 measurement ID (starts with G-), used by the frontend to initialise gtag.js.',
                'format_error' => 'The measurement ID must look like G-XXXXXXXXXX.',
            ],
            'ga_api_secret' => [
                'current_label' => 'Current API Secret',
                'replace_label' => 'Replace API Secret',
                'label' => 'Measurement Protocol API Secret',
                'helper' => 'Used by the backend to send server-side events to GA4. Never exposed to the frontend.',
            ],
            'ga_property_id' => [
                'label' => 'Property ID',
                'helper' => 'The GA4 property ID (a plain number, from Admin > Property Settings) — used to read reports back via the Analytics Data API. Different from the Measurement ID above.',
                'format_error' => 'The property ID must be numbers only.',
            ],
            'ga_service_account_json' => [
                'current_label' => 'Current Service Account JSON',
                'replace_label' => 'Replace Service Account JSON',
                'label' => 'Service Account JSON',
                'helper' => 'The full contents of the Google Cloud service account key file, pasted as-is. That service account must have Viewer access on the GA4 property. Used only to read reports; never sent to the frontend.',
            ],
        ],
    ],

    'website_analytics' => [
        'navigation_label' => 'Website Analytics',
        'title' => 'Website Analytics',
        'description' => 'Traffic over the last 30 days, read from Google Analytics.',
        'not_configured' => 'Google Analytics is not enabled, or the Property ID / Service Account JSON have not been configured yet.',
        'go_to_settings' => 'Go to Google Analytics Settings',
        'processing_delay_notice' => 'Events sent by our system reach Google immediately, but Google itself takes 24-48 hours to process and verify them before they appear in the report below. This delay is entirely on Google\'s side — you can check the Realtime report directly inside Google Analytics for immediate data.',
        'stat_views' => 'Views',
        'stat_visitors' => 'Visitors',
        'last_days' => 'Last 30 days',
        'table_title' => 'Visitors & Views',
        'column_date' => 'Date',
        'column_visitors' => 'Visitors',
        'column_views' => 'Views',
        'top_referrers_title' => 'Top Traffic Sources',
        'top_pages_title' => 'Most Visited Pages',
        'direct_traffic' => 'Direct',
        'no_data' => 'No data for this period.',
        'errors' => [
            'invalid_credentials' => 'The stored Service Account JSON could not be parsed. Please check it on the Google Analytics Settings page.',
            'fetch_failed' => 'Could not fetch data from Google Analytics. Check the Property ID and Service Account credentials.',
        ],
    ],

    'dashboard' => [
        'today_bookings' => 'Today\'s Bookings',
        'support_messages' => 'Support Messages',
        'support_messages_new' => 'New: :count',
        'today_visits' => 'Visits Today',
        'analytics_unavailable' => 'Analytics unavailable',
        'no_bookings_today' => 'No bookings today',
        'column_time' => 'Time',
    ],

];
