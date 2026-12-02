<?php

/**
 * قسم الدين — بند 2: التلاوات الصوتية.
 *
 * التلاوة آية بآية (ملف mp3 لكل آية) عشان التكرار والتتبّع والتحميل أوفلاين تبقى على مستوى الآية.
 * السيرفر بيجيب الملف مرة من المصدر الأصلي وبيحتفظ به على الديسك (storage/app/deen/audio-cache) ويقدّمه بعد كده لأي مستخدم
 * من عندنا (من غير ما المتصفح يكلّم مصدر خارجي، فالتحميل أوفلاين والـ CSP والمصادقة شغّالين زي باقي القسم).
 *
 * كل قارئ = مصدر مستقل في سجل المراجعة الشرعية (audio-<id>): القارئ ما يظهرش للمستخدمين قبل ما المراجع يعتمده.
 * folders ما اتجرّبتش من بيئة التطوير (مفيش نت): شغّل  php artisan deen:audio verify  على السيرفر، وأي قارئ يفشل عدّل folder بتاعه أو عطّله (enabled=false).
 */
return [
    'enabled' => (bool) env('DEEN_AUDIO_ENABLED', true),

    /** رابط ملف الآية: {folder} مجلد القارئ، {s} رقم السورة 3 خانات، {a} رقم الآية 3 خانات. المضيف ثابت (مفيش مدخلات من المستخدم فيه). */
    'upstream' => env('DEEN_AUDIO_UPSTREAM', 'https://everyayah.com/data/{folder}/{s}{a}.mp3'),

    'source' => [
        'source_url'  => 'https://everyayah.com',
        'license'     => 'Unverified — review required',
        'license_url' => 'https://everyayah.com',
        'attribution' => 'Audio: EveryAyah.com — recitations by their respective reciters.',
        'notice'      => 'Recitation audio is served from EveryAyah.com. Confirm redistribution terms before enabling in production.',
    ],

    /** أقصى حجم لملف آية واحدة بالبايت (حماية من استجابة غلط من المصدر). */
    'max_bytes' => 8 * 1024 * 1024,
    'http_timeout' => (int) env('DEEN_AUDIO_HTTP_TIMEOUT', 25),

    /**
     * كاش الصوت على السيرفر "مؤقت" مش مخزن دايم: سقف صغير + مدة صلاحية، والتنضيف تلقائي (بنظام الأقدم استخدامًا) بعد أي تحميل جديد.
     * اللي بيتمسح بيتحمّل تاني من المصدر عند أول سماع. اللي عايز يسمعه أوفلاين يحمّله على جهازه (تبويب أوفلاين)، والجهاز بيحتفظ بكاش مؤقت لوحده.
     * cache_max_mb: أقصى حجم بالميجا (0 = من غير حد). cache_ttl_days: أي ملف محدّش سمعه من الأيام دي بيتمسح (0 = مفيش).
     * auto_prune=false بيرجّع للتنضيف اليدوي بس (php artisan deen:audio prune).
     */
    'cache_max_mb'   => (int) env('DEEN_AUDIO_CACHE_MAX_MB', 300),
    'cache_ttl_days' => (int) env('DEEN_AUDIO_CACHE_TTL_DAYS', 7),
    'auto_prune'     => (bool) env('DEEN_AUDIO_AUTO_PRUNE', true),

    /** سرعات التشغيل وخيارات التكرار اللي الفرونت بيعرضها. */
    'speeds'  => [0.75, 1, 1.25, 1.5],
    'repeat'  => ['ayah' => [1, 2, 3, 5, 7, 10], 'range' => [1, 2, 3, 5, 0]],  // 0 = بلا نهاية

    /**
     * style: murattal مرتّل | mujawwad مجوّد | muallim معلّم (يردد الآية للحفظ).
     * country: رمز البلد. rank: ترتيب العرض.
     */
    'reciters' => [
        ['id' => 'alafasy',       'folder' => 'Alafasy_128kbps',                  'name_ar' => 'مشاري راشد العفاسي',          'name_en' => 'Mishary Rashid Alafasy',    'style' => 'murattal',  'country' => 'KW', 'bitrate' => 128],
        ['id' => 'husary',        'folder' => 'Husary_128kbps',                   'name_ar' => 'محمود خليل الحصري',           'name_en' => 'Mahmoud Khalil Al-Husary',  'style' => 'murattal',  'country' => 'EG', 'bitrate' => 128],
        ['id' => 'husary-mujawwad', 'folder' => 'Husary_Mujawwad_128kbps',        'name_ar' => 'محمود خليل الحصري (مجوّد)',   'name_en' => 'Al-Husary (Mujawwad)',      'style' => 'mujawwad',  'country' => 'EG', 'bitrate' => 128],
        ['id' => 'husary-muallim', 'folder' => 'Husary_Muallim_128kbps',          'name_ar' => 'الحصري (المعلّم)',            'name_en' => 'Al-Husary (Teacher)',       'style' => 'muallim',   'country' => 'EG', 'bitrate' => 128],
        ['id' => 'abdulbasit',    'folder' => 'Abdul_Basit_Murattal_192kbps',     'name_ar' => 'عبد الباسط عبد الصمد (مرتّل)', 'name_en' => 'Abdul Basit (Murattal)',    'style' => 'murattal',  'country' => 'EG', 'bitrate' => 192],
        ['id' => 'abdulbasit-mujawwad', 'folder' => 'Abdul_Basit_Mujawwad_128kbps', 'name_ar' => 'عبد الباسط عبد الصمد (مجوّد)', 'name_en' => 'Abdul Basit (Mujawwad)', 'style' => 'mujawwad',  'country' => 'EG', 'bitrate' => 128],
        ['id' => 'minshawi',      'folder' => 'Minshawy_Murattal_128kbps',        'name_ar' => 'محمد صديق المنشاوي (مرتّل)',   'name_en' => 'Al-Minshawi (Murattal)',    'style' => 'murattal',  'country' => 'EG', 'bitrate' => 128],
        ['id' => 'minshawi-mujawwad', 'folder' => 'Minshawy_Mujawwad_192kbps',    'name_ar' => 'محمد صديق المنشاوي (مجوّد)',   'name_en' => 'Al-Minshawi (Mujawwad)',    'style' => 'mujawwad',  'country' => 'EG', 'bitrate' => 192],
        ['id' => 'tablawi',       'folder' => 'Mohammad_al_Tablaway_128kbps',     'name_ar' => 'محمد محمود الطبلاوي',          'name_en' => 'Mohammad Al-Tablawi',       'style' => 'murattal',  'country' => 'EG', 'bitrate' => 128],
        ['id' => 'sudais',        'folder' => 'Abdurrahmaan_As-Sudais_192kbps',   'name_ar' => 'عبد الرحمن السديس',           'name_en' => 'Abdurrahman As-Sudais',     'style' => 'murattal',  'country' => 'SA', 'bitrate' => 192],
        ['id' => 'shuraym',       'folder' => 'Saood_ash-Shuraym_128kbps',        'name_ar' => 'سعود الشريم',                 'name_en' => 'Saud Ash-Shuraym',          'style' => 'murattal',  'country' => 'SA', 'bitrate' => 128],
        ['id' => 'maher',         'folder' => 'MaherAlMuaiqly128kbps',                 'name_ar' => 'ماهر المعيقلي',               'name_en' => 'Maher Al-Muaiqly',          'style' => 'murattal',  'country' => 'SA', 'bitrate' => 128],
        ['id' => 'hudhaify',      'folder' => 'Hudhaify_128kbps',                 'name_ar' => 'علي بن عبد الرحمن الحذيفي',     'name_en' => 'Ali Al-Hudhaify',           'style' => 'murattal',  'country' => 'SA', 'bitrate' => 128],
        ['id' => 'shatree',       'folder' => 'Abu_Bakr_Ash-Shaatree_128kbps',    'name_ar' => 'أبو بكر الشاطري',             'name_en' => 'Abu Bakr Ash-Shaatree',     'style' => 'murattal',  'country' => 'SA', 'bitrate' => 128],
        ['id' => 'ghamadi',       'folder' => 'Ghamadi_40kbps',                   'name_ar' => 'سعد الغامدي',                 'name_en' => 'Saad Al-Ghamdi',            'style' => 'murattal',  'country' => 'SA', 'bitrate' => 40],
    ],
];
