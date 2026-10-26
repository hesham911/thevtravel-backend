<?php

/**
 * The legal pages' headings and SEO, in the five public content languages.
 *
 * The body is deliberately absent. No approved privacy policy or terms have
 * been supplied for TheVTravel, and legal clauses are not drafted here — the
 * frontend's own fixture says the same (vtravel-design/data/legalPages.js).
 * The editor's rich-text body and "last updated" date are therefore seeded
 * empty: the page renders its "Content is being prepared." state until
 * approved copy is pasted in, and seeding again never overwrites what an
 * administrator has written.
 */

return [
    'privacy' => [
        // The section payload a page_sections row is created with. The body
        // and the introduction are seeded as empty strings in every language,
        // not left absent: a key that exists is never backfilled again, so an
        // administrator's own copy — or a field they deliberately clear —
        // survives every later seeder run.
        'section' => [
            'title' => [
                'en' => 'Privacy Policy',
                'fr' => 'Politique de confidentialité',
                'de' => 'Datenschutzerklärung',
                'ru' => 'Политика конфиденциальности',
                'zh' => '隐私政策',
            ],
            'intro' => [
                'en' => '',
                'fr' => '',
                'de' => '',
                'ru' => '',
                'zh' => '',
            ],
            'body' => [
                'en' => '',
                'fr' => '',
                'de' => '',
                'ru' => '',
                'zh' => '',
            ],
            'updated_at' => null,
        ],
        'meta' => [
            'meta_title' => [
                'en' => 'Privacy Policy | TheVTravel',
                'fr' => 'Politique de confidentialité | TheVTravel',
                'de' => 'Datenschutzerklärung | TheVTravel',
                'ru' => 'Политика конфиденциальности | TheVTravel',
                'zh' => '隐私政策 | TheVTravel',
            ],
            'meta_description' => [
                'en' => 'How TheVTravel handles the details you share when you ask about a private journey or a transfer in Egypt.',
                'fr' => 'Comment TheVTravel traite les informations que vous partagez lors d’une demande de voyage privé ou de transfert en Égypte.',
                'de' => 'Wie TheVTravel mit den Angaben umgeht, die Sie bei einer Anfrage zu einer Privatreise oder einem Transfer in Ägypten mitteilen.',
                'ru' => 'Как TheVTravel обращается с данными, которые вы сообщаете при запросе частного путешествия или трансфера в Египте.',
                'zh' => 'TheVTravel 如何处理您在咨询埃及私人旅程或接送服务时提供的信息。',
            ],
            'public_path' => [
                'en' => '/privacy-policy',
            ],
        ],
    ],
    'terms' => [
        // The section payload a page_sections row is created with. The body
        // and the introduction are seeded as empty strings in every language,
        // not left absent: a key that exists is never backfilled again, so an
        // administrator's own copy — or a field they deliberately clear —
        // survives every later seeder run.
        'section' => [
            'title' => [
                'en' => 'Terms & Conditions',
                'fr' => 'Conditions générales',
                'de' => 'Allgemeine Geschäftsbedingungen',
                'ru' => 'Условия использования',
                'zh' => '条款与条件',
            ],
            'intro' => [
                'en' => '',
                'fr' => '',
                'de' => '',
                'ru' => '',
                'zh' => '',
            ],
            'body' => [
                'en' => '',
                'fr' => '',
                'de' => '',
                'ru' => '',
                'zh' => '',
            ],
            'updated_at' => null,
        ],
        'meta' => [
            'meta_title' => [
                'en' => 'Terms & Conditions | TheVTravel',
                'fr' => 'Conditions générales | TheVTravel',
                'de' => 'Allgemeine Geschäftsbedingungen | TheVTravel',
                'ru' => 'Условия использования | TheVTravel',
                'zh' => '条款与条件 | TheVTravel',
            ],
            'meta_description' => [
                'en' => 'The terms that apply when you request a private journey or a transfer with TheVTravel.',
                'fr' => 'Les conditions applicables lorsque vous demandez un voyage privé ou un transfert auprès de TheVTravel.',
                'de' => 'Die Bedingungen, die gelten, wenn Sie bei TheVTravel eine Privatreise oder einen Transfer anfragen.',
                'ru' => 'Условия, которые применяются при запросе частного путешествия или трансфера в TheVTravel.',
                'zh' => '您向 TheVTravel 预订私人旅程或接送服务时适用的条款。',
            ],
            'public_path' => [
                'en' => '/terms-and-conditions',
            ],
        ],
    ],
];
