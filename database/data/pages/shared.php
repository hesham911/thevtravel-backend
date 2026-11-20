<?php

/**
 * The header and footer copy every page shares, plus the home page's
 * transfer banner, transcribed from the implemented frontend
 * (vtravel-design/components/SiteHeader.vue, SiteFooter.vue and
 * TransferBanner.vue) in the six public content languages.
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
                'en' => 'Explore tours',
                'fr' => 'Nos excursions',
                'de' => 'Ausflüge ansehen',
                'ru' => 'Выбрать тур',
                'zh' => '探索行程',
                'uk' => 'Обрати тур',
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
                'uk' => 'Замовити трансфер',
            ],
            'whatsapp_cta' => [
                'en' => 'Chat on WhatsApp',
                'fr' => 'Discuter sur WhatsApp',
                'de' => 'Auf WhatsApp chatten',
                'ru' => 'Написать в WhatsApp',
                'zh' => '通过 WhatsApp 联系',
                'uk' => 'Написати у WhatsApp',
            ],
        ],
        'footer_brand' => [
            'body' => [
                'en' => "Private journeys across Egypt,\nat your own pace.",
                'fr' => "Voyages privés à travers l’Égypte,\nà votre rythme.",
                'de' => "Privatreisen durch Ägypten,\nin Ihrem eigenen Tempo.",
                'ru' => "Частные путешествия по Египту,\nв своем собственном темпе.",
                'zh' => "遍及埃及的私人旅程，\n按您自己的节奏。",
                'uk' => "Приватні подорожі Єгиптом\nу вашому власному ритмі.",
            ],
            'copyright' => [
                'en' => 'TheVTravel. All rights reserved.',
                'fr' => 'TheVTravel. Tous droits réservés.',
                'de' => 'TheVTravel. Alle Rechte vorbehalten.',
                'ru' => 'TheVTravel. Все права защищены.',
                'zh' => 'TheVTravel 保留所有权利。',
                'uk' => 'TheVTravel. Усі права захищено.',
            ],
            'payment_note' => [
                'en' => 'No online payment. No deposit.',
                'fr' => 'Pas de paiement en ligne. Aucun dépôt.',
                'de' => 'Keine Online-Zahlung. Keine Anzahlung.',
                'ru' => 'Никакой онлайн-оплаты. Без залога.',
                'zh' => '无需在线支付，无需押金。',
                'uk' => 'Без онлайн-оплати. Без депозиту.',
            ],
            'booking_note' => [
                'en' => 'No online payment. Need to confirm your booking.',
                'fr' => 'Pas de paiement en ligne. Besoin de confirmer votre réservation.',
                'de' => 'Keine Online-Zahlung. Sie müssen Ihre Buchung bestätigen.',
                'ru' => 'Никакой онлайн-оплаты. Необходимо подтвердить бронирование.',
                'zh' => '无需在线支付。需要确认您的预订。',
                'uk' => 'Без онлайн-оплати. Потрібно підтвердити ваше бронювання.',
            ],
            'reply_note' => [
                'en' => 'We reply by message, every day.',
                'fr' => 'Nous répondons par message, tous les jours.',
                'de' => 'Wir antworten jeden Tag per Nachricht.',
                'ru' => 'Мы отвечаем сообщениями каждый день.',
                'zh' => '我们每天都会回复消息。',
                'uk' => 'Ми відповідаємо повідомленням щодня.',
            ],
        ],
        'footer_journeys' => [
            'title' => [
                'en' => 'Journeys',
                'fr' => 'Voyages',
                'de' => 'Reisen',
                'ru' => 'Путешествия',
                'zh' => '旅程',
                'uk' => 'Подорожі',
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
                'uk' => 'Приватні трансфери',
            ],
        ],
        'footer_company' => [
            'title' => [
                'en' => 'Company',
                'fr' => 'Entreprise',
                'de' => 'Unternehmen',
                'ru' => 'Компания',
                'zh' => '关于公司',
                'uk' => 'Компанія',
            ],
        ],
        'footer_help' => [
            'title' => [
                'en' => 'Help',
                'fr' => 'Aide',
                'de' => 'Hilfe',
                'ru' => 'Помощь',
                'zh' => '帮助',
                'uk' => 'Довідка',
            ],
        ],
    ],
    'items' => [
        'header_nav' => [
            [
                'link' => '/journeys',
                'title' => [
                    'en' => 'Journeys',
                    'fr' => 'Excursions',
                    'de' => 'Ausflüge',
                    'ru' => 'Экскурсии',
                    'zh' => '行程',
                    'uk' => 'Екскурсії',
                ],
            ],
            [
                // The one row that is a button rather than a link: this
                // target opens the transfer request panel instead of
                // navigating. See the frontend's SiteHeader.
                'link' => '#transfer',
                'title' => [
                    'en' => 'Transfers',
                    'fr' => 'Transferts',
                    'de' => 'Transfers',
                    'ru' => 'Трансферы',
                    'zh' => '接送',
                    'uk' => 'Трансфери',
                ],
            ],
            [
                'link' => '/how-booking-works',
                'title' => [
                    'en' => 'How to book',
                    'fr' => 'Réserver',
                    'de' => 'So buchen Sie',
                    'ru' => 'Как заказать',
                    'zh' => '预订流程',
                    'uk' => 'Як замовити',
                ],
            ],
            [
                'link' => '/faq',
                'title' => [
                    'en' => 'FAQ',
                    'fr' => 'FAQ',
                    'de' => 'FAQ',
                    'ru' => 'Вопросы',
                    'zh' => '常见问题',
                    'uk' => 'Запитання',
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
                    'uk' => 'Про нас',
                ],
            ],
            [
                'link' => '/contact',
                'title' => [
                    'en' => 'Contact',
                    'fr' => 'Contact',
                    'de' => 'Kontakt',
                    'ru' => 'Контакты',
                    'zh' => '联系我们',
                    'uk' => 'Контакти',
                ],
            ],
        ],
        'footer_journeys' => [
            [
                'link' => '/journeys',
                'title' => [
                    'en' => 'Journeys',
                    'fr' => 'Excursions',
                    'de' => 'Ausflüge',
                    'ru' => 'Экскурсии',
                    'zh' => '行程',
                    'uk' => 'Екскурсії',
                ],
            ],
            [
                'link' => '/journeys',
                'title' => [
                    'en' => 'Journeys',
                    'fr' => 'Excursions',
                    'de' => 'Ausflüge',
                    'ru' => 'Экскурсии',
                    'zh' => '行程',
                    'uk' => 'Екскурсії',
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
                    'uk' => 'Трансфери з аеропорту',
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
                    'uk' => 'Між містами',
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
                    'uk' => 'Погодинне обслуговування',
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
                    'uk' => 'Далекі відстані',
                ],
            ],
        ],
        'footer_company' => [
            [
                'link' => '/about',
                'title' => [
                    'en' => 'About us',
                    'fr' => 'À propos',
                    'de' => 'Über uns',
                    'ru' => 'О нас',
                    'zh' => '关于我们',
                    'uk' => 'Про нас',
                ],
            ],
            [
                'link' => '/how-booking-works',
                'title' => [
                    'en' => 'How to book',
                    'fr' => 'Réserver',
                    'de' => 'So buchen Sie',
                    'ru' => 'Как заказать',
                    'zh' => '预订流程',
                    'uk' => 'Як замовити',
                ],
            ],
            [
                'link' => '/contact',
                'title' => [
                    'en' => 'Contact',
                    'fr' => 'Contact',
                    'de' => 'Kontakt',
                    'ru' => 'Контакты',
                    'zh' => '联系我们',
                    'uk' => 'Контакти',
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
                    'ru' => 'Вопросы',
                    'zh' => '常见问题',
                    'uk' => 'Запитання',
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
                    'uk' => 'Умови та положення',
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
                    'uk' => 'Політика конфіденційності',
                ],
            ],
        ],
    ],
];
