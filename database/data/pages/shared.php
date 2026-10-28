<?php

/**
 * The header and footer copy every page shares, plus the home page's
 * transfer banner, transcribed from the implemented frontend
 * (vtravel-design/components/SiteHeader.vue, SiteFooter.vue and
 * TransferBanner.vue) in the five public content languages.
 *
 * The French, German and Russian wording is the frontend's own translation
 * table; Simplified Chinese is new.
 *
 * The header's navigation rows are labels and targets, as the footer's
 * columns are: the routes are the application's own and a row points at one
 * of them. The "Private Transfers" row is the single exception — its target
 * "#transfer" opens the transfer request panel rather than navigating.
 *
 * The footer's Journeys column carries only its fixed links here: the
 * destination links between them are Destination records, so the catalogue
 * and the footer can never disagree about what Egypt's destinations are.
 * Routes are the application's own and are stored as entered, so this is a
 * list of link labels and targets — not a menu builder.
 */

return [
    'sections' => [
        'header' => [
            'cta_text' => [
                'en' => 'Explore journeys',
                'fr' => 'Découvrir les voyages',
                'de' => 'Reisen entdecken',
                'ru' => 'Открыть путешествия',
                'zh' => '探索旅程',
            ],
            'logo_alt' => [
                'en' => 'TheVTravel',
            ],
        ],
        'header_nav' => [],
        'site_buttons' => [
            'transfer_cta' => [
                'en' => 'Request a transfer',
                'fr' => 'Demander un transfert',
                'de' => 'Transfer anfragen',
                'ru' => 'Заказать трансфер',
                'zh' => '预约接送',
            ],
            'whatsapp_cta' => [
                'en' => 'Chat on WhatsApp',
                'fr' => 'Discuter sur WhatsApp',
                'de' => 'Auf WhatsApp chatten',
                'ru' => 'Написать в WhatsApp',
                'zh' => '通过 WhatsApp 联系',
            ],
        ],
        'footer_brand' => [
            'body' => [
                'en' => "Private journeys across Egypt,\nat your own pace.",
                'fr' => "Voyages privés à travers l’Égypte,\nà votre rythme.",
                'de' => "Privatreisen durch Ägypten,\nin Ihrem eigenen Tempo.",
                'ru' => "Частные путешествия по Египту,\nв своем собственном темпе.",
                'zh' => "遍及埃及的私人旅程，\n按您自己的节奏。",
            ],
            'copyright' => [
                'en' => 'TheVTravel. All rights reserved.',
                'fr' => 'LeVTravel. Tous droits réservés.',
                'de' => 'TheVTravel. Alle Rechte vorbehalten.',
                'ru' => 'TheVTravel. Все права защищены.',
                'zh' => 'TheVTravel 保留所有权利。',
            ],
            'payment_note' => [
                'en' => 'No online payment. No deposit.',
                'fr' => 'Pas de paiement en ligne. Aucun dépôt.',
                'de' => 'Keine Online-Zahlung. Keine Anzahlung.',
                'ru' => 'Никакой онлайн-оплаты. Без залога.',
                'zh' => '无需在线支付，无需押金。',
            ],
            'booking_note' => [
                'en' => 'No online payment. Need to confirm your booking.',
                'fr' => 'Pas de paiement en ligne. Besoin de confirmer votre réservation.',
                'de' => 'Keine Online-Zahlung. Sie müssen Ihre Buchung bestätigen.',
                'ru' => 'Никакой онлайн-оплаты. Необходимо подтвердить бронирование.',
                'zh' => '无需在线支付。需要确认您的预订。',
            ],
            'reply_note' => [
                'en' => 'We reply by message, every day.',
                'fr' => 'Nous répondons par message, tous les jours.',
                'de' => 'Wir antworten jeden Tag per Nachricht.',
                'ru' => 'Мы отвечаем сообщениями каждый день.',
                'zh' => '我们每天都会回复消息。',
            ],
        ],
        'footer_journeys' => [
            'title' => [
                'en' => 'Journeys',
                'fr' => 'Voyages',
                'de' => 'Reisen',
                'ru' => 'Путешествия',
                'zh' => '旅程',
            ],
            'destination_limit' => 4,
        ],
        'footer_transfers' => [
            'title' => [
                'en' => 'Private transfers',
                'fr' => 'Transferts privés',
                'de' => 'Privattransfers',
                'ru' => 'Частные трансферы',
                'zh' => '私人接送',
            ],
        ],
        'footer_company' => [
            'title' => [
                'en' => 'Company',
                'fr' => 'Entreprise',
                'de' => 'Unternehmen',
                'ru' => 'Компания',
                'zh' => '关于公司',
            ],
        ],
        'footer_help' => [
            'title' => [
                'en' => 'Help',
                'fr' => 'Aide',
                'de' => 'Helfen',
                'ru' => 'Помощь',
                'zh' => '帮助',
            ],
        ],
    ],
    'items' => [
        'header_nav' => [
            [
                'link' => '/journeys',
                'title' => [
                    'en' => 'Journeys',
                    'fr' => 'Voyages',
                    'de' => 'Reisen',
                    'ru' => 'Путешествия',
                    'zh' => '旅程',
                ],
            ],
            [
                // The one row that is a button rather than a link: this
                // target opens the transfer request panel instead of
                // navigating. See the frontend's SiteHeader.
                'link' => '#transfer',
                'title' => [
                    'en' => 'Private Transfers',
                    'fr' => 'Transferts privés',
                    'de' => 'Private Transfers',
                    'ru' => 'Частные трансферы',
                    'zh' => '私人接送',
                ],
            ],
            [
                'link' => '/how-booking-works',
                'title' => [
                    'en' => 'How booking works',
                    'fr' => 'Comment réserver',
                    'de' => 'So funktioniert die Buchung',
                    'ru' => 'Как бронировать',
                    'zh' => '预订流程',
                ],
            ],
            [
                'link' => '/faq',
                'title' => [
                    'en' => 'FAQ',
                    'fr' => 'FAQ',
                    'de' => 'FAQ',
                    'ru' => 'Вопросы и ответы',
                    'zh' => '常见问题',
                ],
            ],
            [
                'link' => '/about',
                'title' => [
                    'en' => 'About us',
                    'fr' => 'À propos',
                    'de' => 'Über uns',
                    'ru' => 'О нас',
                    'zh' => '关于我们',
                ],
            ],
            [
                'link' => '/contact',
                'title' => [
                    'en' => 'Contact us',
                    'fr' => 'Nous contacter',
                    'de' => 'Kontakt',
                    'ru' => 'Связаться с нами',
                    'zh' => '联系我们',
                ],
            ],
        ],
        'footer_journeys' => [
            [
                'link' => '/journeys',
                'title' => [
                    'en' => 'All journeys',
                    'fr' => 'Tous les voyages',
                    'de' => 'Alle Reisen',
                    'ru' => 'Все путешествия',
                    'zh' => '全部旅程',
                ],
            ],
            [
                'link' => '/journeys',
                'title' => [
                    'en' => 'More destinations',
                    'fr' => 'Plus de destinations',
                    'de' => 'Weitere Ziele',
                    'ru' => 'Больше направлений',
                    'zh' => '更多目的地',
                ],
            ],
        ],
        'footer_transfers' => [
            [
                'link' => '/#transfers',
                'title' => [
                    'en' => 'Airport transfers',
                    'fr' => 'Transferts aéroport',
                    'de' => 'Flughafentransfers',
                    'ru' => 'Трансфер из аэропорта',
                    'zh' => '机场接送',
                ],
            ],
            [
                'link' => '/#transfers',
                'title' => [
                    'en' => 'City to city',
                    'fr' => 'Ville à ville',
                    'de' => 'Von Stadt zu Stadt',
                    'ru' => 'Город в город',
                    'zh' => '城市之间',
                ],
            ],
            [
                'link' => '/#transfers',
                'title' => [
                    'en' => 'Hourly service',
                    'fr' => 'Service horaire',
                    'de' => 'Stündlicher Service',
                    'ru' => 'Почасовое обслуживание',
                    'zh' => '按小时包车',
                ],
            ],
            [
                'link' => '/#transfers',
                'title' => [
                    'en' => 'Long distance',
                    'fr' => 'Longue distance',
                    'de' => 'Lange Distanz',
                    'ru' => 'Большое расстояние',
                    'zh' => '长途接送',
                ],
            ],
        ],
        'footer_company' => [
            [
                'link' => '/about',
                'title' => [
                    'en' => 'About us',
                    'fr' => 'À propos de nous',
                    'de' => 'Über uns',
                    'ru' => 'О нас',
                    'zh' => '关于我们',
                ],
            ],
            [
                'link' => '/how-booking-works',
                'title' => [
                    'en' => 'How booking works',
                    'fr' => 'Comment fonctionne la réservation',
                    'de' => 'So funktioniert die Buchung',
                    'ru' => 'Как работает бронирование',
                    'zh' => '预订流程',
                ],
            ],
            [
                'link' => '/contact',
                'title' => [
                    'en' => 'Contact us',
                    'fr' => 'Contactez-nous',
                    'de' => 'Kontaktieren Sie uns',
                    'ru' => 'Свяжитесь с нами',
                    'zh' => '联系我们',
                ],
            ],
        ],
        'footer_help' => [
            [
                'link' => '/faq',
                'title' => [
                    'en' => 'FAQ',
                    'fr' => 'FAQ',
                    'de' => 'FAQ',
                    'ru' => 'Часто задаваемые вопросы',
                    'zh' => '常见问题',
                ],
            ],
            [
                'link' => '/terms-and-conditions',
                'title' => [
                    'en' => 'Terms & Conditions',
                    'fr' => 'Conditions générales',
                    'de' => 'Allgemeine Geschäftsbedingungen',
                    'ru' => 'Условия использования',
                    'zh' => '条款与条件',
                ],
            ],
            [
                'link' => '/privacy-policy',
                'title' => [
                    'en' => 'Privacy policy',
                    'fr' => 'Politique de confidentialité',
                    'de' => 'Datenschutzrichtlinie',
                    'ru' => 'Политика конфиденциальности',
                    'zh' => '隐私政策',
                ],
            ],
        ],
    ],
];
