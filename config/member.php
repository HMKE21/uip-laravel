<?php
return [
    // مقفول لحد ما نقفل مسارات التعليم عن العضو العام (الخطوة 1 بند 3).
    'signup_enabled' => (bool) env('MEMBER_SIGNUP_ENABLED', false),
    'signups_per_ip_per_day' => (int) env('MEMBER_SIGNUPS_PER_IP', 3),
    // بادئات الـ API المفتوحة للعضو مجانًا. أي حاجة تانية مرفوضة.
    'free_sections' => ['auth', 'deen', 'uipull', 'notifications', 'push', 'account', 'session', 'sessions',
        // الأساسيات المفتوحة لكل عضو: الريلز والشبكة والمنشورات والشات (والمكالمات جواه). الاجتماعات بس بالطلب.
        'reels', 'network', 'posts', 'messaging',
        // جهازي مجاني. أدوات Docker (الترمنال وتشغيل المشاريع) بالطلب، شوف MemberAccess.
        'desktop', 'drive',
        // الترجمة التلقائية للفيديو/الصوت (Whisper المحلي) + ترجمة النصوص: مشغّل الفيديو والصوت في UIPull والمكتبة بيعتمدوا عليها.
        'subtitles'],

    // الدفع (الخطوة 4). اليدوي (فودافون كاش / إنستاباي) بيشتغل دايمًا؛ Paymob اختياري ومقفول لحد ما تحط المفاتيح.
    'currency' => env('MEMBER_CURRENCY', 'EGP'),
    'monthly_days' => (int) env('MEMBER_MONTHLY_DAYS', 30),
    'expiry_reminder_days' => (int) env('MEMBER_EXPIRY_REMINDER_DAYS', 3),
    'paymob' => [
        'enabled' => (bool) env('MEMBER_PAYMOB_ENABLED', false),
        'api_key' => env('PAYMOB_API_KEY'),
        'hmac_secret' => env('PAYMOB_HMAC_SECRET'),
        'integration_id' => env('PAYMOB_INTEGRATION_ID'),
        'iframe_id' => env('PAYMOB_IFRAME_ID'),
        'base_url' => env('PAYMOB_BASE_URL', 'https://accept.paymob.com'),
    ],
];
