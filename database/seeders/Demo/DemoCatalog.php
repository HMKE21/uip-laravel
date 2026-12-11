<?php

namespace Database\Seeders\Demo;

/**
 * كتالوج الجامعة الوهمية: 5 كليات + أقسامها (مصدر واحد تقرأ منه كل Seeders الـ Demo).
 *
 * years  = عدد سنوات الدراسة
 * hours  = إجمالي الساعات المعتمدة المطلوبة للتخرج
 * logo   = [شكل اللوجو, RGB]
 * depts  = [اسم عربي, English, كود القسم]
 */
final class DemoCatalog
{
    /** عدد الطلاب في كل كلية (5 كليات × 2000 = 10,000 طالب). */
    public const STUDENTS_PER_FACULTY = 2000;

    public const UNIVERSITY_EMAIL = 'university@uip.demo';   // نفس حساب "University@uip.demo" (البريد غير حساس لحالة الحروف)

    /** @return array<string,array<string,mixed>> */
    public static function faculties(): array
    {
        return [
            'cs' => [
                'ar' => 'كلية الحاسبات والمعلومات', 'en' => 'Faculty of Computers and Information',
                'short_ar' => 'الحاسبات', 'code' => '11', 'years' => 4, 'hours' => 144,
                'degree_ar' => 'بكالوريوس الحاسبات والمعلومات', 'degree_en' => 'Bachelor of Computers and Information',
                'logo' => ['chip', [37, 99, 235]], 'female_pct' => 45, 'secondary_pct' => [78, 94],
                'dean_ar' => 'أ.د. هشام عبد الحميد السيد', 'dean_en' => 'Prof. Hesham Abdelhamid El-Sayed',
                'skills' => ['PHP', 'Laravel', 'React', 'Python', 'SQL', 'Machine Learning', 'Flutter', 'Docker', 'Git', 'Cyber Security'],
                'interests' => 'الذكاء الاصطناعي، تعلم الآلة، هندسة البرمجيات، قواعد البيانات الضخمة',
                'depts' => [
                    ['علوم الحاسب', 'Computer Science', '01'],
                    ['نظم المعلومات', 'Information Systems', '02'],
                    ['الذكاء الاصطناعي', 'Artificial Intelligence', '03'],
                    ['أمن المعلومات', 'Cyber Security', '04'],
                    ['تكنولوجيا المعلومات', 'Information Technology', '05'],
                ],
            ],
            'med' => [
                'ar' => 'كلية الطب البشري', 'en' => 'Faculty of Medicine',
                'short_ar' => 'الطب البشري', 'code' => '12', 'years' => 6, 'hours' => 216,
                'degree_ar' => 'بكالوريوس الطب والجراحة', 'degree_en' => 'Bachelor of Medicine and Surgery (MBBCh)',
                'logo' => ['cross', [200, 40, 60]], 'female_pct' => 58, 'secondary_pct' => [95, 99],
                'dean_ar' => 'أ.د. مجدي فتحي عبد الرحمن', 'dean_en' => 'Prof. Magdy Fathy Abdelrahman',
                'skills' => ['الإسعافات الأولية', 'التشخيص السريري', 'الأشعة', 'البحث الطبي', 'الإحصاء الحيوي'],
                'interests' => 'الطب الباطني، الجراحة، الصحة العامة، الطب المبني على الدليل',
                'depts' => [
                    ['التشريح والأجنة', 'Anatomy and Embryology', '01'],
                    ['الفسيولوجيا الطبية', 'Medical Physiology', '02'],
                    ['الباطنة العامة', 'Internal Medicine', '03'],
                    ['الجراحة العامة', 'General Surgery', '04'],
                    ['طب الأطفال', 'Pediatrics', '05'],
                    ['النساء والتوليد', 'Obstetrics and Gynecology', '06'],
                ],
            ],
            'dent' => [
                'ar' => 'كلية طب الأسنان', 'en' => 'Faculty of Dentistry',
                'short_ar' => 'طب الأسنان', 'code' => '13', 'years' => 5, 'hours' => 180,
                'degree_ar' => 'بكالوريوس طب وجراحة الفم والأسنان', 'degree_en' => 'Bachelor of Dental Medicine and Surgery',
                'logo' => ['tooth', [13, 148, 136]], 'female_pct' => 62, 'secondary_pct' => [90, 98],
                'dean_ar' => 'أ.د. نبيل صلاح الدين محمود', 'dean_en' => 'Prof. Nabil Salaheldin Mahmoud',
                'skills' => ['حشو الأسنان', 'التركيبات الثابتة', 'الأشعة السنية', 'تقويم الأسنان'],
                'interests' => 'زراعة الأسنان، التقويم، علاج الجذور، طب أسنان الأطفال',
                'depts' => [
                    ['جراحة الفم والفكين', 'Oral and Maxillofacial Surgery', '01'],
                    ['تقويم الأسنان', 'Orthodontics', '02'],
                    ['علاج الجذور', 'Endodontics', '03'],
                    ['الأسنان التعويضية', 'Prosthodontics', '04'],
                    ['طب أسنان الأطفال', 'Pediatric Dentistry', '05'],
                ],
            ],
            'pt' => [
                'ar' => 'كلية العلاج الطبيعي', 'en' => 'Faculty of Physical Therapy',
                'short_ar' => 'العلاج الطبيعي', 'code' => '14', 'years' => 4, 'hours' => 144,
                'degree_ar' => 'بكالوريوس العلاج الطبيعي', 'degree_en' => 'Bachelor of Physical Therapy',
                'logo' => ['shield', [124, 58, 237]], 'female_pct' => 60, 'secondary_pct' => [82, 93],
                'dean_ar' => 'أ.د. سميرة حسين إبراهيم', 'dean_en' => 'Prof. Samira Hussein Ibrahim',
                'skills' => ['التدليك العلاجي', 'التأهيل الحركي', 'العلاج بالكهرباء', 'علاج الإصابات الرياضية'],
                'interests' => 'التأهيل العصبي، العلاج الطبيعي الرياضي، علاج الآلام المزمنة',
                'depts' => [
                    ['العلاج الطبيعي لأمراض الجهاز العصبي', 'PT for Neuromuscular Disorders', '01'],
                    ['العلاج الطبيعي لأمراض القلب والصدر', 'PT for Cardiovascular and Respiratory Disorders', '02'],
                    ['العلاج الطبيعي للعظام', 'PT for Musculoskeletal Disorders', '03'],
                    ['العلاج الطبيعي للأطفال', 'PT for Pediatrics', '04'],
                    ['العلاج الطبيعي للجراحة', 'PT for Surgery', '05'],
                ],
            ],
            'eng' => [
                'ar' => 'كلية الهندسة', 'en' => 'Faculty of Engineering',
                'short_ar' => 'الهندسة', 'code' => '15', 'years' => 5, 'hours' => 180,
                'degree_ar' => 'بكالوريوس الهندسة', 'degree_en' => 'Bachelor of Engineering',
                'logo' => ['gear', [234, 88, 12]], 'female_pct' => 28, 'secondary_pct' => [82, 96],
                'dean_ar' => 'أ.د. جمال رمضان عبد العزيز', 'dean_en' => 'Prof. Gamal Ramadan Abdelaziz',
                'skills' => ['AutoCAD', 'MATLAB', 'Revit', 'SolidWorks', 'PLC', 'Python'],
                'interests' => 'الإنشاءات الخرسانية، الطاقة المتجددة، أنظمة التحكم، الميكاترونيكس',
                'depts' => [
                    ['الهندسة المدنية', 'Civil Engineering', '01'],
                    ['الهندسة المعمارية', 'Architectural Engineering', '02'],
                    ['الهندسة الكهربية', 'Electrical Engineering', '03'],
                    ['الهندسة الميكانيكية', 'Mechanical Engineering', '04'],
                ],
            ],
        ];
    }

