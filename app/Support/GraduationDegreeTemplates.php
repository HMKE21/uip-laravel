<?php

namespace App\Support;

/**
 * قوالب جاهزة لاسم الدرجة العلمية على شهادة التخرج، لكل نوع كلية.
 *
 * الموظف مش بيكتب اسم الدرجة بإيده: النظام بيطابق اسم الكلية (عربي أو إنجليزي) على القوالب
 * اللي تحت، ويملا الدرجة تلقائي. التعديل اليدوي اختياري (لو الجامعة عايزة صياغة مختلفة).
 *
 * الترتيب مهم: الأكثر تحديدًا الأول (طب الأسنان قبل الطب، الطب البيطري قبل الطب، إلخ).
 * لو غيّرت حاجة هنا، غيّر نفس القوالب في
 * src/components/graduation/degreeTemplates.js (الفرونت بيعرضها كمعاينة قبل الاعتماد).
 */
class GraduationDegreeTemplates
{
    /** @var array<int, array{key:string, match:string[], ar:string, en:string}> */
    private const TEMPLATES = [
        ['key' => 'dentistry',    'match' => ['اسنان', 'dentist', 'dental'],                         'ar' => 'بكالوريوس طب وجراحة الفم والأسنان', 'en' => 'Bachelor of Dental Medicine and Surgery'],
        ['key' => 'veterinary',   'match' => ['بيطر', 'veterin'],                                    'ar' => 'بكالوريوس العلوم الطبية البيطرية',   'en' => 'Bachelor of Veterinary Medical Sciences'],
        ['key' => 'physio',       'match' => ['علاج طبيعي', 'physical therapy', 'physiotherap'],     'ar' => 'بكالوريوس العلاج الطبيعي',           'en' => 'Bachelor of Physical Therapy'],
        ['key' => 'nursing',      'match' => ['تمريض', 'nursing'],                                   'ar' => 'بكالوريوس التمريض',                  'en' => 'Bachelor of Nursing Science'],
        ['key' => 'pharmacy',     'match' => ['صيدل', 'pharmac'],                                    'ar' => 'بكالوريوس العلوم الصيدلية',          'en' => 'Bachelor of Pharmaceutical Sciences'],
        ['key' => 'medicine',     'match' => ['طب بشري', '=طب', '=الطب', '=medicine', 'medical school'],      'ar' => 'بكالوريوس الطب والجراحة',            'en' => 'Bachelor of Medicine and Surgery (M.B., B.Ch.)'],
        ['key' => 'applied_med',  'match' => ['علوم طبيه تطبيقيه', 'applied medical', 'health sciences', 'علوم الصحه'], 'ar' => 'بكالوريوس العلوم الطبية التطبيقية', 'en' => 'Bachelor of Applied Medical Sciences'],
        ['key' => 'computers',    'match' => ['حاسب', 'معلومات', 'computer', 'informatics', 'information tech', 'information system', 'artificial intell', 'ذكاء اصطناعي', 'data science', 'علوم البيانات', 'سيبراني', 'cyber'], 'ar' => 'بكالوريوس علوم الحاسب', 'en' => 'Bachelor of Computer Science'],
        ['key' => 'engineering',  'match' => ['هندس', 'engineering'],                                'ar' => 'بكالوريوس الهندسة',                  'en' => 'Bachelor of Engineering'],
        ['key' => 'architecture', 'match' => ['عمار', 'architect'],                                  'ar' => 'بكالوريوس العمارة',                  'en' => 'Bachelor of Architecture'],
        ['key' => 'law',          'match' => ['حقوق', 'law', 'legal'],                               'ar' => 'ليسانس الحقوق',                      'en' => 'Bachelor of Laws (LL.B.)'],
        ['key' => 'sharia',       'match' => ['شريع', 'sharia', 'islamic law'],                      'ar' => 'ليسانس الشريعة والقانون',            'en' => 'Bachelor of Sharia and Law'],
        ['key' => 'languages',    'match' => ['ألسن', 'languages', 'translation', 'ترجمه'],  'ar' => 'ليسانس الألسن',                      'en' => 'Bachelor of Languages and Translation'],
        ['key' => 'dar_uloom',    'match' => ['دار العلوم', 'dar al-uloom', 'dar al uloom'],         'ar' => 'ليسانس دار العلوم',                  'en' => 'Bachelor of Dar Al-Uloom'],
        ['key' => 'arts',         'match' => ['اداب', 'arts and humanit', 'faculty of arts', 'humanities'], 'ar' => 'ليسانس الآداب',               'en' => 'Bachelor of Arts'],
        ['key' => 'mass_comm',    'match' => ['اعلام', 'mass comm', 'media', 'journalism'],          'ar' => 'بكالوريوس الإعلام',                  'en' => 'Bachelor of Mass Communication'],
        ['key' => 'tourism',      'match' => ['سياح', 'فنادق', 'tourism', 'hotel', 'hospitality'],   'ar' => 'بكالوريوس السياحة والفنادق',        'en' => 'Bachelor of Tourism and Hotels'],
        ['key' => 'econ_politics','match' => ['اقتصاد وعلوم سياسيه', 'علوم سياسيه', 'political', 'economics'], 'ar' => 'بكالوريوس الاقتصاد والعلوم السياسية', 'en' => 'Bachelor of Economics and Political Science'],
        ['key' => 'business',     'match' => ['ادار', 'اعمال', 'business', 'management', 'administration'], 'ar' => 'بكالوريوس إدارة الأعمال', 'en' => 'Bachelor of Business Administration'],
        ['key' => 'commerce',     'match' => ['تجار', 'commerce', 'accounting', 'محاسب'],            'ar' => 'بكالوريوس التجارة',                  'en' => 'Bachelor of Commerce'],
        ['key' => 'early_child',  'match' => ['طفوله', 'رياض اطفال', 'early childhood', 'kindergarten'], 'ar' => 'بكالوريوس التربية للطفولة المبكرة', 'en' => 'Bachelor of Early Childhood Education'],
        ['key' => 'phys_edu',     'match' => ['تربيه رياضيه', 'تربية رياضية', 'physical education', 'sports'], 'ar' => 'بكالوريوس التربية الرياضية', 'en' => 'Bachelor of Physical Education'],
        ['key' => 'education',    'match' => ['تربي', 'education', 'التعليم'],                       'ar' => 'بكالوريوس التربية',                  'en' => 'Bachelor of Education'],
        ['key' => 'fine_arts',    'match' => ['فنون جميله', 'fine arts'],                            'ar' => 'بكالوريوس الفنون الجميلة',           'en' => 'Bachelor of Fine Arts'],
        ['key' => 'applied_arts', 'match' => ['فنون تطبيقيه', 'applied arts', 'design', 'تصميم'],    'ar' => 'بكالوريوس الفنون التطبيقية',         'en' => 'Bachelor of Applied Arts'],
        ['key' => 'agriculture',  'match' => ['زراع', 'agricult'],                                   'ar' => 'بكالوريوس العلوم الزراعية',          'en' => 'Bachelor of Agricultural Sciences'],
        ['key' => 'archaeology',  'match' => ['اثار', 'archaeolog'],                                 'ar' => 'ليسانس الآثار',                      'en' => 'Bachelor of Archaeology'],
        ['key' => 'science',      'match' => ['علوم', 'science'],                                    'ar' => 'بكالوريوس العلوم',                   'en' => 'Bachelor of Science'],
    ];

