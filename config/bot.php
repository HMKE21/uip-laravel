<?php
/**
 * UIPE Bot — بوت المحادثة (موقع + Telegram) + بوت التنبيهات الأمنية (UIPE Security Alerts Bot). كل القيم تتغيّر من .env من غير تعديل كود.
 * شوف BOT-README.md.
 */
return [
    'enabled' => (bool) env('BOT_ENABLED', true),
    'name'    => env('BOT_NAME', 'UIPE Assistant'),

    // لو الـ AI مش متظبّط (AI_FEATURES_ENABLED/AI_API_KEY) البوت بيكمّل من قاعدة المعرفة لوحدها.
    'use_llm' => (bool) env('BOT_USE_LLM', true),

    // عتبات الثقة (0..1) للمطابقة على قاعدة المعرفة.
    'direct_answer_score' => (float) env('BOT_DIRECT_SCORE', 0.82), // أعلى منها: رد مباشر من القاعدة من غير LLM
    'context_min_score'   => (float) env('BOT_CONTEXT_MIN', 0.22),  // أقل منها: الـ entry مش بتتبعت كسياق للـ LLM
    'offline_min_score'   => (float) env('BOT_OFFLINE_MIN', 0.45),  // لو مفيش LLM: أقل ثقة نرد بيها من القاعدة

    'history_turns'  => (int) env('BOT_HISTORY_TURNS', 4),    // آخر كام رسالة تتبعت للـ LLM كسياق محادثة (أقل = أسرع)
    'context_items'  => (int) env('BOT_CONTEXT_ITEMS', 4),    // أقصى عدد entries من القاعدة في برومبت الـ LLM
    'context_chars'  => (int) env('BOT_CONTEXT_CHARS', 1100), // أقصى حروف من إجابة كل entry في البرومبت
    'max_input_chars' => (int) env('BOT_MAX_INPUT', 1200),
    'max_tokens'     => (int) env('BOT_MAX_TOKENS', 520),

    // ── سرعة ──
    // مهلة الـ LLM (ثواني) — بعدها بنرد من القاعدة. الستريمينج: مهلة كلية + أقصى صمت بين أجزاء الرد.
    'llm_timeout'      => (int) env('BOT_LLM_TIMEOUT', 20),
    'llm_stream_total' => (int) env('BOT_LLM_STREAM_TOTAL', 45),
    'llm_idle'         => (int) env('BOT_LLM_IDLE', 12),
    // كاش نتايج البحث وإجابات الـ LLM لأول سؤال في الجلسة (ثواني، 0 = مقفول). بيتمسحوا تلقائيًا لما القاعدة تتعدّل.
    'search_cache_ttl' => (int) env('BOT_SEARCH_CACHE_TTL', 600),
    'answer_cache_ttl' => (int) env('BOT_ANSWER_CACHE_TTL', 1800),
    // لو أحسن نتيجة من المرشّحين أقل من كده نعمل مسح كامل للقاعدة (بيمسك الأخطاء الإملائية).
    'full_scan_below'  => (float) env('BOT_FULL_SCAN_BELOW', 0.5),
    // سؤال توضيحي (من غير LLM): لو أول موضوعين فرقهم أقل من ده نسأل المستخدم يقصد أنهي.
    'clarify_gap'      => (float) env('BOT_CLARIFY_GAP', 0.05),
    'temperature'    => (float) env('BOT_TEMPERATURE', 0.3),
    'index_ttl'      => (int) env('BOT_INDEX_TTL', 300),      // ثواني كاش فهرس القاعدة

    // حدود الاستخدام (طلب/دقيقة) لكل زائر.
    'rate_limit_web'      => (int) env('BOT_RATE_WEB', 20),
    'rate_limit_telegram' => (int) env('BOT_RATE_TELEGRAM', 25),

    // ── موديل UIPE الصغير المحلي (llama.cpp، متوافق مع OpenAI) — مقفول افتراضيًا. شوف LOCAL-LLM.md ──
    'local_llm' => [
        'enabled'    => (bool) env('BOT_LOCAL_LLM_ENABLED', false),
        'base_url'   => rtrim((string) env('BOT_LOCAL_LLM_URL', 'http://127.0.0.1:9932/v1'), '/'),
        'api_key'    => env('BOT_LOCAL_LLM_KEY', ''),       // نفس قيمة --api-key في llama-server (لو مفيش، سيبه فاضي)
        'model'      => env('BOT_LOCAL_LLM_MODEL', 'uipe-assistant'),
        'timeout'    => (int) env('BOT_LOCAL_LLM_TIMEOUT', 45),
        'max_tokens' => (int) env('BOT_LOCAL_LLM_MAX_TOKENS', 300),
        'context_items' => (int) env('BOT_LOCAL_LLM_CONTEXT_ITEMS', 3),   // التدريب كان لحد 3 مقتطفات
        'context_chars' => (int) env('BOT_LOCAL_LLM_CONTEXT_CHARS', 1000), // لازم = --context-chars وقت بناء الداتاسيت
        // لو الموديل رفض والقاعدة واثقة بالقدر ده: نرد من القاعدة.
        'override_min_score' => (float) env('BOT_LOCAL_LLM_OVERRIDE_SCORE', 0.45),
    ],

    'site_url' => rtrim((string) env('BOT_SITE_URL', env('FRONTEND_URL', 'https://uip-nub.vercel.app')), '/'),

    'telegram' => [
        'enabled'        => (bool) env('TELEGRAM_BOT_ENABLED', true),
        // true = المعالجة جوّه نفس الطلب (استخدمه لو الاستضافة مش بتشغّل after-response: FrankenPHP/Octane/worker).
        'sync'           => (bool) env('TELEGRAM_SYNC', false),
        // توكن البوت من BotFather. لو فاضي بنحاول نقراه من قناة Telegram المتظبّطة في قنوات التصعيد.
        'token'          => env('TELEGRAM_BOT_TOKEN', ''),
        'username'       => env('TELEGRAM_BOT_USERNAME', 'uipe_security_alerts_bot'),
        // سر الـ webhook: Telegram بيبعته في الهيدر X-Telegram-Bot-Api-Secret-Token (حروف/أرقام/_/- بس، لحد 256).
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET', ''),
        // chat ids (مفصولة بفاصلة) مسموح لها بأوامر الأمان فورًا. غير كده لازم /link <code> من بورتال الأمان.
        'admin_chat_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('TELEGRAM_ADMIN_CHAT_IDS', ''))))),
        // التنبيهات التلقائية: أقل خطورة تتبعت (low|medium|high|critical — info=low و warning=medium). الافتراضي medium = نشاط مشبوه فأعلى.
        'push_min_severity' => env('TELEGRAM_PUSH_MIN_SEVERITY', 'medium'),
        // أقل خطورة لحادثة جديدة تتبعت (محتاجة تدخل).
        'push_incident_min_severity' => env('TELEGRAM_PUSH_INCIDENT_MIN_SEVERITY', 'high'),
        // إشعار عند حظر عنوان IP جديد (يدوي أو تلقائي).
        'push_ip_blocks' => (bool) env('TELEGRAM_PUSH_IP_BLOCKS', true),
        // تنبيهات صحة السيرفر (health_*) مش تنبيهات أمنية — مستبعدة افتراضيًا.
        'push_include_health' => (bool) env('TELEGRAM_PUSH_INCLUDE_HEALTH', false),
        'push_dedupe_minutes' => (int) env('TELEGRAM_PUSH_DEDUPE_MIN', 10),
        'push_incident_resolved' => (bool) env('TELEGRAM_PUSH_RESOLVED', true),
        'daily_summary_time' => env('TELEGRAM_DAILY_SUMMARY_AT', '08:00'),
        // التقرير الأسبوعي: اليوم (0=الأحد … 6=السبت) والوقت.
        'weekly_report_day'  => (int) env('TELEGRAM_WEEKLY_REPORT_DAY', 6),
        'weekly_report_time' => env('TELEGRAM_WEEKLY_REPORT_AT', '09:00'),
        'link_code_ttl_minutes' => (int) env('TELEGRAM_LINK_TTL_MIN', 10),
    ],

    // ── بوت المحادثة العام (بوت تليجرام تاني منفصل عن بوت الأمان) ──
    // أنشئه من BotFather (مثلاً @UIPE_Assistant_bot) وحط التوكن هنا. لو التوكن فاضي البوت التاني بيفضل مقفول.
    'chat_bot' => [
        'enabled'        => (bool) env('TELEGRAM_CHAT_BOT_ENABLED', true),
        'token'          => env('TELEGRAM_CHAT_BOT_TOKEN', ''),
        'username'       => env('TELEGRAM_CHAT_BOT_USERNAME', 'UIPE_Assistant_bot'),
        'webhook_secret' => env('TELEGRAM_CHAT_WEBHOOK_SECRET', ''),
    ],

    // ── إرسال التقارير/الملفات/الصور لرقم موبايل عبر بوت الأمان ──
    // تليجرام مبيسمحش للبوت يبعت لرقم من غير ما صاحب الرقم يفتح البوت ويشارك رقمه (زرار "مشاركة رقمي").
    // المستخدم بيسجّل الرقم في الموقع → صاحب الرقم يشاركه مع البوت مرة → الإرسال يشتغل.
    'delivery' => [
        'enabled'              => (bool) env('BOT_DELIVERY_ENABLED', true),
        // كود الدولة اللي بيتضاف للأرقام المحلية اللي بتبدأ بصفر (20 = مصر).
        'default_country_code' => env('BOT_DELIVERY_COUNTRY_CODE', '20'),
        // أقصى حجم للملف الواحد (Telegram بيسمح بـ 50MB للرفع من البوت).
        'max_file_mb'          => (int) env('BOT_DELIVERY_MAX_FILE_MB', 45),
        'max_files_per_send'   => (int) env('BOT_DELIVERY_MAX_FILES', 10),
        'max_recipients_per_user' => (int) env('BOT_DELIVERY_MAX_RECIPIENTS', 30),
        // حد الإرسال لكل مستخدم في الدقيقة.
        'rate_per_minute'      => (int) env('BOT_DELIVERY_RATE', 12),
    ],

    // فهم اللغة: تفعيل التوسعة بالمرادفات + سياق المتابعة ("وبعدين؟" / "طب والدكتور؟").
    'nlu' => [
        'synonyms'         => (bool) env('BOT_NLU_SYNONYMS', true),
        'followup'         => (bool) env('BOT_NLU_FOLLOWUP', true),
        'franco'           => (bool) env('BOT_NLU_FRANCO', true),   // قاموس فرانكو-آراب (mashro3 / arfa3…)
        'followup_max_tokens' => (int) env('BOT_NLU_FOLLOWUP_MAX_TOKENS', 3),
    ],
];
