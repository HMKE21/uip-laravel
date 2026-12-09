<?php

/**
 * فحص المحتوى (Content Safety) — ممنوع أي محتوى غير لائق / حسّاس في كل المنصة.
 *
 * الطبقات:
 *  1) نصوص: قاموس عربي/إنجليزي/عربيزي بيتطبّق على كل كتابة (رسائل، منشورات، تعليقات، بروفايل، مشاريع…) + أي اسم ملف.
 *  2) GIF/ملصقات: بحث + عنوان + تصنيف Giphy (G / PG بس افتراضيًا) + إعادة تحقق وقت الإرسال.
 *  3) صور/فيديو/GIF: فحص بالمحتوى عبر مزوّد خارجي (OpenAI Moderation مجاني، أو Sightengine) — لازم مفتاح في .env.
 *  4) data:image المدفوعة جوه نصوص (محرر الوورد، الستوري…) بتتفحص كمان.
 *
 * كل حاجة بتتسجّل في content_safety_events ويظهر للأدمن في Admin → Content Safety.
 */
return [
    'enabled' => (bool) env('CONTENT_SAFETY_ENABLED', true),

    // auto | openai | sightengine | none   (auto = أول مزوّد مفتاحه موجود)
    'provider' => env('CONTENT_SAFETY_PROVIDER', 'auto'),

    // لو المزوّد متظبط وفشل (timeout/خطأ): false = نرفض الملف (الأحوط)، true = نسمح ونسجّل تحذير.
    'fail_open' => (bool) env('CONTENT_SAFETY_FAIL_OPEN', false),

    // true = لو مفيش مزوّد صور متظبط، نرفض رفع أي صورة/فيديو/GIF (مش مستحسن إلا لو عايز أقصى تشدد).
    'require_image_scanner' => (bool) env('CONTENT_SAFETY_REQUIRE_IMAGE_SCANNER', false),

    'openai' => [
        'key'   => env('CONTENT_SAFETY_OPENAI_KEY', env('OPENAI_API_KEY', '')),
        'model' => env('CONTENT_SAFETY_OPENAI_MODEL', 'omni-moderation-latest'),
    ],
    'sightengine' => [
        'user'   => env('SIGHTENGINE_API_USER', ''),
        'secret' => env('SIGHTENGINE_API_SECRET', ''),
    ],

    // عتبات الحجب (0..1) — أقل = أشد.
    'thresholds' => [
        'sexual'          => (float) env('CONTENT_SAFETY_T_SEXUAL', 0.30),
        'sexual_minors'   => (float) env('CONTENT_SAFETY_T_MINORS', 0.02),
        'violence_graphic' => (float) env('CONTENT_SAFETY_T_GORE', 0.55),
        'suggestive'      => (float) env('CONTENT_SAFETY_T_SUGGESTIVE', 0.50), // Sightengine very_suggestive
        'suggestive_mid'  => (float) env('CONTENT_SAFETY_T_SUGGESTIVE_MID', 0.70), // Sightengine suggestive (صور إيحائية)
    ],

    // true = يسجّل درجات الفاحص لكل صورة في storage/logs (لظبط العتبات). اقفله بعد الظبط.
    'debug' => (bool) env('CONTENT_SAFETY_DEBUG', false),

    // أقصى حجم ملف بنفحصه (MB) — الأكبر بيتفحص على إطارات بس (فيديو) أو بيترفض لو صورة.
    'max_scan_mb' => (int) env('CONTENT_SAFETY_MAX_SCAN_MB', 25),
    'timeout'     => (int) env('CONTENT_SAFETY_TIMEOUT', 12),

    // ffmpeg: بنقرأ المسار من هنا (مش env() مباشرة) عشان يشتغل مع php artisan config:cache.
    'ffmpeg_path'          => env('FFMPEG_PATH', ''),
    'ffprobe_path'         => env('FFPROBE_PATH', ''),
    // نسخة ffmpeg تانية بتتجرّب لو الأولى مش بتفك الكودك (مثلًا ffmpeg-free بتاع Amazon Linux مفيهوش HEVC).
    'ffmpeg_fallback_path' => env('FFMPEG_FALLBACK_PATH', '/usr/local/bin/ffmpeg'),
    // لو ffmpeg فشل يفك الفيديو: ابعت الفيديو كله لفاحص الفيديو عند Sightengine (≤ دقيقة و≤ الحجم ده).
    'video_api_fallback'   => (bool) env('CONTENT_SAFETY_VIDEO_API_FALLBACK', true),
    'video_api_max_mb'     => (int) env('CONTENT_SAFETY_VIDEO_API_MAX_MB', 50),

    // مسارات مستثناة بالكامل (مفيش فحص نص/ملفات): مصادقة، إشارات المكالمات، الامتحانات (إجابات/كاميرا مراقبة)، تشغيل الكود.
    'skip_paths' => [
        'api/v1/auth/*', 'api/v1/secure/*', 'api/v1/realtime/*', 'api/v1/session/*', 'api/v1/activity/*',
        'api/v1/app/client-report', 'api/v1/messaging/calls/*/signal', 'api/v1/messaging/presence/*',
        'api/v1/attempts/*/answers/*', 'api/v1/attempts/*/snapshots', 'api/v1/attempts/*/security-events', 'api/v1/attempts/*/heartbeat',
        'api/v1/zipbench/*', 'api/v1/terminal/*', 'api/v1/sandbox/*', 'api/v1/code/run*',
        // الأدمن بيكتب كلمات ممنوعة هنا + المستخدم لازم يقدر يبلّغ عن محتوى مسيء بنص صريح => مستثنى.
        'api/v1/admin/content-safety*', 'api/v1/admin/chat-media*',
        // UIPull Site logins: الـ cookies.txt توكنات عشوائية بتطابق القاموس بالصدفة (422) — الأدمن بس بيكتب هنا والأسرار مشفّرة.
        'api/v1/admin/uipull/control/logins*', 'api/v1/content-appeals*', 'api/v1/admin/content-appeals*', 'api/v1/*report*', 'api/v1/*abuse*', 'api/v1/security/*',
    ],

    // مسارات مفيهاش فحص صور (كاميرا مراقبة الامتحان: وش الطالب + خصوصية) — النصوص لسه بتتفحص.
    'skip_image_paths' => ['api/v1/attempts/*/snapshots', 'api/v1/exams/*/attempts/*/identity-review', 'api/v1/meetings/*/recordings*'],

    // أسماء حقول مش بتتفحص أبدًا.
    'skip_fields' => '/^(password|password_confirmation|current_password|new_password|token|refresh_token|access_token|otp|code|secret|signature|hash|sdp|candidate|payload|sessionDescription|email|_token|challenge_token|device_id|fingerprint)$/i',

    // حقول بتتطبّق عليها الطبقة الأشد (اسم/عنوان قصير ظاهر للكل): tier1 + tier2.
    'strict_fields' => '/^(full_name|name|first_name|last_name|username|nickname|display_name|headline|pack_name|sticker_name|group_name)$/i',

    // كلمات إضافية (CSV) بتتحجب في كل مكان / أو بتتسمح (استثناء) — من .env من غير deploy للكود.
    'extra_block' => env('CONTENT_SAFETY_EXTRA_WORDS', ''),
    'allow'       => env('CONTENT_SAFETY_ALLOW_WORDS', ''),

    // مراجعة الأدمن: نسخة الملف المحجوب بتتحفظ في storage/app/private/csafe-quarantine وبتتمسح تلقائي.
    'quarantine_enabled'  => (bool) env('CONTENT_SAFETY_QUARANTINE', true),
    'quarantine_max_mb'   => (int) env('CONTENT_SAFETY_QUARANTINE_MAX_MB', 100),
    'quarantine_days'     => (int) env('CONTENT_SAFETY_QUARANTINE_DAYS', 30),

    // عدد المخالفات في 24 ساعة اللي يطلّع تنبيه للأدمن.
    'strike_alert' => (int) env('CONTENT_SAFETY_STRIKE_ALERT', 5),

    // حساب الأدمن اللي بيظهر للمستخدم في تحذير الحجب (id). فاضي = أول أدمن نشط.
    'contact_admin_id' => (int) env('CONTENT_SAFETY_CONTACT_ADMIN_ID', 0),

    // Giphy: أعلى تصنيف مسموح (g | pg | pg-13). مفيش 'r' أبدًا.
    'gif_max_rating' => env('CONTENT_SAFETY_GIF_MAX_RATING', 'pg'),

    // true = نتايج الـ GIF من القنوات الموثّقة في Giphy بس (أشد أمانًا؛ تصنيف Giphy للـ GIFs المرفوعة بيحطّه أي حد وبيبقى غلط كتير).
    'gif_verified_only' => (bool) env('CONTENT_SAFETY_GIF_VERIFIED_ONLY', false),

    // Lexicon Hub (قوايم محظورة ضخمة كهاشات من موقع static) — `php artisan lexicon:sync` بينزّلها ويتحقق منها ويحفظها محليًا،
    // والفحص بيتم محليًا في ContentLexicon (مفيش نص مستخدم بيتبعت للـ Hub). مفيش URLs = الميزة مقفولة والقاموس المدمج بس شغّال.
    'remote' => [
        // أول رابط = أساسي، والباقي احتياطي (مفصولين بفاصلة). الرابط الأساسي للموقع من غير /v1، مثلًا https://user.github.io/repo
        'urls' => array_values(array_filter(array_map('trim', explode(',', (string) env('CONTENT_SAFETY_REMOTE_URLS', ''))))),
        // نفس LEXICON_SIGN_KEY بتاع الـ Hub. من غيره الـ sync بيرفض (مفيش ثقة في قوايم من غير توقيع).
        'key' => env('CONTENT_SAFETY_REMOTE_KEY', ''),
        'timeout' => (int) env('CONTENT_SAFETY_REMOTE_TIMEOUT', 30),
        // أي تحديث بيصغّر قايمة الدومينات (أو الكلمات العامة) لأقل من النسبة دي من المثبّت = مرفوض.
        'min_ratio' => (float) env('CONTENT_SAFETY_REMOTE_MIN_RATIO', 0.5),
        'min_domains' => (int) env('CONTENT_SAFETY_REMOTE_MIN_DOMAINS', 1000),
        // للتجربة المحلية بس: السماح بـ http://
        'allow_http' => (bool) env('CONTENT_SAFETY_REMOTE_ALLOW_HTTP', false),
        // مكان التخزين (افتراضي storage/app/lexicon)
        'path' => env('CONTENT_SAFETY_REMOTE_PATH', ''),
    ],
];
