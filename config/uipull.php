<?php

/**
 * UIPull — تحميل فيديو/صوت/صورة من لينك (يوتيوب وغيره) جوّه "جهازي" (My PC). كل قيمة بتتغير من الـ .env بدون لمس الكود.
 *
 *   UIPULL_ENABLED          false = الميزة مقفولة بالكامل (افتراضي true).
 *   UIPULL_YTDLP_BIN        مسار yt-dlp لو مركّب بنفسك (فاضي = UIPullBinary بينزّله لوحده ويحدّثه).
 *   UIPULL_AUTO_INSTALL     true (افتراضي) = لو yt-dlp مش موجود، نزّله من GitHub Releases أوتوماتيك.
 *   UIPULL_UPDATE_HOURS     كل كام ساعة يتحدّث yt-dlp (المواقع بتغيّر نفسها، فالتحديث ضروري). 0 = بلا تحديث تلقائي.
 *   UIPULL_BIN_DIR          مجلد تخزين الـ binary (افتراضي storage/app/uipull/bin — ويتحفظ لو storage/app مربوط بـ Volume).
 *   UIPULL_TMP_DIR          مجلد التحميل المؤقت قبل النقل لـ My PC (افتراضي storage/app/uipull/tmp).
 *   UIPULL_COOKIES_FILE     ملف cookies بصيغة Netscape (لو يوتيوب طلب تسجيل دخول من IP السيرفر). فاضي = بلا cookies.
 *   UIPULL_PROXY            proxy للتحميل (http://user:pass@host:port أو socks5://127.0.0.1:40000). ممكن أكتر من واحد مفصولين بفاصلة
 *                           (بيتوزّعوا عشوائيًا). حل لو IP السيرفر (داتا سنتر زي AWS) محظور من يوتيوب.
 *   UIPULL_PROXY_HOSTS      لو مضبوطة (مثلًا youtube.com,youtu.be,vimeo.com) الـ proxy بيتستخدم للدومينات دي بس؛ فاضي = لكل المواقع.
 *   UIPULL_COOKIES_FILE     (فوق) لو فاضي بنستخدم الملف اللي اتحفظ بـ php artisan uipull:cookies import (storage/app/uipull/cookies.txt).
 *   UIPULL_JS_RUNTIME       runtime جافاسكريبت لـ yt-dlp (مثلًا deno أو node) — يوتيوب بيحتاجه في النسخ الحديثة. فاضي = الافتراضي.
 *   UIPULL_DAILY_LIMIT      أقصى عدد تحميلات لكل مستخدم في اليوم (0 = بلا حد).
 *   UIPULL_MAX_ACTIVE       أقصى عدد تحميلات شغالة في نفس الوقت لكل مستخدم.
 *   UIPULL_MAX_MB           أكبر حجم لملف واحد.
 *   UIPULL_MAX_MINUTES      أطول مدة فيديو/صوت مسموحة.
 *   UIPULL_ANALYZE_TIMEOUT  ثواني الانتظار لتحليل الرابط.
 *   UIPULL_DOWNLOAD_TIMEOUT أقصى ثواني للتحميل الواحد (افتراضي 700). لازم يكون أقل من --timeout بتاع الـ queue worker
 *                           ومن DB_QUEUE_RETRY_AFTER (780 عندكم)، وإلا الـ job بيتقتل أو بيتكرر.
 *   UIPULL_IDLE_TIMEOUT     ثواني بدون أي تقدّم يتحسب بعدها التحميل معلّق ويتقفل (افتراضي 90).
 *   UIPULL_BLOCKED_HOSTS    دومينات ممنوعة (مفصولة بفاصلة) — الدومين واللواحق بتاعته.
 *   UIPULL_FOLDER           اسم المجلد في My PC اللي بتتحفظ فيه التحميلات.
 *   UIPULL_KEEP_JOBS_DAYS   مدة الاحتفاظ بسجل التحميلات المنتهية.
 *   UIPULL_SCRAPE_PREVIEW_UA true (افتراضي) = لو الصفحة مفيهاش ميديا للمتصفح العادي، نجرّب نفتحها بهوية "معاينة الروابط" (og tags للمحتوى العام).
 */
return [
    'enabled'          => filter_var(env('UIPULL_ENABLED', true), FILTER_VALIDATE_BOOL),
    'ytdlp_bin'        => trim((string) env('UIPULL_YTDLP_BIN', '')),
    'auto_install'     => filter_var(env('UIPULL_AUTO_INSTALL', true), FILTER_VALIDATE_BOOL),
    'update_hours'     => max(0, (int) env('UIPULL_UPDATE_HOURS', 24)),
    'bin_dir'          => trim((string) env('UIPULL_BIN_DIR', '')) ?: storage_path('app/uipull/bin'),
    'tmp_dir'          => trim((string) env('UIPULL_TMP_DIR', '')) ?: storage_path('app/uipull/tmp'),
    'cookies_file'     => trim((string) env('UIPULL_COOKIES_FILE', '')),
    'proxy'            => trim((string) env('UIPULL_PROXY', '')),
    'proxy_hosts'      => array_values(array_filter(array_map(
        static fn ($h) => strtolower(trim($h)),
        explode(',', (string) env('UIPULL_PROXY_HOSTS', ''))
    ))),
    // cookies اللي اتحفظت بالأمر uipull:cookies (مش في public، وبصلاحيات 600).
    'cookies_stored'   => storage_path('app/uipull/cookies.txt'),
    'js_runtime'       => trim((string) env('UIPULL_JS_RUNTIME', '')),
    'daily_limit'      => max(0, (int) env('UIPULL_DAILY_LIMIT', 20)),
    'max_active'       => max(1, (int) env('UIPULL_MAX_ACTIVE', 2)),
    'max_mb'           => max(1, (int) env('UIPULL_MAX_MB', 500)),
    'max_minutes'      => max(1, (int) env('UIPULL_MAX_MINUTES', 180)),
    'analyze_timeout'  => max(10, (int) env('UIPULL_ANALYZE_TIMEOUT', 60)),
    'download_timeout' => max(60, (int) env('UIPULL_DOWNLOAD_TIMEOUT', 700)),
    'idle_timeout'     => max(20, (int) env('UIPULL_IDLE_TIMEOUT', 90)),
    'blocked_hosts'    => array_values(array_filter(array_map(
        static fn ($h) => strtolower(trim($h)),
        explode(',', (string) env('UIPULL_BLOCKED_HOSTS', ''))
    ))),
    'folder'           => trim((string) env('UIPULL_FOLDER', 'UIPE Pull')) ?: 'UIPE Pull',
    'keep_jobs_days'   => max(1, (int) env('UIPULL_KEEP_JOBS_DAYS', 30)),
    'scrape_preview_ua' => filter_var(env('UIPULL_SCRAPE_PREVIEW_UA', true), FILTER_VALIDATE_BOOL),

    // صيغ الصوت والفيديو والجودات اللي بنعرضها للطالب (الجودة الفعلية بتتحدد من اللي الرابط بيوفّره).
    'video_heights'    => [2160, 1440, 1080, 720, 480, 360, 240, 144],
    'audio_formats'    => ['mp3', 'm4a'],
    'audio_bitrates'   => [320, 192, 128, 64],
];
