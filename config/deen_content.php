<?php

/**
 * قسم الدين — المرحلة 1: محتوى الأدوات الثابتة (بند 4 السبحة، بند 5 المواقيت والقبلة والتقويم الهجري).
 *
 * ده "مصدر" مش كود: النصوص والزوايا والتواريخ هنا بتتحوّل بأمر  php artisan deen:build-content  لملفات في storage/app/deen/tools
 * وكل مصدر منها بيتسجّل في سجل المراجعة الشرعية (F3) ومبيتقدّمش للمستخدمين قبل الاعتماد (لو DEEN_REQUIRE_APPROVAL=true).
 * أي تعديل هنا بيغيّر البصمة (sha256) فالمصدر يرجع مسودة ويحتاج اعتماد من جديد — ده المقصود.
 *
 * حساب المواقيت والقبلة والتاريخ الهجري بيتم على جهاز المستخدم (الموقع مبيتبعتش للسيرفر خالص — F6).
 * السيرفر بيقدّم بس إعدادات الحساب (طرق الحساب والزوايا) والمناسبات، فتتعدّل من غير نسخة تطبيق جديدة.
 */
return [
    /** نسخة الصياغة؛ زوّدها لو غيّرت المحتوى من غير ما يتغيّر النص (بتدخل في الـ ETag). */
    'revision' => 1,

    // ------------------------------------------------------------------ السبحة (بند 4)
    'tasbih' => [
        'name_ar' => 'السبحة الإلكترونية — صيغ التسبيح',
        'name_en' => 'Digital tasbih — dhikr presets',
        'source_url' => '', 'license' => 'Original compilation (common short phrases)', 'license_url' => '',
        'attribution' => 'صيغ تسبيح مشهورة مجمّعة داخليًا — تحتاج مراجعة شرعية قبل الإتاحة.',
        'notice' => '',
        /** target = العدد المستهدف الافتراضي. steps = سبحة متعددة المراحل (ختام الصلاة): الانتقال تلقائي بين المراحل. */
        'items' => [
            ['id' => 'subhanallah',     'text_ar' => 'سُبْحَانَ اللَّهِ',                         'text_en' => 'Glory be to Allah',                    'target' => 33],
            ['id' => 'alhamdulillah',   'text_ar' => 'الْحَمْدُ لِلَّهِ',                         'text_en' => 'All praise is for Allah',              'target' => 33],
            ['id' => 'allahu-akbar',    'text_ar' => 'اللَّهُ أَكْبَرُ',                           'text_en' => 'Allah is the Greatest',                'target' => 33],
            ['id' => 'la-ilaha-illa',   'text_ar' => 'لَا إِلَٰهَ إِلَّا اللَّهُ',                   'text_en' => 'There is no god but Allah',            'target' => 100],
            ['id' => 'istighfar',       'text_ar' => 'أَسْتَغْفِرُ اللَّهَ',                        'text_en' => 'I seek Allah’s forgiveness',           'target' => 100],
            ['id' => 'hawqala',         'text_ar' => 'لَا حَوْلَ وَلَا قُوَّةَ إِلَّا بِاللَّهِ',     'text_en' => 'There is no power nor might except with Allah', 'target' => 100],
            ['id' => 'subhanallah-bihamdih', 'text_ar' => 'سُبْحَانَ اللَّهِ وَبِحَمْدِهِ',        'text_en' => 'Glory be to Allah and praise Him',     'target' => 100],
            ['id' => 'salawat',         'text_ar' => 'اللَّهُمَّ صَلِّ وَسَلِّمْ عَلَى نَبِيِّنَا مُحَمَّدٍ', 'text_en' => 'O Allah, send blessings and peace upon our Prophet Muhammad', 'target' => 100],
        ],
        'sequences' => [
            ['id' => 'after-prayer', 'title_ar' => 'تسبيح ختام الصلاة', 'title_en' => 'After-prayer tasbih',
             'steps' => [['item' => 'subhanallah', 'target' => 33], ['item' => 'alhamdulillah', 'target' => 33], ['item' => 'allahu-akbar', 'target' => 34]]],
        ],
        /** أهداف سريعة يختار منها المستخدم لعدّاد حر. */
        'targets' => [33, 99, 100, 500, 1000],
    ],

    // ------------------------------------------------------------------ المواقيت والقبلة والتقويم (بند 5)
    'prayer' => [
        'name_ar' => 'طرق حساب مواقيت الصلاة والقبلة',
        'name_en' => 'Prayer-time calculation methods and Qibla',
        'source_url' => 'https://praytimes.org/calculation', 'license' => 'Public calculation parameters', 'license_url' => '',
        'attribution' => 'زوايا الفجر والعشاء حسب كل جهة (مرجع: praytimes.org / الهيئة المصرية العامة للمساحة / رابطة العالم الإسلامي / أم القرى).',
        'notice' => 'Calculated times are an estimate; local mosque timetables take precedence.',
        'default_method' => 'egypt',
        /**
         * fajr / isha = زاوية الشمس تحت الأفق بالدرجات. isha_min = عدد دقايق بعد المغرب بدل الزاوية (أم القرى/قطر).
         * isha_min_ramadan = نفس الشيء في رمضان. الدقايق المضافة (adjust) اختيارية وبيضبطها المستخدم.
         */
        'methods' => [
            ['id' => 'egypt',   'name_ar' => 'الهيئة المصرية العامة للمساحة',            'name_en' => 'Egyptian General Authority of Survey', 'fajr' => 19.5, 'isha' => 17.5, 'isha_min' => null, 'isha_min_ramadan' => null, 'regions' => ['EG', 'SD', 'LY', 'SY', 'LB', 'IQ', 'PS', 'JO']],
            ['id' => 'mwl',     'name_ar' => 'رابطة العالم الإسلامي',                     'name_en' => 'Muslim World League',                  'fajr' => 18.0, 'isha' => 17.0, 'isha_min' => null, 'isha_min_ramadan' => null, 'regions' => ['EU', 'FAR_EAST', 'US_SOME']],
            ['id' => 'umm-al-qura', 'name_ar' => 'أم القرى (مكة المكرمة)',                'name_en' => 'Umm al-Qura (Makkah)',                 'fajr' => 18.5, 'isha' => null, 'isha_min' => 90, 'isha_min_ramadan' => 120, 'regions' => ['SA', 'YE']],
            ['id' => 'karachi', 'name_ar' => 'جامعة العلوم الإسلامية بكراتشي',            'name_en' => 'University of Islamic Sciences, Karachi', 'fajr' => 18.0, 'isha' => 18.0, 'isha_min' => null, 'isha_min_ramadan' => null, 'regions' => ['PK', 'IN', 'BD', 'AF']],
            ['id' => 'isna',    'name_ar' => 'الجمعية الإسلامية لأمريكا الشمالية',         'name_en' => 'Islamic Society of North America',     'fajr' => 15.0, 'isha' => 15.0, 'isha_min' => null, 'isha_min_ramadan' => null, 'regions' => ['US', 'CA']],
            ['id' => 'kuwait',  'name_ar' => 'وزارة الأوقاف الكويتية',                    'name_en' => 'Kuwait Ministry of Awqaf',             'fajr' => 18.0, 'isha' => 17.5, 'isha_min' => null, 'isha_min_ramadan' => null, 'regions' => ['KW']],
            ['id' => 'qatar',   'name_ar' => 'قطر',                                        'name_en' => 'Qatar',                                'fajr' => 18.0, 'isha' => null, 'isha_min' => 90, 'isha_min_ramadan' => 90, 'regions' => ['QA']],
            ['id' => 'dubai',   'name_ar' => 'الإمارات (دبي)',                             'name_en' => 'UAE (Dubai)',                          'fajr' => 18.2, 'isha' => 18.2, 'isha_min' => null, 'isha_min_ramadan' => null, 'regions' => ['AE']],
            ['id' => 'singapore', 'name_ar' => 'سنغافورة / ماليزيا',                       'name_en' => 'Singapore / Malaysia',                 'fajr' => 20.0, 'isha' => 18.0, 'isha_min' => null, 'isha_min_ramadan' => null, 'regions' => ['SG', 'MY', 'ID', 'BN']],
        ],
        /** معامل ظل العصر: standard = ١ (الجمهور)، hanafi = ٢ (الحنفية). */
        'asr' => [
            ['id' => 'standard', 'factor' => 1, 'name_ar' => 'الجمهور (الشافعية والمالكية والحنابلة)', 'name_en' => 'Standard (Shafi’i, Maliki, Hanbali)'],
            ['id' => 'hanafi',   'factor' => 2, 'name_ar' => 'الحنفية',                                'name_en' => 'Hanafi'],
        ],
        /** عرض عالي (فوق 48°): بيتحدد وقت الفجر/العشاء لو الزاوية مش بتتحقق. */
        'high_latitude' => [
            ['id' => 'none',          'name_ar' => 'بدون',           'name_en' => 'None'],
            ['id' => 'angle',         'name_ar' => 'حسب الزاوية',     'name_en' => 'Angle based'],
            ['id' => 'one-seventh',   'name_ar' => 'سُبع الليل',      'name_en' => 'One-seventh of the night'],
            ['id' => 'middle-night',  'name_ar' => 'منتصف الليل',     'name_en' => 'Middle of the night'],
        ],
        'adjust_range_minutes' => 30,
        /** القبلة: إحداثيات الكعبة المشرفة. الحساب (الدائرة العظمى) على الجهاز. */
        'qibla' => ['lat' => 21.422487, 'lng' => 39.826206, 'name_ar' => 'الكعبة المشرفة', 'name_en' => 'The Holy Kaaba'],
        /** التقويم الهجري: الأساس أم القرى (Intl)، وفي مصر الرؤية فممكن يختلف يوم → المستخدم يضبط ±. */
        'hijri' => ['base' => 'umalqura', 'offset_default' => 0, 'offset_min' => -2, 'offset_max' => 2],
    ],

    // ------------------------------------------------------------------ المناسبات الهجرية (بند 5 — التقويم)
    'occasions' => [
        'name_ar' => 'المناسبات والأيام الفاضلة (التقويم الهجري)',
        'name_en' => 'Occasions and virtuous days (Hijri calendar)',
        'source_url' => '', 'license' => 'Original compilation (dates only)', 'license_url' => '',
        'attribution' => 'مواعيد المناسبات الهجرية المتفق عليها — تحتاج مراجعة شرعية قبل الإتاحة.',
        'notice' => '',
        /**
         * month: 1-12 (محرم … ذو الحجة)، 0 = كل شهر. day / to_day (اختياري لو فترة). months_except: شهور لا تنطبق فيها.
         * kind: fast صيام | season موسم/أيام فاضلة | eid عيد | date تاريخ/ذكرى (بدون عبادة مخصوصة).
         * التواريخ المختلف في فضلها أو عبادتها (المولد، الإسراء والمعراج) مسجّلة كـ date ومتروك للمراجع إبقاؤها أو حذفها.
         */
        'items' => [
            ['id' => 'hijri-new-year',  'month' => 1,  'day' => 1,  'kind' => 'date',   'title_ar' => 'رأس السنة الهجرية',                  'title_en' => 'Islamic New Year'],
            ['id' => 'tasua',           'month' => 1,  'day' => 9,  'kind' => 'fast',   'title_ar' => 'تاسوعاء (صيام)',                     'title_en' => 'Tasu’a (fasting)'],
            ['id' => 'ashura',          'month' => 1,  'day' => 10, 'kind' => 'fast',   'title_ar' => 'عاشوراء (صيام)',                     'title_en' => 'Ashura (fasting)'],
            ['id' => 'mawlid',          'month' => 3,  'day' => 12, 'kind' => 'date',   'title_ar' => 'ذكرى المولد النبوي (تاريخ متداول)',   'title_en' => 'Prophet’s birth anniversary (commonly cited date)'],
            ['id' => 'isra-miraj',      'month' => 7,  'day' => 27, 'kind' => 'date',   'title_ar' => 'ذكرى الإسراء والمعراج (تاريخ متداول)', 'title_en' => 'Isra and Mi’raj anniversary (commonly cited date)'],
            ['id' => 'ramadan-start',   'month' => 9,  'day' => 1,  'kind' => 'season', 'title_ar' => 'أول رمضان',                          'title_en' => 'First of Ramadan'],
            ['id' => 'last-ten-nights', 'month' => 9,  'day' => 21, 'to_day' => 30, 'kind' => 'season', 'title_ar' => 'العشر الأواخر من رمضان', 'title_en' => 'Last ten nights of Ramadan'],
            ['id' => 'eid-al-fitr',     'month' => 10, 'day' => 1,  'kind' => 'eid',    'title_ar' => 'عيد الفطر المبارك',                  'title_en' => 'Eid al-Fitr'],
            ['id' => 'six-shawwal',     'month' => 10, 'day' => 2,  'to_day' => 29, 'kind' => 'fast', 'title_ar' => 'صيام ست من شوال (يبدأ من ٢ شوال)', 'title_en' => 'Six days of Shawwal (from the 2nd)'],
            ['id' => 'first-ten-hijjah', 'month' => 12, 'day' => 1, 'to_day' => 9,  'kind' => 'season', 'title_ar' => 'عشر ذي الحجة',        'title_en' => 'First days of Dhul Hijjah'],
            ['id' => 'arafah',          'month' => 12, 'day' => 9,  'kind' => 'fast',   'title_ar' => 'يوم عرفة',                           'title_en' => 'Day of Arafah'],
            ['id' => 'eid-al-adha',     'month' => 12, 'day' => 10, 'kind' => 'eid',    'title_ar' => 'عيد الأضحى المبارك',                 'title_en' => 'Eid al-Adha'],
            ['id' => 'tashreeq',        'month' => 12, 'day' => 11, 'to_day' => 13, 'kind' => 'eid', 'title_ar' => 'أيام التشريق',            'title_en' => 'Days of Tashreeq'],
            // الأيام البيض: ١٣ و١٤ و١٥ من كل شهر هجري (ما عدا ١٣ ذي الحجة لأنه من أيام التشريق).
            ['id' => 'white-13', 'month' => 0, 'day' => 13, 'months_except' => [12], 'kind' => 'fast', 'title_ar' => 'الأيام البيض (١٣)', 'title_en' => 'White Days (13th)'],
            ['id' => 'white-14', 'month' => 0, 'day' => 14, 'kind' => 'fast', 'title_ar' => 'الأيام البيض (١٤)', 'title_en' => 'White Days (14th)'],
            ['id' => 'white-15', 'month' => 0, 'day' => 15, 'kind' => 'fast', 'title_ar' => 'الأيام البيض (١٥)', 'title_en' => 'White Days (15th)'],
        ],
        'months' => [
            1 => ['ar' => 'محرم', 'en' => 'Muharram'], 2 => ['ar' => 'صفر', 'en' => 'Safar'], 3 => ['ar' => 'ربيع الأول', 'en' => 'Rabi’ al-awwal'],
            4 => ['ar' => 'ربيع الآخر', 'en' => 'Rabi’ al-thani'], 5 => ['ar' => 'جمادى الأولى', 'en' => 'Jumada al-ula'], 6 => ['ar' => 'جمادى الآخرة', 'en' => 'Jumada al-akhira'],
            7 => ['ar' => 'رجب', 'en' => 'Rajab'], 8 => ['ar' => 'شعبان', 'en' => 'Sha’ban'], 9 => ['ar' => 'رمضان', 'en' => 'Ramadan'],
            10 => ['ar' => 'شوال', 'en' => 'Shawwal'], 11 => ['ar' => 'ذو القعدة', 'en' => 'Dhul Qa’dah'], 12 => ['ar' => 'ذو الحجة', 'en' => 'Dhul Hijjah'],
        ],
    ],

    // ------------------------------------------------------------------ متابعة العبادات والأهداف وخطط الختمة (بند 7)
    'worship' => [
        'name_ar' => 'متابعة العبادات — هيكل التتبع والأهداف وخطط الختمة',
        'name_en' => 'Worship tracking — structure, goals and Khatma plans',
        'source_url' => '', 'license' => 'Original compilation (tracking structure only)', 'license_url' => '',
        'attribution' => 'قائمة عبادات عامة متفق على أصلها (فرائض وسنن وأذكار وصيام وصدقة) لأغراض التتبع الشخصي فقط، من غير أحكام أو أدلة — تحتاج مراجعة شرعية قبل الإتاحة.',
        'notice' => '',
        'groups' => [
            ['id' => 'fard',    'icon' => 'clock',        'title_ar' => 'الصلوات المفروضة', 'title_en' => 'Obligatory prayers'],
            ['id' => 'sunnah',  'icon' => 'star',         'title_ar' => 'السنن والنوافل',    'title_en' => 'Sunnah and voluntary prayers'],
            ['id' => 'quran',   'icon' => 'book-open',    'title_ar' => 'القرآن',             'title_en' => 'Quran'],
            ['id' => 'adhkar',  'icon' => 'heart',        'title_ar' => 'الأذكار',            'title_en' => 'Adhkar'],
            ['id' => 'fasting', 'icon' => 'moon',         'title_ar' => 'الصيام',             'title_en' => 'Fasting'],
            ['id' => 'giving',  'icon' => 'heart',         'title_ar' => 'الصدقة والبر',       'title_en' => 'Charity and good deeds'],
            ['id' => 'friday',  'icon' => 'calendar',     'title_ar' => 'يوم الجمعة',         'title_en' => 'Friday'],
        ],
        /**
         * kind: check = تمّت/لا (jamaa = يدعم علامة «في جماعة») | count = عدد (max + unit).
         * days: أيام الأسبوع اللي بتظهر فيها (0 = الأحد … 6 = السبت)، من غير days = كل يوم. default = بتظهر من أول مرة.
         */
        'items' => [
            ['id' => 'fajr',    'group' => 'fard', 'kind' => 'check', 'jamaa' => true, 'title_ar' => 'الفجر',  'title_en' => 'Fajr'],
            ['id' => 'dhuhr',   'group' => 'fard', 'kind' => 'check', 'jamaa' => true, 'title_ar' => 'الظهر',  'title_en' => 'Dhuhr'],
            ['id' => 'asr',     'group' => 'fard', 'kind' => 'check', 'jamaa' => true, 'title_ar' => 'العصر',  'title_en' => 'Asr'],
            ['id' => 'maghrib', 'group' => 'fard', 'kind' => 'check', 'jamaa' => true, 'title_ar' => 'المغرب', 'title_en' => 'Maghrib'],
            ['id' => 'isha',    'group' => 'fard', 'kind' => 'check', 'jamaa' => true, 'title_ar' => 'العشاء', 'title_en' => 'Isha'],
            ['id' => 'rawatib', 'group' => 'sunnah', 'kind' => 'check', 'title_ar' => 'السنن الرواتب',        'title_en' => 'Regular Sunnah prayers'],
            ['id' => 'duha',    'group' => 'sunnah', 'kind' => 'check', 'title_ar' => 'صلاة الضحى',           'title_en' => 'Duha prayer'],
            ['id' => 'witr',    'group' => 'sunnah', 'kind' => 'check', 'title_ar' => 'الوتر',                'title_en' => 'Witr'],
            ['id' => 'qiyam',   'group' => 'sunnah', 'kind' => 'check', 'default' => false, 'title_ar' => 'قيام الليل', 'title_en' => 'Night prayer'],
            ['id' => 'quran-pages', 'group' => 'quran', 'kind' => 'count', 'max' => 604, 'unit' => 'page', 'title_ar' => 'قراءة القرآن (صفحات)', 'title_en' => 'Quran reading (pages)'],
            ['id' => 'quran-listen', 'group' => 'quran', 'kind' => 'check', 'default' => false, 'title_ar' => 'الاستماع إلى القرآن', 'title_en' => 'Listening to the Quran'],
            ['id' => 'adhkar-morning', 'group' => 'adhkar', 'kind' => 'check', 'title_ar' => 'أذكار الصباح',  'title_en' => 'Morning adhkar'],
            ['id' => 'adhkar-evening', 'group' => 'adhkar', 'kind' => 'check', 'title_ar' => 'أذكار المساء',  'title_en' => 'Evening adhkar'],
            ['id' => 'adhkar-sleep',   'group' => 'adhkar', 'kind' => 'check', 'title_ar' => 'أذكار النوم',   'title_en' => 'Bedtime adhkar'],
            ['id' => 'adhkar-after-prayer', 'group' => 'adhkar', 'kind' => 'check', 'default' => false, 'title_ar' => 'أذكار بعد الصلاة', 'title_en' => 'Adhkar after prayer'],
            ['id' => 'dhikr-count', 'group' => 'adhkar', 'kind' => 'count', 'default' => false, 'max' => 100000, 'unit' => 'count', 'title_ar' => 'ذكر وتسبيح (عدد)', 'title_en' => 'Dhikr and tasbih (count)'],
            ['id' => 'fast',    'group' => 'fasting', 'kind' => 'check', 'default' => false, 'title_ar' => 'صيام اليوم', 'title_en' => 'Fasting today'],
            ['id' => 'sadaqah', 'group' => 'giving', 'kind' => 'check', 'default' => false, 'title_ar' => 'صدقة',        'title_en' => 'Charity'],
            ['id' => 'kahf',    'group' => 'friday', 'kind' => 'check', 'days' => [5], 'title_ar' => 'قراءة سورة الكهف', 'title_en' => 'Reading Surat Al-Kahf'],
            ['id' => 'salawat-friday', 'group' => 'friday', 'kind' => 'check', 'days' => [5], 'default' => false, 'title_ar' => 'الإكثار من الصلاة على النبي ﷺ', 'title_en' => 'Sending blessings upon the Prophet ﷺ'],
        ],
        'goals' => [
            'periods' => ['daily', 'weekly', 'monthly'],
            'max_goals' => 20,
            /** أهداف جاهزة: item من items، target منطقي للفترة (check ≤ عدد أيام الفترة، count ≤ max × الأيام). */
            'suggestions' => [
                ['id' => 'fajr-daily', 'item' => 'fajr',           'period' => 'weekly',  'target' => 7,   'title_ar' => 'الفجر كل يوم',                 'title_en' => 'Fajr every day'],
                ['id' => 'quran-5-pages',      'item' => 'quran-pages',    'period' => 'daily',   'target' => 5,   'title_ar' => 'خمس صفحات من القرآن يوميًا',  'title_en' => 'Five Quran pages a day'],
                ['id' => 'quran-20-pages',     'item' => 'quran-pages',    'period' => 'daily',   'target' => 20,  'title_ar' => 'عشرون صفحة يوميًا (ختمة شهرية)', 'title_en' => 'Twenty pages a day (monthly Khatma)'],
                ['id' => 'quran-month-100',    'item' => 'quran-pages',    'period' => 'monthly', 'target' => 100, 'title_ar' => 'مئة صفحة في الشهر',             'title_en' => '100 pages a month'],
                ['id' => 'morning-adhkar',     'item' => 'adhkar-morning', 'period' => 'weekly',  'target' => 7,   'title_ar' => 'أذكار الصباح كل يوم',          'title_en' => 'Morning adhkar every day'],
                ['id' => 'evening-adhkar',     'item' => 'adhkar-evening', 'period' => 'weekly',  'target' => 7,   'title_ar' => 'أذكار المساء كل يوم',          'title_en' => 'Evening adhkar every day'],
                ['id' => 'witr-daily',         'item' => 'witr',           'period' => 'weekly',  'target' => 7,   'title_ar' => 'الوتر كل ليلة',                'title_en' => 'Witr every night'],
                ['id' => 'duha-weekly',        'item' => 'duha',           'period' => 'weekly',  'target' => 4,   'title_ar' => 'الضحى أربع مرات في الأسبوع',   'title_en' => 'Duha four times a week'],
                ['id' => 'fast-mon-thu',       'item' => 'fast',           'period' => 'weekly',  'target' => 2,   'title_ar' => 'صيام يومين في الأسبوع',         'title_en' => 'Fast two days a week'],
                ['id' => 'kahf-friday',        'item' => 'kahf',           'period' => 'monthly', 'target' => 4,   'title_ar' => 'الكهف كل جمعة',                'title_en' => 'Al-Kahf every Friday'],
            ],
        ],
        'khatma' => [
            'min_days' => 1, 'max_days' => 730, 'max_active' => 3,
            'presets' => [
                ['id' => 'ramadan',    'days' => 30,  'season' => 'ramadan', 'title_ar' => 'ختمة رمضان (٣٠ يومًا)', 'title_en' => 'Ramadan Khatma (30 days)'],
                ['id' => 'one-month',  'days' => 30,  'title_ar' => 'ختمة في شهر',        'title_en' => 'One month'],
                ['id' => 'two-months', 'days' => 60,  'title_ar' => 'ختمة في شهرين',      'title_en' => 'Two months'],
                ['id' => 'three-months', 'days' => 90, 'title_ar' => 'ختمة في ثلاثة أشهر', 'title_en' => 'Three months'],
                ['id' => 'six-months', 'days' => 180, 'title_ar' => 'ختمة في ستة أشهر',    'title_en' => 'Six months'],
                ['id' => 'one-year',   'days' => 365, 'title_ar' => 'ختمة في سنة',         'title_en' => 'One year'],
                ['id' => 'one-week',   'days' => 7,   'title_ar' => 'ختمة في أسبوع',       'title_en' => 'One week'],
            ],
        ],
        'stats' => ['streak_milestones' => [3, 7, 14, 30, 40, 100, 365], 'windows' => ['week', 'month', 'year']],
        'log'   => ['backfill_days' => 30],
    ],
];
