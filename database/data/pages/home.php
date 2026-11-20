<?php

/**
 * The home page's remaining editorial copy — its transfer banner — and the
 * page's own SEO, in the six public content languages.
 *
 * The hero, the featured journeys row, the "why travel with us" cards and
 * the destination cards are already content: the first two and the last are
 * Journey and Destination records, the words around them are seeded by
 * JourneysPageSeeder. Only the transfer banner was still hard-coded in the
 * frontend (vtravel-design/components/TransferBanner.vue), and this is its
 * copy.
 *
 * The banner's words, photo and button label are content; requesting a
 * transfer is not part of this task and the button keeps the behaviour the
 * frontend already gives it.
 */

return [
    'transfer_banner' => [
        'subtitle' => [
            'en' => 'Private transfers',
            'fr' => 'Transferts privés',
            'de' => 'Privattransfers',
            'ru' => 'Частные трансферы',
            'zh' => '私人接送',
            'uk' => 'Приватні трансфери',
        ],
        'title' => [
            'en' => 'Travel in comfort, every step of the way.',
            'fr' => 'Voyagez confortablement, à chaque étape du chemin.',
            'de' => 'Reisen Sie bequem, bei jedem Schritt.',
            'ru' => 'Путешествуйте с комфортом на каждом этапе пути.',
            'zh' => '全程舒适，每一步都安心。',
            'uk' => 'Подорожуйте з комфортом на кожному кроці.',
        ],
        'body' => [
            'en' => 'Airport arrival to your next stop. Professional drivers, comfortable vehicles and door-to-door service you can trust.',
            'fr' => 'Arrivée à l\'aéroport jusqu\'à votre prochain arrêt. Des chauffeurs professionnels, des véhicules confortables et un service porte-à-porte en qui vous pouvez avoir confiance.',
            'de' => 'Ankunft am Flughafen zu Ihrem nächsten Stopp. Professionelle Fahrer, komfortable Fahrzeuge und Tür-zu-Tür-Service, dem Sie vertrauen können.',
            'ru' => 'Прибытие в аэропорт до следующей остановки. Профессиональные водители, комфортабельные автомобили и комплексное обслуживание, которому можно доверять.',
            'zh' => '从抵达机场到下一站。专业司机、舒适车辆，提供值得信赖的门到门服务。',
            'uk' => 'Від прибуття в аеропорт до наступної зупинки. Професійні водії, комфортні авто та надійний сервіс від дверей до дверей.',
        ],
        'cta_text' => [
            'en' => 'Arrange a transfer',
            'fr' => 'Organiser un transfert',
            'de' => 'Vereinbaren Sie einen Transfer',
            'ru' => 'Организовать трансфер',
            'zh' => '预约接送',
            'uk' => 'Замовити трансфер',
        ],
        'image_alt' => [
            'en' => 'A private transfer van beside the Nile at sunset',
            'fr' => 'Un van de transfert privé au bord du Nil au coucher du soleil',
            'de' => 'Ein privater Transferwagen am Nil bei Sonnenuntergang',
            'ru' => 'Частный трансферный фургон на берегу Нила на закате.',
            'zh' => '夕阳下，一辆私人接送车停在尼罗河畔',
            'uk' => 'Мікроавтобус приватного трансферу біля Нілу на заході сонця',
        ],
    ],
    'meta' => [
        'meta_title' => [
            'en' => 'TheVTravel | Journeys across Egypt',
            'fr' => 'TheVTravel | Voyages à travers l’Égypte',
            'de' => 'TheVTravel | Reisen durch Ägypten',
            'ru' => 'TheVTravel | Путешествия по Египту',
            'zh' => 'TheVTravel | 埃及深度旅程',
            'uk' => 'TheVTravel | Подорожі Єгиптом',
        ],
        'meta_description' => [
            'en' => 'Journeys across Egypt. You choose the date. We take care of the rest. Handpicked private journeys, locally planned and paid at the start of your trip.',
            'fr' => 'Voyages à travers l’Égypte. Vous choisissez la date, nous nous occupons du reste. Des voyages privés triés sur le volet, planifiés localement et payés au début de votre séjour.',
            'de' => 'Reisen durch Ägypten. Sie wählen das Datum, wir kümmern uns um den Rest. Handverlesene Privatreisen, vor Ort geplant und zu Beginn Ihrer Reise bezahlt.',
            'ru' => 'Путешествия по Египту. Вы выбираете дату, мы заботимся обо всём остальном. Отобранные частные поездки, спланированные на месте и оплачиваемые в начале поездки.',
            'zh' => '埃及深度旅程。您选择日期，其余的交给我们。精心甄选的私人旅程，由本地团队规划，行程开始时付款。',
            'uk' => 'Подорожі Єгиптом. Ви обираєте дату. Про решту піклуємося ми. Ретельно відібрані приватні подорожі, сплановані на місці та сплачені на початку поїздки.',
        ],
        'public_path' => [
            'en' => '/',
        ],
    ],
];
