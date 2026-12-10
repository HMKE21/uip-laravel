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
    // مفتاح الكاش اللي بيحمل المزوّد النشط في وضع auto (بيكتبه محرك القرار في بند 6).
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
    ],
];
