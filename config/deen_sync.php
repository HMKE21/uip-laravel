<?php

/**
 * قسم الدين — F5: المزامنة بين الأجهزة + الأوفلاين.
 *
 * المزامنة اختيارية (opt-in) لكل مستخدم من POST /v1/deen/sync/settings. قبل ما يفعّلها السيرفر مبيخزّن أي حاجة.
 * الداتا بتتخزّن كمستندات JSON مشفّرة (Laravel Crypt / APP_KEY) لكل مستخدم، والسيرفر مبيقراش محتواها ولا بيحلّلها.
 * المجموعات الحساسة (sensitive = سجل العبادات والأهداف والختمات) محتاجة موافقة منفصلة (sensitive=true) — F6 — ولو اتلغت بتتمسح من السيرفر.
 *
 * keys: single = مستند واحد اسمه 'main' | many = مستندات كتير، المفتاح من 1 إلى 80 حرف [A-Za-z0-9:._-]
 */
return [
    'enabled' => (bool) env('DEEN_SYNC_ENABLED', true),

    'collections' => [
        'prefs'     => ['keys' => 'single', 'sensitive' => false, 'max_bytes' => 4096],   // إعدادات القراءة
        'progress'  => ['keys' => 'single', 'sensitive' => false, 'max_bytes' => 2048],   // آخر موضع قراءة
        'marks'     => ['keys' => 'many',   'sensitive' => false, 'max_bytes' => 1024],   // علامة مرجعية لكل آية (المفتاح "سورة:آية")
        'reminders' => ['keys' => 'single', 'sensitive' => false, 'max_bytes' => 16384],  // اختيارات التذكيرات (الجدولة نفسها بتفضل على كل جهاز)
        'tasbih'    => ['keys' => 'many',   'sensitive' => false, 'max_bytes' => 1024],   // بند 4: عدّاد السبحة (المفتاح = معرّف الصيغة أو 'free')
        'audio'     => ['keys' => 'single', 'sensitive' => false, 'max_bytes' => 2048],   // بند 2: إعدادات التلاوة (القارئ، السرعة، التكرار)
        'adhkar'    => ['keys' => 'single', 'sensitive' => false, 'max_bytes' => 4096],   // بند 3: إعدادات الأذكار (حجم الخط، آخر فئة)
        'prayer'    => ['keys' => 'single', 'sensitive' => false, 'max_bytes' => 2048],   // بند 5: طريقة الحساب والمذهب وتعديل الدقايق وفرق الهجري (مش الموقع — الموقع مبيتزامنش)
        // بند 7 — حساسة (موافقة منفصلة، بتتمسح من السيرفر لو الموافقة اتلغت). السيرفر مبيقراش محتواها (مشفّر) ومفيش أي تحليل أو تجميع.
        'ibadah'    => ['keys' => 'many',   'sensitive' => true,  'max_bytes' => 2048],   // سجل العبادات: مستند لكل يوم، المفتاح 'YYYY-MM-DD'، المحتوى { عبادة: قيمة }
        'goals'     => ['keys' => 'many',   'sensitive' => true,  'max_bytes' => 2048],   // الأهداف: مستند لكل هدف، المفتاح = معرّف الهدف
        'khatma'    => ['keys' => 'many',   'sensitive' => true,  'max_bytes' => 4096],   // خطط الختمة: مستند لكل خطة، المفتاح = معرّف الخطة (البداية والأيام وتقدّم الصفحات)
        // بند 8 و9 — غير حساسة (القراءة والمفضلة بس، مفيش سجل عبادات).
        'hadith'    => ['keys' => 'single', 'sensitive' => false, 'max_bytes' => 2048],   // بند 8: إعدادات الحديث (آخر كتاب/باب/حديث، حجم الخط)
        'hmarks'    => ['keys' => 'many',   'sensitive' => false, 'max_bytes' => 1024],   // بند 8: حديث مفضّل/علامة (المفتاح "كتاب:رقم" زي bukhari:1)
        'knowledge' => ['keys' => 'single', 'sensitive' => false, 'max_bytes' => 2048],   // بند 9: إعدادات المعرفة (آخر قسم/مادة، حجم الخط)
        'kmarks'    => ['keys' => 'many',   'sensitive' => false, 'max_bytes' => 1024],   // بند 9: مادة مفضّلة (المفتاح "قسم:معرّف")
        // بند 10 و11 — غير حساسة. حسابات الزكاة (المبالغ والأصول) بتفضل على الجهاز ومبتتزامنش.
        'seasons'   => ['keys' => 'single', 'sensitive' => false, 'max_bytes' => 2048],   // بند 10: إعدادات المواسم (آخر دليل/قسم، حجم الخط، أساس النصاب المختار)
        'learn'     => ['keys' => 'single', 'sensitive' => false, 'max_bytes' => 4096],   // بند 11: تقدّم دروس التعلم (الدروس المكتملة، آخر درس)
        'quiz'      => ['keys' => 'many',   'sensitive' => false, 'max_bytes' => 4096],   // بند 11: نتيجة كل مجموعة اختبار (المفتاح = كود المجموعة: الأفضل، المحاولات، الأسئلة الخاطئة)
        // بند 12 — المكتبة الإسلامية: غير حساسة (إعدادات وعلامات ومكان التوقف). مفيش سجل استماع ولا قراءة بيتجمّع على السيرفر.
        'lib'       => ['keys' => 'single', 'sensitive' => false, 'max_bytes' => 2048],   // بند 12: إعدادات المكتبة (حجم الخط، آخر رف/تصنيف، آخر إذاعة)
        'lmarks'    => ['keys' => 'many',   'sensitive' => false, 'max_bytes' => 1024],   // بند 12: مفضّلة (المفتاح "رف:معرّف" زي books:usul-al-islam / audio:x / radio:y)
        'lprog'     => ['keys' => 'many',   'sensitive' => false, 'max_bytes' => 1024],   // بند 12: مكان التوقف (كتاب: الفصل والموضع | صوتية: الحلقة والثانية) — المفتاح "رف:معرّف"
    ],

    'limits' => [
        /** أقصى عدد مستندات (غير محذوفة) لكل مستخدم. */
        'max_docs'       => (int) env('DEEN_SYNC_MAX_DOCS', 5000),
        /** أقصى عدد تغييرات في الطلب الواحد. */
        'max_push'       => 100,
        /** حجم صفحة الـ pull. */
        'page_size'      => 200,
        /** المستند المحذوف (tombstone) بيتشال نهائيًا بعد كام يوم (php artisan deen:sync-prune). */
        'tombstone_days' => (int) env('DEEN_SYNC_TOMBSTONE_DAYS', 90),
        /** F6: المستند الحساس المحذوف (سجل العبادات/الأهداف/الختمات) بيتشال أسرع (مفتاحه ممكن يحمل تاريخ). */
        'sensitive_tombstone_days' => (int) env('DEEN_SYNC_SENSITIVE_TOMBSTONE_DAYS', 14),
    ],
];
