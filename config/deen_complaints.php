<?php

/**
 * قسم الدين — نظام الشكاوى والبلاغات.
 *
 * كل حاجة هنا قابلة للتعديل من غير لمس الكود: القوالب (والحقول الخاصة بكل قالب)، الحالات، الأولويات، مهلة الرد (SLA)،
 * حدود المرفقات، حدود منع الإساءة، والردود الجاهزة للأدمن.
 *
 * حقل القالب: key (حروف إنجليزي صغيرة/أرقام/_)، type (text | number | textarea | select | url)، required، max، options (للـ select)،
 * label [en, ar]. اللي في context_keys بيتجمّع منه مفتاح السياق عشان نكتشف الشكاوى المتكررة على نفس الآية/الحديث.
 */
return [
    /** الفورم مفتوح للزوار من غير حساب. false = لازم تسجيل دخول (بيرجع 401 للزائر). */
    'allow_guests' => (bool) env('DEEN_COMPLAINTS_GUESTS', true),

    /** ممكن تقفل استقبال شكاوى جديدة مؤقتًا من غير ما تمسح حاجة (بيرجع 503 للفورم الجديد، والمتابعة تفضل شغّالة). */
    'accepting' => (bool) env('DEEN_COMPLAINTS_ACCEPTING', true),

    'statuses' => [
        'new'          => ['Received', 'جديدة'],
        'acknowledged' => ['Acknowledged', 'تم الاستلام'],
        'in_review'    => ['Under review', 'قيد المراجعة'],
        'needs_info'   => ['Needs more info', 'محتاجة توضيح'],
        'resolved'     => ['Resolved', 'تم الحل'],
        'rejected'     => ['Rejected', 'مرفوضة'],
        'duplicate'    => ['Duplicate', 'مكررة'],
    ],

    /** حالات "مقفولة": بتتسجّل resolved_at ومينفعش المشتكي يرد عليها. */
    'closed_statuses' => ['resolved', 'rejected', 'duplicate'],

    'priorities' => [
        'normal' => ['Normal', 'عادية'],
        'urgent' => ['Urgent', 'عاجلة'],
    ],

    /** مهلة أول رد بالساعات حسب الأولوية. بعدها الشكوى بتتعلّم متأخرة (overdue) في لوحة الأدمن. */
    'sla_hours' => ['urgent' => 24, 'normal' => 120],

    'limits' => [
        'title_max'        => 160,
        'description_min'  => 10,
        'description_max'  => 4000,
        'reply_max'        => 3000,
        'links_max'        => 5,
        'files_max'        => 6,           // عدد المرفقات في الشكوى الواحدة (ونفس الحد في كل رد من المشتكي)
        'image_max_kb'     => 6 * 1024,    // 6MB
        'video_max_kb'     => 40 * 1024,   // 40MB
        'file_max_kb'      => 6 * 1024,    // PDF / نص
        'total_max_kb'     => 80 * 1024,   // إجمالي المرفقات في طلب واحد
        'min_fill_seconds' => 4,           // أقل وقت منطقي لتعبئة الفورم (حماية من البوتات)
    ],

    /** MIME مسموح لكل نوع. الامتداد بيتحدد من الـ MIME الفعلي للملف مش من اسمه. */
    'mimes' => [
        'image' => ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'],
        'video' => ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov'],
        'file'  => ['application/pdf' => 'pdf', 'text/plain' => 'txt'],
    ],

    /** منع الإساءة (بصمة IP مشفّرة، مش IP خام). */
    'abuse' => [
        'per_ip_hour'      => 6,    // أقصى شكاوى جديدة من نفس الجهاز/الشبكة في الساعة
        'per_ip_day'       => 20,
        'duplicate_window_minutes' => 30, // نفس النص بالظبط من نفس البصمة في الفترة دي = مرفوض كتكرار
    ],

    /** الردود الجاهزة للأدمن [key => [en, ar]]. بتتحط في صندوق الرد ويقدر يعدّلها قبل الإرسال. */
    'canned_replies' => [
        'thanks'      => ['Thank you for reporting this. We have received it and will review it shortly.', 'جزاك الله خيرًا على التنبيه. استلمنا بلاغك وهنراجعه قريبًا.'],
        'fixed'       => ['Thank you. The issue you reported has been reviewed and corrected.', 'جزاك الله خيرًا. اتراجع الخطأ اللي بلّغت عنه واتصلّح.'],
        'need_source' => ['Could you please share the source or a screenshot showing the issue so we can verify it?', 'ممكن تبعتلنا المصدر أو صورة توضّح المشكلة عشان نتأكد منها؟'],
        'not_error'   => ['We reviewed this carefully and it matches the approved source, so no change was made. Thank you for your care.', 'راجعنا الموضوع كويس وهو مطابق للمصدر المعتمد، فمحصلش تعديل. جزاك الله خيرًا على حرصك.'],
        'duplicate'   => ['This was already reported and is being handled. Thank you for helping.', 'البلاغ ده اتبلّغ عنه قبل كده وبيتم التعامل معاه. شكرًا لمساعدتك.'],
    ],

    /**
     * القوالب الجاهزة. urgent_default = الأولوية المقترحة (المشتكي يقدر يغيّرها). context_keys = حقول بتكوّن مفتاح السياق.
     * icon = اسم أيقونة من مكتبة الأيقونات الحالية في الفرونت.
     */
    'templates' => [
        'quran_text' => [
            'label' => ['Error in a Quran verse', 'خطأ في آية أو تشكيل'],
            'hint'  => ['Wrong word, missing mark, or wrong verse text.', 'كلمة غلط أو تشكيل ناقص أو نص آية مش مظبوط.'],
            'icon' => 'book-open', 'urgent_default' => true, 'context_keys' => ['surah', 'ayah'],
            'fields' => [
                ['key' => 'surah', 'type' => 'number', 'required' => true,  'max' => 3,   'label' => ['Surah number', 'رقم السورة']],
                ['key' => 'ayah',  'type' => 'number', 'required' => true,  'max' => 3,   'label' => ['Ayah number', 'رقم الآية']],
                ['key' => 'wrong_text',   'type' => 'textarea', 'required' => false, 'max' => 600, 'label' => ['What is shown (wrong)', 'المكتوب عندنا (الغلط)']],
                ['key' => 'correct_text', 'type' => 'textarea', 'required' => false, 'max' => 600, 'label' => ['What it should be', 'الصح في رأيك']],
                ['key' => 'source', 'type' => 'text', 'required' => false, 'max' => 200, 'label' => ['Source (mushaf / website)', 'المصدر (مصحف / موقع)']],
            ],
        ],
        'hadith' => [
            'label' => ['Error in a hadith', 'خطأ في حديث'],
            'hint'  => ['Wrong text, narrator, number or grading.', 'نص أو راوي أو رقم أو درجة مش مظبوطة.'],
            'icon' => 'scroll-text', 'urgent_default' => true, 'context_keys' => ['book', 'number'],
            'fields' => [
                ['key' => 'book',   'type' => 'text', 'required' => true,  'max' => 80,  'label' => ['Book / collection', 'الكتاب / المجموعة']],
                ['key' => 'number', 'type' => 'text', 'required' => true,  'max' => 20,  'label' => ['Hadith number', 'رقم الحديث']],
                ['key' => 'problem', 'type' => 'select', 'required' => true, 'options' => ['text' => ['Wrong text', 'نص غلط'], 'grading' => ['Wrong grading', 'درجة غلط'], 'narrator' => ['Wrong narrator', 'راوي غلط'], 'number' => ['Wrong number', 'رقم غلط'], 'other' => ['Other', 'حاجة تانية']], 'label' => ['What is wrong', 'إيه الغلط']],
                ['key' => 'correct_text', 'type' => 'textarea', 'required' => false, 'max' => 800, 'label' => ['What it should be', 'الصح في رأيك']],
                ['key' => 'source', 'type' => 'text', 'required' => false, 'max' => 200, 'label' => ['Source / reference', 'المصدر / المرجع']],
            ],
        ],
        'knowledge' => [
            'label' => ['Error in information / tafsir / fatwa', 'خطأ في معلومة أو تفسير أو فتوى'],
            'hint'  => ['A written explanation or ruling that looks wrong.', 'شرح أو حكم مكتوب شكله غلط.'],
            'icon' => 'lightbulb', 'urgent_default' => true, 'context_keys' => ['section', 'item'],
            'fields' => [
                ['key' => 'section', 'type' => 'text', 'required' => true,  'max' => 80,  'label' => ['Section', 'القسم']],
                ['key' => 'item',    'type' => 'text', 'required' => false, 'max' => 120, 'label' => ['Item / title', 'العنوان / البند']],
                ['key' => 'correct_text', 'type' => 'textarea', 'required' => false, 'max' => 800, 'label' => ['What it should be', 'الصح في رأيك']],
                ['key' => 'source', 'type' => 'text', 'required' => false, 'max' => 200, 'label' => ['Source / reference', 'المصدر / المرجع']],
            ],
        ],
        'audio' => [
            'label' => ['Audio / recitation problem', 'مشكلة في صوت أو تلاوة'],
            'hint'  => ['Wrong reciter, cut audio, or wrong verse playing.', 'قارئ غلط أو صوت بيتقطع أو آية مش مطابقة.'],
            'icon' => 'headphones', 'urgent_default' => false, 'context_keys' => ['reciter', 'surah'],
            'fields' => [
                ['key' => 'reciter', 'type' => 'text',   'required' => false, 'max' => 80, 'label' => ['Reciter', 'القارئ']],
                ['key' => 'surah',   'type' => 'number', 'required' => false, 'max' => 3,  'label' => ['Surah number', 'رقم السورة']],
                ['key' => 'ayah',    'type' => 'number', 'required' => false, 'max' => 3,  'label' => ['Ayah number', 'رقم الآية']],
            ],
        ],
        'prayer' => [
            'label' => ['Prayer times / Qibla', 'مواقيت الصلاة أو القبلة'],
            'hint'  => ['A time or direction that does not match your city.', 'وقت أو اتجاه مش مطابق لمدينتك.'],
            'icon' => 'compass', 'urgent_default' => false, 'context_keys' => ['city'],
            'fields' => [
                ['key' => 'city',   'type' => 'text', 'required' => true,  'max' => 80, 'label' => ['City / country', 'المدينة / البلد']],
                ['key' => 'prayer', 'type' => 'select', 'required' => false, 'options' => ['fajr' => ['Fajr', 'الفجر'], 'dhuhr' => ['Dhuhr', 'الظهر'], 'asr' => ['Asr', 'العصر'], 'maghrib' => ['Maghrib', 'المغرب'], 'isha' => ['Isha', 'العشاء'], 'qibla' => ['Qibla', 'القبلة']], 'label' => ['Which one', 'أنهي واحدة']],
                ['key' => 'expected', 'type' => 'text', 'required' => false, 'max' => 120, 'label' => ['What you expected', 'اللي كنت متوقعه']],
            ],
        ],
        'halaqa' => [
            'label' => ['A circle / lesson / teacher', 'حلقة أو درس أو معلّم'],
            'hint'  => ['Inappropriate or incorrect content in a circle.', 'محتوى مش مناسب أو غلط في حلقة.'],
            'icon' => 'users', 'urgent_default' => true, 'context_keys' => ['circle'],
            'fields' => [
                ['key' => 'circle', 'type' => 'text', 'required' => true,  'max' => 160, 'label' => ['Circle / series title', 'اسم الحلقة / السلسلة']],
                ['key' => 'lesson', 'type' => 'text', 'required' => false, 'max' => 160, 'label' => ['Lesson (if any)', 'الدرس (لو موجود)']],
            ],
        ],
        'technical' => [
            'label' => ['Technical problem', 'مشكلة تقنية'],
            'hint'  => ['Something is broken, slow or looks wrong.', 'حاجة واقفة أو بطيئة أو شكلها مش مظبوط.'],
            'icon' => 'bug', 'urgent_default' => false, 'context_keys' => [],
            'fields' => [
                ['key' => 'device',  'type' => 'text', 'required' => false, 'max' => 120, 'label' => ['Device / browser', 'الجهاز / المتصفح']],
                ['key' => 'steps',   'type' => 'textarea', 'required' => false, 'max' => 800, 'label' => ['Steps to reproduce', 'إزاي نعيد المشكلة']],
            ],
        ],
        'suggestion' => [
            'label' => ['Suggestion', 'اقتراح'],
            'hint'  => ['An idea to make the section better.', 'فكرة تحسّن القسم.'],
            'icon' => 'sparkles', 'urgent_default' => false, 'context_keys' => [],
            'fields' => [],
        ],
        // ---- نموذج «تواصل معنا» في صفحة سياسة الخصوصية للمنصة كلها (scope = platform): نفس مسار الشكاوى — رقم متابعة، حالات، ردود، لوحة الأدمن.
        // مش بتظهر في فورم قسم الدين (الفرونت بيفلتر scope=platform)، وبتظهر للأدمن في نفس الصندوق بعلامة «المنصة».
        'platform_complaint' => ['scope' => 'platform', 'label' => ['Platform: Complaint', 'المنصة: شكوى'], 'hint' => ['A complaint about UIPE.', 'شكوى عن المنصة.'], 'icon' => 'alert-triangle', 'urgent_default' => false, 'context_keys' => [], 'fields' => []],
        'platform_suggestion' => ['scope' => 'platform', 'label' => ['Platform: Suggestion', 'المنصة: اقتراح'], 'hint' => ['An idea for UIPE.', 'فكرة للمنصة.'], 'icon' => 'sparkles', 'urgent_default' => false, 'context_keys' => [], 'fields' => []],
        'platform_privacy' => ['scope' => 'platform', 'label' => ['Platform: Privacy request', 'المنصة: طلب خصوصية'], 'hint' => ['A privacy question or data request.', 'سؤال أو طلب يخص الخصوصية والبيانات.'], 'icon' => 'lock', 'urgent_default' => true, 'context_keys' => [], 'fields' => []],
        'platform_problem' => ['scope' => 'platform', 'label' => ['Platform: Problem report', 'المنصة: إبلاغ عن مشكلة'], 'hint' => ['Something is broken.', 'حاجة واقفة أو مش شغالة.'], 'icon' => 'wrench', 'urgent_default' => false, 'context_keys' => [], 'fields' => []],
        'platform_question' => ['scope' => 'platform', 'label' => ['Platform: Question', 'المنصة: استفسار'], 'hint' => ['A question about UIPE.', 'سؤال عن المنصة.'], 'icon' => 'info', 'urgent_default' => false, 'context_keys' => [], 'fields' => []],
        'platform_other' => ['scope' => 'platform', 'label' => ['Platform: Other', 'المنصة: أخرى'], 'hint' => ['Anything else.', 'أي حاجة تانية.'], 'icon' => 'mail', 'urgent_default' => false, 'context_keys' => [], 'fields' => []],
        'other' => [
            'label' => ['Something else', 'حاجة تانية'],
            'hint'  => ['Anything that does not fit above.', 'أي حاجة مش داخلة في اللي فوق.'],
            'icon' => 'message-square', 'urgent_default' => false, 'context_keys' => [],
            'fields' => [],
        ],
    ],
];
