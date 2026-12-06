<?php

/**
 * UIPE Communication Gateway — إعدادات البوابة الموحدة (SMS + إيميل).
 * المزوّد وبياناته بتتضبط من لوحة الأدمن (جدول comm_provider_configs، مشفّرة)؛ الملف ده للحدود والافتراضيات بس.
 */
return [
    /** سواقين الـ SMS المدعومة. log = للتجربة (مبيبعتش فعليًا). http = أي مزوّد (مصري مثلًا) بقالب طلب. textbee = تليفون أندرويد بشريحتك. */
    'drivers' => ['log', 'textbee', 'twilio', 'brevo', 'vonage', 'http'],

    /** الاسم التجاري الافتراضي اللي بيظهر في الرسايل ({brand}) — كل جامعة تقدر تغيّره من إعداداتها. */
    'brand' => env('COMMS_BRAND', 'UIPE'),

    /** كود الدولة الافتراضي للأرقام المحلية (20 = مصر): 010xxxxxxxx → +2010xxxxxxxx. */
    'default_country' => env('COMMS_DEFAULT_COUNTRY', '20'),

    /**
     * الدول المسموح الإرسال ليها (أكواد دولية، مفصولة بفاصلة). الافتراضي مصر بس — حماية من استنزاف الرصيد (SMS pumping).
     * ضيف أكواد تانية (مثلًا 20,966,971) لو محتاج.
     */
    'allowed_countries' => array_values(array_filter(array_map('trim', explode(',', (string) env('COMMS_ALLOWED_COUNTRIES', '20'))))),

    /** حدود الإرسال: لكل رقم في الساعة/اليوم، ولكل نطاق (جامعة أو عام) في اليوم. 0 = بلا حد. */
    'limits' => [
        'per_number_hour' => (int) env('COMMS_SMS_PER_NUMBER_HOUR', 5),
        'per_number_day'  => (int) env('COMMS_SMS_PER_NUMBER_DAY', 15),
        'per_scope_day'   => (int) env('COMMS_SMS_PER_SCOPE_DAY', 2000),
    ],

    'sms' => [
        /** أقصى عدد شرايح للرسالة الواحدة (الرسالة العربية 70 حرف للشريحة). */
        'max_segments' => (int) env('COMMS_SMS_MAX_SEGMENTS', 4),
        'timeout'      => (int) env('COMMS_SMS_TIMEOUT', 12),
    ],

    /**
     * القناة الافتراضية لكل غرض لما الطلب يقول auto (الأدمن يغيّرها بمفتاح settings باسم comms_mode_{purpose}).
     * email | sms | both | email_then_sms | sms_then_email
     */
    'default_modes' => [
        'otp'         => 'email_then_sms',
        // البند 3: كل المرسلين غير الـ OTP. الافتراضي إيميل بس (زي قبل)؛ الـ SMS بيتضاف لمستخدم فعّله بنفسه (تفضيلاته)
        // أو لما الأدمن يغيّر الوضع هنا/من PUT /v1/comms/modes لوضع فيه sms (both | email_then_sms | sms_then_email | sms).
        'notify'      => 'email',   // الإشعارات العامة (مشاريع، رسائل، إعلانات…)
        'security'    => 'email',   // تنبيهات أمنية للمستخدم
        'account_lock'=> 'email',   // إشعار قفل الحساب
        'fees'        => 'email',   // الرسوم والمصروفات
        'exams'       => 'email',   // تذكيرات ونتائج الامتحانات
        'escalation'  => 'email',   // تصعيد التنبيهات الأمنية للمناوبين
        'default'     => 'email',
    ],

    /** البند 3 — إشعارات المستخدمين عبر SMS. */
    'notify' => [
        /** أغراض حرجة: بتتخطى ساعات الهدوء (والمرسل لازم يكون رقمه متوثّق). */
        'critical_purposes' => ['security', 'account_lock'],
        /** أقصى طول لنص SMS إشعار (حروف) — بيتقصّ بعدها. */
        'sms_max_chars' => (int) env('COMMS_NOTIFY_SMS_MAX_CHARS', 200),
        /** الـ SMS المؤجّل (ساعات هدوء) بيتلغي لو عدّى عليه الوقت ده — منبعتش خبر متقادم. */
        'sms_expire_hours' => (int) env('COMMS_NOTIFY_SMS_EXPIRE_HOURS', 12),
        'sms_max_attempts' => 3,
    ],

    /**
     * البند 5 — المراقبة والحماية.
     * الأرقام دي افتراضيات؛ كلها ممكن تتغيّر من .env.
     */
    'monitoring' => [
        /** الأرقام الغلط / غير الواصلة (CommBadNumberService). */
        'bad_number' => [
            'permanent_block_days' => (int) env('COMMS_BAD_PERMANENT_DAYS', 365), // رقم مش موجود / خط أرضي
            'soft_fail_threshold'  => (int) env('COMMS_BAD_SOFT_THRESHOLD', 3),   // فشل مؤقت متكرر (مقفول/مفيش شبكة)
            'soft_window_days'     => (int) env('COMMS_BAD_SOFT_WINDOW_DAYS', 7),
            'soft_block_hours'     => (int) env('COMMS_BAD_SOFT_BLOCK_HOURS', 72),
        ],

        /**
         * حد لكل IP — بيتطبّق على رسايل الأكواد (OTP) اللي بتتطلب من HTTP بس (الـ IP مبيتخزنش، hash بس).
         * الأرقام كريمة عن قصد عشان شبكة الجامعة (NAT) ما تتحجبش وهي سليمة؛ قلّلها لو عايز تشدّد.
         */
        'ip' => [
            'per_hour'         => (int) env('COMMS_IP_PER_HOUR', 30),
            'per_day'          => (int) env('COMMS_IP_PER_DAY', 150),
            'distinct_numbers_hour' => (int) env('COMMS_IP_DISTINCT_NUMBERS_HOUR', 15), // نفس الـ IP بيجرّب أرقام كتير = SMS pumping
        ],

        /** مراقب التحويل (OTP اتبعت ← اتدخل فعلًا): نسبة تحويل واطية جدًا = حد بيستنزف الرصيد. */
        'conversion' => [
            'window_minutes' => (int) env('COMMS_CONV_WINDOW_MIN', 30),
            'grace_minutes'  => (int) env('COMMS_CONV_GRACE_MIN', 3),    // الرسايل الأحدث من كده مبتتحسبش (المستخدم لسه بيكتب الكود)
            'min_sample'     => (int) env('COMMS_CONV_MIN_SAMPLE', 30),
            'min_rate'       => (float) env('COMMS_CONV_MIN_RATE', 0.15),
            'pause_minutes'  => (int) env('COMMS_CONV_PAUSE_MIN', 60),
        ],

        /** مراقب الارتفاع المفاجئ في أكواد الـ SMS. */
        'spike' => [
            'window_minutes' => (int) env('COMMS_SPIKE_WINDOW_MIN', 10),
            'factor'         => (float) env('COMMS_SPIKE_FACTOR', 6),    // × المتوسط المعتاد لنفس المدة
            'min_count'      => (int) env('COMMS_SPIKE_MIN_COUNT', 60),  // ومينفعش أقل من كده أبدًا
            'pause_minutes'  => (int) env('COMMS_SPIKE_PAUSE_MIN', 30),
        ],

        /** بادئات أرقام محظورة (بدون +، مثلًا 20155 أو 96650) — الأدمن يزوّد عليها من الواجهة (settings: comms_blocked_prefixes). */
        'blocked_prefixes' => array_values(array_filter(array_map('trim', explode(',', (string) env('COMMS_BLOCKED_PREFIXES', ''))))),

        /** تقارير التسليم (DLR): السر اللي بيوقّع روابط الـ callback (الافتراضي APP_KEY). غيّره عشان تبطّل الروابط القديمة. */
        'dlr' => [
            'secret'                => env('COMMS_DLR_SECRET'),
            'twilio_verify_signature' => (bool) env('COMMS_DLR_TWILIO_VERIFY', false),
            /** عدد رفض شركات المحمول (anti-spam) في الساعة اللي يطلّع تنبيه عاجل. */
            'anti_spam_alert_per_hour' => (int) env('COMMS_DLR_ANTISPAM_ALERT', 10),
        ],

        /** الاحتفاظ بالبيانات (يوم). التجميع اليومي comm_usage_daily بيفضل دايمًا. */
        'retention' => [
            'messages_days' => (int) env('COMMS_RETAIN_MESSAGES_DAYS', 90),
            'body_days'     => (int) env('COMMS_RETAIN_BODY_DAYS', 30),    // نص الرسايل غير السرية بيتمسح بعد المدة دي
            'events_days'   => (int) env('COMMS_RETAIN_EVENTS_DAYS', 365),
        ],
    ],
];
