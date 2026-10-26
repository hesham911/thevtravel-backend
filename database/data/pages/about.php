<?php

/**
 * The About page's copy, transcribed from the implemented frontend
 * (vtravel-design/pages/about.vue), in the five public content languages.
 *
 * The French, German and Russian wording is the frontend's own translation
 * table, so nothing already written is re-translated; Simplified Chinese is
 * new. Nothing here is invented: every string is one the page already
 * renders.
 *
 * `sections` is merged into each page_sections row's `data` by
 * WebsiteContentDefinitions (as its default_data); `items` are the
 * page_section_items rows AboutUsSeeder creates, in list order.
 */

return [
    'sections' => [
        'hero' => [
            'subtitle' => [
                'en' => 'About TheVTravel',
                'fr' => 'À propos de TheVTravel',
                'de' => 'Über TheVTravel',
                'ru' => 'О TheVTravel',
                'zh' => '关于 TheVTravel',
            ],
            'title' => [
                'en' => 'Egypt, planned with local care',
                'fr' => 'L’Égypte, organisée avec une attention locale',
                'de' => 'Ägypten, mit lokaler Sorgfalt geplant',
                'ru' => 'Египет: путешествия с заботой местных экспертов',
                'zh' => '埃及之旅，由本地团队用心规划',
            ],
            'body' => [
                'en' => 'We create private journeys and transfers shaped around you—planned by real people who know Egypt and confirm every detail before you travel.',
                'fr' => 'Nous créons des voyages et des transferts privés façonnés autour de vous, planifiés par de vraies personnes qui connaissent l\'Égypte et confirment chaque détail avant votre voyage.',
                'de' => 'Wir erstellen private Reisen und Transfers, die auf Sie zugeschnitten sind – geplant von echten Menschen, die Ägypten kennen und jedes Detail vor Ihrer Reise bestätigen.',
                'ru' => 'Мы создаем частные поездки и трансферы, созданные специально для вас, запланированные реальными людьми, которые знают Египет и подтверждают каждую деталь перед поездкой.',
                'zh' => '我们为您量身打造私人旅程与接送服务——由真正了解埃及的当地团队规划，并在出行前确认每一个细节。',
            ],
            'image_alt' => [
                'en' => 'A felucca sailing on the Nile at sunset',
                'fr' => 'Une felouque naviguant sur le Nil au coucher du soleil',
                'de' => 'Eine Feluke segelt bei Sonnenuntergang auf dem Nil',
                'ru' => 'Фелюга, плывущая по Нилу на закате',
                'zh' => '夕阳下，一艘费卢卡帆船在尼罗河上航行',
            ],
        ],
        'philosophy' => [
            'subtitle' => [
                'en' => 'Our philosophy',
                'fr' => 'Notre philosophie',
                'de' => 'Unsere Philosophie',
                'ru' => 'Наша философия',
                'zh' => '我们的理念',
            ],
            'title' => [
                'en' => 'Private travel. Considered in every detail.',
                'fr' => 'Voyage privé. Considéré dans les moindres détails.',
                'de' => 'Privatreisen. Bis ins Detail durchdacht.',
                'ru' => 'Частное путешествие. Продумано до мелочей.',
                'zh' => '私人旅行，细节处皆是用心。',
            ],
            'body' => [
                'en' => 'Travel in Egypt should feel personal, unhurried and effortless. We believe the best journeys are built on listening closely, sharing honest advice and handling the details with care. No scripts—just thoughtful planning and local expertise you can rely on.',
                'fr' => 'Voyager en Égypte doit être personnel, sans hâte et sans effort. Nous pensons que les meilleurs voyages reposent sur une écoute attentive, le partage de conseils honnêtes et le traitement des détails avec soin. Pas de scripts, juste une planification réfléchie et une expertise locale sur laquelle vous pouvez compter.',
                'de' => 'Reisen in Ägypten sollten sich persönlich, ohne Eile und mühelos anfühlen. Wir glauben, dass die besten Reisen darauf basieren, genau zuzuhören, ehrliche Ratschläge zu geben und sorgfältig mit den Details umzugehen. Keine Skripte – nur durchdachte Planung und lokales Fachwissen, auf das Sie sich verlassen können.',
                'ru' => 'Путешествие в Египет должно быть личным, неспешным и легким. Мы считаем, что лучшие путешествия строятся на том, чтобы внимательно слушать, делиться честными советами и внимательно относиться к деталям. Никаких сценариев — только продуманное планирование и местный опыт, на который можно положиться.',
                'zh' => '在埃及旅行，应当私密、从容而轻松。我们相信，最好的旅程源自用心倾听、诚实建议与对细节的照料。没有套路，只有周到的规划和值得依赖的本地专业。',
            ],
        ],
        'route_horizon' => [
            'subtitle' => [
                'en' => 'Route & horizon',
                'fr' => 'Itinéraire & horizon',
                'de' => 'Route & Horizont',
                'ru' => 'Маршрут и горизонт',
                'zh' => '路线与远景',
            ],
            'title' => [
                'en' => "The route we follow.\nThe horizon we keep.",
                'fr' => "L\'itinéraire que nous suivons.\nL\'horizon que nous gardons.",
                'de' => "Die Route, der wir folgen.\nDen Horizont behalten wir.",
                'ru' => "Маршрут, которым мы следуем.\nГоризонт, который мы сохраняем.",
                'zh' => "我们遵循的路线。\n我们守望的远景。",
            ],
            'body' => [
                'en' => 'We connect the timeless places of Egypt with a travel experience that is smooth, private and deeply local.',
                'fr' => 'Nous connectons les lieux intemporels de l\'Égypte avec une expérience de voyage fluide, privée et profondément locale.',
                'de' => 'Wir verbinden die zeitlosen Orte Ägyptens mit einem Reiseerlebnis, das reibungslos, privat und zutiefst lokal ist.',
                'ru' => 'Мы соединяем вневременные места Египта с незабываемыми, приватными и глубоко местными путешествиями.',
                'zh' => '我们将埃及的永恒之地，与顺畅、私密且深具本地底蕴的旅行体验连接起来。',
            ],
        ],
        'booking_steps' => [
            'subtitle' => [
                'en' => 'How TheVTravel works',
                'fr' => 'Comment fonctionne TheVTravel',
                'de' => 'So funktioniert TheVTravel',
                'ru' => 'Как работает TheVTravel',
                'zh' => 'TheVTravel 的服务方式',
            ],
            'title' => [
                'en' => 'Simple steps. Personal care.',
                'fr' => 'Des étapes simples. Soins personnels.',
                'de' => 'Einfache Schritte. Persönliche Betreuung.',
                'ru' => 'Простые шаги. Персональный уход.',
                'zh' => '步骤简单，服务贴心。',
            ],
            'payment_note' => [
                'en' => 'No online payment. No deposit.',
                'fr' => 'Pas de paiement en ligne. Aucun dépôt.',
                'de' => 'Keine Online-Zahlung. Keine Anzahlung.',
                'ru' => 'Никакой онлайн-оплаты. Без залога.',
                'zh' => '无需在线支付，无需押金。',
            ],
        ],
        'people' => [
            'subtitle' => [
                'en' => 'People-focused service',
                'fr' => 'Un service axé sur les personnes',
                'de' => 'Menschenorientierter Service',
                'ru' => 'Сервис, ориентированный на людей',
                'zh' => '以人为本的服务',
            ],
            'title' => [
                'en' => 'Real people. Here for your journey.',
                'fr' => 'De vraies personnes. Ici pour votre voyage.',
                'de' => 'Echte Menschen. Hier für Ihre Reise.',
                'ru' => 'Настоящие люди. Здесь для вашего путешествия.',
                'zh' => '真实的人，为您的旅程而在。',
            ],
            'body' => [
                'en' => 'From your first message to your final day in Egypt, you’ll have a dedicated local team on hand—responsive, discreet and committed to your peace of mind.',
                'fr' => 'De votre premier message à votre dernier jour en Égypte, vous disposerez d\'une équipe locale dédiée, réactive, discrète et soucieuse de votre tranquillité d\'esprit.',
                'de' => 'Von Ihrer ersten Nachricht bis zu Ihrem letzten Tag in Ägypten steht Ihnen ein engagiertes Team vor Ort zur Seite – reaktionsschnell, diskret und engagiert für Ihre Sicherheit.',
                'ru' => 'От вашего первого сообщения до последнего дня в Египте у вас будет под рукой преданная местная команда — отзывчивая, сдержанная и заботящаяся о вашем спокойствии.',
                'zh' => '从您的第一条消息到在埃及的最后一天，都有专属的本地团队为您服务——回应及时、行事得体，让您安心。',
            ],
            'image_alt' => [
                'en' => 'A local TheVTravel host welcoming a guest',
                'fr' => 'Un hôte TheVTravel local accueillant un invité',
                'de' => 'Ein lokaler TheVTravel-Gastgeber begrüßt einen Gast',
                'ru' => 'Местный ведущий TheVTravel приветствует гостя',
                'zh' => 'TheVTravel 的当地接待人员迎接客人',
            ],
        ],
        'destinations' => [
            'subtitle' => [
                'en' => 'Journeys across Egypt',
                'fr' => 'Voyages à travers l’Égypte',
                'de' => 'Reisen durch Ägypten',
                'ru' => 'Путешествия по Египту',
                'zh' => '埃及深度旅程',
            ],
            'title' => [
                'en' => 'Timeless places. Seamless journeys.',
                'fr' => 'Des lieux intemporels. Des voyages fluides.',
                'de' => 'Zeitlose Orte. Nahtlose Reisen.',
                'ru' => 'Вечные места. Бесшовные путешествия.',
                'zh' => '永恒之地，无缝旅程。',
            ],
        ],
        'values' => [
            'subtitle' => [
                'en' => 'Responsible guest care',
                'fr' => 'Prise en charge responsable des clients',
                'de' => 'Verantwortungsvolle Gästebetreuung',
                'ru' => 'Ответственная забота о гостях',
                'zh' => '负责任的待客之道',
            ],
            'title' => [
                'en' => 'Travel well. Leave only what is good.',
                'fr' => 'Voyagez bien. Ne laissez que ce qui est bon.',
                'de' => 'Reisen Sie gut. Lass nur das Gute übrig.',
                'ru' => 'Путешествуйте хорошо. Оставьте только хорошее.',
                'zh' => '好好旅行，只留下美好。',
            ],
            'body' => [
                'en' => 'We care for the places we share with you and the people who welcome us. Our choices support local communities, respect culture and protect the beauty of Egypt.',
                'fr' => 'Nous prenons soin des lieux que nous partageons avec vous et des personnes qui nous accueillent. Nos choix soutiennent les communautés locales, respectent la culture et protègent la beauté de l’Égypte.',
                'de' => 'Wir kümmern uns um die Orte, die wir mit Ihnen teilen, und um die Menschen, die uns willkommen heißen. Unsere Entscheidungen unterstützen lokale Gemeinschaften, respektieren die Kultur und schützen die Schönheit Ägyptens.',
                'ru' => 'Мы заботимся о местах, которые делим с вами, и о людях, которые нас приветствуют. Наш выбор поддерживает местные сообщества, уважает культуру и защищает красоту Египта.',
                'zh' => '我们珍视与您共享的地方，也珍视欢迎我们的人们。我们的选择支持当地社区、尊重文化，并守护埃及之美。',
            ],
        ],
        'cta' => [
            'title' => [
                'en' => 'Ready to explore Egypt your way?',
                'fr' => 'Prêt à découvrir l’Égypte à votre rythme ?',
                'de' => 'Bereit, Ägypten auf Ihre Weise zu entdecken?',
                'ru' => 'Готовы открыть Египет в своём ритме?',
                'zh' => '准备好以自己的方式探索埃及了吗？',
            ],
            'body' => [
                'en' => 'Share your ideas and we’ll take care of the rest.',
                'fr' => 'Partagez vos idées et nous nous occuperons du reste.',
                'de' => 'Teilen Sie Ihre Ideen mit und wir kümmern uns um den Rest.',
                'ru' => 'Поделитесь своими идеями, а мы позаботимся обо всем остальном.',
                'zh' => '告诉我们您的想法，其余的交给我们。',
            ],
            'cta_text' => [
                'en' => 'Explore journeys',
                'fr' => 'Découvrir les voyages',
                'de' => 'Reisen entdecken',
                'ru' => 'Открыть путешествия',
                'zh' => '探索旅程',
            ],
            'image_alt' => [
                'en' => 'Feluccas sailing on the Nile at sunset',
                'fr' => 'Felouques naviguant sur le Nil au coucher du soleil',
                'de' => 'Feluken segeln bei Sonnenuntergang auf dem Nil',
                'ru' => 'Фелукки плывут по Нилу на закате',
                'zh' => '夕阳下，几艘费卢卡帆船在尼罗河上航行',
            ],
            'cta_url' => '/journeys',
        ],
    ],
    'items' => [
        'philosophy' => [
            [
                'icon' => 'lock',
                'title' => [
                    'en' => 'Private by design',
                    'fr' => 'Privé par conception',
                    'de' => 'Von Natur aus privat',
                    'ru' => 'Частный по дизайну',
                    'zh' => '私密，始于设计',
                ],
                'description' => [
                    'en' => 'Your journey is crafted around you. From the pace to the places, every choice is yours.',
                    'fr' => 'Votre voyage est construit autour de vous. Du rythme aux lieux, chaque choix vous appartient.',
                    'de' => 'Ihre Reise dreht sich um Sie herum. Vom Tempo bis zu den Orten haben Sie die Wahl.',
                    'ru' => 'Ваше путешествие создано вокруг вас. От темпа до мест — каждый выбор за вами.',
                    'zh' => '您的旅程围绕您而设计。从节奏到地点，每一个选择都由您决定。',
                ],
            ],
            [
                'icon' => 'pin',
                'title' => [
                    'en' => 'Local knowledge',
                    'fr' => 'Connaissance locale',
                    'de' => 'Lokales Wissen',
                    'ru' => 'Местные знания',
                    'zh' => '本地洞见',
                ],
                'description' => [
                    'en' => 'We live and work here. You benefit from trusted relationships and up-to-date local insight.',
                    'fr' => 'Nous vivons et travaillons ici. Vous bénéficiez de relations de confiance et d’informations locales actualisées.',
                    'de' => 'Wir leben und arbeiten hier. Sie profitieren von vertrauensvollen Beziehungen und aktuellen lokalen Erkenntnissen.',
                    'ru' => 'Мы живем и работаем здесь. Вы получаете выгоду от надежных отношений и актуальной информации о местных условиях.',
                    'zh' => '我们在这里生活和工作。您将受益于可信赖的本地人脉与最新的当地资讯。',
                ],
            ],
            [
                'icon' => 'people-pin',
                'title' => [
                    'en' => 'Clear human confirmation',
                    'fr' => 'Confirmation humaine claire',
                    'de' => 'Klare menschliche Bestätigung',
                    'ru' => 'Ясное человеческое подтверждение',
                    'zh' => '真人明确确认',
                ],
                'description' => [
                    'en' => 'A real person confirms every detail before you travel, so there are no surprises on the day.',
                    'fr' => 'Une vraie personne confirme chaque détail avant votre voyage, il n\'y a donc pas de surprise le jour même.',
                    'de' => 'Eine echte Person bestätigt jedes Detail vor Ihrer Reise, sodass es an diesem Tag keine Überraschungen gibt.',
                    'ru' => 'Реальный человек уточняет каждую деталь перед поездкой, поэтому сюрпризов в этот день не будет.',
                    'zh' => '出行前由真人确认每一个细节，当天不会有任何意外。',
                ],
            ],
        ],
        'route_horizon' => [
            [
                'icon' => 'ear',
                'title' => [
                    'en' => 'Listen',
                    'fr' => 'Ecoute',
                    'de' => 'Hören Sie',
                    'ru' => 'Слушай',
                    'zh' => '倾听',
                ],
                'description' => [
                    'en' => 'We listen carefully to understand your travel style.',
                    'fr' => 'Nous écoutons attentivement pour comprendre votre style de voyage.',
                    'de' => 'Wir hören aufmerksam zu, um Ihren Reisestil zu verstehen.',
                    'ru' => 'Мы внимательно слушаем, чтобы понять ваш стиль путешествия.',
                    'zh' => '我们用心倾听，了解您的旅行风格。',
                ],
            ],
            [
                'icon' => 'map',
                'title' => [
                    'en' => 'Design',
                    'fr' => 'Conception',
                    'de' => 'Design',
                    'ru' => 'Дизайн',
                    'zh' => '规划',
                ],
                'description' => [
                    'en' => 'We shape your journey with the right places and practical detail.',
                    'fr' => 'Nous façonnons votre voyage avec les bons endroits et les détails pratiques.',
                    'de' => 'Wir gestalten Ihre Reise mit den richtigen Orten und praktischen Details.',
                    'ru' => 'Мы формируем ваше путешествие с помощью правильных мест и практических деталей.',
                    'zh' => '我们以合适的地点与实用的细节塑造您的旅程。',
                ],
            ],
            [
                'icon' => 'person',
                'title' => [
                    'en' => 'Confirm',
                    'fr' => 'Confirmer',
                    'de' => 'Bestätigen',
                    'ru' => 'Подтвердить',
                    'zh' => '确认',
                ],
                'description' => [
                    'en' => 'A real person reviews and confirms everything with you.',
                    'fr' => 'Une personne réelle examine et confirme tout avec vous.',
                    'de' => 'Eine echte Person überprüft und bestätigt alles mit Ihnen.',
                    'ru' => 'Реальный человек все проверит и подтвердит вместе с вами.',
                    'zh' => '由真人与您一同复核并确认全部安排。',
                ],
            ],
            [
                'icon' => 'sunrise',
                'title' => [
                    'en' => 'Care',
                    'fr' => 'Soins',
                    'de' => 'Pflege',
                    'ru' => 'Уход',
                    'zh' => '陪伴',
                ],
                'description' => [
                    'en' => 'We stay by your side throughout your journey in Egypt.',
                    'fr' => 'Nous restons à vos côtés tout au long de votre voyage en Egypte.',
                    'de' => 'Wir bleiben während Ihrer gesamten Reise in Ägypten an Ihrer Seite.',
                    'ru' => 'Мы остаемся рядом с вами на протяжении всего вашего путешествия по Египту.',
                    'zh' => '在埃及的旅程中，我们始终在您身边。',
                ],
            ],
        ],
        'booking_steps' => [
            [
                'icon' => null,
                'title' => [
                    'en' => 'Send your request',
                    'fr' => 'Envoyez votre demande',
                    'de' => 'Senden Sie Ihre Anfrage',
                    'ru' => 'Отправить запрос',
                    'zh' => '提交您的需求',
                ],
                'description' => [
                    'en' => 'Tell us your dates, interests and travel style.',
                    'fr' => 'Dites-nous vos dates, vos intérêts et votre style de voyage.',
                    'de' => 'Teilen Sie uns Ihre Daten, Interessen und Ihren Reisestil mit.',
                    'ru' => 'Расскажите нам о своих датах, интересах и стиле путешествия.',
                    'zh' => '告诉我们您的日期、兴趣与旅行风格。',
                ],
            ],
            [
                'icon' => null,
                'title' => [
                    'en' => 'We confirm every detail',
                    'fr' => 'Nous confirmons chaque détail',
                    'de' => 'Wir bestätigen jedes Detail',
                    'ru' => 'Мы подтверждаем каждую деталь',
                    'zh' => '我们确认每个细节',
                ],
                'description' => [
                    'en' => 'We plan your journey and confirm everything with you.',
                    'fr' => 'Nous planifions votre voyage et confirmons tout avec vous.',
                    'de' => 'Wir planen Ihre Reise und stimmen alles mit Ihnen ab.',
                    'ru' => 'Мы планируем ваше путешествие и все согласовываем с вами.',
                    'zh' => '我们为您规划旅程，并与您确认全部安排。',
                ],
            ],
            [
                'icon' => null,
                'title' => [
                    'en' => 'Pay at the start',
                    'fr' => 'Payer au début',
                    'de' => 'Bezahlen Sie am Anfang',
                    'ru' => 'Оплата в начале',
                    'zh' => '行程开始时付款',
                ],
                'description' => [
                    'en' => 'You pay securely at the start of your trip. No online payment.',
                    'fr' => 'Vous payez en toute sécurité au début de votre voyage. Pas de paiement en ligne.',
                    'de' => 'Sie bezahlen sicher zu Beginn Ihrer Reise. Keine Online-Zahlung.',
                    'ru' => 'Вы безопасно платите в начале поездки. Никакой онлайн-оплаты.',
                    'zh' => '您在行程开始时安全付款，无需在线支付。',
                ],
            ],
        ],
        'destinations' => [
            [
                'icon' => 'pin',
                'title' => [
                    'en' => 'Cairo',
                    'fr' => 'Le Caire',
                    'de' => 'Kairo',
                    'ru' => 'Каир',
                    'zh' => '开罗',
                ],
                'description' => [
                    'en' => "Timeless heritage\nand vibrant life.",
                    'fr' => "Un patrimoine intemporel\net une vie vibrante.",
                    'de' => "Zeitloses Erbe\nund pulsierendes Leben.",
                    'ru' => "Вневременное наследие\nи яркая жизнь.",
                    'zh' => "悠久的历史遗产\n与鲜活的城市生活。",
                ],
            ],
            [
                'icon' => 'pin',
                'title' => [
                    'en' => 'Luxor',
                    'fr' => 'Louxor',
                    'de' => 'Luxor',
                    'ru' => 'Луксор',
                    'zh' => '卢克索',
                ],
                'description' => [
                    'en' => "Pharaohs, temples and\niconic river landscapes.",
                    'fr' => "Pharaons, temples et\npaysages fluviaux emblématiques.",
                    'de' => "Pharaonen, Tempel und\nikonische Flusslandschaften.",
                    'ru' => "Фараоны, храмы и\nкультовые речные пейзажи.",
                    'zh' => "法老、神庙\n与标志性的河畔风光。",
                ],
            ],
            [
                'icon' => 'pin',
                'title' => [
                    'en' => 'Aswan',
                    'fr' => 'Assouan',
                    'de' => 'Assuan',
                    'ru' => 'Асуан',
                    'zh' => '阿斯旺',
                ],
                'description' => [
                    'en' => "Serene river life and\nNubian culture.",
                    'fr' => "Une vie fluviale sereine et\nCulture nubienne.",
                    'de' => "Ruhiges Leben am Fluss und\nNubische Kultur.",
                    'ru' => "Безмятежная речная жизнь и\nНубийская культура.",
                    'zh' => "宁静的河畔生活\n与努比亚文化。",
                ],
            ],
            [
                'icon' => 'pin',
                'title' => [
                    'en' => 'The Nile',
                    'fr' => 'Le Nil',
                    'de' => 'Der Nil',
                    'ru' => 'Нил',
                    'zh' => '尼罗河',
                ],
                'description' => [
                    'en' => "Sail, relax and let the\nriver set the rhythm.",
                    'fr' => "Naviguez, détendez-vous et laissez le\nla rivière donne le rythme.",
                    'de' => "Segeln, entspannen und die Seele baumeln lassen\nDer Fluss gab den Rhythmus vor.",
                    'ru' => "Плывите, расслабьтесь и позвольте\nрека задавала ритм.",
                    'zh' => "扬帆、放松，\n让河流决定节奏。",
                ],
            ],
            [
                'icon' => 'pin',
                'title' => [
                    'en' => 'Abu Simbel',
                    'fr' => 'Abou Simbel',
                    'de' => 'Abu Simbel',
                    'ru' => 'Абу-Симбел',
                    'zh' => '阿布辛贝',
                ],
                'description' => [
                    'en' => "An unforgettable journey\ninto ancient history.",
                    'fr' => "Un voyage inoubliable\ndans l\'histoire ancienne.",
                    'de' => "Eine unvergessliche Reise\nin die antike Geschichte.",
                    'ru' => "Незабываемое путешествие\nв древнюю историю.",
                    'zh' => "一段难忘的旅程，\n走进远古历史。",
                ],
            ],
        ],
        'values' => [
            [
                'icon' => 'leaf',
                'title' => [
                    'en' => 'Respect culture',
                    'fr' => 'Respecter la culture',
                    'de' => 'Respektieren Sie die Kultur',
                    'ru' => 'Уважайте культуру',
                    'zh' => '尊重文化',
                ],
                'description' => [
                    'en' => 'We promote respectful travel and meaningful connections.',
                    'fr' => 'Nous favorisons les voyages respectueux et les relations significatives.',
                    'de' => 'Wir fördern respektvolles Reisen und sinnvolle Verbindungen.',
                    'ru' => 'Мы пропагандируем уважительные путешествия и значимые связи.',
                    'zh' => '我们提倡尊重当地的旅行方式与有意义的交流。',
                ],
            ],
            [
                'icon' => 'community',
                'title' => [
                    'en' => 'Support local',
                    'fr' => 'Soutenir localement',
                    'de' => 'Unterstützen Sie vor Ort',
                    'ru' => 'Поддержка местных',
                    'zh' => '支持本地',
                ],
                'description' => [
                    'en' => 'We work with local partners and support local livelihoods.',
                    'fr' => 'Nous travaillons avec des partenaires locaux et soutenons les moyens de subsistance locaux.',
                    'de' => 'Wir arbeiten mit lokalen Partnern zusammen und unterstützen die Lebensgrundlagen vor Ort.',
                    'ru' => 'Мы работаем с местными партнерами и поддерживаем местные средства к существованию.',
                    'zh' => '我们与本地伙伴合作，支持当地人的生计。',
                ],
            ],
            [
                'icon' => 'protect',
                'title' => [
                    'en' => 'Protect places',
                    'fr' => 'Protéger les lieux',
                    'de' => 'Orte schützen',
                    'ru' => 'Берегите места',
                    'zh' => '守护地方',
                ],
                'description' => [
                    'en' => 'We encourage responsible choices that care for nature and heritage.',
                    'fr' => 'Nous encourageons des choix responsables respectueux de la nature et du patrimoine.',
                    'de' => 'Wir fördern verantwortungsvolle Entscheidungen, die die Natur und das Erbe schützen.',
                    'ru' => 'Мы поощряем ответственный выбор, который заботится о природе и наследии.',
                    'zh' => '我们鼓励负责任的选择，呵护自然与文化遗产。',
                ],
            ],
            [
                'icon' => 'heart',
                'title' => [
                    'en' => 'Travel mindfully',
                    'fr' => 'Voyagez en pleine conscience',
                    'de' => 'Reisen Sie achtsam',
                    'ru' => 'Путешествуйте осознанно',
                    'zh' => '用心旅行',
                ],
                'description' => [
                    'en' => 'We believe small choices create a better experience for everyone.',
                    'fr' => 'Nous pensons que les petits choix créent une meilleure expérience pour chacun.',
                    'de' => 'Wir glauben, dass kleine Entscheidungen ein besseres Erlebnis für alle schaffen.',
                    'ru' => 'Мы считаем, что небольшой выбор создает лучший опыт для всех.',
                    'zh' => '我们相信，小小的选择能为每个人带来更好的体验。',
                ],
            ],
        ],
    ],
    'meta' => [
        'meta_title' => [
            'en' => 'About TheVTravel | Egypt, planned with local care',
            'fr' => 'À propos de TheVTravel | L’Égypte, organisée avec une attention locale',
            'de' => 'Über TheVTravel | Ägypten, mit lokaler Sorgfalt geplant',
            'ru' => 'О TheVTravel | Египет: путешествия с заботой местных экспертов',
            'zh' => '关于 TheVTravel | 埃及之旅，由本地团队用心规划',
        ],
        'meta_description' => [
            'en' => 'Private journeys and transfers across Egypt, planned by a local team that confirms every detail before you travel. No online payment, no deposit.',
            'fr' => 'Voyages et transferts privés à travers l’Égypte, planifiés par une équipe locale qui confirme chaque détail avant votre départ. Aucun paiement en ligne, aucun acompte.',
            'de' => 'Private Reisen und Transfers in ganz Ägypten, geplant von einem lokalen Team, das jedes Detail vor Ihrer Reise bestätigt. Keine Online-Zahlung, keine Anzahlung.',
            'ru' => 'Частные поездки и трансферы по Египту, спланированные местной командой, которая подтверждает каждую деталь перед поездкой. Без онлайн-оплаты и без депозита.',
            'zh' => '遍及埃及的私人旅程与接送服务，由本地团队规划，并在出行前确认每个细节。无需在线支付，无需押金。',
        ],
        'public_path' => [
            'en' => '/about',
        ],
    ],
];