    /** يوحّد الكتابة: يشيل التشكيل، ويوحّد الألف والتاء المربوطة والياء، ويحوّل لحروف صغيرة. */
    public static function normalize(?string $text): string
    {
        $t = mb_strtolower(trim((string) $text));
        if ($t === '') {
            return '';
        }
        $t = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $t) ?? $t;
        $t = strtr($t, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي']);
        return preg_replace('/\s+/u', ' ', $t) ?? $t;
    }

    /**
     * القالب المناسب لكلية، أو null لو مفيش تطابق.
     *
     * @return array{key:string, ar:string, en:string}|null
     */
    public static function resolve(?string $facultyAr, ?string $facultyEn = null, ?string $departmentAr = null, ?string $departmentEn = null): ?array
    {
        // الكلية أولًا. لو اسمها مش واضح (مثلًا اسم عام) نجرّب القسم.
        foreach ([[$facultyAr, $facultyEn], [$departmentAr, $departmentEn]] as [$ar, $en]) {
            $hay = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', self::normalize(($ar ?? '') . ' ' . ($en ?? ''))));
            if ($hay === '') {
                continue;
            }
            $hay = ' ' . $hay . ' ';
            foreach (self::TEMPLATES as $tpl) {
                foreach ($tpl['match'] as $needle) {
                    // '=كلمة' يعني الكلمة كاملة (عشان "الطب" ما تطابقش "الطبيعة").
                    $n = $needle[0] === '=' ? ' ' . self::normalize(substr($needle, 1)) . ' ' : self::normalize($needle);
                    if (str_contains($hay, $n)) {
                        return ['key' => $tpl['key'], 'ar' => $tpl['ar'], 'en' => $tpl['en']];
                    }
                }
            }
        }
        return null;
    }

    /** كل القوالب (للعرض أو لقايمة اختيار). */
    public static function all(): array
    {
        return array_map(fn (array $t) => ['key' => $t['key'], 'ar' => $t['ar'], 'en' => $t['en']], self::TEMPLATES);
    }
}
