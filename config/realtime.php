<?php

/**
 * خطة Pusher الاحتياطي (بند 2) — إعدادات طبقة RealtimeManager.
 *
 * ده الافتراضي بس (من الـ ENV). في بند 3 القيم دي هتتقرأ من DB (لوحة الأدمن)
 * ويبقى الـ ENV مجرد fallback. كل القراءة بتتم من مكان واحد:
 * App\Services\Realtime\RealtimeManager::settings().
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
];
