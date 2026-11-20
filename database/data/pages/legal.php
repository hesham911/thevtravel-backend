<?php

/** Draft legal content in the six public languages, pending business and legal approval. */
$drafts = json_decode(file_get_contents(__DIR__.'/legal-drafts.json'), true, flags: JSON_THROW_ON_ERROR);

return [
    'privacy' => [
        'section' => [
            'title' => [
                'en' => 'Privacy Policy',
                'fr' => 'Politique de confidentialité',
                'de' => 'Datenschutzerklärung',
                'ru' => 'Политика конфиденциальности',
                'zh' => '隐私政策',
                'uk' => 'Політика конфіденційності',
            ],
            'intro' => [
                'en' => '',
                'fr' => '',
                'de' => '',
                'ru' => '',
                'zh' => '',
                'uk' => '',
            ],
            'body' => $drafts['privacy'],
            'updated_at' => null,
        ],
        'meta' => [
            'meta_title' => [
                'en' => 'Privacy Policy | TheVTravel',
                'fr' => 'Politique de confidentialité | TheVTravel',
                'de' => 'Datenschutzerklärung | TheVTravel',
                'ru' => 'Политика конфиденциальности | TheVTravel',
                'zh' => '隐私政策 | TheVTravel',
                'uk' => 'Політика конфіденційності | TheVTravel',
            ],
            'meta_description' => [
                'en' => 'How TheVTravel handles the details you share when you ask about a private journey or a transfer in Egypt.',
                'fr' => 'Comment TheVTravel traite les informations que vous partagez lors d’une demande de voyage privé ou de transfert en Égypte.',
                'de' => 'Wie TheVTravel mit den Angaben umgeht, die Sie bei einer Anfrage zu einer Privatreise oder einem Transfer in Ägypten mitteilen.',
                'ru' => 'Как TheVTravel обращается с данными, которые вы сообщаете при запросе частного путешествия или трансфера в Египте.',
                'zh' => 'TheVTravel 如何处理您在咨询埃及私人旅程或接送服务时提供的信息。',
                'uk' => 'Як TheVTravel обробляє дані, які ви надаєте, запитуючи про приватну подорож або трансфер у Єгипті.',
            ],
            'public_path' => [
                'en' => '/privacy-policy',
            ],
        ],
    ],
    'terms' => [
        'section' => [
            'title' => [
                'en' => 'Terms & Conditions',
                'fr' => 'Conditions générales',
                'de' => 'Allgemeine Geschäftsbedingungen',
                'ru' => 'Условия использования',
                'zh' => '条款与条件',
                'uk' => 'Умови та положення',
            ],
            'intro' => [
                'en' => '',
                'fr' => '',
                'de' => '',
                'ru' => '',
                'zh' => '',
                'uk' => '',
            ],
            'body' => $drafts['terms'],
            'updated_at' => null,
        ],
        'meta' => [
            'meta_title' => [
                'en' => 'Terms & Conditions | TheVTravel',
                'fr' => 'Conditions générales | TheVTravel',
                'de' => 'Allgemeine Geschäftsbedingungen | TheVTravel',
                'ru' => 'Условия использования | TheVTravel',
                'zh' => '条款与条件 | TheVTravel',
                'uk' => 'Умови та положення | TheVTravel',
            ],
            'meta_description' => [
                'en' => 'The terms that apply when you request a private journey or a transfer with TheVTravel.',
                'fr' => 'Les conditions applicables lorsque vous demandez un voyage privé ou un transfert auprès de TheVTravel.',
                'de' => 'Die Bedingungen, die gelten, wenn Sie bei TheVTravel eine Privatreise oder einen Transfer anfragen.',
                'ru' => 'Условия, которые применяются при запросе частного путешествия или трансфера в TheVTravel.',
                'zh' => '您向 TheVTravel 预订私人旅程或接送服务时适用的条款。',
                'uk' => 'Умови, що застосовуються, коли ви замовляєте приватну подорож або трансфер у TheVTravel.',
            ],
            'public_path' => [
                'en' => '/terms-and-conditions',
            ],
        ],
    ],
];
