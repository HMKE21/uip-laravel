<?php

/**
 * قسم الدين (UIPE Deen) — F1 (الهيكل) + F2 (استيراد المحتوى والتراخيص).
 *
 * المحتوى كله ملفات JSON ثابتة في storage/app/deen (بيتولّد مرة بأمر  php artisan deen:import-quran )
 * وبيتقدّم من الملف مباشرة مع ETag + Cache-Control: صفر استعلام على الداتا بيز في قراءة المحتوى.
 */
return [
    /** مجلد المحتوى الجاهز (خارج public: بيتقدّم من خلال الـ API بس، مش بيتفتح كملفات مباشرة). */
    'path' => env('DEEN_PATH', storage_path('app/deen')),

    /**
     * true (الافتراضي): محتوى القسم (المصحف، الأذكار، المواقيت، الحديث، المعرفة، المكتبة، الحلقات المسجّلة للمشاهدة…)
     * مفتوح للكل مجانًا من غير حساب على /deen (الميدلوير DeenPublicAccess).
     * false: يرجع لشرط تسجيل الدخول + صلاحية deen.use. المزامنة والخصوصية والحلقات المباشرة والإدارة محتاجة حساب في الحالتين.
     */
    'public' => (bool) env('DEEN_PUBLIC', true),

    /**
     * false (الحالي): المحتوى بيتقدّم بعد الاستيراد مباشرة.
     * true (بعد F3 - سير المراجعة الشرعية): مصدر حالته مش "approved" في manifest.json بيتقفل.
     */
    'require_approval' => (bool) env('DEEN_REQUIRE_APPROVAL', false),

    /** true (الافتراضي) = إشعارات الدين بتشغّل صوت التنبيه. الأدمن يقدر يقفلها من إعدادات الدين (الأقسام). */
    'notification_sound' => (bool) env('DEEN_NOTIFICATION_SOUND', true),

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

    /**
     * بند 3: الأذكار والأدعية. كل مجموعة = مصدر (adhkar-<code>) بيتستورد من ملف JSON عام (أو ملف محلي بـ --file)
     * وبيتسجّل في سجل المراجعة الشرعية. الصيغ المقبولة مشروحة في AdhkarNormalizer.
     * ⚠ الرابط الافتراضي ما اتجرّبش (مفيش نت في بيئة التطوير) والترخيص غير مؤكد → المصدر بيدخل مسودة والمراجع هو اللي يقرر.
     */
    'adhkar' => [
        'hisn' => [
            'name_ar'     => 'حصن المسلم',
            'name_en'     => 'Hisn al-Muslim (Fortress of the Muslim)',
            'url'         => 'https://raw.githubusercontent.com/rn0x/Adhkar-json/main/adhkar.json',
            'source_url'  => 'https://github.com/rn0x/Adhkar-json',
            'license'     => 'Unverified — review required',
            'license_url' => 'https://github.com/rn0x/Adhkar-json',
            'attribution' => 'حصن المسلم — سعيد بن علي بن وهف القحطاني (via rn0x/Adhkar-json)',
            'notice'      => 'Dataset license is unverified. Review the text against the printed Hisn al-Muslim before approving.',
            'min_categories' => 10,
            'min_items'      => 50,
        ],
    ],

    /**
     * بند 8: مكتبة الحديث. كل كتاب = مصدر (hadith-<code>) بيتستورد من ملف JSON عام (أو ملف محلي بـ --file) ويتسجّل في المراجعة الشرعية.
     * الصيغ المقبولة في HadithNormalizer (hadith-api، hadith-json، وصيغة عامة). النص بيتحفظ كما هو، والدرجة والتخريج بيتاخدوا من الملف فقط — مفيش
     * حكم على حديث بيتألّف هنا. ⚠ الرابط والترخيص ما اتجرّبوش (مفيش نت وقت الكتابة) → كل كتاب بيدخل مسودة والمراجع هو اللي يقرر.
     *
     * edition       اسم النسخة في fawazahmed0/hadith-api (بيتركّب منه الرابط)
     * grade_default حكم عام على الكتاب كله (للصحيحين مثلًا) لو الملف مفيهوش درجة لكل حديث. بيظهر للمستخدم بعلامة scope=collection
     *               عشان يتفرّق عن الحكم على الحديث نفسه. سيبه فاضي لو الكتاب فيه الصحيح وغيره.
     */
    'hadith' => [
        'url_template' => 'https://cdn.jsdelivr.net/gh/fawazahmed0/hadith-api@1/editions/{edition}.json',
        'timeout'      => (int) env('DEEN_HADITH_HTTP_TIMEOUT', 300),
        'source_url'   => 'https://github.com/fawazahmed0/hadith-api',
        'license'      => 'Unverified — review required',
        'license_url'  => 'https://github.com/fawazahmed0/hadith-api',
        'attribution'  => 'Free Hadith API — fawazahmed0/hadith-api',
        'notice'       => 'Dataset license and text accuracy are unverified. Compare samples with the printed edition and verify the grading source before approving.',
        /** أقل عدد أحاديث مقبول للكتاب (حماية من ملف ناقص/خاطئ). بيتخطى بـ --min-hadith للاختبار. */
        'default_min_hadith' => 30,
        'collections' => [
            'bukhari'  => ['edition' => 'ara-bukhari',  'order' => 1, 'kind' => 'sahih', 'min_hadith' => 7000,
                'name_ar' => 'صحيح البخاري', 'name_en' => 'Sahih al-Bukhari', 'author_ar' => 'الإمام محمد بن إسماعيل البخاري (ت 256 هـ)',
                'grade_default' => ['k' => 'sahih', 'by' => 'حكم عام على الكتاب (صحيح البخاري)']],
            'muslim'   => ['edition' => 'ara-muslim',   'order' => 2, 'kind' => 'sahih', 'min_hadith' => 5000,
                'name_ar' => 'صحيح مسلم', 'name_en' => 'Sahih Muslim', 'author_ar' => 'الإمام مسلم بن الحجاج النيسابوري (ت 261 هـ)',
                'grade_default' => ['k' => 'sahih', 'by' => 'حكم عام على الكتاب (صحيح مسلم)']],
            'abudawud' => ['edition' => 'ara-abudawud', 'order' => 3, 'kind' => 'sunan', 'min_hadith' => 4000,
                'name_ar' => 'سنن أبي داود', 'name_en' => 'Sunan Abi Dawud', 'author_ar' => 'الإمام أبو داود السجستاني (ت 275 هـ)'],
            'tirmidhi' => ['edition' => 'ara-tirmidhi', 'order' => 4, 'kind' => 'sunan', 'min_hadith' => 3000,
                'name_ar' => 'جامع الترمذي', 'name_en' => 'Jami at-Tirmidhi', 'author_ar' => 'الإمام أبو عيسى الترمذي (ت 279 هـ)'],
            'nasai'    => ['edition' => 'ara-nasai',    'order' => 5, 'kind' => 'sunan', 'min_hadith' => 4500,
                'name_ar' => 'سنن النسائي', 'name_en' => "Sunan an-Nasa'i", 'author_ar' => 'الإمام أحمد بن شعيب النسائي (ت 303 هـ)'],
            'ibnmajah' => ['edition' => 'ara-ibnmajah', 'order' => 6, 'kind' => 'sunan', 'min_hadith' => 3500,
                'name_ar' => 'سنن ابن ماجه', 'name_en' => 'Sunan Ibn Majah', 'author_ar' => 'الإمام محمد بن يزيد ابن ماجه (ت 273 هـ)'],
            'malik'    => ['edition' => 'ara-malik',    'order' => 7, 'kind' => 'muwatta', 'min_hadith' => 1500,
                'name_ar' => 'موطأ مالك', 'name_en' => 'Muwatta Malik', 'author_ar' => 'الإمام مالك بن أنس (ت 179 هـ)'],
            'nawawi'   => ['edition' => 'ara-nawawi',   'order' => 8, 'kind' => 'arbaeen', 'min_hadith' => 40,
                'name_ar' => 'الأربعون النووية', 'name_en' => "An-Nawawi's Forty Hadith", 'author_ar' => 'الإمام يحيى بن شرف النووي (ت 676 هـ)'],
        ],
        /** درجات الحديث المعروفة: المفتاح الداخلي ← الاسم المعروض. أي درجة خارجها بتتحوّل لـ other وبيتحفظ نصها الأصلي. */
        'grades' => [
            'sahih' => 'صحيح', 'hasan' => 'حسن', 'daif' => 'ضعيف', 'mawdu' => 'موضوع', 'other' => 'أخرى',
        ],
        /** لو الملف فيه أكتر من مُحكِّم على نفس الحديث، الترتيب ده بيحدد الأول (للعرض)؛ الباقي بيتحفظ في grades. أسماء بتتقارن بعد التطبيع. */
        'grader_priority' => ['الألباني', 'albani', 'al-albani', 'zubair', 'الزبير', 'شعيب', 'shuaib', 'arnaut'],
        /** بيانات الحديث اليومي: كتب بالترتيب، أقصى طول، والدرجات المقبولة. */
        'daily' => ['collections' => ['nawawi', 'bukhari', 'muslim'], 'max_chars' => 400, 'grades' => ['sahih']],
    ],

    /**
     * بند 9: المعرفة الإسلامية — نظام محتوى واحد بأربعة أقسام. كل قسم = مصدر (knowledge-<section>) بيتراجع لوحده من المراجع المتخصص،
     * بس كلهم بنفس الشكل (موضوع ← مادة ← فقرات) وبنفس الـ endpoints والبحث. الاستيراد من ملف JSON (الافتراضي database/deen/knowledge/seed.json).
     * require_sources: المادة لازم يكون ليها مرجع واحد على الأقل (أو فقرة آية، في قسم القصص). الغرض: مفيش محتوى شرعي من غير إسناد.
     */
    'knowledge' => [
        'seed_file' => 'database/deen/knowledge/seed.json',
        'source_url'  => '',
        'license'     => 'Original compilation — Sharia review required',
        'license_url' => '',
        'attribution' => 'تجميع داخلي من مراجع معروفة (مذكورة مع كل مادة) — يحتاج مراجعة شرعية قبل الاعتماد.',
        'notice'      => 'Starter content compiled in-house. Replace or extend it with your reviewed content via deen:import-knowledge --file=.',
        'limits' => ['max_topics' => 60, 'max_entries' => 600, 'max_blocks' => 60, 'max_ayah_range' => 300, 'resolve_ayahs_max' => 40],
        'sections' => [
            'fiqh'     => ['order' => 1, 'icon' => 'scale',    'name_ar' => 'الفقه',         'name_en' => 'Fiqh',               'require_sources' => true,  'require_scope' => true],
            'seerah'   => ['order' => 2, 'icon' => 'book-open', 'name_ar' => 'السيرة النبوية', 'name_en' => 'Prophetic biography', 'require_sources' => true,  'require_when' => true],
            'prophets' => ['order' => 3, 'icon' => 'star',     'name_ar' => 'قصص الأنبياء',   'name_en' => 'Stories of the prophets', 'require_sources' => true, 'require_ayah' => true],
            'history'  => ['order' => 4, 'icon' => 'landmark', 'name_ar' => 'التاريخ الإسلامي', 'name_en' => 'Islamic history',    'require_sources' => true,  'require_when' => true],
        ],
        /** نطاق الحكم في الفقه: اتفاق | مذهب معيّن | خلاف. */
        'scopes' => ['consensus' => 'محل اتفاق', 'madhhab' => 'مذهب معيّن', 'khilaf' => 'محل خلاف'],
        'madhhabs' => ['hanafi' => 'الحنفي', 'maliki' => 'المالكي', 'shafii' => 'الشافعي', 'hanbali' => 'الحنبلي'],
    ],

    /**
     * بند 6: الرئيسية. «آية اليوم» و«ذكر اليوم» بيتختاروا بترتيب ثابت حسب التاريخ (نفس اليوم ← نفس الاختيار لكل المستخدمين)،
     * من غير أي بيانات مستخدم. الآيات قصار معروفة [سورة، آية]؛ كل زوج بيتحقق منه رقم الآية قبل الاستخدام.
     * ذكر اليوم بيتاخد من أول مجموعة أذكار متاحة (معتمدة لو require_approval شغّال)، وبس من الأذكار اللي طولها ≤ dhikr_max_chars.
     */
    'daily' => [
        'ayahs' => [[94, 5], [13, 28], [93, 3], [65, 3], [39, 53], [3, 139], [20, 46], [29, 69], [40, 60], [9, 40], [94, 6], [18, 10], [2, 152], [2, 286]],
        'dhikr_max_chars' => 240,
        // Titles (prefixes) of the adhkar categories «ذكر اليوم» is picked from: everyday adhkar only, not situational duas.
        'dhikr_categories' => [
            'أذكار الصباح والمساء', 'أذكار النوم', 'أذكار الاستيقاظ', 'الأذكار بعد السلام من الصلاة', 'الاستغفار',
            'فضل التسبيح', 'فضل الصلاة على النبي', 'دعاء الهم والحزن', 'دعاء الكرب', 'الدعاء بعد التشهد الأخير',
        ],
    ],

    /** أقصى عدد آيات بتتحمّل نصها في فقرة آية واحدة داخل الأدلة (?ayahs=1). */
    'resolve_ayahs_max' => 40,

    /**
     * بند 10: رمضان والمواسم. كل ملف بيرجّع ['guides' => [code => دليل]] (+ الترخيص والإسناد على مستوى الملف).
     * البناء: php artisan deen:build-guides --domain=seasons. كل دليل = مصدر مراجعة مستقل (seasons-<code>).
     */
    'seasons' => [
        'files'  => ['database/deen/seasons.php'],
        'limits' => ['max_sections' => 40, 'max_blocks' => 60],
    ],

    /** بند 11: دروس التجويد (دليل بنفس الشكل). البناء: php artisan deen:build-guides --domain=learn */
    'learn' => [
        'files'  => ['database/deen/learn/tajweed.php'],
        'limits' => ['max_sections' => 40, 'max_blocks' => 60],
    ],

    /**
     * بند 11: الاختبارات. كل ملف = مجموعة أسئلة (['set' => code, 'name_ar' => …, 'questions' => [...]]) ومصدر مراجعة مستقل (quiz-<set>).
     * min_questions: أقل عدد أسئلة لمجموعة (حماية من ملف ناقص). السؤال اليومي بيتختار من المجموعات المتاحة بترتيب ثابت حسب التاريخ.
     * البناء: php artisan deen:build-quiz
     */
    'quiz' => [
        'files' => [
            'database/deen/quiz/tajweed.php', 'database/deen/quiz/quran.php',
            'database/deen/quiz/seerah.php', 'database/deen/quiz/fiqh.php',
        ],
        'min_questions' => 10,
    ],

    /**
     * بند 12: المكتبة الإسلامية — ثلاثة رفوف، كل رف مصدر مراجعة مستقل (library-books / library-audio / library-radio).
     *   books  كتب: نص كامل (فصول بنفس فقرات الأدلة) للكتب المسموح بنشرها، أو كتاب «مرجعي» بروابط خارجية فقط. الكتاب النصي لازم ليه ترخيص ومرجع/طبعة.
     *   audio  صوتيات: سلاسل حلقات بروابط مباشرة لصاحب الحق (مفيش ملفات صوت بتتخزّن عندنا). الرابط https وعلى مضيف من audio_hosts.
     *   radio  إذاعات: بث مباشر https (الرابط لازم يكون عام، مش IP ولا localhost). radio_hosts فاضية = أي مضيف عام؛ املاها لو عايز قائمة بيضا.
     * كل ملف بيرجّع ['license' => …, 'attribution' => …, 'books'|'series'|'stations' => [...]]. البناء: php artisan deen:build-library
     * ⚠ الروابط ما بتتجرّبش وقت البناء (مفيش اتصال)، فالمراجع لازم يتأكد إنها شغّالة وإن الترخيص بيسمح قبل الاعتماد.
     */
    'library' => [
        'files' => [
            'books' => ['database/deen/library/books.php'],
            'audio' => ['database/deen/library/audio.php'],
            'radio' => ['database/deen/library/radio.php'],
        ],
        'shelves' => [
            'books' => ['order' => 1, 'icon' => 'book-open', 'name_ar' => 'الكتب',     'name_en' => 'Books'],
            'audio' => ['order' => 2, 'icon' => 'volume',    'name_ar' => 'الصوتيات',  'name_en' => 'Audio'],
            'radio' => ['order' => 3, 'icon' => 'radio',     'name_ar' => 'الإذاعات',  'name_en' => 'Radio'],
        ],
        /** تصنيفات مشتركة بين الرفوف (id ← اسم). عنصر بتصنيف مش هنا بيترفض. */
        'categories' => [
            'quran'    => ['order' => 1, 'name_ar' => 'القرآن وعلومه',  'name_en' => 'Quran & its sciences'],
            'tafsir'   => ['order' => 2, 'name_ar' => 'التفسير',        'name_en' => 'Tafsir'],
            'aqeedah'  => ['order' => 3, 'name_ar' => 'العقيدة',        'name_en' => 'Creed'],
            'hadith'   => ['order' => 4, 'name_ar' => 'الحديث وعلومه',  'name_en' => 'Hadith & its sciences'],
            'fiqh'     => ['order' => 5, 'name_ar' => 'الفقه وأصوله',   'name_en' => 'Fiqh & usul'],
            'seerah'   => ['order' => 6, 'name_ar' => 'السيرة والتاريخ', 'name_en' => 'Seerah & history'],
            'tazkiyah' => ['order' => 7, 'name_ar' => 'الرقائق والتزكية', 'name_en' => 'Spirituality & manners'],
            'lectures' => ['order' => 8, 'name_ar' => 'دروس ومحاضرات',  'name_en' => 'Lessons & lectures'],
            'general'  => ['order' => 9, 'name_ar' => 'عام',            'name_en' => 'General'],
        ],
        /** المضيفات المسموحة لروابط الصوتيات (المضيف نفسه أو أي نطاق فرعي منه). فاضية = أي مضيف عام. */
        'audio_hosts' => ['archive.org', 'islamhouse.com', 'mp3quran.net'],
        'radio_hosts' => [],
        'limits' => [
            'max_books' => 300, 'max_chapters' => 200, 'max_blocks' => 80, 'max_links' => 6,
            'max_series' => 300, 'max_episodes' => 500, 'max_stations' => 200,
            'search_chars' => 8000,   // أقصى طول نص بيتحط في فهرس البحث لكل فصل
        ],
    ],
];
