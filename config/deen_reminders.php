<?php

/**
 * قسم الدين — F4: كتالوج التذكيرات (التذكيرات والإشعارات المحلية).
 *
 * مهم: جداول المستخدم (إيه اللي شغّله وإمتى) بتتخزّن وبتتجدول على جهازه بس (Capacitor LocalNotifications) —
 * السيرفر مبيخزّنش ولا بيعرف أي تذكير لأي مستخدم (خصوصية سجل العبادات — F6).
 * الدور الوحيد للسيرفر: يقدّم الكتالوج ده (أنواع التذكيرات، مواعيدها الافتراضية، نصوص الإشعار عربي/إنجليزي، الحدود)
 * كملف ثابت مع ETag، فتقدر تعدّل صياغة الإشعارات من غير ما تنزّل نسخة جديدة من التطبيق.
 *
 * شكل كل عنصر:
 *   kind        daily = كل يوم في وقت ثابت | weekly = أيام محددة من الأسبوع (days: 0=الأحد … 6=السبت)
 *   time        HH:MM (توقيت الجهاز المحلي)
 *   link        مسار نسبي جوّه /<portal>/deen/ بيفتحه الإشعار ('' = رئيسية الدين، 'resume' = آخر موضع قراءة)
 *   requires    null أو اسم بند لسه مش مبني ('prayer_times' بند 5، 'hijri' بند 5) — العنصر بيظهر "قريبًا" ومش بيتجدول
 *   available   false = مخفي عن التفعيل (بيظهر كـ "قريبًا")
 *
 * نصوص الإشعار عبارات تنبيه عامة فقط (من غير آيات/أحاديث) عشان مش بتعدّي على سير المراجعة الشرعية (F3).
 */
