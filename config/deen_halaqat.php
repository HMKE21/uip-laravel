<?php

/**
 * قسم الدين — بند 14: الحلقات التعليمية المباشرة (على نظام الاجتماعات الموجود).
 *
 * الحلقة = معلّم معتمد + منهج + جلسات. كل جلسة = اجتماع عادي (meetings) مربوط بيها (attachable_type = deen_halaqa)،
 * فالغرفة والـ SFU والتحكم في المشاركين والحضور والتذكيرات والتقويم كلها بتيجي من نظام الاجتماعات من غير تكرار.
 *
 * مفيش محتوى جاهز هنا يتراجع (الحلقة بتتقدّم لايف)، فالمراجعة الشرعية على حاجتين: المعلّم (طلب اعتماد) والحلقة (العنوان والوصف والمنهج والمراجع)
 * قبل ما تظهر في القائمة. المراجع بصلاحية deen.review، والقراءة بـ deen.manage أو deen.review.
 */
return [
    // مفتاح تشغيل عام (يتقفل من .env من غير ما نحذف حاجة).
    'enabled' => (bool) env('DEEN_HALAQAT_ENABLED', true),

    // لو false: الحلقة بتظهر في القائمة بعد ما المعلّم يقدّمها من غير مراجع (مش مُوصى بيه). المعلّم لازم يتعتمد في الحالتين لو teacher_requires_approval.
    'require_review' => (bool) env('DEEN_HALAQAT_REQUIRE_REVIEW', true),
    'teacher_requires_approval' => (bool) env('DEEN_HALAQAT_TEACHER_APPROVAL', true),

    /** تصنيفات الحلقات (id ← اسم). حلقة بتصنيف مش هنا بتترفض. */
    'categories' => [
        'quran'    => ['order' => 1, 'name_ar' => 'القرآن وتلاوته',      'name_en' => 'Quran recitation'],
        'tajweed'  => ['order' => 2, 'name_ar' => 'التجويد',            'name_en' => 'Tajweed'],
        'hifz'     => ['order' => 3, 'name_ar' => 'الحفظ والمراجعة',     'name_en' => 'Memorization & revision'],
        'tafsir'   => ['order' => 4, 'name_ar' => 'التفسير',            'name_en' => 'Tafsir'],
        'aqeedah'  => ['order' => 5, 'name_ar' => 'العقيدة',            'name_en' => 'Creed'],
        'hadith'   => ['order' => 6, 'name_ar' => 'الحديث وعلومه',      'name_en' => 'Hadith & its sciences'],
        'fiqh'     => ['order' => 7, 'name_ar' => 'الفقه وأصوله',       'name_en' => 'Fiqh & usul'],
        'seerah'   => ['order' => 8, 'name_ar' => 'السيرة والتاريخ',    'name_en' => 'Seerah & history'],
        'tazkiyah' => ['order' => 9, 'name_ar' => 'الرقائق والتزكية',   'name_en' => 'Spirituality & manners'],
        'arabic'   => ['order' => 10, 'name_ar' => 'اللغة العربية',     'name_en' => 'Arabic language'],
        'general'  => ['order' => 11, 'name_ar' => 'عام',               'name_en' => 'General'],
    ],

    'levels' => ['all', 'beginner', 'intermediate', 'advanced'],
    'languages' => ['ar', 'en'],

    /** أسباب البلاغ عن حلقة أو معلّم. */
    'report_reasons' => ['wrong_content', 'misleading', 'inappropriate', 'impersonation', 'other'],

    'limits' => [
        'title_max' => 120, 'description_max' => 2000, 'syllabus_max' => 4000, 'sources_max' => 2000,
        'bio_max' => 1000, 'qualifications_max' => 1500, 'display_name_max' => 80, 'note_max' => 500,
        'default_capacity' => 50, 'max_capacity' => 300,
        'max_active_per_teacher' => 10,        // draft/pending/published/paused (مش المؤرشفة)
        'min_duration_minutes' => 15, 'max_duration_minutes' => 180,
        'max_repeat_weeks' => 12,              // جلسة أسبوعية متكررة: أقصى عدد أسابيع في طلب واحد
        'max_upcoming_sessions' => 40,         // جلسات جاية لكل حلقة
        'horizon_days' => 120,                 // أبعد ميعاد مسموح لجلسة
        'min_lead_minutes' => 5,               // أقل مدة بين دلوقتي وبداية الجلسة
        'list_page' => 20, 'list_max_page' => 50,
        'max_pending_reports_per_user' => 5,
        'max_enrollments_per_user' => 30,      // حلقات نشطة للطالب الواحد
        'session_title_max' => 120,
    ],

    /**
     * الحلقات المسجّلة (سلاسل دروس من يوتيوب يضيفها الأدمن). التصنيفات والمستويات واللغات هي نفسها فوق.
     * - youtube_api_key: اختياري. بدونه: إضافة روابط فيديوهات فردية (العنوان من oEmbed) شغّالة، واستيراد قائمة تشغيل كاملة + مدة الدرس لأ.
     * - privacy_domain: true = المشغّل بيستخدم youtube-nocookie.com (من غير كوكيز تتبّع لحد ما المستخدم يشغّل).
     */
    'recorded' => [
        'enabled'         => (bool) env('DEEN_RECORDED_ENABLED', true),
        'youtube_api_key' => env('DEEN_YOUTUBE_API_KEY'),
        'privacy_domain'  => (bool) env('DEEN_RECORDED_NOCOOKIE', true),
        'http_timeout'    => 8,
        'limits' => [
            'title_max' => 160, 'speaker_max' => 120, 'speaker_bio_max' => 1500, 'description_max' => 3000,
            'lesson_title_max' => 200, 'lesson_description_max' => 2000,
            'max_lessons_per_series' => 300,
            'max_urls_per_request'   => 50,     // روابط في طلب إضافة واحد
            'playlist_max_items'     => 200,    // أقصى عدد فيديوهات من قائمة تشغيل في استيراد واحد
            'list_page' => 20, 'list_max_page' => 50,
            'resume_completed_pct' => 92,       // لو المستخدم وصل للنسبة دي من الدرس يتحسب مكتمل
        ],
    ],
];