    /** تركيبة هيئة التدريس لكل قسم (36 عضو/معيد في القسم — مناسبة لـ 2000 طالب في الكلية): [rank name_en => العدد] */
    public const STAFF_MIX = [
        'Professor' => 4,
        'Associate Professor' => 3,
        'Assistant Professor' => 5,
        'Lecturer' => 6,
        'Assistant Lecturer' => 3,
        'Demonstrator' => 9,
        'Teaching Assistant' => 6,
    ];

    /** [الرتبة => [أقل عمر, أكبر عمر]] */
    public const STAFF_AGES = [
        'Professor' => [50, 65], 'Associate Professor' => [45, 55], 'Assistant Professor' => [38, 48],
        'Lecturer' => [33, 42], 'Assistant Lecturer' => [28, 36], 'Demonstrator' => [24, 30], 'Teaching Assistant' => [23, 29],
    ];

    public const RANKS = [
        ['Professor', 'أستاذ', 'academic', 10], ['Associate Professor', 'أستاذ مشارك', 'academic', 20],
        ['Assistant Professor', 'أستاذ مساعد', 'academic', 30], ['Lecturer', 'مدرس', 'academic', 40],
        ['Assistant Lecturer', 'مدرس مساعد', 'academic', 50], ['Demonstrator', 'معيد', 'academic', 60],
        ['Teaching Assistant', 'معيد مساعد تدريس', 'academic', 70], ['Dean', 'عميد الكلية', 'administrative', 30],
        ['Vice Dean', 'وكيل الكلية', 'administrative', 40], ['Head of Department', 'رئيس القسم', 'administrative', 50],
        ['University President', 'رئيس الجامعة', 'administrative', 10], ['Administrative Staff', 'موظف إداري', 'administrative', 60],
    ];

    public const DEGREE_UNIS = [
        ['جامعة القاهرة', 'مصر'], ['جامعة عين شمس', 'مصر'], ['جامعة الإسكندرية', 'مصر'], ['جامعة المنصورة', 'مصر'],
        ['جامعة أسيوط', 'مصر'], ['جامعة طنطا', 'مصر'], ['جامعة الأزهر', 'مصر'], ['جامعة ميونخ التقنية', 'ألمانيا'],
        ['جامعة مانشستر', 'المملكة المتحدة'], ['جامعة تورنتو', 'كندا'],
    ];

    public const JOBS_FATHER = ['موظف حكومي', 'مهندس', 'محاسب', 'مدرس', 'طبيب', 'تاجر', 'سائق', 'فني كهرباء', 'مزارع', 'محامٍ', 'صيدلي', 'موظف بنك', 'أعمال حرة', 'ضابط شرطة', 'مقاول'];
}
