<?php

/**
 * قسم الدين (UIPE Deen) — F1 (الهيكل) + F2 (استيراد المحتوى والتراخيص).
 *
 * المحتوى كله ملفات JSON ثابتة في storage/app/deen (بيتولّد مرة بأمر  php artisan deen:import-quran )
 * وبيتقدّم من الملف مباشرة مع ETag + Cache-Control: صفر استعلام على الداتا بيز في قراءة المحتوى.
 */
return [
    /** مجلد المحتوى الجاهز (خارج public: كل الطلبات بتعدّي على uip.auth + صلاحية deen.use). */
    'path' => env('DEEN_PATH', storage_path('app/deen')),

    /**
     * false (الحالي): المحتوى بيتقدّم بعد الاستيراد مباشرة.
     * true (بعد F3 - سير المراجعة الشرعية): مصدر حالته مش "approved" في manifest.json بيتقفل.
     */
    'require_approval' => (bool) env('DEEN_REQUIRE_APPROVAL', false),

    /** true = نفس الشخص يقدر يقدّم ويعتمد (مناسب لأدمن واحد). false = لازم مراجع تاني غير اللي قدّم. */
    'allow_self_approve' => (bool) env('DEEN_ALLOW_SELF_APPROVE', true),

    /** مدة كاش المحتوى عند المتصفح بالثواني؛ بعدها بيسأل السيرفر (304 لو ما اتغيّرش) فالإيقاف بيوصل خلال المدة دي. */
    'cache_ttl' => (int) env('DEEN_CACHE_TTL', 3600),

    'http_timeout' => (int) env('DEEN_HTTP_TIMEOUT', 90),

    'quran' => [
        /** رواية حفص عن عاصم، رسم عثماني — Tanzil (صيغة sura|aya|text). */
        'text' => [
            'key'         => 'quran-text-uthmani',
            'name_ar'     => 'نص المصحف (رواية حفص عن عاصم، الرسم العثماني)',
            'name_en'     => 'Quran text (Hafs, Uthmani script)',
            'url'         => 'https://tanzil.net/pub/download/index.php?quranType=uthmani&outType=txt-2&agree=true',
            'source_url'  => 'https://tanzil.net',
            'license'     => 'CC BY 3.0',
            'license_url' => 'https://creativecommons.org/licenses/by/3.0/',
            'attribution' => 'Tanzil Quran Text © Tanzil Project — tanzil.net',
            // شرط ترخيص Tanzil: النص يتنسخ كما هو من غير تعديل، ورابط tanzil.net يظهر في أي موقع/تطبيق بيستخدمه.
            'notice'      => 'Verbatim copy only — do not modify the text; keep the link to tanzil.net visible.',
        ],
        /** فهرس السور/الأجزاء/الصفحات/الأرباع/السجدات (XML من Tanzil). */
        'meta' => [
            'key'         => 'quran-metadata',
            'name_ar'     => 'بيانات المصحف (السور، الأجزاء، الصفحات، السجدات)',
            'name_en'     => 'Quran metadata',
            'url'         => 'https://tanzil.net/res/text/metadata/quran-data.xml',
            'source_url'  => 'https://tanzil.net',
            'license'     => 'Tanzil metadata',
            'license_url' => 'https://tanzil.net',
            'attribution' => 'Tanzil Project — tanzil.net',
            'notice'      => '',
        ],
        /** الترجمات (صيغة Tanzil sura|aya|text). الترخيص لازم يتراجع قبل التفعيل في الإنتاج. */
        'translations' => [
            'en.sahih' => [
                'name_ar' => 'ترجمة إنجليزية (Saheeh International)', 'name_en' => 'English — Saheeh International', 'lang' => 'en',
                'url' => 'https://tanzil.net/trans/en.sahih',
                'source_url' => 'https://tanzil.net/trans/', 'license' => 'See file header (Tanzil translations)',
                'license_url' => 'https://tanzil.net/trans/', 'attribution' => 'Saheeh International via Tanzil — tanzil.net',
            ],
        ],
        /**
         * التفاسير (لكل سورة ملف JSON). {surah} بيتبدّل برقم السورة. الصيغة المتوقعة: {"ayahs":[{"ayah":1,"text":"..."}]} (أو "verses").
         * الترخيص غير مؤكد → بيتسجّل "pending_review" ومطلوب مراجعته (F3) قبل ما يتفعّل للمستخدمين.
         */
        'tafsir' => [
            'ar-muyassar' => [
                'name_ar' => 'التفسير الميسر', 'name_en' => 'Al-Tafsir Al-Muyassar', 'lang' => 'ar',
                'url' => 'https://cdn.jsdelivr.net/gh/spa5k/tafsir_api@main/tafsir/ar-tafsir-muyassar/{surah}.json',
                'source_url' => 'https://github.com/spa5k/tafsir_api', 'license' => 'Unverified — review required',
                'license_url' => '', 'attribution' => 'التفسير الميسر — مجمع الملك فهد لطباعة المصحف الشريف (via spa5k/tafsir_api)',
            ],
        ],
    ],
];
