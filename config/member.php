<?php
return [
    // مقفول لحد ما نقفل مسارات التعليم عن العضو العام (الخطوة 1 بند 3).
    'signup_enabled' => (bool) env('MEMBER_SIGNUP_ENABLED', false),
    'signups_per_ip_per_day' => (int) env('MEMBER_SIGNUPS_PER_IP', 3),
    // بادئات الـ API المفتوحة للعضو مجانًا. أي حاجة تانية مرفوضة.
    'free_sections' => ['auth', 'deen', 'uipull', 'notifications', 'push', 'account', 'session', 'sessions',
        // السوشيال: الريلز والمتابعة، ورفع فيديو الريل. المنشورات والشات والمكالمات والاجتماعات لسه بالطلب.
        'reels', 'network', 'posts/follow', 'posts/media', 'messaging/uploads'],
];
