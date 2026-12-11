<?php

/**
 * Reels — فيديوهات رأسية قصيرة. كل قيمة بتتغير من الـ .env من غير لمس الكود.
 *
 *   REELS_ENABLED          false = الميزة مقفولة بالكامل (افتراضي true).
 *   REELS_MAX_SECONDS      أطول مدة للريل بالثواني (افتراضي 90).
 *   REELS_SOURCE_MAX_SECONDS أطول فيديو يتقبل كمصدر للقص قبل النشر (افتراضي 600 = 10 دقايق؛ الناتج بعد القص لازم يكون ≤ REELS_MAX_SECONDS).
 *   REELS_MIN_SECONDS      أقصر مدة (افتراضي 1).
 *   REELS_MAX_MB           أكبر حجم لملف الفيديو قبل التحويل (افتراضي 200).
 *   REELS_MAX_CAPTION      أقصى طول للكابشن (افتراضي 2200 حرف).
 *   REELS_MAX_TAGS         أقصى عدد وسوم للريل (افتراضي 15).
 *   REELS_DAILY_LIMIT      أقصى عدد ريلز ينشرها المستخدم في اليوم (0 = بلا حد، افتراضي 20).
 *   REELS_PAGE_SIZE        عدد الريلز في كل صفحة فيد (افتراضي 8، أقصى 20).
 *   REELS_VERTICAL_W/H     مقاس الفيديو الرأسي بعد التحويل (افتراضي 720x1280).
 *   REELS_CROP_MODE        pad = نحط خلفية مموّهة حوالين الفيديو الأفقي (افتراضي) | crop = نقص من الجوانب.
 *   REELS_ENCODE_TIMEOUT   أقصى ثواني لتحويل ريل واحد (افتراضي 240).
 *   REELS_SIGNED_TTL       عمر رابط الفيديو الموقّع بالثواني (افتراضي 3600 = ساعة؛ الرابط بيفضل ثابت طول النافذة دي عشان المتصفح يستخدم الكاش ومينزّلش الفيديو تاني).
 *   REELS_MAX_KBPS         أقصى معدّل بيانات للفيديو بعد التحويل بالكيلوبت/ث (افتراضي 1800؛ بيقلّل حجم الريل وبالتالي استهلاك النت).
 *   REELS_AUTO_HIDE_REPORTS  عدد البلاغات المختلفة (pending) اللي بتوقّف الريل لحد مراجعة الأدمن (0 = إيقاف الميزة، افتراضي 5).
 *   REELS_FEEDBACK_DAILY   أقصى عدد بلاغات "شيء ما لا يعمل" للمستخدم في اليوم (افتراضي 10).
 */
return [
    'enabled'        => filter_var(env('REELS_ENABLED', true), FILTER_VALIDATE_BOOL),
    'max_seconds'    => max(5, (int) env('REELS_MAX_SECONDS', 90)),
    'source_max_seconds' => max(5, (int) env('REELS_SOURCE_MAX_SECONDS', 600)),
    'min_seconds'    => max(1, (int) env('REELS_MIN_SECONDS', 1)),
    'max_mb'         => max(1, (int) env('REELS_MAX_MB', 200)),
    'max_caption'    => max(50, (int) env('REELS_MAX_CAPTION', 2200)),
    'max_tags'       => max(0, (int) env('REELS_MAX_TAGS', 15)),
    'daily_limit'    => max(0, (int) env('REELS_DAILY_LIMIT', 20)),
    'page_size'      => min(20, max(1, (int) env('REELS_PAGE_SIZE', 8))),
    'vertical_w'     => max(240, (int) env('REELS_VERTICAL_W', 720)),
    'vertical_h'     => max(426, (int) env('REELS_VERTICAL_H', 1280)),
    'crop_mode'      => in_array(strtolower((string) env('REELS_CROP_MODE', 'pad')), ['pad', 'crop'], true) ? strtolower((string) env('REELS_CROP_MODE', 'pad')) : 'pad',
    'encode_timeout' => max(30, (int) env('REELS_ENCODE_TIMEOUT', 240)),
    'max_kbps'       => max(500, (int) env('REELS_MAX_KBPS', 1800)),
    'signed_ttl'     => max(60, (int) env('REELS_SIGNED_TTL', 3600)),

    'visibilities'   => ['public', 'followers', 'private'],
    'comments_modes' => ['everyone', 'followers', 'none'],

    // قايمة الثلاث نقاط (بند 6)
    'report_reasons'      => ['spam', 'harassment', 'hate', 'violence', 'sexual', 'misinformation', 'copyright', 'other'],
    'hide_reasons'        => ['not_interested', 'seen_too_much', 'irrelevant', 'other'],
    'feedback_categories' => ['playback', 'audio', 'upload', 'comments', 'subtitles', 'other'],
    'playback_speeds'     => [0.5, 0.75, 1, 1.25, 1.5, 2],
    'auto_hide_reports'   => max(0, (int) env('REELS_AUTO_HIDE_REPORTS', 5)),
    'feedback_daily'      => max(1, (int) env('REELS_FEEDBACK_DAILY', 10)),
];