return [
    /** مفتاح إيقاف كامل: لو false الكتالوج بيرجّع قائمة فاضية والتطبيق بيعرض "التذكيرات غير متاحة". */
    'enabled' => (bool) env('DEEN_REMINDERS_ENABLED', true),

    /** بيتزوّد مع أي تعديل في الصياغة/الأنواع عشان الفرونت يعرف إن فيه تحديث (بيدخل في الـ ETag). */
    'revision' => 4,

    /**
     * المرحلة 1 (بند 5): تفعيل التذكيرات الذكية «قبل الصلاة» و«الأيام البيض». جدولتها على الجهاز من المواقيت المحسوبة والتاريخ الهجري،
     * فلا تفعّلها (true) غير بعد نشر الفرونت اللي بيفهم حقل schedule (prayer / hijri). قبل كده بتفضل «قريبًا».
     */
    'smart_schedules' => (bool) env('DEEN_REMINDERS_SMART', false),

    'limits' => [
        /** أقصى عدد تذكيرات مخصّصة لكل جهاز. */
        'max_custom' => (int) env('DEEN_REMINDERS_MAX_CUSTOM', 10),
        /** أقصى طول لعنوان التذكير المخصص. */
        'max_title' => 60,
        /** أقل فاصل مسموح بين تذكيرين بالدقايق (منعًا لإزعاج المستخدم). */
        'min_gap_minutes' => 5,
    ],

    'channel' => [
        'id'            => 'deen-reminders',
        'name_ar'       => 'تذكيرات الدين',
        'name_en'       => 'Deen reminders',
        'description_ar' => 'تذكيرات الأذكار والورد وصلاة الجمعة',
        'description_en' => 'Adhkar, daily reading and Friday reminders',
    ],

    'items' => [
        [
            'id' => 'adhkar_morning', 'group' => 'adhkar', 'kind' => 'daily', 'icon' => 'sun',
            'time' => '05:30', 'days' => [0, 1, 2, 3, 4, 5, 6], 'link' => '', 'requires' => null, 'available' => true,
            'title_ar' => 'أذكار الصباح', 'title_en' => 'Morning adhkar',
            'body_ar'  => 'حان وقت أذكار الصباح.', 'body_en' => 'It is time for your morning adhkar.',
        ],
        [
            'id' => 'adhkar_evening', 'group' => 'adhkar', 'kind' => 'daily', 'icon' => 'moon',
            'time' => '17:30', 'days' => [0, 1, 2, 3, 4, 5, 6], 'link' => '', 'requires' => null, 'available' => true,
            'title_ar' => 'أذكار المساء', 'title_en' => 'Evening adhkar',
            'body_ar'  => 'حان وقت أذكار المساء.', 'body_en' => 'It is time for your evening adhkar.',
        ],
        [
            'id' => 'adhkar_sleep', 'group' => 'adhkar', 'kind' => 'daily', 'icon' => 'moon',
            'time' => '22:30', 'days' => [0, 1, 2, 3, 4, 5, 6], 'link' => '', 'requires' => null, 'available' => true,
            'title_ar' => 'أذكار النوم', 'title_en' => 'Bedtime adhkar',
            'body_ar'  => 'قبل ما تنام: أذكار النوم.', 'body_en' => 'Before you sleep: your bedtime adhkar.',
        ],
        [
            'id' => 'wird_daily', 'group' => 'quran', 'kind' => 'daily', 'icon' => 'book-open',
            'time' => '20:00', 'days' => [0, 1, 2, 3, 4, 5, 6], 'link' => 'resume', 'requires' => null, 'available' => true,
            'title_ar' => 'وردك من القرآن', 'title_en' => 'Your daily Quran reading',
            'body_ar'  => 'كمّل وردك اليوم من حيث وقفت.', 'body_en' => 'Continue today’s reading from where you stopped.',
        ],
        [
            'id' => 'kahf_friday', 'group' => 'friday', 'kind' => 'weekly', 'icon' => 'calendar',
            'time' => '10:00', 'days' => [5], 'link' => 'quran/surah/18', 'requires' => null, 'available' => true,
            'title_ar' => 'سورة الكهف', 'title_en' => 'Surat Al-Kahf',
            'body_ar'  => 'النهارده الجمعة — متنساش قراءة سورة الكهف.', 'body_en' => 'It is Friday — do not forget to read Surat Al-Kahf.',
        ],
        [
            'id' => 'friday_prep', 'group' => 'friday', 'kind' => 'weekly', 'icon' => 'calendar',
            'time' => '09:00', 'days' => [5], 'link' => '', 'requires' => null, 'available' => true,
            'title_ar' => 'الاستعداد للجمعة', 'title_en' => 'Friday preparation',
            'body_ar'  => 'يوم الجمعة: الغسل والتبكير للصلاة والإكثار من الصلاة على النبي ﷺ.', 'body_en' => 'It is Friday: prepare for the prayer and send blessings upon the Prophet ﷺ.',
        ],
        [
            'id' => 'fast_mon_thu', 'group' => 'fasting', 'kind' => 'weekly', 'icon' => 'clock',
            // يتذكّر مساء الأحد والأربعاء لصيام الاثنين والخميس.
            'time' => '20:30', 'days' => [0, 3], 'link' => '', 'requires' => null, 'available' => true,
            'title_ar' => 'صيام الاثنين والخميس', 'title_en' => 'Monday & Thursday fast',
            'body_ar'  => 'بكرة يوم صيام (اثنين/خميس) — نوي الصيام لو حابب.', 'body_en' => 'Tomorrow is a Monday/Thursday fasting day — make your intention if you wish.',
        ],
        // ↓ بند 7: متابعة العبادات. التذكير نص عام فقط؛ مفيش أي حاجة من سجل المستخدم بتتبعت أو بتتخزّن على السيرفر.
        [
            'id' => 'worship_log', 'group' => 'worship', 'kind' => 'daily', 'icon' => 'check-circle',
            'time' => '21:30', 'days' => [0, 1, 2, 3, 4, 5, 6], 'link' => 'worship', 'requires' => null, 'available' => true,
            'title_ar' => 'سجّل عباداتك اليوم', 'title_en' => 'Log your worship today',
            'body_ar'  => 'خُد دقيقة وسجّل عباداتك النهارده.', 'body_en' => 'Take a minute to log today’s worship.',
        ],
        [
            'id' => 'goals_review', 'group' => 'worship', 'kind' => 'weekly', 'icon' => 'list-checks',
            'time' => '17:00', 'days' => [5], 'link' => 'worship/goals', 'requires' => null, 'available' => true,
            'title_ar' => 'راجع أهدافك', 'title_en' => 'Review your goals',
            'body_ar'  => 'راجع تقدّم أهدافك وخطة ختمتك هذا الأسبوع.', 'body_en' => 'Review your goals and Khatma plan for this week.',
        ],
        // ↓ بند 8: حديث اليوم. نص عام فقط؛ الحديث نفسه بيتعرض جوّه التطبيق من «حديث اليوم» في الرئيسية.
        [
            'id' => 'hadith_daily', 'group' => 'knowledge', 'kind' => 'daily', 'icon' => 'book-open',
            'time' => '08:00', 'days' => [0, 1, 2, 3, 4, 5, 6], 'link' => 'hadith', 'requires' => null, 'available' => true,
            'title_ar' => 'حديث اليوم', 'title_en' => 'Hadith of the day',
            'body_ar'  => 'حديث اليوم في انتظارك.', 'body_en' => 'Your hadith of the day is waiting.',
        ],
        // ↓ تذكيرات ذكية (بند 5): بتفضل "قريبًا" لحد ما deen_reminders.smart_schedules يتفعّل.
        [
            // schedule=prayer: الجهاز بيحسب مواعيد الصلوات المختارة (prayers) ويضيف offset_minutes (سالب = قبل)؛ time مش بيتستخدم.
            'id' => 'prayer_before', 'group' => 'prayer', 'kind' => 'daily', 'icon' => 'clock', 'smart' => true, 'schedule' => 'prayer',
            'offset_minutes' => -10, 'prayers' => ['fajr', 'dhuhr', 'asr', 'maghrib', 'isha'],
            'time' => '00:00', 'days' => [0, 1, 2, 3, 4, 5, 6], 'link' => '', 'requires' => 'prayer_times', 'available' => false,
            'title_ar' => 'قبل الصلاة بعشر دقايق', 'title_en' => '10 minutes before prayer',
            'body_ar'  => 'باقي عشر دقايق على الصلاة.', 'body_en' => '10 minutes until prayer time.',
        ],
        [
            // schedule=hijri: بيتذكّر مساء يوم 12 و13 و14 هجري (لصيام 13 و14 و15). مساء 12 ذو الحجة مستثنى (13 ذو الحجة من أيام التشريق).
            'id' => 'white_days', 'group' => 'fasting', 'kind' => 'weekly', 'icon' => 'moon', 'smart' => true, 'schedule' => 'hijri',
            'hijri_days' => [12, 13, 14], 'hijri_except' => [[12, 12]],
            'time' => '20:30', 'days' => [], 'link' => '', 'requires' => 'hijri', 'available' => false,
            'title_ar' => 'الأيام البيض', 'title_en' => 'The White Days',
            'body_ar'  => 'بكرة من الأيام البيض (١٣ و١٤ و١٥ من الشهر الهجري).', 'body_en' => 'Tomorrow is one of the White Days (13th–15th of the Hijri month).',
        ],
    ],
];
