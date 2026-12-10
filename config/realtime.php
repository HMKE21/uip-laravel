<?php

/**
 * خطة Pusher الاحتياطي (بند 2) — إعدادات طبقة RealtimeManager.
 *
 * ده الافتراضي بس (من الـ ENV). القيم الفعلية بتتقرأ من جدول realtime_settings
 * (App\Services\Realtime\RealtimeSettings) والـ ENV مجرد fallback.
 *
 * الأوضاع:
 *   reverb : Reverb فقط (السلوك الحالي قبل الخطة)
 *   pusher : Pusher فقط
 *   auto   : Auto-failover — بنبعت للمزوّد النشط (primary لحد ما يقرر المحرك غير كده — بند 6)
 *   both   : الاتنين معاً (كل event يتبعت مرتين) — تحويل مؤقت فقط
 */
return [
    'mode'    => env('REALTIME_MODE', 'reverb'),
    'primary' => env('REALTIME_PRIMARY', 'reverb'),
    // (قديم) كان بيحمل المزوّد النشط في الكاش. من بند 6 الحالة بتتخزن في قاعدة المنصة الأم
    // (FailoverStore) لأن الكاش معزول لكل tenant. المفتاح مبقاش مستخدم (سايبينه عشان أي ENV/كود قديم ما يتكسرش).
    'active_cache_key' => 'realtime:active_provider',

    // مدة (بالثواني) الاحتفاظ بإعدادات DB في ذاكرة الـ process. مهمة للـ queue workers طويلة العمر:
    // أي تعديل من اللوحة بيوصلها خلال المدة دي من غير restart.
    'settings_ttl' => (int) env('REALTIME_SETTINGS_TTL', 10),

    // عتبات محرك القرار (بنود 5-6) — قيم افتراضية، وتتعدّل من اللوحة (DB: threshold.<name>).
    'thresholds' => [
        'failover_fail_rate_pct'        => (int) env('REALTIME_FAILOVER_FAIL_RATE_PCT', 30),   // نسبة فشل الـ publish اللي تعتبر عطل
        'failover_latency_ms'           => (int) env('REALTIME_FAILOVER_LATENCY_MS', 2000),    // latency أعلى منها = بطء
        'failover_consecutive_failures' => (int) env('REALTIME_FAILOVER_CONSECUTIVE', 3),      // فشل متتالي قبل التبديل
        'failback_stable_seconds'       => (int) env('REALTIME_FAILBACK_STABLE_SECONDS', 300), // ثبات Reverb قبل الرجوع له
        'min_dwell_seconds'             => (int) env('REALTIME_MIN_DWELL_SECONDS', 120),       // أقل مدة بين تبديلين (يمنع التذبذب)
        'health_interval_seconds'       => (int) env('REALTIME_HEALTH_INTERVAL_SECONDS', 15),  // فاصل فحص الصحة
        // بند 6 — محرك القرار (FailoverDecision):
        'min_samples'                   => (int) env('REALTIME_FAILOVER_MIN_SAMPLES', 10),     // أقل محاولات إرسال عشان نسبة الفشل تتعدّ
        'client_fail_rate_pct'          => (int) env('REALTIME_FAILOVER_CLIENT_FAIL_RATE_PCT', 50), // نسبة المستخدمين الفاشلين (بشرط enough_evidence)
        'streak_fresh_seconds'          => (int) env('REALTIME_FAILOVER_STREAK_FRESH_SECONDS', 120), // سلسلة فشل إرسال أقدم من كده بتتجاهل
    ],

    // بند 6 — حالة الـ failover (App\Services\Realtime\FailoverStore / FailoverEngine).
    'failover' => [
        // مدة (ثواني) الاحتفاظ بالمزوّد النشط في ذاكرة الـ process (بيتقرا مع كل broadcast).
        'state_ttl'        => (int) env('REALTIME_FAILOVER_STATE_TTL', 3),
        // الاحتفاظ بسجل التبديل (أيام).
        'events_keep_days' => (int) env('REALTIME_FAILOVER_EVENTS_KEEP_DAYS', 90),
        // اجتماع شغّال = started_at موجود ومفيش ended_at/cancelled_at، وبدأ خلال المدة دي (دقايق) — أقدم من كده بنعتبره اتنسى مفتوح.
        'busy_window_minutes' => (int) env('REALTIME_FAILOVER_BUSY_WINDOW_MINUTES', 180),
    ],

    // بند 5 — مراقب الصحة (App\Services\Realtime\HealthStore / HealthProbe / HealthMonitor).
    'health' => [
        // نافذة الحساب (بالدقايق) اللي محرك القرار (بند 6) هيقرا منها نسبة الفشل والـ latency.
        'window_minutes'        => (int) env('REALTIME_HEALTH_WINDOW_MINUTES', 5),
        // نافذة تقارير المتصفحات (بالدقايق) + أقل عدد مستخدمين مختلفين عشان التقارير تتعدّ دليل (صوت واحد مش كفاية).
        'client_window_minutes' => (int) env('REALTIME_HEALTH_CLIENT_WINDOW_MINUTES', 5),
        'client_min_reporters'  => (int) env('REALTIME_HEALTH_CLIENT_MIN_REPORTERS', 3),
        // الاحتفاظ بالعدّادات (بالساعات) قبل ما prune يمسحها.
        'retention_hours'       => (int) env('REALTIME_HEALTH_RETENTION_HOURS', 48),
        // مهلة طلب الفحص (ثواني) — لازم تفضل أقل بكتير من فاصل الفحص.
        'probe_timeout'         => (int) env('REALTIME_HEALTH_PROBE_TIMEOUT', 5),
        // بعد كام ثانية من آخر فحص ناجح نعتبر الفحص نفسه "قديم" (الـ scheduler واقف).
        'probe_stale_seconds'   => (int) env('REALTIME_HEALTH_PROBE_STALE_SECONDS', 180),
        // الفحص بـ publish حقيقي على قناة صحة (بيستهلك رسالة من حصة Pusher، فمقفول افتراضياً له).
        'probe_publish' => [
            'reverb' => filter_var(env('REALTIME_PROBE_PUBLISH_REVERB', true), FILTER_VALIDATE_BOOLEAN),
            'pusher' => filter_var(env('REALTIME_PROBE_PUBLISH_PUSHER', false), FILTER_VALIDATE_BOOLEAN),
        ],
        'probe_channel' => 'realtime-health',
    ],
];
