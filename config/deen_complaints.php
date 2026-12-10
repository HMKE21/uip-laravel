<?php

/**
 * قسم الدين — نظام الشكاوى والبلاغات.
 *
 * كل ما هنا قابل للتعديل دون المساس بالشيفرة: القوالب (والحقول الخاصة بكل قالب)، الحالات، الأولويات، مهلة الرد (SLA)،
 * حدود المرفقات، حدود منع الإساءة، والردود الجاهزة للمديرين.
 *
 * حقل القالب: key (حروف إنجليزية صغيرة/أرقام/_)، type (text | number | textarea | select | url)، required، max، options (للـ select)،
 * label [en, ar]. تُجمَّع الحقول المذكورة في context_keys لتكوين مفتاح السياق، لاكتشاف الشكاوى المتكررة على الآية أو الحديث نفسه.
 */
return [
    /** النموذج مفتوح للزوار دون حساب. false = يلزم تسجيل الدخول (يُرجع 401 للزائر). */
    'allow_guests' => (bool) env('DEEN_COMPLAINTS_GUESTS', true),

    /** يمكن إيقاف استقبال الشكاوى الجديدة مؤقتًا دون حذف أي شيء (يُرجع 503 للنموذج الجديد، وتظل المتابعة تعمل). */
    'accepting' => (bool) env('DEEN_COMPLAINTS_ACCEPTING', true),

    'statuses' => [
        'new'          => ['Received', 'جديدة'],
        'acknowledged' => ['Acknowledged', 'تم الاستلام'],
        'in_review'    => ['Under review', 'قيد المراجعة'],
        'needs_info'   => ['Needs more info', 'تحتاج إلى توضيح'],
        'resolved'     => ['Resolved', 'تم الحل'],
        'rejected'     => ['Rejected', 'مرفوضة'],
        'duplicate'    => ['Duplicate', 'مكررة'],
    ],

    /** الحالات «المغلقة»: يُسجَّل فيها resolved_at ولا يمكن للمشتكي الرد عليها. */
    'closed_statuses' => ['resolved', 'rejected', 'duplicate'],

    'priorities' => [
        'normal' => ['Normal', 'عادية'],
        'urgent' => ['Urgent', 'عاجلة'],
    ],

    /** مهلة الرد الأول بالساعات حسب الأولوية. بعدها تُعلَّم الشكوى متأخرة (overdue) في لوحة الإدارة. */
    'sla_hours' => ['urgent' => 24, 'normal' => 120],

    'limits' => [
        'title_max'        => 160,
        'description_min'  => 10,
        'description_max'  => 4000,
        'reply_max'        => 3000,
        'links_max'        => 5,
        'files_max'        => 6,           // عدد المرفقات في الشكوى الواحدة (والحد نفسه في كل رد من المشتكي)
        'image_max_kb'     => 6 * 1024,    // 6MB
        'video_max_kb'     => 40 * 1024,   // 40MB
        'file_max_kb'      => 6 * 1024,    // PDF / نص
        'total_max_kb'     => 80 * 1024,   // إجمالي المرفقات في طلب واحد
        'min_fill_seconds' => 4,           // أقل وقت منطقي لتعبئة النموذج (حماية من البرامج الآلية)
    ],

    /** أنواع MIME المسموحة لكل نوع. يُحدَّد الامتداد من الـ MIME الفعلي للملف لا من اسمه. */
    'mimes' => [
        'image' => ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'],
        'video' => ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov'],
        'file'  => ['application/pdf' => 'pdf', 'text/plain' => 'txt'],
    ],

    /** منع الإساءة (بصمة IP مشفّرة، لا IP خام). */
    'abuse' => [
        'per_ip_hour'      => 6,    // أقصى عدد شكاوى جديدة من الجهاز أو الشبكة نفسها في الساعة
        'per_ip_day'       => 20,
        'duplicate_window_minutes' => 30, // النص نفسه تمامًا من البصمة نفسها خلال هذه المدة = مرفوض بوصفه مكررًا
    ],

    /** الردود الجاهزة للمديرين [key => [en, ar]]. تُوضع في صندوق الرد ويمكن تعديلها قبل الإرسال. */
    'canned_replies' => [
        'thanks'      => ['Thank you for reporting this. We have received it and will review it shortly.', 'جزاك الله خيرًا على التنبيه. استلمنا بلاغك وسنراجعه قريبًا.'],
        'fixed'       => ['Thank you. The issue you reported has been reviewed and corrected.', 'جزاك الله خيرًا. تمت مراجعة الخطأ الذي أبلغت عنه وتصحيحه.'],
        'need_source' => ['Could you please share the source or a screenshot showing the issue so we can verify it?', 'هل يمكنك إرسال المصدر أو صورة توضّح المشكلة حتى نتأكد منها؟'],
        'not_error'   => ['We reviewed this carefully and it matches the approved source, so no change was made. Thank you for your care.', 'راجعنا الأمر بعناية وهو مطابق للمصدر المعتمد، لذا لم يُجرَ أي تعديل. جزاك الله خيرًا على حرصك.'],
        'duplicate'   => ['This was already reported and is being handled. Thank you for helping.', 'سبق الإبلاغ عن هذه المشكلة ويجري التعامل معها. شكرًا لمساعدتك.'],
    ],

    /**
     * القوالب الجاهزة. urgent_default = الأولوية المقترحة (يمكن للمشتكي تغييرها). context_keys = الحقول التي تكوّن مفتاح السياق.
     * icon = اسم أيقونة من مكتبة الأيقونات الحالية في الواجهة الأمامية.
     */
    'templates' => [
        'quran_text' => [
            'label' => ['Error in a Quran verse', 'خطأ في آية أو تشكيل'],
            'hint'  => ['Wrong word, missing mark, or wrong verse text.', 'كلمة خاطئة أو تشكيل ناقص أو نص آية غير صحيح.'],
            'icon' => 'book-open', 'urgent_default' => true, 'context_keys' => ['surah', 'ayah'],
            'fields' => [
                ['key' => 'surah', 'type' => 'number', 'required' => true,  'max' => 3,   'label' => ['Surah number', 'رقم السورة']],
                ['key' => 'ayah',  'type' => 'number', 'required' => true,  'max' => 3,   'label' => ['Ayah number', 'رقم الآية']],
                ['key' => 'wrong_text',   'type' => 'textarea', 'required' => false, 'max' => 600, 'label' => ['What is shown (wrong)', 'النص المعروض لدينا (الخاطئ)']],
                ['key' => 'correct_text', 'type' => 'textarea', 'required' => false, 'max' => 600, 'label' => ['What it should be', 'الصواب من وجهة نظرك']],
                ['key' => 'source', 'type' => 'text', 'required' => false, 'max' => 200, 'label' => ['Source (mushaf / website)', 'المصدر (مصحف / موقع)']],
            ],
        ],
        'hadith' => [
            'label' => ['Error in a hadith', 'خطأ في حديث'],
            'hint'  => ['Wrong text, narrator, number or grading.', 'خطأ في النص أو الراوي أو الرقم أو الدرجة.'],
            'icon' => 'scroll-text', 'urgent_default' => true, 'context_keys' => ['book', 'number'],
            'fields' => [
                ['key' => 'book',   'type' => 'text', 'required' => true,  'max' => 80,  'label' => ['Book / collection', 'الكتاب / المجموعة']],
                ['key' => 'number', 'type' => 'text', 'required' => true,  'max' => 20,  'label' => ['Hadith number', 'رقم الحديث']],
                ['key' => 'problem', 'type' => 'select', 'required' => true, 'options' => ['text' => ['Wrong text', 'نص خاطئ'], 'grading' => ['Wrong grading', 'درجة خاطئة'], 'narrator' => ['Wrong narrator', 'راوٍ خاطئ'], 'number' => ['Wrong number', 'رقم خاطئ'], 'other' => ['Other', 'أمر آخر']], 'label' => ['What is wrong', 'ما الخطأ']],
                ['key' => 'correct_text', 'type' => 'textarea', 'required' => false, 'max' => 800, 'label' => ['What it should be', 'الصواب من وجهة نظرك']],
                ['key' => 'source', 'type' => 'text', 'required' => false, 'max' => 200, 'label' => ['Source / reference', 'المصدر / المرجع']],
            ],
        ],
        'knowledge' => [
            'label' => ['Error in information / tafsir / fatwa', 'خطأ في معلومة أو تفسير أو فتوى'],
            'hint'  => ['A written explanation or ruling that looks wrong.', 'شرح أو حكم مكتوب يبدو خاطئًا.'],
            'icon' => 'lightbulb', 'urgent_default' => true, 'context_keys' => ['section', 'item'],
            'fields' => [
                ['key' => 'section', 'type' => 'text', 'required' => true,  'max' => 80,  'label' => ['Section', 'القسم']],
                ['key' => 'item',    'type' => 'text', 'required' => false, 'max' => 120, 'label' => ['Item / title', 'العنوان / البند']],
                ['key' => 'correct_text', 'type' => 'textarea', 'required' => false, 'max' => 800, 'label' => ['What it should be', 'الصواب من وجهة نظرك']],
                ['key' => 'source', 'type' => 'text', 'required' => false, 'max' => 200, 'label' => ['Source / reference', 'المصدر / المرجع']],
            ],
        ],
        'audio' => [
            'label' => ['Audio / recitation problem', 'مشكلة في صوت أو تلاوة'],
            'hint'  => ['Wrong reciter, cut audio, or wrong verse playing.', 'قارئ خاطئ أو صوت متقطع أو آية غير مطابقة.'],
            'icon' => 'headphones', 'urgent_default' => false, 'context_keys' => ['reciter', 'surah'],
            'fields' => [
                ['key' => 'reciter', 'type' => 'text',   'required' => false, 'max' => 80, 'label' => ['Reciter', 'القارئ']],
                ['key' => 'surah',   'type' => 'number', 'required' => false, 'max' => 3,  'label' => ['Surah number', 'رقم السورة']],
                ['key' => 'ayah',    'type' => 'number', 'required' => false, 'max' => 3,  'label' => ['Ayah number', 'رقم الآية']],
            ],
        ],
        'prayer' => [
            'label' => ['Prayer times / Qibla', 'مواقيت الصلاة أو القبلة'],
            'hint'  => ['A time or direction that does not match your city.', 'وقت أو اتجاه لا يطابق مدينتك.'],
            'icon' => 'compass', 'urgent_default' => false, 'context_keys' => ['city'],
            'fields' => [
                ['key' => 'city',   'type' => 'text', 'required' => true,  'max' => 80, 'label' => ['City / country', 'المدينة / البلد']],
                ['key' => 'prayer', 'type' => 'select', 'required' => false, 'options' => ['fajr' => ['Fajr', 'الفجر'], 'dhuhr' => ['Dhuhr', 'الظهر'], 'asr' => ['Asr', 'العصر'], 'maghrib' => ['Maghrib', 'المغرب'], 'isha' => ['Isha', 'العشاء'], 'qibla' => ['Qibla', 'القبلة']], 'label' => ['Which one', 'أيّها']],
                ['key' => 'expected', 'type' => 'text', 'required' => false, 'max' => 120, 'label' => ['What you expected', 'ما كنت تتوقعه']],
            ],
        ],
        'halaqa' => [
            'label' => ['A circle / lesson / teacher', 'حلقة أو درس أو معلّم'],
            'hint'  => ['Inappropriate or incorrect content in a circle.', 'محتوى غير مناسب أو خاطئ في حلقة.'],
            'icon' => 'users', 'urgent_default' => true, 'context_keys' => ['circle'],
            'fields' => [
                ['key' => 'circle', 'type' => 'text', 'required' => true,  'max' => 160, 'label' => ['Circle / series title', 'اسم الحلقة / السلسلة']],
                ['key' => 'lesson', 'type' => 'text', 'required' => false, 'max' => 160, 'label' => ['Lesson (if any)', 'الدرس (إن وُجد)']],
            ],
        ],
        'technical' => [
            'label' => ['Technical problem', 'مشكلة تقنية'],
            'hint'  => ['Something is broken, slow or looks wrong.', 'شيء متوقف أو بطيء أو يظهر بشكل غير صحيح.'],
            'icon' => 'bug', 'urgent_default' => false, 'context_keys' => [],
            'fields' => [
                ['key' => 'device',  'type' => 'text', 'required' => false, 'max' => 120, 'label' => ['Device / browser', 'الجهاز / المتصفح']],
                ['key' => 'steps',   'type' => 'textarea', 'required' => false, 'max' => 800, 'label' => ['Steps to reproduce', 'خطوات تكرار المشكلة']],
            ],
        ],
        'suggestion' => [
            'label' => ['Suggestion', 'اقتراح'],
            'hint'  => ['An idea to make the section better.', 'فكرة تحسّن القسم.'],
            'icon' => 'sparkles', 'urgent_default' => false, 'context_keys' => [],
            'fields' => [],
        ],
        // ---- نموذج «تواصل معنا» في صفحة سياسة الخصوصية للمنصة كلها (scope = platform): مسار الشكاوى نفسه — رقم متابعة، حالات، ردود، لوحة الإدارة.
        // لا تظهر في نموذج قسم الدين (الواجهة تستبعد scope=platform)، وتظهر للمدير في الصندوق نفسه بعلامة «المنصة».
        'platform_complaint' => ['scope' => 'platform', 'label' => ['Platform: Complaint', 'المنصة: شكوى'], 'hint' => ['A complaint about UIPE.', 'شكوى عن المنصة.'], 'icon' => 'alert-triangle', 'urgent_default' => false, 'context_keys' => [], 'fields' => []],
        'platform_suggestion' => ['scope' => 'platform', 'label' => ['Platform: Suggestion', 'المنصة: اقتراح'], 'hint' => ['An idea for UIPE.', 'فكرة للمنصة.'], 'icon' => 'sparkles', 'urgent_default' => false, 'context_keys' => [], 'fields' => []],
        'platform_privacy' => ['scope' => 'platform', 'label' => ['Platform: Privacy request', 'المنصة: طلب خصوصية'], 'hint' => ['A privacy question or data request.', 'سؤال أو طلب يخص الخصوصية والبيانات.'], 'icon' => 'lock', 'urgent_default' => true, 'context_keys' => [], 'fields' => []],
        'platform_problem' => ['scope' => 'platform', 'label' => ['Platform: Problem report', 'المنصة: إبلاغ عن مشكلة'], 'hint' => ['Something is broken.', 'شيء متوقف أو لا يعمل.'], 'icon' => 'wrench', 'urgent_default' => false, 'context_keys' => [], 'fields' => []],
        'platform_question' => ['scope' => 'platform', 'label' => ['Platform: Question', 'المنصة: استفسار'], 'hint' => ['A question about UIPE.', 'سؤال عن المنصة.'], 'icon' => 'info', 'urgent_default' => false, 'context_keys' => [], 'fields' => []],
        'platform_other' => ['scope' => 'platform', 'label' => ['Platform: Other', 'المنصة: أخرى'], 'hint' => ['Anything else.', 'أي أمر آخر.'], 'icon' => 'mail', 'urgent_default' => false, 'context_keys' => [], 'fields' => []],
        'other' => [
            'label' => ['Something else', 'أمر آخر'],
            'hint'  => ['Anything that does not fit above.', 'أي أمر لا يندرج تحت ما سبق.'],
            'icon' => 'message-square', 'urgent_default' => false, 'context_keys' => [],
            'fields' => [],
        ],
    ],
];
