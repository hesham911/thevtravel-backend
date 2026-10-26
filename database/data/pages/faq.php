<?php

/**
 * The FAQ page's copy and the published question catalogue, transcribed from
 * the implemented frontend (vtravel-design/pages/faq.vue), in the five
 * public content languages.
 *
 * The French, German and Russian wording is the frontend's own translation
 * table; Simplified Chinese is new.
 *
 * `categories` and `faqs` are FaqCategory and Faq records — the modules the
 * dashboard already has — not page content. A question may belong to several
 * categories, which is what the page's filter chips match on. The page's own
 * "All Questions" chip is not a category: it is the unfiltered state, and the
 * frontend owns its label.
 */

return [
    'sections' => [
        'hero' => [
            'title' => [
                'en' => 'Frequently Asked Questions',
                'fr' => 'Questions fréquentes',
                'de' => 'Häufig gestellte Fragen',
                'ru' => 'Часто задаваемые вопросы',
                'zh' => '常见问题',
            ],
            'body' => [
                'en' => "Find answers to the most common questions\nabout booking your private journey with us.",
                'fr' => "Trouvez les réponses aux questions les plus courantes\nsur la réservation de votre voyage privé avec nous.",
                'de' => "Finden Sie Antworten auf die häufigsten Fragen\nInformationen zur Buchung Ihrer Privatreise bei uns.",
                'ru' => "Найдите ответы на самые распространенные вопросы\nо бронировании вашего частного путешествия у нас.",
                'zh' => "在这里找到最常见问题的答案，\n了解如何向我们预订私人旅程。",
            ],
            'image_alt' => [
                'en' => 'A felucca sailing past ancient Egyptian temple columns on the Nile at sunset',
                'fr' => 'Une felouque naviguant devant les colonnes du temple égyptien antique sur le Nil au coucher du soleil',
                'de' => 'Eine Feluke segelt bei Sonnenuntergang an antiken ägyptischen Tempelsäulen auf dem Nil vorbei',
                'ru' => 'Фелюга, проплывающая мимо колонн древнеегипетского храма по Нилу на закате',
                'zh' => '夕阳下，一艘费卢卡帆船驶过尼罗河畔古埃及神庙的石柱',
            ],
        ],
        'help' => [
            'title' => [
                'en' => 'Still have questions?',
                'fr' => 'Vous avez encore des questions ?',
                'de' => 'Sie haben noch Fragen?',
                'ru' => 'Остались вопросы?',
                'zh' => '还有疑问吗？',
            ],
            'body' => [
                'en' => "We’re here to help. Our travel experts\nwill be happy to assist you.",
                'fr' => "Nous sommes là pour vous aider. Nos experts en voyages\nse fera un plaisir de vous aider.",
                'de' => "Wir sind hier, um zu helfen. Unsere Reiseexperten\nhelfen Ihnen gerne weiter.",
                'ru' => "Мы здесь, чтобы помочь. Наши эксперты по путешествиям\nбудем рады помочь вам.",
                'zh' => "我们随时为您提供帮助。我们的旅行顾问\n将很乐意为您服务。",
            ],
            'cta_text' => [
                'en' => 'Chat on WhatsApp',
                'fr' => 'Discutez sur WhatsApp',
                'de' => 'Chatten Sie auf WhatsApp',
                'ru' => 'Чат в WhatsApp',
                'zh' => '通过 WhatsApp 联系我们',
            ],
        ],
    ],
    'categories' => [
        [
            'slug' => 'booking',
            'icon' => 'calendar',
            'name' => [
                'en' => 'Booking & Requests',
                'fr' => 'Réservation et demandes',
                'de' => 'Buchung & Anfragen',
                'ru' => 'Бронирование и запросы',
                'zh' => '预订与咨询',
            ],
        ],
        [
            'slug' => 'payments',
            'icon' => 'card',
            'name' => [
                'en' => 'Payments',
                'fr' => 'Paiements',
                'de' => 'Zahlungen',
                'ru' => 'Платежи',
                'zh' => '付款',
            ],
        ],
        [
            'slug' => 'journeys',
            'icon' => 'map',
            'name' => [
                'en' => 'Journeys',
                'fr' => 'Voyages',
                'de' => 'Reisen',
                'ru' => 'Путешествия',
                'zh' => '旅程',
            ],
        ],
        [
            'slug' => 'transfers',
            'icon' => 'car',
            'name' => [
                'en' => 'Private Transfers',
                'fr' => 'Transferts privés',
                'de' => 'Private Transfers',
                'ru' => 'Частные трансферы',
                'zh' => '私人接送',
            ],
        ],
        [
            'slug' => 'before',
            'icon' => 'suitcase',
            'name' => [
                'en' => 'Before You Go',
                'fr' => 'Avant de partir',
                'de' => 'Bevor Sie gehen',
                'ru' => 'Прежде чем уйти',
                'zh' => '出行前',
            ],
        ],
        [
            'slug' => 'during',
            'icon' => 'camera',
            'name' => [
                'en' => 'During Your Trip',
                'fr' => 'Pendant votre voyage',
                'de' => 'Während Ihrer Reise',
                'ru' => 'Во время вашей поездки',
                'zh' => '行程期间',
            ],
        ],
        [
            'slug' => 'changes',
            'icon' => 'refresh',
            'name' => [
                'en' => 'Changes & Cancellations',
                'fr' => 'Modifications et annulations',
                'de' => 'Änderungen und Stornierungen',
                'ru' => 'Изменения и отмены',
                'zh' => '变更与取消',
            ],
        ],
        [
            'slug' => 'other',
            'icon' => 'dots',
            'name' => [
                'en' => 'Other',
                'fr' => 'Autre',
                'de' => 'Andere',
                'ru' => 'Другое',
                'zh' => '其他',
            ],
        ],
    ],
    'faqs' => [
        [
            'categories' => [
                'booking',
            ],
            'question' => [
                'en' => 'How do I book a private journey?',
                'fr' => 'Comment réserver un voyage privé ?',
                'de' => 'Wie buche ich eine Privatreise?',
                'ru' => 'Как забронировать частное путешествие?',
                'zh' => '我该如何预订私人旅程？',
            ],
            'answer' => [
                'en' => "Simply choose the journey you’re interested in and click “Request this journey”.\nFill in your details, preferred date, number of travelers and any special requests.\nWe’ll contact you within 24 hours to confirm availability and all the details.",
                'fr' => 'Choisissez simplement le voyage qui vous intéresse et cliquez sur « Demander ce voyage ». Remplissez vos coordonnées, la date souhaitée, le nombre de voyageurs et toute demande particulière. Nous vous contacterons dans les 24 heures pour confirmer la disponibilité et tous les détails.',
                'de' => 'Wählen Sie einfach die Reise aus, die Sie interessiert, und klicken Sie auf „Diese Reise anfordern“. Geben Sie Ihre Daten, Ihr Wunschdatum, die Anzahl der Reisenden und etwaige Sonderwünsche ein. Wir werden uns innerhalb von 24 Stunden mit Ihnen in Verbindung setzen, um die Verfügbarkeit und alle Details zu bestätigen.',
                'ru' => 'Просто выберите путешествие, которое вас интересует, и нажмите «Запросить это путешествие». Заполните свои данные, предпочтительную дату, количество путешественников и любые особые пожелания. Мы свяжемся с вами в течение 24 часов, чтобы подтвердить наличие и все детали.',
                'zh' => "只需选择您感兴趣的旅程，并点击「预订此旅程」。\n填写您的联系信息、理想日期、出行人数以及任何特殊要求。\n我们将在 24 小时内与您联系，确认可预订情况与全部细节。",
            ],
            'slug' => 'book-private-journey',
        ],
        [
            'categories' => [
                'booking',
            ],
            'question' => [
                'en' => 'Do you have fixed dates for the journeys?',
                'fr' => 'Avez-vous des dates fixes pour les voyages ?',
                'de' => 'Gibt es feste Termine für die Reisen?',
                'ru' => 'Есть ли у вас фиксированные даты поездок?',
                'zh' => '旅程有固定的出发日期吗？',
            ],
            'answer' => [
                'en' => 'Our private journeys are planned around your preferred dates, subject to availability. Send your request and our team will confirm the details with you.',
                'fr' => 'Nos voyages privés sont planifiés autour de vos dates préférées, sous réserve de disponibilité. Envoyez votre demande et notre équipe confirmera les détails avec vous.',
                'de' => 'Unsere Privatreisen werden je nach Verfügbarkeit zu Ihrem Wunschtermin geplant. Senden Sie Ihre Anfrage und unser Team wird die Details mit Ihnen bestätigen.',
                'ru' => 'Наши частные поездки планируются на выбранные вами даты при наличии свободных мест. Отправьте запрос, и наша команда согласует с вами детали.',
                'zh' => '我们的私人旅程会围绕您理想的日期安排，具体视可预订情况而定。请提交需求，我们的团队会与您确认细节。',
            ],
            'slug' => 'fixed-dates',
        ],
        [
            'categories' => [
                'payments',
            ],
            'question' => [
                'en' => 'How and when do I pay?',
                'fr' => 'Comment et quand dois-je payer ?',
                'de' => 'Wie und wann bezahle ich?',
                'ru' => 'Как и когда я плачу?',
                'zh' => '我该如何以及何时付款？',
            ],
            'answer' => [
                'en' => 'Payment details are confirmed with you personally once your journey and availability have been agreed.',
                'fr' => 'Les détails du paiement sont confirmés personnellement avec vous une fois que votre voyage et votre disponibilité ont été convenus.',
                'de' => 'Die Zahlungsdetails werden nach der Vereinbarung Ihrer Anreise und Verfügbarkeit persönlich mit Ihnen bestätigt.',
                'ru' => 'Платежные реквизиты подтверждаются лично вами после согласования поездки и наличия мест.',
                'zh' => '在旅程与可预订情况确认后，我们会与您单独确认付款方式。',
            ],
            'slug' => 'how-pay',
        ],
        [
            'categories' => [
                'payments',
            ],
            'question' => [
                'en' => 'Is there an online payment or deposit?',
                'fr' => 'Y a-t-il un paiement ou un dépôt en ligne ?',
                'de' => 'Gibt es eine Online-Zahlung oder Anzahlung?',
                'ru' => 'Есть ли онлайн-платеж или депозит?',
                'zh' => '需要在线支付或支付押金吗？',
            ],
            'answer' => [
                'en' => 'No online payment or deposit is required. A member of our team will confirm the arrangements with you.',
                'fr' => 'Aucun paiement ou dépôt en ligne n\'est requis. Un membre de notre équipe confirmera les modalités avec vous.',
                'de' => 'Es ist keine Online-Zahlung oder Anzahlung erforderlich. Ein Mitglied unseres Teams wird die Vereinbarungen mit Ihnen bestätigen.',
                'ru' => 'Никаких онлайн-платежей или депозитов не требуется. Член нашей команды подтвердит с вами договоренности.',
                'zh' => '无需在线支付，也无需押金。我们的团队成员会与您确认具体安排。',
            ],
            'slug' => 'deposit',
        ],
        [
            'categories' => [
                'journeys',
            ],
            'question' => [
                'en' => 'Can I customize my itinerary?',
                'fr' => 'Puis-je personnaliser mon itinéraire ?',
                'de' => 'Kann ich meine Reiseroute anpassen?',
                'ru' => 'Могу ли я настроить свой маршрут?',
                'zh' => '我可以定制行程吗？',
            ],
            'answer' => [
                'en' => 'Yes. Share your interests, pace and priorities in your request so the journey can be shaped around you.',
                'fr' => 'Oui. Partagez vos intérêts, votre rythme et vos priorités dans votre demande afin que le voyage puisse être façonné autour de vous.',
                'de' => 'Ja. Teilen Sie in Ihrer Anfrage Ihre Interessen, Ihr Tempo und Ihre Prioritäten mit, damit die Reise nach Ihren Wünschen gestaltet werden kann.',
                'ru' => 'Да. Поделитесь своими интересами, темпом и приоритетами в своем запросе, чтобы путешествие могло быть сформировано вокруг вас.',
                'zh' => '可以。请在需求中告知您的兴趣、节奏与优先事项，以便我们围绕您来安排旅程。',
            ],
            'slug' => 'customize',
        ],
        [
            'categories' => [
                'journeys',
                'during',
            ],
            'question' => [
                'en' => 'What’s included in the price?',
                'fr' => 'Qu\'est-ce qui est inclus dans le prix ?',
                'de' => 'Was ist im Preis inbegriffen?',
                'ru' => 'Что включено в цену?',
                'zh' => '价格包含哪些内容？',
            ],
            'answer' => [
                'en' => 'Inclusions vary by journey. Your confirmation will clearly set out what is included before you travel.',
                'fr' => 'Les inclusions varient selon le voyage. Votre confirmation indiquera clairement ce qui est inclus avant votre voyage.',
                'de' => 'Die Inklusivleistungen variieren je nach Reise. In Ihrer Bestätigung wird klar dargelegt, was vor Ihrer Reise inbegriffen ist.',
                'ru' => 'Включения варьируются в зависимости от поездки. Перед поездкой в ​​вашем подтверждении будет четко указано, что включено.',
                'zh' => '不同旅程所含内容各异。出行前，您的确认函会清楚列明包含的项目。',
            ],
            'slug' => 'included',
        ],
        [
            'categories' => [
                'transfers',
            ],
            'question' => [
                'en' => 'Can I book a private transfer only?',
                'fr' => 'Puis-je réserver un transfert privé uniquement ?',
                'de' => 'Kann ich nur einen privaten Transfer buchen?',
                'ru' => 'Могу ли я заказать только частный трансфер?',
                'zh' => '我可以只预订私人接送吗？',
            ],
            'answer' => [
                'en' => 'Yes. Private transfers can be requested independently of a journey.',
                'fr' => 'Oui. Des transferts privés peuvent être demandés indépendamment d\'un trajet.',
                'de' => 'Ja. Privattransfers können unabhängig von einer Reise angefragt werden.',
                'ru' => 'Да. Индивидуальный трансфер можно заказать независимо от поездки.',
                'zh' => '可以。私人接送可以独立于旅程单独预订。',
            ],
            'slug' => 'transfer-only',
        ],
        [
            'categories' => [
                'changes',
            ],
            'question' => [
                'en' => 'What if I need to change or cancel my request?',
                'fr' => 'Que faire si je dois modifier ou annuler ma demande ?',
                'de' => 'Was passiert, wenn ich meine Anfrage ändern oder stornieren muss?',
                'ru' => 'Что делать, если мне нужно изменить или отменить свой запрос?',
                'zh' => '如果我需要变更或取消需求怎么办？',
            ],
            'answer' => [
                'en' => 'Contact our team as soon as your plans change and we’ll help you review the available options.',
                'fr' => 'Contactez notre équipe dès que vos plans changent et nous vous aiderons à examiner les options disponibles.',
                'de' => 'Kontaktieren Sie unser Team, sobald sich Ihre Pläne ändern, und wir helfen Ihnen, die verfügbaren Optionen zu prüfen.',
                'ru' => 'Свяжитесь с нашей командой, как только ваши планы изменятся, и мы поможем вам рассмотреть доступные варианты.',
                'zh' => '计划有变时请尽快联系我们的团队，我们会帮您了解可选方案。',
            ],
            'slug' => 'change-cancel',
        ],
        [
            'categories' => [
                'before',
                'other',
            ],
            'question' => [
                'en' => 'Is travel insurance included?',
                'fr' => 'L\'assurance voyage est-elle incluse ?',
                'de' => 'Ist eine Reiseversicherung inbegriffen?',
                'ru' => 'Включена ли туристическая страховка?',
                'zh' => '价格包含旅行保险吗？',
            ],
            'answer' => [
                'en' => 'Travel insurance is not included. We recommend arranging suitable cover before your trip.',
                'fr' => 'L\'assurance voyage n\'est pas incluse. Nous vous recommandons de souscrire une couverture adaptée avant votre voyage.',
                'de' => 'Eine Reiseversicherung ist nicht inbegriffen. Wir empfehlen Ihnen, vor Ihrer Reise einen geeigneten Versicherungsschutz zu arrangieren.',
                'ru' => 'Туристическая страховка не включена. Мы рекомендуем организовать подходящее страховое покрытие перед поездкой.',
                'zh' => '不包含旅行保险。我们建议您在出行前自行安排合适的保险。',
            ],
            'slug' => 'insurance',
        ],
    ],
    'meta' => [
        'meta_title' => [
            'en' => 'Frequently Asked Questions | TheVTravel',
            'fr' => 'Foire aux questions | TheVTravel',
            'de' => 'Häufig gestellte Fragen | TheVTravel',
            'ru' => 'Часто задаваемые вопросы | TheVTravel',
            'zh' => '常见问题 | TheVTravel',
        ],
        'meta_description' => [
            'en' => 'Answers to the most common questions about booking a private journey in Egypt: dates, payment, transfers, changes and what is included.',
            'fr' => 'Réponses aux questions les plus fréquentes sur la réservation d’un voyage privé en Égypte : dates, paiement, transferts, modifications et prestations incluses.',
            'de' => 'Antworten auf die häufigsten Fragen zur Buchung einer privaten Reise in Ägypten: Termine, Zahlung, Transfers, Änderungen und Leistungen.',
            'ru' => 'Ответы на самые частые вопросы о бронировании частного путешествия по Египту: даты, оплата, трансферы, изменения и что включено.',
            'zh' => '关于预订埃及私人旅程的常见问题解答：日期、付款、接送、变更以及包含的项目。',
        ],
        'public_path' => [
            'en' => '/faq',
        ],
    ],
];
