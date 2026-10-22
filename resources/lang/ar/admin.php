<?php

return [

    'access_management' => [
        'title' => 'إدارة الصلاحيات',
        'navigation_label' => 'الصلاحيات',
        'navigation_group' => 'إعدادات المنصة',
        'roles_section' => 'أدوار الأدمن',
        'admins_section' => 'إدارة الموظفين',
        'create_role' => '+ إنشاء دور جديد',
        'create_role_heading' => 'إنشاء دور جديد',
        'edit_role' => 'تعديل',
        'edit_role_heading' => 'تعديل الدور',
        'delete_role' => 'حذف',
        'delete_role_heading' => 'حذف الدور',
        'delete_role_description' => 'هل أنت متأكد من حذف هذا الدور؟ لا يمكن التراجع عن هذا الإجراء.',
        'delete_role_confirm' => 'نعم، احذف',
        'save' => 'حفظ',
        'arabic_role_name' => 'اسم الدور بالعربية',
        'english_role_name' => 'اسم الدور بالإنجليزية',
        'permissions' => 'الصلاحيات',
        'no_permissions' => 'لا توجد صلاحيات مرتبطة.',
        'no_roles' => 'لا توجد أدوار محددة.',
        'column_name' => 'الاسم',
        'column_email' => 'البريد الإلكتروني',
        'column_role' => 'الدور',
        'column_status' => 'الحالة',
        'status_active' => 'نشط',
        'status_suspended' => 'موقوف',
        'status_blocked' => 'محظور',
        'status_pending' => 'معلق',
        'status_inactive' => 'غير نشط',
        'cannot_delete_super_admin' => 'لا يمكن حذف دور المدير العام',
        'cannot_delete_super_admin_body' => 'دور المدير العام محمي ولا يمكن حذفه.',
        'cannot_delete_role_with_admins' => 'لا يمكن حذف هذا الدور',
        'cannot_delete_role_with_admins_body' => 'يوجد موظفون مرتبطون بهذا الدور. يرجى إعادة تعيين أدوارهم أولاً.',
        'role_created' => 'تم إنشاء الدور بنجاح',
        'role_updated' => 'تم تحديث الدور بنجاح',
        'role_deleted' => 'تم حذف الدور بنجاح',

        // Admin/Employee management
        'create_admin' => '+ إضافة موظف جديد',
        'create_admin_heading' => 'إضافة موظف جديد',
        'edit_admin' => 'تعديل',
        'edit_admin_heading' => 'تعديل بيانات الموظف',
        'delete_admin' => 'حذف',
        'delete_admin_heading' => 'حذف الموظف',
        'delete_admin_description' => 'هل أنت متأكد من حذف هذا الموظف؟ سيتم حذفه بشكل مؤقت ويمكن استعادته لاحقاً.',
        'delete_admin_confirm' => 'نعم، احذف',
        'suspend_admin' => 'إيقاف',
        'activate_admin' => 'تفعيل',
        'suspend_admin_heading' => 'إيقاف الموظف',
        'activate_admin_heading' => 'تفعيل الموظف',
        'suspend_admin_description' => 'هل أنت متأكد من إيقاف هذا الموظف؟ لن يتمكن من الدخول إلى لوحة التحكم.',
        'activate_admin_description' => 'هل أنت متأكد من تفعيل هذا الموظف؟ سيتمكن من الدخول إلى لوحة التحكم.',
        'suspend_admin_confirm' => 'نعم، أوقف',
        'activate_admin_confirm' => 'نعم، فعّل',

        // Form fields
        'field_email' => 'البريد الإلكتروني',
        'field_password' => 'كلمة المرور',
        'field_password_confirmation' => 'تأكيد كلمة المرور',
        'field_type' => 'النوع',
        'field_status' => 'الحالة',
        'field_role' => 'الدور',

        // Type options
        'type_admin' => 'أدمن',
        'type_super_admin' => 'مدير عام',

        // Notifications
        'admin_created' => 'تم إضافة الموظف بنجاح',
        'admin_updated' => 'تم تحديث بيانات الموظف بنجاح',
        'admin_deleted' => 'تم حذف الموظف بنجاح',
        'admin_suspended' => 'تم إيقاف الموظف بنجاح',
        'admin_activated' => 'تم تفعيل الموظف بنجاح',

        // Safety blocks
        'unauthorized' => 'ليس لديك صلاحية لتنفيذ هذا الإجراء',
        'cannot_self_suspend' => 'لا يمكنك إيقاف حسابك الخاص',
        'cannot_self_delete' => 'لا يمكنك حذف حسابك الخاص',
        'cannot_delete_protected_admin' => 'لا يمكن حذف هذا الحساب المحمي',
        'cannot_remove_super_admin_role' => 'لا يمكن إزالة دور المدير العام من الحساب الرئيسي.',
        'cannot_change_root_admin_email' => 'لا يمكن تغيير البريد الإلكتروني للحساب الرئيسي.',
        'cannot_change_root_admin_type' => 'لا يمكن تغيير نوع الحساب الرئيسي.',
    ],

    'locale_switcher' => [
        'switch_to' => 'English',
    ],

    'profile' => [
        'title' => 'ملفي الشخصي',
        'navigation_label' => 'الملف الشخصي',

        'section_basic_info' => 'المعلومات الأساسية',
        'section_change_password' => 'تغيير كلمة المرور',
        'section_phone_numbers' => 'أرقام الهاتف',

        'field_first_name' => 'الاسم الأول',
        'field_last_name' => 'الاسم الأخير',
        'field_email' => 'البريد الإلكتروني',
        'field_job_title' => 'المسمى الوظيفي',
        'field_locale' => 'اللغة',
        'field_current_password' => 'كلمة المرور الحالية',
        'field_new_password' => 'كلمة المرور الجديدة',
        'field_new_password_confirmation' => 'تأكيد كلمة المرور الجديدة',
        'field_phone' => 'رقم الهاتف',
        'field_phone_hint' => 'أدخل بصيغة E.164، مثال: 20XXXXXXXXXX+',
        'field_is_primary' => 'الرقم الأساسي',
        'field_phone_status' => 'الحالة',

        'email_password_hint' => 'أدخل كلمة المرور الحالية لتأكيد تغيير البريد الإلكتروني.',
        'phone_add' => 'إضافة رقم هاتف',
        'phone_limit_reached' => 'تم الوصول إلى الحد الأقصى لأرقام الهاتف',
        'phone_already_exists' => 'رقم الهاتف مستخدم بالفعل',
        'phone_invalid' => 'رقم هاتف غير صالح',

        'saved' => 'تم حفظ الملف الشخصي بنجاح.',
        'email_changed_verification_note' => 'تم تحديث بريدك الإلكتروني. تم إرسال بريد تحقق إلى العنوان الجديد.',
        'cannot_change_root_email' => 'لا يمكن تغيير البريد الإلكتروني للحساب الرئيسي.',
    ],

    'cms' => [
        'navigation_group_content_management' => 'إدارة المحتوى',
        'navigation_group_settings' => 'الإعدادات',
        'navigation_group_support' => 'الدعم',
        'navigation_group_marketing' => 'إعدادات التسويق',

        // Shared fields
        'field_title_en' => 'العنوان (إنجليزي)',
        'field_title_ar' => 'العنوان (عربي)',
        'field_name_en' => 'الاسم (إنجليزي)',
        'field_name_ar' => 'الاسم (عربي)',
        'field_slug' => 'الرابط المختصر',
        'field_content_en' => 'المحتوى (إنجليزي)',
        'field_content_ar' => 'المحتوى (عربي)',
        'field_description_en' => 'الوصف (إنجليزي)',
        'field_description_ar' => 'الوصف (عربي)',
        'field_excerpt_en' => 'المقتطف (إنجليزي)',
        'field_excerpt_ar' => 'المقتطف (عربي)',
        'field_meta_title_en' => 'عنوان الميتا (إنجليزي)',
        'field_meta_title_ar' => 'عنوان الميتا (عربي)',
        'field_meta_description_en' => 'وصف الميتا (إنجليزي)',
        'field_meta_description_ar' => 'وصف الميتا (عربي)',
        'field_status' => 'الحالة',
        'field_published_at' => 'تاريخ النشر',
        'field_sort_order' => 'ترتيب العرض',
        'field_category' => 'التصنيف',

        // Status values
        'status_draft' => 'مسودة',
        'status_published' => 'منشور',
        'status_archived' => 'مؤرشف',

        // Tabs
        'tab_english' => 'الإنجليزية',
        'tab_arabic' => 'العربية',
        'tab_content' => 'المحتوى',
        'tab_seo' => 'تحسين محركات البحث',

        // Section labels
        'section_basic' => 'المعلومات الأساسية',
        'section_content' => 'محتوى الصفحة',
        'section_seo' => 'الميتا وتحسين محركات البحث',
        'section_cover_image' => 'صورة الغلاف',
        'section_publish' => 'النشر',

        // Actions
        'action_publish' => 'نشر',
        'action_archive' => 'أرشفة',
        'action_restore' => 'استعادة كمسودة',
        'action_published' => 'تم النشر',
        'action_archived' => 'تمت الأرشفة',
        'action_restored' => 'تمت الاستعادة كمسودة',
        'publication_state_unauthorized' => 'ليس لديك صلاحية لتغيير حالة نشر هذا المحتوى',

        // Blog categories resource
        'blog_categories_navigation_label' => 'تصنيفات المدونة',
        'blog_categories_model_label' => 'تصنيف مدونة',
        'blog_categories_plural_model_label' => 'تصنيفات المدونة',

        // Blogs resource
        'blogs_navigation_label' => 'مقالات المدونة',
        'blogs_model_label' => 'مقال',
        'blogs_plural_model_label' => 'مقالات المدونة',

        // FAQ categories resource
        'faq_categories_navigation_label' => 'تصنيفات الأسئلة',
        'faq_categories_model_label' => 'تصنيف أسئلة',
        'faq_categories_plural_model_label' => 'تصنيفات الأسئلة',

        // FAQs resource
        'faqs_navigation_label' => 'الأسئلة الشائعة',
        'faqs_model_label' => 'سؤال',
        'faqs_plural_model_label' => 'الأسئلة الشائعة',
        'field_question_en' => 'السؤال (إنجليزي)',
        'field_question_ar' => 'السؤال (عربي)',
        'field_answer_en' => 'الإجابة (إنجليزية)',
        'field_answer_ar' => 'الإجابة (عربية)',

        // Page sections resource
        'page_sections_navigation_label' => 'أقسام الصفحات',
        'page_sections_model_label' => 'قسم صفحة',
        'page_sections_plural_model_label' => 'أقسام الصفحات',
        'field_page' => 'الصفحة',
        'field_section_key' => 'مفتاح القسم',
        'field_section_label' => 'التسمية',
        'field_updated_at' => 'تاريخ التحديث',
        'field_description_en' => 'الوصف (إنجليزي)',
        'field_description_ar' => 'الوصف (عربي)',

        'page_section_editing_label' => 'أنت تعدل الآن: :page — :section',

        // Page section items resource
        'page_section_items_navigation_label' => 'عناصر الأقسام',
        'page_section_items_model_label' => 'عنصر القسم',
        'page_section_items_plural_model_label' => 'عناصر الأقسام',
        'field_page_section' => 'قسم الصفحة',
        'field_icon' => 'الأيقونة',
        'field_link' => 'رابط',
        'field_image' => 'الصورة',
        // Inline items repeater on the section edit form (SectionItemsRepeater)
        'section_items_label' => ':section — العناصر',
        'section_items_add' => 'إضافة عنصر',
        // Structured per-row extras (ContentItemFields) for sections that declare them
        'field_icon_image' => 'صورة الأيقونة',
        'field_icon_image_helper' => 'الأيقونة الصغيرة القابلة للنقر التي تظهر في صف الخطوات.',
        'field_icon_image_inactive' => 'صورة الأيقونة (غير مفعّلة)',
        'field_icon_image_inactive_helper' => 'الحالة الافتراضية (غير المحددة) للأيقونة الصغيرة القابلة للنقر التي تظهر في صف الخطوات.',
        'field_icon_image_active' => 'صورة الأيقونة (مفعّلة)',
        'field_icon_image_active_helper' => 'الحالة المفعّلة (المحددة) لنفس الأيقونة. اتركها فارغة للاستمرار في استخدام الأيقونة غير المفعّلة.',
        'field_content_image' => 'صورة المحتوى / الرسم التوضيحي',
        'field_slide_foreground_image' => 'الصورة الأمامية للسلايدر',
        'field_slide_foreground_image_helper' => 'الصورة الصغيرة أو العنصر البصري الذي يظهر فوق خلفية السلايدر.',
        'field_slide_background_image' => 'خلفية السلايدر',
        'field_slide_background_image_helper' => 'الصورة الكبيرة التي تظهر كخلفية لهذا العنصر داخل سلايدر Technology Banner.',
        'field_subtitle_en' => 'العنوان الفرعي (إنجليزي)',
        'field_subtitle_ar' => 'العنوان الفرعي (عربي)',
        'field_points_label_en' => 'عنوان قائمة النقاط (إنجليزي)',
        'field_points_label_ar' => 'عنوان قائمة النقاط (عربي)',
        'field_value_en' => 'القيمة (إنجليزي)',
        'field_value_ar' => 'القيمة (عربي)',
        'field_value_helper' => 'الرقم الذي تعرضه البطاقة، مثال +150 أو 98%.',
        'field_points' => 'النقاط',
        'field_points_add' => 'إضافة نقطة',
        'field_point_en' => 'النقطة (إنجليزي)',
        'field_point_ar' => 'النقطة (عربي)',
        // تخطيط تبويبات اللغات: اسم اللغة موجود في التبويب نفسه.
        'field_title' => 'العنوان',
        'field_description' => 'الوصف',
        'field_subtitle' => 'العنوان الفرعي',
        'field_value' => 'القيمة',
        'field_points_label' => 'عنوان قائمة النقاط',
        'field_point' => 'النقطة',
        // Home → Get In Touch: contact details are read from their single source of truth
        // About Us → Team: the people cards are read from Team Members
        'get_in_touch_helper' => 'يتم قراءة الهاتف والبريد الإلكتروني والعنوان من إعدادات الموقع → التواصل، وإحداثيات الخريطة من محتوى الموقع → اتصل بنا → تواصل معنا. عدّلها هناك وستظهر تلقائيًا في الصفحة الرئيسية.',

        // Service categories resource
        // Category images — one upload per place the category appears on the site

        // Services resource
        // Service images — one upload per place the service appears on the site

        // Projects resource
        'field_cover' => 'صورة الغلاف',

        // Team members resource

        // Testimonials resource
        'testimonials_navigation_label' => 'آراء العملاء',
        'testimonials_model_label' => 'رأي عميل',
        'testimonials_plural_model_label' => 'آراء العملاء',
        'field_author_name' => 'اسم صاحب الرأي',
        'field_author_role_en' => 'منصب صاحب الرأي (إنجليزي)',
        'field_author_role_ar' => 'منصب صاحب الرأي (عربي)',
        'field_review_en' => 'التقييم (إنجليزي)',
        'field_review_ar' => 'التقييم (عربي)',
        'field_review_en_max_error' => 'يجب ألا يتجاوز التقييم الإنجليزي 140 حرفًا.',
        'field_review_en_charset_error' => 'يجب أن يحتوي التقييم الإنجليزي على أحرف إنجليزية فقط.',
        'field_review_ar_max_error' => 'يجب ألا يتجاوز التقييم العربي 140 حرفًا.',
        'field_review_ar_charset_error' => 'يجب أن يحتوي التقييم العربي على أحرف عربية فقط.',
        'field_rating' => 'عدد النجوم',
        'field_avatar' => 'الصورة الشخصية',

        // Newsletter subscribers resource
        'newsletter_subscribers_navigation_label' => 'مشتركو النشرة البريدية',
        'newsletter_subscribers_model_label' => 'مشترك نشرة بريدية',
        'newsletter_subscribers_plural_model_label' => 'مشتركو النشرة البريدية',
        'field_email' => 'البريد الإلكتروني',
        'field_subscribed_at' => 'تاريخ الاشتراك',

        // Job postings resource

        // Job applications resource
        'field_full_name' => 'الاسم بالكامل',
        'field_phone_number' => 'رقم الهاتف',

        // Bookings resource
        'bookings_navigation_label' => 'الحجوزات',
        'bookings_model_label' => 'حجز',
        'bookings_plural_model_label' => 'الحجوزات',
        'field_scheduled_at' => 'موعد الحجز',
        'field_duration_minutes' => 'المدة (دقائق)',
        'field_notes' => 'ملاحظات',
        'field_confirmed_by' => 'تم التأكيد بواسطة',
        'booking_status_pending' => 'قيد الانتظار',
        'booking_status_confirmed' => 'مؤكد',
        'booking_status_cancelled' => 'ملغى',
        'booking_status_completed' => 'مكتمل',

        // Settings page
        'settings_navigation_label' => 'إعدادات الموقع',
        'settings_title' => 'إعدادات الموقع',
        'settings_group_general' => 'عام',
        'settings_group_home' => 'الصفحة الرئيسية',
        'settings_group_contact' => 'بيانات التواصل',
        'settings_group_booking' => 'حجز مكالمة',
        'settings_group_footer' => 'تذييل الصفحة',
        'settings_group_social' => 'التواصل الاجتماعي',
        'settings_field_key' => 'المفتاح',
        'settings_field_value' => 'القيمة',
        'settings_field_description' => 'الوصف',
        'settings_saved' => 'تم حفظ الإعدادات بنجاح.',
        'settings_no_settings' => 'لا توجد إعدادات عامة.',

        // Legacy (no longer defined) page sections
        'legacy_section_title' => 'القسم لم يعد متاحاً',
        'legacy_section_body' => 'هذا القسم لم يعد جزءاً من تعريف المحتوى النشط ولا يمكن تعديله.',

        // Generic multi-image (gallery) upload helper
        'gallery_helper' => 'اسحب لإعادة الترتيب. الصيغ المقبولة: JPEG، PNG، WebP، SVG. الحجم الأقصى 5MB لكل صورة.',
        'settings_phone_number' => 'رقم الهاتف',
        'settings_add_phone' => 'إضافة رقم هاتف',
        'settings_office_address_en' => 'عنوان المكتب (إنجليزي)',
        'settings_office_address_ar' => 'عنوان المكتب (عربي)',
        'settings_site_tagline_en' => 'شعار الموقع (إنجليزي)',
        'settings_site_tagline_ar' => 'شعار الموقع (عربي)',
        'settings_footer_copyright_en' => 'نص حقوق النشر (إنجليزي)',
        'settings_footer_copyright_ar' => 'نص حقوق النشر (عربي)',
        'settings_site_logo_en' => 'الشعار الأساسي (إنجليزي)',
        'settings_site_logo_ar' => 'الشعار الأساسي (عربي)',
        'settings_secondary_logo_en' => 'الشعار الثانوي (إنجليزي)',
        'settings_secondary_logo_ar' => 'الشعار الثانوي (عربي)',
        'weekdays' => [
            'sunday' => 'الأحد',
            'monday' => 'الاثنين',
            'tuesday' => 'الثلاثاء',
            'wednesday' => 'الأربعاء',
            'thursday' => 'الخميس',
            'friday' => 'الجمعة',
            'saturday' => 'السبت',
        ],

        // Setting key labels
        'settings_keys' => [
            // General
            'site_name' => 'اسم الموقع',
            'site_logo' => 'شعار الموقع',
            'secondary_logo' => 'الشعار الثانوي',
            'company_portfolio_pdf' => 'ملف الشركة (PDF)',
            'site_tagline' => 'شعار الموقع',
            'contact_email' => 'بريد التواصل',
            'support_email' => 'بريد الدعم',

            // Home page
            'hero_title' => 'عنوان البانر الرئيسي',
            'hero_subtitle' => 'العنوان الفرعي للبانر',
            'hero_description' => 'وصف البانر الرئيسي',
            'hero_primary_cta_text' => 'نص زر الدعوة الأساسي',
            'hero_secondary_cta_text' => 'نص زر الدعوة الثانوي',
            'how_it_works_title' => 'عنوان قسم — كيف يعمل',
            'features_title' => 'عنوان قسم — الميزات',
            'testimonials_title' => 'عنوان قسم — آراء العملاء',
            'cta_banner_title' => 'عنوان بانر — دعوة لاتخاذ إجراء',
            'cta_banner_description' => 'وصف بانر — دعوة لاتخاذ إجراء',
            'faq_title' => 'عنوان قسم — الأسئلة الشائعة',

            // Footer
            'footer_contact_email' => 'بريد التواصل في التذييل',
            'footer_copyright' => 'نص حقوق النشر',
            'footer_customer_services_title' => 'عنوان عمود — خدمة العملاء',
            'footer_quick_links_title' => 'عنوان عمود — روابط سريعة',
            'footer_description' => 'وصف التذييل (JSON: {"en", "ar"})',
            'footer_quick_links' => 'الروابط السريعة (قائمة JSON من {"label": {"en", "ar"}, "url"})',
            'footer_solutions_title' => 'عنوان عمود — الحلول (JSON: {"en", "ar"})',
            'footer_cta_title' => 'الدعوة لاتخاذ إجراء — العنوان (JSON: {"en", "ar"})',
            'footer_cta_description' => 'الدعوة لاتخاذ إجراء — الوصف (JSON: {"en", "ar"})',
            'footer_cta_button_text' => 'الدعوة لاتخاذ إجراء — نص الزر (JSON: {"en", "ar"})',
            'footer_cta_button_url' => 'الدعوة لاتخاذ إجراء — رابط الزر',

            // Contact
            'contact_phones' => 'أرقام الهاتف',
            'contact_address' => 'عنوان المكتب',
            'contact_working_hours_from_day' => 'ساعات العمل — من يوم',
            'contact_working_hours_to_day' => 'ساعات العمل — إلى يوم',
            'contact_working_hours_from_time' => 'ساعات العمل — من وقت',
            'contact_working_hours_to_time' => 'ساعات العمل — إلى وقت',
            'contact_map_url' => 'رابط خرائط جوجل',

            // Booking
            'booking_working_days' => 'أيام العمل (0=أحد ... 6=سبت، مفصولة بفاصلة)',
            'booking_start_time' => 'وقت بداية اليوم (HH:MM)',
            'booking_end_time' => 'وقت نهاية اليوم (HH:MM، آخر موعد متاح)',
            'booking_slot_interval_minutes' => 'الفاصل بين المواعيد (دقائق)',
            'booking_meeting_duration_minutes' => 'مدة الاجتماع (دقائق)',

            // Social
            'social_twitter' => 'رابط تويتر / X',
            'social_linkedin' => 'رابط لينكدإن',
            'social_instagram' => 'رابط إنستغرام',
            'social_facebook' => 'رابط فيسبوك',
            'social_youtube' => 'رابط يوتيوب',
            'social_whatsapp' => 'رابط واتساب',
            'social_tiktok' => 'رابط تيك توك',
        ],

        // Website Content (curated admin UX)
        'website_content_navigation_label' => 'محتوى الصفحات',
        'website_content_title' => 'محتوى الصفحات',
        'website_content_description' => 'اختر الصفحة أو منطقة المحتوى التي تريد تعديلها. لا يمكن إضافة أو حذف صفحات من هنا.',
        'website_content_card_home' => 'الصفحة الرئيسية',
        'website_content_card_about_us' => 'صفحة من نحن',
        'website_content_card_privacy_policy' => 'سياسة الخصوصية',
        'website_content_card_terms_and_conditions' => 'الشروط والأحكام',
        'website_content_card_contact_us' => 'اتصل بنا',
        'website_content_card_footer' => 'التذييل',
        'website_content_type_sections' => 'صفحة قائمة على الأقسام',
        'website_content_type_global' => 'تذييل عام',
        'website_content_action_edit' => 'تعديل المحتوى',
        'website_content_action_manage_sections' => 'إدارة الأقسام',
        'website_content_not_seeded' => 'محتوى الصفحة غير مُهيّأ',
        'website_content_footer_helper' => 'يتم إدارة محتوى التذييل (بريد التواصل، حقوق النشر، الروابط) من تبويب التذييل في إعدادات الموقع.',
        'website_content_sections_title' => 'إدارة الأقسام',
        'website_content_card_crawler_files' => 'ملف robots.txt وخريطة الموقع',
        'website_content_action_seo_settings' => 'إعدادات تحسين محركات البحث',
        'locale_en' => 'الإنجليزية',
        'locale_ar' => 'العربية',
        'locale_fr' => 'الفرنسية',
        'locale_de' => 'الألمانية',
        'locale_ru' => 'الروسية',
        'locale_zh' => 'الصينية (المبسطة)',
        'page_seo_settings_title' => 'إعدادات تحسين محركات البحث للصفحة',
        'page_seo_settings_description' => 'بيانات محركات البحث الخاصة بهذه الصفحة. تُعاد هذه القيم عبر الواجهة العامة وتُستخدم في بناء خريطة الموقع.',
        'page_seo_field_meta_title' => 'عنوان الميتا',
        'page_seo_field_meta_description' => 'وصف الميتا',
        'page_seo_field_public_path' => 'المسار العام',
        'page_seo_field_public_path_helper' => 'مسار الصفحة على الموقع العام بهذه اللغة (مثال ‎/ar/about-us). يُستخدم في خريطة الموقع وبدائل اللغات والرابط الأساسي الافتراضي. تغييره لا ينقل الصفحة في الواجهة الأمامية بذاته.',
        'page_seo_field_public_path_format_error' => 'يجب أن يبدأ بـ / وألا يحتوي على مسافات (مثال ‎/ar/about-us).',
        'page_seo_field_public_path_taken' => 'هذا المسار مستخدم بالفعل في صفحة أخرى.',
        'page_seo_field_canonical_url' => 'الرابط الأساسي (Canonical)',
        'page_seo_field_canonical_url_helper' => 'اتركه فارغًا لاستخدام الرابط العام للصفحة تلقائيًا.',
        'page_seo_field_is_indexable' => 'السماح لمحركات البحث بفهرسة هذه الصفحة',
        'page_seo_field_is_indexable_helper' => 'إيقافه يطلب من محركات البحث عدم فهرسة الصفحة ويحذفها من خريطة الموقع.',
        'page_seo_field_include_in_sitemap' => 'تضمينها في ملف sitemap.xml',
        'page_seo_field_include_in_sitemap_helper' => 'إيقافه يحذف الصفحة من خريطة الموقع دون تغيير إعداد الفهرسة.',
        'page_seo_saved' => 'تم حفظ إعدادات تحسين محركات البحث',
        'page_seo_unauthorized' => 'غير مصرح',
        'page_seo_missing_page' => 'لا يوجد سجل محتوى لهذه الصفحة بعد، لذا لا يمكن حفظ إعداداتها.',
        'sitemap_robots_settings_title' => 'ملف robots.txt',
        'sitemap_robots_settings_description' => 'يتحكم في ملف ‎/robots.txt العام. خريطة الموقع لا تحتاج تعديلًا هنا — تُولَّد تلقائيًا من إعدادات كل صفحة.',
        'sitemap_robots_field_body' => 'قواعد ملف robots.txt',
        'sitemap_robots_field_body_helper' => 'يُضاف سطر "Sitemap:" تلقائيًا — لا تكتبه هنا.',
        'sitemap_robots_field_confirm_disallow_all' => 'أدرك أن هذا يمنع جميع محركات البحث من الزحف إلى الموقع بالكامل.',
        'sitemap_robots_preview_label' => 'معاينة ملف robots.txt النهائي',
        'sitemap_robots_saved' => 'تم تحديث ملف robots.txt',
        'sitemap_robots_unauthorized' => 'غير مصرح',
        'sitemap_robots_danger_warning' => 'هذا يمنع جميع محركات البحث من الموقع بالكامل. فعّل خانة التأكيد للحفظ رغم ذلك.',
        'website_content_sections_back' => 'العودة إلى محتوى الصفحات',
        'website_content_breadcrumb_sections' => 'الأقسام',
        'website_content_sections_empty' => 'لا توجد أقسام',
        'website_content_field_section_key' => 'مفتاح القسم',
        'website_content_field_sort_order' => 'ترتيب العرض',
        'website_content_field_status' => 'الحالة',

        // Contact messages resource
        'contact_messages_navigation_label' => 'الرسائل',
        'contact_messages_model_label' => 'رسالة',
        'contact_messages_plural_model_label' => 'الرسائل',
        'field_contact_name' => 'الاسم',
        'field_contact_email' => 'البريد الإلكتروني',
        'field_contact_phone' => 'الهاتف',
        'field_contact_subject' => 'الموضوع',
        'field_contact_message' => 'الرسالة',
        'field_contact_status' => 'الحالة',
        'field_admin_reply' => 'رد الإدارة',
        'field_replied_at' => 'تاريخ الرد',
        'contact_status_new' => 'جديدة',
        'contact_status_in_review' => 'قيد المراجعة',
        'contact_status_replied' => 'تم الرد',
        'contact_status_closed' => 'مغلقة',
        'contact_status_spam' => 'بريد مزعج',
        'contact_message_updated' => 'تم تحديث الرسالة بنجاح.',
    ],

    'marketing_pixels' => [
        'navigation_label' => 'إعدادات البيكسل',
        'title' => 'إعدادات البيكسل',
        'description' => 'إعداد تتبع Meta وإكس وتيك توك للحملات التسويقية.',
        'field_pixel_id' => 'معرّف البيكسل',
        'field_is_public' => 'مفعّل',
        'field_is_public_helper' => 'عند التفعيل يتم إرسال المعرّف إلى الموقع وتثبيت البيكسل. إيقاف المفتاح لا يحذف المعرّف المحفوظ.',
        'saved' => 'تم حفظ إعدادات البيكسل بنجاح.',
        'unauthorized' => 'ليس لديك صلاحية لتعديل إعدادات التسويق.',
        'tabs' => [
            'meta' => 'Meta (فيسبوك)',
        ],
        'sections' => [
            'meta_pixel' => 'بيكسل Meta',
            'conversions_api' => 'واجهة التحويلات',
            'testing' => 'الاختبار',
        ],
        'fields' => [
            'meta_capi_enabled' => 'تفعيل واجهة التحويلات',
            'meta_capi_current_access_token' => 'رمز الوصول الحالي',
            'meta_capi_replace_access_token' => 'استبدال رمز الوصول',
            'meta_capi_test_mode' => 'وضع الاختبار',
            'meta_capi_test_event_code' => 'رمز حدث الاختبار',
        ],
        'platforms' => [
            'facebook' => 'Meta (فيسبوك)',
            'x' => 'إكس (تويتر)',
            'tiktok' => 'تيك توك',
        ],
        'helpers' => [
            'facebook' => 'معرّف بيكسل Meta من مدير الأحداث في Meta.',
            'x' => 'معرّف بيكسل إكس من مدير الإعلانات.',
            'tiktok' => 'معرّف بيكسل تيك توك من مدير أحداث TikTok Ads.',
            'meta_capi_current_access_token' => 'محفوظ بأمان. تظهر الأحرف الأربعة الأخيرة فقط.',
            'meta_capi_replace_access_token' => 'ألصق رمزًا جديدًا لاستبدال الرمز المحفوظ. اترك الحقل فارغًا للاحتفاظ بالرمز الحالي.',
        ],
        'states' => [
            'meta_capi_access_token_not_configured' => 'غير مُعدّ',
            'meta_capi_access_token_ending_unavailable' => 'محفوظ بأمان. ستظهر نهاية الرمز بعد استبداله.',
        ],
        'formats' => [
            'facebook' => 'أرقام فقط، من 6 إلى 32 خانة. مثال: 123456789012345',
            'x' => 'حروف وأرقام إنجليزية، من 4 إلى 16 خانة. مثال: o1a2b',
            'tiktok' => 'حروف وأرقام إنجليزية، من 8 إلى 64 خانة. مثال: C4A1B2C3D4E5F6G7H8I9',
        ],
        'validation' => [
            'invalid_format' => 'صيغة معرّف بيكسل :platform غير صحيحة. يرجى مراجعة الصيغة الموضحة أسفل الحقل، مع عدم ترك مسافات داخل المعرّف.',
        ],
    ],

    'analytics_settings' => [
        'navigation_label' => 'إعدادات تحليلات جوجل',
        'title' => 'إعدادات تحليلات جوجل',
        'description' => 'إعدادات تكامل Google Analytics (GA4). يُشارك معرّف القياس مع الواجهة الأمامية عبر نقطة الإعدادات العامة، بينما يبقى المفتاح السري على الخادم لإرسال الأحداث.',
        'saved' => 'تم حفظ إعدادات التحليلات بنجاح.',
        'unauthorized' => 'لا تملك صلاحية تعديل هذه الإعدادات.',
        'secret_not_configured' => 'غير مُهيّأ',
        'secret_configured' => 'مُهيّأ (ينتهي بـ :ending)',

        'fields' => [
            'ga_enabled' => [
                'label' => 'تفعيل Google Analytics',
                'helper' => 'هل يجب على الواجهة الأمامية تفعيل Google Analytics أم لا.',
            ],
            'ga_measurement_id' => [
                'label' => 'معرّف القياس',
                'helper' => 'معرّف قياس GA4 (يبدأ بـ G-)، تستخدمه الواجهة الأمامية لتفعيل gtag.js.',
                'format_error' => 'معرّف القياس يجب أن يكون بالشكل G-XXXXXXXXXX.',
            ],
            'ga_api_secret' => [
                'current_label' => 'مفتاح الـ API الحالي',
                'replace_label' => 'استبدال مفتاح الـ API',
                'label' => 'المفتاح السري لبروتوكول القياس',
                'helper' => 'يستخدمه الخادم لإرسال الأحداث إلى GA4 مباشرة. لا يُعرض أبدًا للواجهة الأمامية.',
            ],
            'ga_property_id' => [
                'label' => 'معرّف الخاصية (Property ID)',
                'helper' => 'معرّف خاصية GA4 (رقم عادي، من Admin > Property Settings) — يُستخدم لقراءة التقارير عبر Analytics Data API. يختلف عن معرّف القياس أعلاه.',
                'format_error' => 'معرّف الخاصية يجب أن يكون أرقامًا فقط.',
            ],
            'ga_service_account_json' => [
                'current_label' => 'ملف حساب الخدمة الحالي',
                'replace_label' => 'استبدال ملف حساب الخدمة',
                'label' => 'ملف JSON لحساب الخدمة',
                'helper' => 'المحتوى الكامل لملف مفتاح حساب الخدمة من Google Cloud، يُلصق كما هو. يجب أن يمتلك حساب الخدمة هذا صلاحية Viewer على خاصية GA4. يُستخدم فقط لقراءة التقارير، ولا يُرسل أبدًا للواجهة الأمامية.',
            ],
        ],
    ],

    'website_analytics' => [
        'navigation_label' => 'إحصائيات الموقع',
        'title' => 'إحصائيات الموقع',
        'description' => 'حركة الزيارات خلال آخر 30 يوم، مقروءة من Google Analytics.',
        'not_configured' => 'Google Analytics غير مفعّل، أو لم يتم إعداد معرّف الخاصية / ملف JSON لحساب الخدمة بعد.',
        'go_to_settings' => 'الذهاب إلى إعدادات تحليلات جوجل',
        'processing_delay_notice' => 'الأحداث التي يتم إرسالها من نظامنا تصل إلى جوجل فورًا، لكن جوجل نفسها تأخذ لغاية 24-48 ساعة عشان تعالجها وتتأكد منها قبل ما تظهر في التقرير تحت. هذا التأخير من جوجل نفسها — يمكنك مراجعة تقرير Realtime مباشرة داخل Google Analytics للبيانات الفورية.',
        'stat_views' => 'المشاهدات',
        'stat_visitors' => 'الزوار',
        'last_days' => 'آخر 30 يوم',
        'table_title' => 'الزوار والمشاهدات',
        'column_date' => 'التاريخ',
        'column_visitors' => 'الزوار',
        'column_views' => 'المشاهدات',
        'top_referrers_title' => 'أهم مصادر الزيارات',
        'top_pages_title' => 'أكثر الصفحات زيارة',
        'direct_traffic' => 'مباشر',
        'no_data' => 'لا توجد بيانات لهذه الفترة.',
        'errors' => [
            'invalid_credentials' => 'تعذّر قراءة ملف JSON لحساب الخدمة المحفوظ. يرجى مراجعته في صفحة إعدادات تحليلات جوجل.',
            'fetch_failed' => 'تعذّر جلب البيانات من Google Analytics. يرجى مراجعة معرّف الخاصية وبيانات اعتماد حساب الخدمة.',
        ],
    ],

    'dashboard' => [
        'today_bookings' => 'حجوزات اليوم',
        'support_messages' => 'رسائل الدعم',
        'support_messages_new' => 'جديد: :count',
        'today_visits' => 'زيارات اليوم',
        'analytics_unavailable' => 'إحصائيات الزيارات غير متاحة',
        'no_bookings_today' => 'لا توجد حجوزات اليوم',
        'column_time' => 'الوقت',
    ],

];
