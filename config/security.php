<?php
/**
 * نسخة من config/security.php القديمة — الأجزاء المستخدمة في بند 2
 * (Infra) بس: rate_limit_per_min (fallback الـ UipRateLimitMiddleware)
 * وsecurity_headers (UipSecurityHeadersMiddleware). csrf_enabled مش
 * منقول: الـ access token Bearer (مفيش CSRF عليه)، لكن الـ refresh
 * token بقى في كوكي HttpOnly فـ refresh/logout محميين بـ double-submit CSRF
 * (X-CSRF-Token) + SameSite — شوف App\Support\AuthCookies. geoip بند 25 batch 3 (Country
 * Restrictions) — نفس مفاتيح القديمة بالظبط، GeoIpService بيقراها.
 */

return [
    // مفاتيح المصادقة: كلها هنا (مش env() جوه الكود) عشان `php artisan config:cache` ميكسرش الدخول
    // (env() بترجّع null لما الكونفيج يتكاشّى => JWT_SECRET فاضي => كل الـ API يقع 500).
    'jwt' => [
        'secret'         => env('JWT_SECRET'),
        'enc_key'        => env('JWT_ENC_KEY'),
        'enc_key_prev'   => env('JWT_ENC_KEY_PREV'),
        'access_ttl'     => (int) env('JWT_ACCESS_TTL', 900),
        'refresh_ttl'    => (int) env('JWT_REFRESH_TTL', 1209600),
        'require_sid'    => filter_var(env('AUTH_REQUIRE_SID', false), FILTER_VALIDATE_BOOLEAN),
        'require_sealed' => filter_var(env('AUTH_REQUIRE_SEALED', false), FILTER_VALIDATE_BOOLEAN),
    ],
    'cors_allowed_origins'  => (string) env('CORS_ALLOWED_ORIGINS', ''),
    'auth_allowed_origins'  => (string) env('AUTH_ALLOWED_ORIGINS', ''),
    'trust_only_last_xff'   => filter_var(env('TRUST_ONLY_LAST_XFF', true), FILTER_VALIDATE_BOOLEAN),
    'cookie' => [
        'samesite'           => (string) env('AUTH_COOKIE_SAMESITE', 'strict'),
        'samesite_device'    => (string) env('AUTH_COOKIE_SAMESITE', 'lax'),
        'secure'             => env('AUTH_COOKIE_SECURE'),
        'domain'             => (string) env('AUTH_COOKIE_DOMAIN', ''),
        'allow_body_refresh' => filter_var(env('AUTH_ALLOW_BODY_REFRESH', true), FILTER_VALIDATE_BOOLEAN),
        'refresh_transport'  => (string) env('AUTH_REFRESH_TRANSPORT', 'cookie'),
    ],

    'rate_limit_per_min' => (int) env('RATE_LIMIT_PER_MIN', 60),

    // سقف مستقل لطلبات محاولة الامتحان الشغالة (attempts/{id}/answers|security-events|submit)
    // — أعلى من العام عشان الحفظ التلقائي ميتعطّلش بـ 429 في نص الامتحان.
    'exam_attempt_rate_limit_per_min' => (int) env('EXAM_ATTEMPT_RATE_LIMIT_PER_MIN', 240),

    'security_headers' => [
        'X-Frame-Options'        => 'DENY',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy'        => 'strict-origin-when-cross-origin',
        // الـ API بيرجّع JSON/ملفات بس: لو رد اتفتح كصفحة، أي سكريبت/frame ممنوع.
        'Content-Security-Policy' => "default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
        'Strict-Transport-Security' => 'max-age=31536000; includeSubDomains',
        'Permissions-Policy'     => 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()',
        'Cross-Origin-Opener-Policy' => 'same-origin',
    ],

    // سر مشترك مع Vercel (نفس القيمة في UIP_PROXY_SECRET على Vercel وRailway) —
    // بيوقّع الـ IP الحقيقي للمستخدم، شوف UipTrustedClientIpMiddleware.
    'proxy_secret' => (string) env('UIP_PROXY_SECRET', ''),

    // رموز OTP (تأكيد الإيميل، نسيان كلمة السر، استرجاع الحساب، "مش أنا"): حد على الحساب كله مش على الرمز الواحد.
    // max_wrong غلطة => حظر block_minutes دقيقة. أكتر من max_sends رمز في send_window_minutes دقيقة => نفس الحظر.
    // دي القيم الافتراضية؛ الأدمن يقدر يغيّرها من Admin > Platform Policy > OTP protection من غير .env (Reset بيرجّعها لهنا).
    'otp' => [
        'max_wrong'           => (int) env('OTP_MAX_WRONG', 5),
        'block_minutes'       => (int) env('OTP_BLOCK_MINUTES', 10),
        'max_sends'           => (int) env('OTP_MAX_SENDS', 5),
        'send_window_minutes' => (int) env('OTP_SEND_WINDOW_MINUTES', 60),
    ],

    // دخول دائم (زي فيسبوك): عمر الـ refresh token لما "Persistent sign-in" شغّال في Admin > Platform Policy.
    // بيتجدد مع كل استخدام. المتصفحات بتقص الكوكي عند ~400 يوم، فالسنة هي الحد العملي.
    'persistent_refresh_ttl' => (int) env('PERSISTENT_REFRESH_TTL', 31536000),

    // حد الأجهزة الافتراضي لأي دور الأدمن مظبطش له رقم من Admin > Platform Policy > Devices per account:
    // enabled=true => جهاز واحد لكل حساب، enabled=false (SINGLE_SESSION_ENFORCED=false) => بلا حد.
    // الأدمن بيغيّر الرقم لكل دور من الداشبورد من غير deploy.
    'single_session' => [
        'enabled'      => filter_var(env('SINGLE_SESSION_ENFORCED', true), FILTER_VALIDATE_BOOLEAN),
        'live_seconds' => (int) env('SESSION_LIVE_SECONDS', 120),
    ],

    // تفعيل حساب pending من غير لينك الإيميل (زرار "فعّل حسابي دلوقتي" في صفحة الدخول). always | outage | off
    'email_activation_fallback' => env('EMAIL_ACTIVATION_FALLBACK', 'always'),

    // مهلة SLA للحوادث (بالساعات) حسب الخطورة: من وقت اكتشاف الحادثة لحد حلّها. تتغير من .env بدون deploy للكود.
    'incident_sla_hours' => [
        'critical' => (int) env('INCIDENT_SLA_CRITICAL_HOURS', 4),
        'high'     => (int) env('INCIDENT_SLA_HIGH_HOURS', 24),
        'medium'   => (int) env('INCIDENT_SLA_MEDIUM_HOURS', 72),
        'low'      => (int) env('INCIDENT_SLA_LOW_HOURS', 168),
    ],
    // لما يعدّي الوقت المستهلك من المهلة النسبة دي والحادثة لسه مفتوحة تبقى "مهددة بالتأخير" (at_risk).
    'incident_sla_at_risk_ratio' => (float) env('INCIDENT_SLA_AT_RISK_RATIO', 0.75),

    'geoip' => [
        'enabled'      => (bool) env('GEOIP_ENABLED', true),
        // بيتسأل أكتر من مزوّد بالتوازي ويتدمجوا في موقع واحد (مدينة + إحداثيات + ثقة). الأسماء: ip-api, ipwho, ipapi, ipapi-is (أعلام VPN/Proxy/Tor/Datacenter صريحة), geojs, freeipapi, ipinfo, maxmind.
        'providers'    => array_values(array_filter(array_map('trim', explode(',', (string) env('GEOIP_PROVIDERS', 'ip-api,ipwho,ipapi,ipapi-is,geojs'))))),
        'ipapi_key'    => env('GEOIP_IPAPI_KEY', ''),      // اختياري: مفتاح ip-api Pro (HTTPS + حدود أعلى)
        'ipinfo_token' => env('GEOIP_IPINFO_TOKEN', ''),   // اختياري: توكن ipinfo.io (أدق + أعلام VPN/hosting)
        'mmdb_city'    => env('GEOIP_MMDB_CITY', ''),      // اختياري: مسار GeoLite2-City.mmdb (محتاج composer require geoip2/geoip2)
        // fallback قديم: رابط بيرجّع كود دولة نصي بس — بيتستخدم لو كل المزوّدين فشلوا.
        'provider_url' => env('GEOIP_PROVIDER_URL', 'https://ipapi.co/{ip}/country/'),
        'timeout'      => (int) env('GEOIP_TIMEOUT', 3),
        // 7 أيام (كانت 30): IP كان نضيف ممكن يبقى VPN/Proxy أو يتنقل لدولة تانية، فمانثقش في نتيجة قديمة شهر.
        'cache_days'   => (int) env('GEOIP_CACHE_DAYS', 7),
    ],

    // سياسة الدول: مصدر الدولة وتصرّف النظام لما الدولة ماتحدّدتش.
    'country' => [
        // الدولة اللي Vercel شافها على الـ edge (موقّعة بـ HMAC من middleware.js، لازم UIP_PROXY_SECRET). مفيش اعتماد على API خارجي، فمبتفشلش.
        'trust_edge_country'    => (bool) env('COUNTRY_TRUST_EDGE', true),
        // وضع (سماح فقط) + دولة غير معروفة: true (الافتراضي) = ارفض دايمًا حتى لو زرار (فتح آمن) شغال، وكمان بيتخزّن fail_open=false.
        // ده اللي بيقفل ثغرة "أي حد برّه البلد المسموحة يعدّي لو الـ GeoIP وقع". في وضع "حظر" بيتبع زرار (فتح آمن) بالظبط.
        'allowlist_fail_closed' => (bool) env('COUNTRY_ALLOWLIST_FAIL_CLOSED', true),
    ],

    // منع الدخول عبر VPN / Proxy / Tor / IP سيرفر (UipAnonymizerBlockMiddleware + GET /api/v1/network-status).
    // الكشف بيعتمد على قائمة Tor الرسمية + أعلام proxy/hosting من GeoIpService (ip-api وipinfo وfreeipapi). كشف بأفضل جهد، مش 100%.
    'anonymizer' => [
        'enabled'        => (bool) env('ANONYMIZER_BLOCK_ENABLED', true),   // false = إيقاف كامل (kill switch)
        'block_tor'      => (bool) env('ANONYMIZER_BLOCK_TOR', true),       // عناوين Tor exit nodes
        'block_proxy'    => (bool) env('ANONYMIZER_BLOCK_PROXY', true),     // علم proxy/VPN من مزوّدي GeoIP
        'block_hosting'  => (bool) env('ANONYMIZER_BLOCK_HOSTING', true),   // IP تابع لداتا سنتر/كلاود (أغلب سيرفرات الـ VPN)
        'fail_open'      => (bool) env('ANONYMIZER_FAIL_OPEN', false),      // صارم افتراضيًا: مزوّدين GeoIP واقعين أو IP مجهول تمامًا = احظر. true = اسمح (أقل أمانًا)
        'cache_minutes'  => (int) env('ANONYMIZER_CACHE_MINUTES', 360),     // مدة حفظ قرار "محظور" لكل IP
        'allowed_cache_minutes' => (int) env('ANONYMIZER_ALLOWED_CACHE_MINUTES', 60), // مدة حفظ قرار "مسموح" (أقصر، عشان IP نضيف ممكن يتحط عليه VPN)
        'tor_refresh_hours' => (int) env('ANONYMIZER_TOR_REFRESH_HOURS', 6),
        // IP / CIDR مستثناة دايمًا (مفصولة بفاصلة). كمان قائمة الموثوقين بتاعة Security > Network control بتتحترم.
        'allow_ips'      => array_values(array_filter(array_map('trim', explode(',', (string) env('ANONYMIZER_ALLOW_IPS', ''))))),
        // طبقة ASN / اسم المزوّد (بتشتغل فوق أعلام GeoIP): لو المزوّدين ماحطّوش علم hosting/proxy على IP تابع لداتا سنتر
        // أو لشركة VPN معروفة، بنمسكه من رقم الـ ASN أو من اسم الشركة. ANONYMIZER_ASN_LAYER=false لإيقافها.
        'asn_layer'      => (bool) env('ANONYMIZER_ASN_LAYER', true),
        // أرقام ASN إضافية (مفصولة بفاصلة) تتحظر كـ "داتا سنتر" فوق القائمة المدمجة في AnonymizerDetectionService::HOSTING_ASNS.
        'extra_asns'     => array_values(array_filter(array_map('trim', explode(',', (string) env('ANONYMIZER_EXTRA_ASNS', ''))))),
        // أرقام ASN مستثناة من الحظر (مثلًا شبكة جامعة شغّالة على سحابة). بتتغلّب على القائمة المدمجة والإضافية.
        'allow_asns'     => array_values(array_filter(array_map('trim', explode(',', (string) env('ANONYMIZER_ALLOW_ASNS', ''))))),
        // الحماية الشاملة: نفس الحظر على كل المسارات اللي برّه /api/* (/, /broadcasting/auth, أي مسار مجهول…) —
        // لأن رابط السيرفر الأصلي (Railway) عام، وأدوات الفحص/السكان بتضربه مباشرة من غير ما تعدّي على Vercel.
        'guard_non_api'  => (bool) env('ANONYMIZER_GUARD_NON_API', true),
        'global_exempt_paths' => [
            'up',          // health check بتاع المنصة
            'uploads/*',   // ملفات عامة (لوجو/أفاتار) لازم تظهر حتى في صفحة الحظر نفسها
        ],
        // مسارات ماتتفحصش: لازمة لعرض صفحة الحظر نفسها، أو سيرفر-لسيرفر (بتوكن) من داتا سنتر.
        'exempt_paths'   => [
            'api/v1/network-status',
            'api/v1/secure/*',
            'api/v1/mail/webhooks/*',
            'api/v1/bot/telegram/webhook',       // Telegram -> سيرفرنا (من داتا سنتر)، محمي بسر الـ webhook
            'api/v1/bot/telegram/chat-webhook',
            'api/v1/billing/paymob/webhook',   // Paymob -> سيرفرنا (من داتا سنتر)، محمي بتوقيع HMAC
            'api/dev/*',
            'api/oauth/*',
        ],
    ],
];
