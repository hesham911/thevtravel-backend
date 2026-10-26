<?php

/**
 * The Contact page's copy, transcribed from the implemented frontend
 * (vtravel-design/pages/contact.vue), in the five public content languages.
 *
 * The French, German and Russian wording is the frontend's own translation
 * table; Simplified Chinese is new. The contact form's field labels are
 * deliberately absent — they are interface text the frontend translates
 * itself, and form submission is not part of this content model.
 *
 * A method or path card's `subtitle` is the label of its link ("Open
 * WhatsApp", the address itself); its `link` is the target, left null on the
 * WhatsApp card so the shared WhatsApp setting is the one place that holds
 * the number.
 */

return [
    'sections' => [
        'hero' => [
            'subtitle' => [
                'en' => 'We\'re here for you',
                'fr' => 'Nous sommes là pour vous',
                'de' => 'Wir sind für Sie da',
                'ru' => 'Мы здесь для тебя',
                'zh' => '我们随时为您服务',
            ],
            'title' => [
                'en' => 'Let’s plan the journey together.',
                'fr' => 'Planifions votre voyage ensemble.',
                'de' => 'Planen wir Ihre Reise gemeinsam.',
                'ru' => 'Давайте спланируем путешествие вместе.',
                'zh' => '让我们一起规划这段旅程。',
            ],
            'body' => [
                'en' => "Have a question or ready to plan your trip?\nReach out anytime—real people, real replies.",
                'fr' => "Vous avez une question ou êtes prêt à planifier votre voyage ?\nContactez-nous à tout moment : de vraies personnes, de vraies réponses.",
                'de' => "Haben Sie eine Frage oder möchten Sie Ihre Reise planen?\nKontaktieren Sie uns jederzeit – echte Menschen, echte Antworten.",
                'ru' => "Есть вопросы или готовы спланировать поездку?\nОбращайтесь в любое время — реальные люди, реальные ответы.",
                'zh' => "有疑问，或已准备规划行程？\n随时联系我们——真人回复，真诚沟通。",
            ],
            'reply_note' => [
                'en' => 'We reply by message, every day.',
                'fr' => 'Nous répondons par message, tous les jours.',
                'de' => 'Wir antworten jeden Tag per Nachricht.',
                'ru' => 'Мы отвечаем сообщениями каждый день.',
                'zh' => '我们每天都会回复消息。',
            ],
            'image_alt' => [
                'en' => 'A felucca sailing on the Nile at sunset',
                'fr' => 'Une felouque naviguant sur le Nil au coucher du soleil',
                'de' => 'Eine Feluke segelt bei Sonnenuntergang auf dem Nil',
                'ru' => 'Фелюга, плывущая по Нилу на закате',
                'zh' => '夕阳下，一艘费卢卡帆船在尼罗河上航行',
            ],
        ],
        'methods' => [
            'subtitle' => [
                'en' => 'Get in touch',
                'fr' => 'Contactez-nous',
                'de' => 'Nehmen Sie Kontakt auf',
                'ru' => 'Свяжитесь с нами',
                'zh' => '联系我们',
            ],
            'body' => [
                'en' => "Share your ideas and we’ll take care of the rest,\nwith clear replies and local insight.",
                'fr' => "Partagez vos idées et nous nous occuperons du reste,\navec des réponses claires et un aperçu local.",
                'de' => "Teilen Sie Ihre Ideen mit und wir kümmern uns um den Rest,\nmit klaren Antworten und lokalem Einblick.",
                'ru' => "Поделитесь своими идеями, а мы позаботимся обо всем остальном,\nс четкими ответами и местным пониманием.",
                'zh' => "告诉我们您的想法，其余的交给我们，\n我们会给出清晰的回复与本地见解。",
            ],
        ],
        'form' => [
            'subtitle' => [
                'en' => 'Send us a message',
                'fr' => 'Envoyez-nous un message',
                'de' => 'Senden Sie uns eine Nachricht',
                'ru' => 'Отправьте нам сообщение',
                'zh' => '给我们留言',
            ],
            'body' => [
                'en' => 'We reply by message, every day.',
                'fr' => 'Nous répondons par message, tous les jours.',
                'de' => 'Wir antworten jeden Tag per Nachricht.',
                'ru' => 'Мы отвечаем сообщениями каждый день.',
                'zh' => '我们每天都会回复消息。',
            ],
        ],
        'paths' => [
            'subtitle' => [
                'en' => 'Choose the right path',
                'fr' => 'Choisissez le bon chemin',
                'de' => 'Wählen Sie den richtigen Weg',
                'ru' => 'Выберите правильный путь',
                'zh' => '选择合适的方式',
            ],
            'title' => [
                'en' => 'What can we help you with?',
                'fr' => 'En quoi pouvons-nous vous aider ?',
                'de' => 'Wobei können wir Ihnen helfen?',
                'ru' => 'Чем мы можем вам помочь?',
                'zh' => '我们能为您做些什么？',
            ],
        ],
        'service_area' => [
            'subtitle' => [
                'en' => 'Where we help',
                'fr' => 'Où nous aidons',
                'de' => 'Wo wir helfen',
                'ru' => 'Где мы помогаем',
                'zh' => '我们的服务范围',
            ],
            'title' => [
                'en' => 'Our service area',
                'fr' => 'Notre zone de service',
                'de' => 'Unser Servicebereich',
                'ru' => 'Наша зона обслуживания',
                'zh' => '我们的服务区域',
            ],
            'body' => [
                'en' => 'We create private journeys and transfers across Egypt.',
                'fr' => 'Nous créons des voyages et des transferts privés à travers l\'Égypte.',
                'de' => 'Wir organisieren private Reisen und Transfers in ganz Ägypten.',
                'ru' => 'Мы создаем частные путешествия и трансферы по Египту.',
                'zh' => '我们在埃及各地提供私人旅程与接送服务。',
            ],
            'sub_body' => [
                'en' => "From Cairo and the Nile Valley to Luxor, Aswan,\nthe Red Sea and beyond.",
                'fr' => "Du Caire et de la vallée du Nil à Louxor, Assouan,\nla mer Rouge et au-delà.",
                'de' => "Von Kairo und dem Niltal bis Luxor, Assuan,\ndas Rote Meer und darüber hinaus.",
                'ru' => "От Каира и долины Нила до Луксора, Асуана,\nКрасное море и за его пределами.",
                'zh' => "从开罗与尼罗河谷，到卢克索、阿斯旺、\n红海乃至更远的地方。",
            ],
            'cta_text' => [
                'en' => 'Explore journeys',
                'fr' => 'Découvrir les voyages',
                'de' => 'Reisen entdecken',
                'ru' => 'Открыть путешествия',
                'zh' => '探索旅程',
            ],
            'cta_url' => '/journeys',
        ],
        'faq' => [
            'subtitle' => [
                'en' => 'Contact FAQ',
                'fr' => 'FAQ Contactez-nous',
                'de' => 'Kontakt-FAQ',
                'ru' => 'Контакты Часто задаваемые вопросы',
                'zh' => '联系常见问题',
            ],
            'title' => [
                'en' => 'Common questions',
                'fr' => 'Questions courantes',
                'de' => 'Häufige Fragen',
                'ru' => 'Общие вопросы',
                'zh' => '常见问题',
            ],
        ],
        'cta' => [
            'title' => [
                'en' => 'Ready to plan your Egypt journey?',
                'fr' => 'Prêt à organiser votre voyage en Égypte ?',
                'de' => 'Bereit, Ihre Ägyptenreise zu planen?',
                'ru' => 'Готовы спланировать путешествие по Египту?',
                'zh' => '准备好规划您的埃及之旅了吗？',
            ],
            'body' => [
                'en' => 'Share your ideas and we\'ll create a journey that feels just right.',
                'fr' => 'Partagez vos idées et nous créerons un voyage qui vous ressemble.',
                'de' => 'Teilen Sie Ihre Ideen mit uns, und wir gestalten eine Reise, die zu Ihnen passt.',
                'ru' => 'Поделитесь идеями, и мы создадим путешествие, которое вам подходит.',
                'zh' => '告诉我们您的想法，我们将为您打造恰到好处的旅程。',
            ],
            'cta_text' => [
                'en' => 'Send your request',
                'fr' => 'Envoyez votre demande',
                'de' => 'Senden Sie Ihre Anfrage',
                'ru' => 'Отправить запрос',
                'zh' => '提交您的需求',
            ],
            'image_alt' => [
                'en' => 'A felucca sailing the Nile at sunset',
                'fr' => 'Une felouque naviguant sur le Nil au coucher du soleil',
                'de' => 'Eine Feluke segelt bei Sonnenuntergang auf dem Nil',
                'ru' => 'Фелюга, плывущая по Нилу на закате',
                'zh' => '夕阳下，一艘费卢卡帆船航行在尼罗河上',
            ],
            'cta_url' => '#contact-form',
        ],
    ],
    'items' => [
        'methods' => [
            [
                'icon' => 'whatsapp',
                'link' => null,
                'title' => [
                    'en' => 'Message us on WhatsApp',
                    'fr' => 'Envoyez-nous un message sur WhatsApp',
                    'de' => 'Schreiben Sie uns eine Nachricht auf WhatsApp',
                    'ru' => 'Напишите нам в WhatsApp',
                    'zh' => '通过 WhatsApp 联系我们',
                ],
                'description' => [
                    'en' => "Our preferred way to connect.\nQuick, simple and personal.",
                    'fr' => "Notre moyen préféré de nous connecter.\nRapide, simple et personnel.",
                    'de' => "Unsere bevorzugte Art der Verbindung.\nSchnell, einfach und persönlich.",
                    'ru' => "Наш предпочтительный способ подключения.\nБыстро, просто и индивидуально.",
                    'zh' => "这是我们首选的联系方式。\n快捷、简单且贴心。",
                ],
                'subtitle' => [
                    'en' => 'Open WhatsApp',
                    'fr' => 'Ouvrez WhatsApp',
                    'de' => 'Öffnen Sie WhatsApp',
                    'ru' => 'Открыть WhatsApp',
                    'zh' => '打开 WhatsApp',
                ],
            ],
            [
                'icon' => 'mail',
                'link' => 'mailto:hello@thevtravel.com',
                'title' => [
                    'en' => 'Email us',
                    'fr' => 'Envoyez-nous un courriel',
                    'de' => 'Schicken Sie uns eine E-Mail',
                    'ru' => 'Напишите нам',
                    'zh' => '发送邮件',
                ],
                'description' => [
                    'en' => "Send us your questions or ideas.\nWe\'ll get back to you soon.",
                    'fr' => "Envoyez-nous vos questions ou idées.\nNous vous répondrons bientôt.",
                    'de' => "Senden Sie uns Ihre Fragen oder Ideen.\nWir werden uns bald bei Ihnen melden.",
                    'ru' => "Присылайте нам свои вопросы или идеи.\nМы скоро свяжемся с вами.",
                    'zh' => "把您的疑问或想法发给我们。\n我们会尽快回复您。",
                ],
                'subtitle' => [
                    'en' => 'hello@thevtravel.com',
                ],
            ],
            [
                'icon' => 'headset',
                'link' => 'mailto:support@thevtravel.com',
                'title' => [
                    'en' => 'Booking support',
                    'fr' => 'Assistance à la réservation',
                    'de' => 'Buchungsunterstützung',
                    'ru' => 'Поддержка бронирования',
                    'zh' => '预订支持',
                ],
                'description' => [
                    'en' => "Need help with an existing booking?\nWe\'re here to help.",
                    'fr' => "Besoin d\'aide avec une réservation existante ?\nNous sommes là pour vous aider.",
                    'de' => "Benötigen Sie Hilfe bei einer bestehenden Buchung?\nWir sind hier, um zu helfen.",
                    'ru' => "Нужна помощь с существующим бронированием?\nМы здесь, чтобы помочь.",
                    'zh' => "已有预订需要协助？\n我们随时为您提供帮助。",
                ],
                'subtitle' => [
                    'en' => 'support@thevtravel.com',
                ],
            ],
        ],
        'paths' => [
            [
                'icon' => 'compass',
                'link' => '#contact-form',
                'title' => [
                    'en' => 'Journey request',
                    'fr' => 'Demande de trajet',
                    'de' => 'Reiseanfrage',
                    'ru' => 'Запрос на поездку',
                    'zh' => '旅程咨询',
                ],
                'description' => [
                    'en' => 'Planning a private journey, day tour or custom itinerary.',
                    'fr' => 'Planification d\'un voyage privé, d\'une excursion d\'une journée ou d\'un itinéraire personnalisé.',
                    'de' => 'Planen Sie eine private Reise, eine Tagestour oder eine individuelle Reiseroute.',
                    'ru' => 'Планирование частного путешествия, однодневного тура или индивидуального маршрута.',
                    'zh' => '规划私人旅程、一日游或定制行程。',
                ],
                'subtitle' => [
                    'en' => 'Send your request',
                    'fr' => 'Envoyez votre demande',
                    'de' => 'Senden Sie Ihre Anfrage',
                    'ru' => 'Отправить запрос',
                    'zh' => '提交您的需求',
                ],
            ],
            [
                'icon' => 'car',
                'link' => '#contact-form',
                'title' => [
                    'en' => 'Transfer request',
                    'fr' => 'Demande de transfert',
                    'de' => 'Transferanfrage',
                    'ru' => 'Запрос на трансфер',
                    'zh' => '接送需求',
                ],
                'description' => [
                    'en' => 'Airport transfers, city to city or private car with driver.',
                    'fr' => 'Transferts aéroport, ville à ville ou voiture privée avec chauffeur.',
                    'de' => 'Flughafentransfers, Stadt-zu-Stadt-Transfers oder Privatwagen mit Fahrer.',
                    'ru' => 'Трансфер из аэропорта, из города в город или на личном автомобиле с водителем.',
                    'zh' => '机场接送、城市之间，或配司机的专车。',
                ],
                'subtitle' => [
                    'en' => 'Request a transfer',
                    'fr' => 'Demander un transfert',
                    'de' => 'Transfer anfragen',
                    'ru' => 'Запросить трансфер',
                    'zh' => '预约接送',
                ],
            ],
            [
                'icon' => 'ticket',
                'link' => 'mailto:support@thevtravel.com',
                'title' => [
                    'en' => 'Existing booking help',
                    'fr' => 'Aide à la réservation existante',
                    'de' => 'Bestehende Buchungshilfe',
                    'ru' => 'Существующая справка по бронированию',
                    'zh' => '已有预订的协助',
                ],
                'description' => [
                    'en' => 'Changes, questions or support with your current booking.',
                    'fr' => 'Modifications, questions ou assistance concernant votre réservation actuelle.',
                    'de' => 'Änderungen, Fragen oder Unterstützung bei Ihrer aktuellen Buchung.',
                    'ru' => 'Изменения, вопросы или поддержка по вашему текущему бронированию.',
                    'zh' => '现有预订的变更、疑问或支持。',
                ],
                'subtitle' => [
                    'en' => 'Get support',
                    'fr' => 'Obtenir de l\'aide',
                    'de' => 'Holen Sie sich Unterstützung',
                    'ru' => 'Получить поддержку',
                    'zh' => '获取支持',
                ],
            ],
        ],
        'faq' => [
            [
                'icon' => null,
                'link' => null,
                'title' => [
                    'en' => 'How do I get a reply?',
                    'fr' => 'Comment puis-je obtenir une réponse ?',
                    'de' => 'Wie erhalte ich eine Antwort?',
                    'ru' => 'Как мне получить ответ?',
                    'zh' => '我多久能收到回复？',
                ],
                'description' => [
                    'en' => 'Send the form or email us. A real member of the team will reply personally.',
                    'fr' => 'Envoyez le formulaire ou envoyez-nous un courriel. Un vrai membre de l’équipe vous répondra personnellement.',
                    'de' => 'Senden Sie das Formular oder senden Sie uns eine E-Mail. Ein echtes Mitglied des Teams wird Ihnen persönlich antworten.',
                    'ru' => 'Отправьте форму или напишите нам. Настоящий член команды ответит лично.',
                    'zh' => '提交表单或给我们发邮件，团队中的真人会亲自回复您。',
                ],
            ],
            [
                'icon' => null,
                'link' => null,
                'title' => [
                    'en' => 'Can you help me plan a custom itinerary?',
                    'fr' => 'Pouvez-vous m\'aider à planifier un itinéraire personnalisé ?',
                    'de' => 'Können Sie mir bei der Planung einer individuellen Reiseroute helfen?',
                    'ru' => 'Можете ли вы помочь мне спланировать индивидуальный маршрут?',
                    'zh' => '你们能帮我规划定制行程吗？',
                ],
                'description' => [
                    'en' => 'Yes. Tell us your dates, interests and preferred pace and we’ll help shape the right private journey.',
                    'fr' => 'Oui. Dites-nous vos dates, vos intérêts et votre rythme préféré et nous vous aiderons à façonner le bon voyage privé.',
                    'de' => 'Ja. Teilen Sie uns Ihre Daten, Interessen und Ihr bevorzugtes Tempo mit und wir helfen Ihnen, die richtige private Reise zu gestalten.',
                    'ru' => 'Да. Сообщите нам ваши даты, интересы и предпочтительный темп, и мы поможем сформировать правильное частное путешествие.',
                    'zh' => '可以。告诉我们您的日期、兴趣与理想节奏，我们会帮您打造合适的私人旅程。',
                ],
            ],
            [
                'icon' => null,
                'link' => null,
                'title' => [
                    'en' => 'Can you arrange airport transfers?',
                    'fr' => 'Pouvez-vous organiser des transferts aéroport ?',
                    'de' => 'Können Sie Flughafentransfers arrangieren?',
                    'ru' => 'Можете ли вы организовать трансфер из аэропорта?',
                    'zh' => '你们可以安排机场接送吗？',
                ],
                'description' => [
                    'en' => 'Yes. We can arrange private airport and city-to-city transfers.',
                    'fr' => 'Oui. Nous pouvons organiser des transferts privés d’aéroport et de ville à ville.',
                    'de' => 'Ja. Wir können private Flughafen- und Stadt-zu-Stadt-Transfers arrangieren.',
                    'ru' => 'Да. Мы можем организовать частный трансфер из аэропорта и города в город.',
                    'zh' => '可以。我们能安排私人机场接送与城市之间的接送。',
                ],
            ],
            [
                'icon' => null,
                'link' => null,
                'title' => [
                    'en' => 'Do you support existing bookings?',
                    'fr' => 'Soutenez-vous les réservations existantes ?',
                    'de' => 'Unterstützen Sie bestehende Buchungen?',
                    'ru' => 'Поддерживаете ли вы существующие бронирования?',
                    'zh' => '你们为已有预订提供支持吗？',
                ],
                'description' => [
                    'en' => 'Yes. Email support@thevtravel.com with your booking details and the change or question.',
                    'fr' => 'Oui. Envoyez un e-mail à support@thevtravel.com avec les détails de votre réservation et le changement ou la question.',
                    'de' => 'Ja. Senden Sie eine E-Mail an support@thevtravel.com mit Ihren Buchungsdaten und der Änderung oder Frage.',
                    'ru' => 'Да. Отправьте электронное письмо по адресу support@thevtravel.com, указав данные вашего бронирования, а также изменение или вопрос.',
                    'zh' => '是的。请将您的预订信息以及变更或疑问发送至 support@thevtravel.com。',
                ],
            ],
            [
                'icon' => null,
                'link' => null,
                'title' => [
                    'en' => 'Is online payment available?',
                    'fr' => 'Le paiement en ligne est-il disponible ?',
                    'de' => 'Ist eine Online-Zahlung möglich?',
                    'ru' => 'Возможна ли онлайн оплата?',
                    'zh' => '可以在线支付吗？',
                ],
                'description' => [
                    'en' => 'No. Payment details are confirmed personally after your request has been reviewed.',
                    'fr' => 'Non. Les détails du paiement sont confirmés personnellement après examen de votre demande.',
                    'de' => 'Nein. Die Zahlungsdetails werden nach Prüfung Ihrer Anfrage persönlich bestätigt.',
                    'ru' => 'Нет. Платежные реквизиты подтверждаются лично после рассмотрения вашего запроса.',
                    'zh' => '不可以。我们会在审核您的需求后，与您单独确认付款方式。',
                ],
            ],
        ],
    ],
    'meta' => [
        'meta_title' => [
            'en' => 'Contact Us | TheVTravel',
            'fr' => 'Nous contacter | TheVTravel',
            'de' => 'Kontakt | TheVTravel',
            'ru' => 'Связаться с нами | TheVTravel',
            'zh' => '联系我们 | TheVTravel',
        ],
        'meta_description' => [
            'en' => 'Plan your Egypt journey with a local team. Message us on WhatsApp or by email — real people, real replies, every day.',
            'fr' => 'Planifiez votre voyage en Égypte avec une équipe locale. Écrivez-nous sur WhatsApp ou par e-mail : de vraies personnes, de vraies réponses, chaque jour.',
            'de' => 'Planen Sie Ihre Ägypten-Reise mit einem lokalen Team. Schreiben Sie uns per WhatsApp oder E-Mail – echte Menschen, echte Antworten, jeden Tag.',
            'ru' => 'Спланируйте поездку по Египту с местной командой. Напишите нам в WhatsApp или по электронной почте — реальные люди отвечают каждый день.',
            'zh' => '与本地团队一起规划您的埃及之旅。通过 WhatsApp 或邮件联系我们——每天都有真人回复。',
        ],
        'public_path' => [
            'en' => '/contact',
        ],
    ],
];
