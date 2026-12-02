<?php

/**
 * المكتبة الإسلامية — رف الكتب (بند 12). بيتبني بـ: php artisan deen:build-library --shelf=books
 * الكتب هنا روابط خارجية بس (kind=link) لمواقع معروفة — مفيش نص بيتخزّن عندنا. المراجع لازم يفتح كل رابط قبل الاعتماد. أضف كتبك هنا بعد ما تتأكد من الترخيص.
 *
 * كتاب نصي (kind=text): نص كامل بفصول — لازم license + sources (مرجع/طبعة) واحد على الأقل. الفقرات بنفس أنواع الأدلة (p, h, list, note, ayah, hadith, table, ex).
 * كتاب مرجعي (kind=link): روابط https خارجية فقط، من غير ما نخزّن النص — لازم رابط واحد على الأقل.
 *
 * مثال (انسخه وعدّل — شوف LibraryNormalizer لشكل chapters/sources بالظبط):
 *   [
 *       'id' => 'example-book', 'title_ar' => '…', 'author_ar' => '…', 'category' => 'fiqh', 'kind' => 'link',
 *       'summary' => '…', 'license' => '…',
 *       'links' => [['title_ar' => 'نسخة PDF', 'url' => 'https://…', 'format' => 'pdf']],
 *   ],
 *
 * التصنيفات المسموحة: config/deen.php ← library.categories
 */
return [
    'license'     => '',
    'license_url' => '',
    'attribution' => '',
    'notice'      => '',
    'source_url'  => '',
    'books'       => [
        [
            'id' => 'sahih-bukhari', 'title_ar' => 'صحيح البخاري', 'title_en' => 'Sahih al-Bukhari', 'author_ar' => 'الإمام محمد بن إسماعيل البخاري',
            'category' => 'hadith', 'kind' => 'link', 'year_h' => 256, 'order' => 1,
            'summary' => 'أصح كتب الحديث بعد كتاب الله، يُقرأ ويُبحث فيه على موقع sunnah.com.',
            'license' => 'رابط خارجي لموقع sunnah.com — لا نخزّن النص',
            'links' => [['label' => 'قراءة على sunnah.com', 'url' => 'https://sunnah.com/bukhari', 'format' => 'html']],
        ],
        [
            'id' => 'sahih-muslim', 'title_ar' => 'صحيح مسلم', 'title_en' => 'Sahih Muslim', 'author_ar' => 'الإمام مسلم بن الحجاج',
            'category' => 'hadith', 'kind' => 'link', 'year_h' => 261, 'order' => 2,
            'summary' => 'ثاني الصحيحين، مرتّب على الأبواب الفقهية، يُقرأ على موقع sunnah.com.',
            'license' => 'رابط خارجي لموقع sunnah.com — لا نخزّن النص',
            'links' => [['label' => 'قراءة على sunnah.com', 'url' => 'https://sunnah.com/muslim', 'format' => 'html']],
        ],
        [
            'id' => 'riyad-as-salihin', 'title_ar' => 'رياض الصالحين', 'title_en' => 'Riyad as-Salihin', 'author_ar' => 'الإمام يحيى بن شرف النووي',
            'category' => 'tazkiyah', 'kind' => 'link', 'year_h' => 676, 'order' => 3,
            'summary' => 'مختارات من الآيات والأحاديث في الآداب والرقائق والترغيب والترهيب.',
            'license' => 'رابط خارجي لموقع sunnah.com — لا نخزّن النص',
            'links' => [['label' => 'قراءة على sunnah.com', 'url' => 'https://sunnah.com/riyadussalihin', 'format' => 'html']],
        ],
        [
            'id' => 'arbaeen-nawawi', 'title_ar' => 'الأربعون النووية', 'title_en' => "An-Nawawi's 40 Hadith", 'author_ar' => 'الإمام يحيى بن شرف النووي',
            'category' => 'hadith', 'kind' => 'link', 'year_h' => 676, 'order' => 4,
            'summary' => 'اثنان وأربعون حديثًا جامعة لأصول الدين وقواعده، من أشهر متون الحديث للحفظ.',
            'license' => 'رابط خارجي لموقع sunnah.com — لا نخزّن النص',
            'links' => [['label' => 'قراءة على sunnah.com', 'url' => 'https://sunnah.com/nawawi40', 'format' => 'html']],
        ],
        [
            'id' => 'hadith-qudsi', 'title_ar' => 'الأربعون القدسية', 'title_en' => '40 Hadith Qudsi', 'author_ar' => 'مجموعة أحاديث قدسية',
            'category' => 'hadith', 'kind' => 'link', 'order' => 5,
            'summary' => 'أحاديث قدسية صحيحة رواها النبي ﷺ عن ربه عز وجل.',
            'license' => 'رابط خارجي لموقع sunnah.com — لا نخزّن النص',
            'links' => [['label' => 'قراءة على sunnah.com', 'url' => 'https://sunnah.com/qudsi40', 'format' => 'html']],
        ],
        [
            'id' => 'adab-al-mufrad', 'title_ar' => 'الأدب المفرد', 'title_en' => 'Al-Adab Al-Mufrad', 'author_ar' => 'الإمام محمد بن إسماعيل البخاري',
            'category' => 'tazkiyah', 'kind' => 'link', 'year_h' => 256, 'order' => 6,
            'summary' => 'كتاب في الآداب والأخلاق والمعاملات من الأحاديث والآثار.',
            'license' => 'رابط خارجي لموقع sunnah.com — لا نخزّن النص',
            'links' => [['label' => 'قراءة على sunnah.com', 'url' => 'https://sunnah.com/adab', 'format' => 'html']],
        ],
        [
            'id' => 'tafsir-ibn-kathir', 'title_ar' => 'تفسير ابن كثير', 'title_en' => 'Tafsir Ibn Kathir', 'author_ar' => 'الإمام إسماعيل بن عمر بن كثير',
            'category' => 'tafsir', 'kind' => 'link', 'year_h' => 774, 'order' => 7,
            'summary' => 'من أشهر التفاسير بالمأثور، يُقرأ آيةً آيةً على موقع Quran.com.',
            'license' => 'رابط خارجي لموقع Quran.com — لا نخزّن النص',
            'links' => [['label' => 'الفاتحة — تفسير ابن كثير', 'url' => 'https://quran.com/1/tafsirs/ar-tafseer-ibn-kathir', 'format' => 'html']],
        ],
    ],
];
