<?php

namespace Database\Seeders\Demo;

/**
 * أسماء المواد الدراسية الوهمية (عربي | English) لكل كلية.
 * 6 مواد في كل فصل دراسي × (عدد سنوات الكلية × 2) فصل:
 *   cs=48 | med=72 | dent=60 | pt=48 | eng=60  => 288 مادة × 3 ساعات = ساعات التخرج في DemoCatalog بالظبط.
 *
 * الترتيب: السنة 1 ف1، السنة 1 ف2، السنة 2 ف1 ... إلخ (كل 6 مواد = فصل).
 */
final class DemoCourses
{
    public const PREFIX = ['cs' => 'CS', 'med' => 'MED', 'dent' => 'DEN', 'pt' => 'PT', 'eng' => 'ENG'];

    /** @return array<int,array{code:string,ar:string,en:string,year:int,sem:int,hours:int}> */
    public static function forFaculty(string $key): array
    {
        $out = [];
        foreach (self::raw()[$key] ?? [] as $i => $line) {
            [$ar, $en] = explode('|', $line, 2);
            $s = intdiv($i, 6);
            $year = intdiv($s, 2) + 1;
            $sem = $s % 2 + 1;
            $n = $i % 6 + 1;
            $out[] = [
                'code' => self::PREFIX[$key] . $year . $sem . str_pad((string) $n, 2, '0', STR_PAD_LEFT),
                'ar' => $ar, 'en' => $en, 'year' => $year, 'sem' => $sem, 'hours' => 3,
            ];
        }

        return $out;
    }

    /** @return array<string,array<int,string>> */
    private static function raw(): array
    {
        return [
            'cs' => [
                // السنة 1 - الفصل 1
                'مقدمة في علوم الحاسب|Introduction to Computer Science', 'أساسيات البرمجة|Programming Fundamentals', 'الرياضيات المتقطعة|Discrete Mathematics',
                'التفاضل والتكامل|Calculus', 'الفيزياء العامة|General Physics', 'مهارات الاتصال والكتابة|Communication and Writing Skills',
                // 1-2
                'البرمجة الكائنية|Object-Oriented Programming', 'الجبر الخطي|Linear Algebra', 'مقدمة في نظم المعلومات|Introduction to Information Systems',
                'التصميم المنطقي|Logic Design', 'الإحصاء والاحتمالات|Probability and Statistics', 'اللغة الإنجليزية التقنية|Technical English',
                // 2-1
                'هياكل البيانات|Data Structures', 'تنظيم وعمارة الحاسب|Computer Organization and Architecture', 'نظم قواعد البيانات|Database Systems',
                'تحليل وتصميم النظم|Systems Analysis and Design', 'التحليل العددي|Numerical Analysis', 'أخلاقيات المهنة وحقوق الإنسان|Professional Ethics and Human Rights',
                // 2-2
                'تحليل وتصميم الخوارزميات|Design and Analysis of Algorithms', 'نظم التشغيل|Operating Systems', 'شبكات الحاسب|Computer Networks',
                'برمجة الويب|Web Programming', 'نظرية الحوسبة|Theory of Computation', 'التفاعل بين الإنسان والحاسب|Human-Computer Interaction',
                // 3-1
                'هندسة البرمجيات|Software Engineering', 'الذكاء الاصطناعي|Artificial Intelligence', 'الرسوم بالحاسب|Computer Graphics',
                'أمن المعلومات|Information Security', 'برمجة تطبيقات المحمول|Mobile Application Development', 'إدارة قواعد البيانات المتقدمة|Advanced Database Management',
                // 3-2
                'تعلم الآلة|Machine Learning', 'الحوسبة السحابية|Cloud Computing', 'تنقيب البيانات|Data Mining',
                'إنترنت الأشياء|Internet of Things', 'اختبار وضمان جودة البرمجيات|Software Testing and Quality Assurance', 'الحوسبة المتوازية|Parallel Computing',
                // 4-1
                'مشروع التخرج (1)|Graduation Project I', 'التعلم العميق|Deep Learning', 'رؤية الحاسب|Computer Vision',
                'تحليلات البيانات الضخمة|Big Data Analytics', 'إدارة المشروعات البرمجية|Software Project Management', 'موضوعات مختارة في علوم الحاسب|Selected Topics in Computer Science',
                // 4-2
                'مشروع التخرج (2)|Graduation Project II', 'الأمن السيبراني|Cybersecurity', 'ريادة الأعمال التقنية|Technology Entrepreneurship',
                'التشفير|Cryptography', 'أخلاقيات الذكاء الاصطناعي|AI Ethics', 'تقنيات الحوسبة الحديثة|Emerging Computing Technologies',
            ],
            'med' => [
                'التشريح العام (1)|Gross Anatomy I', 'علم الأنسجة|Histology', 'الكيمياء الحيوية الطبية (1)|Medical Biochemistry I',
                'علم الأجنة|Embryology', 'الفيزياء الحيوية|Biophysics', 'مقدمة في الطب وأخلاقيات المهنة|Introduction to Medicine and Ethics',
                'التشريح العام (2)|Gross Anatomy II', 'علم الخلية|Cell Biology', 'الكيمياء الحيوية الطبية (2)|Medical Biochemistry II',
                'الفسيولوجيا (1)|Physiology I', 'مهارات التواصل الطبي|Medical Communication Skills', 'الإحصاء الحيوي|Biostatistics',
                'الفسيولوجيا (2)|Physiology II', 'التشريح العصبي|Neuroanatomy', 'الأحياء الدقيقة الطبية|Medical Microbiology',
                'علم المناعة|Immunology', 'علم الطفيليات الطبية|Medical Parasitology', 'طب المجتمع (1)|Community Medicine I',
                'علم الأمراض العام|General Pathology', 'الفارماكولوجيا (1)|Pharmacology I', 'الطب الشرعي والسموم|Forensic Medicine and Toxicology',
                'فسيولوجيا الجهاز العصبي|Neurophysiology', 'طب المجتمع (2)|Community Medicine II', 'مهارات الفحص الإكلينيكي (1)|Clinical Skills I',
                'علم الأمراض الخاص|Systemic Pathology', 'الفارماكولوجيا (2)|Pharmacology II', 'مقدمة في الأمراض الباطنة|Introduction to Internal Medicine',
                'مقدمة في الجراحة|Introduction to Surgery', 'علم النفس الطبي|Medical Psychology', 'مهارات الفحص الإكلينيكي (2)|Clinical Skills II',
                'الأشعة التشخيصية|Diagnostic Radiology', 'الأمراض الباطنة (1)|Internal Medicine I', 'الجراحة العامة (1)|General Surgery I',
                'مقدمة في طب الأطفال|Introductory Pediatrics', 'علم الأوبئة|Epidemiology', 'الطب المبني على الدليل|Evidence-Based Medicine',
                'الأمراض الباطنة (2)|Internal Medicine II', 'الجراحة العامة (2)|General Surgery II', 'طب الأطفال (1)|Pediatrics I',
                'النساء والتوليد (1)|Obstetrics and Gynecology I', 'أمراض القلب والأوعية الدموية|Cardiology', 'أمراض الصدر|Chest Diseases',
                'طب الأطفال (2)|Pediatrics II', 'النساء والتوليد (2)|Obstetrics and Gynecology II', 'طب الأعصاب|Neurology',
                'الأمراض الجلدية والتناسلية|Dermatology and Venereology', 'طب وجراحة العيون|Ophthalmology', 'الأنف والأذن والحنجرة|Otorhinolaryngology',
                'جراحة العظام|Orthopedic Surgery', 'الطب النفسي|Psychiatry', 'جراحة المخ والأعصاب|Neurosurgery',
                'جراحة المسالك البولية|Urology', 'التخدير والرعاية المركزة|Anesthesia and Intensive Care', 'طب الطوارئ|Emergency Medicine',
                'أمراض الجهاز الهضمي والكبد|Gastroenterology and Hepatology', 'أمراض الكلى|Nephrology', 'الغدد الصماء والسكر|Endocrinology and Diabetes',
                'أمراض الدم|Hematology', 'الأورام|Oncology', 'طب المسنين|Geriatrics',
                'الامتياز: الباطنة|Internship: Internal Medicine', 'الامتياز: الجراحة|Internship: Surgery', 'الامتياز: الأطفال|Internship: Pediatrics',
                'الامتياز: النساء والتوليد|Internship: Obstetrics and Gynecology', 'الامتياز: الطوارئ|Internship: Emergency Medicine', 'الامتياز: طب الأسرة|Internship: Family Medicine',
                'الامتياز: العظام|Internship: Orthopedics', 'الامتياز: الرعاية المركزة|Internship: Intensive Care', 'الامتياز: الأشعة|Internship: Radiology',
                'الامتياز: الطب النفسي|Internship: Psychiatry', 'الامتياز: طب المجتمع|Internship: Community Medicine', 'بحث التخرج|Graduation Research Project',
            ],
            'dent' => [
                'التشريح العام لطلاب الأسنان|General Anatomy for Dentistry', 'الكيمياء الحيوية|Biochemistry', 'علم الأنسجة العام|General Histology',
                'الفيزياء الحيوية|Biophysics', 'مقدمة في طب الأسنان|Introduction to Dentistry', 'اللغة الإنجليزية الطبية|Medical English',
                'تشريح الرأس والرقبة|Head and Neck Anatomy', 'الفسيولوجيا العامة|General Physiology', 'علم الأنسجة الفموية|Oral Histology',
                'المواد الحيوية السنية (1)|Dental Biomaterials I', 'مورفولوجيا الأسنان|Dental Morphology', 'مهارات الاتصال|Communication Skills',
                'علم الأمراض العام|General Pathology', 'الأحياء الدقيقة الفموية|Oral Microbiology', 'الفارماكولوجيا|Pharmacology',
                'المواد الحيوية السنية (2)|Dental Biomaterials II', 'الأسنان التعويضية قبل الإكلينيكية|Preclinical Prosthodontics', 'علاج الجذور قبل الإكلينيكي|Preclinical Endodontics',
                'علم الأمراض الفموية|Oral Pathology', 'التخدير الموضعي|Local Anesthesia', 'الأشعة السنية|Dental Radiology',
                'حشو الأسنان قبل الإكلينيكي|Preclinical Operative Dentistry', 'مكافحة العدوى|Infection Control', 'طب الأسنان الوقائي|Preventive Dentistry',
                'الباطنة العامة لطلاب الأسنان|Internal Medicine for Dentistry', 'الجراحة العامة لطلاب الأسنان|General Surgery for Dentistry', 'أمراض اللثة (1)|Periodontology I',
                'معالجة الأسنان التحفظية (1)|Conservative Dentistry I', 'التركيبات الثابتة (1)|Fixed Prosthodontics I', 'جراحة الفم (1)|Oral Surgery I',
                'أمراض اللثة (2)|Periodontology II', 'معالجة الأسنان التحفظية (2)|Conservative Dentistry II', 'التركيبات الثابتة (2)|Fixed Prosthodontics II',
                'جراحة الفم (2)|Oral Surgery II', 'علاج الجذور (1)|Endodontics I', 'طب أسنان الأطفال (1)|Pediatric Dentistry I',
                'تقويم الأسنان (1)|Orthodontics I', 'علاج الجذور (2)|Endodontics II', 'التركيبات المتحركة|Removable Prosthodontics',
                'طب أسنان الأطفال (2)|Pediatric Dentistry II', 'تشخيص أمراض الفم|Oral Diagnosis', 'طب الفم والأشعة|Oral Medicine and Radiology',
                'تقويم الأسنان (2)|Orthodontics II', 'زراعة الأسنان|Dental Implantology', 'جراحة الفكين|Maxillofacial Surgery',
                'طب الأسنان التجميلي|Esthetic Dentistry', 'طب أسنان المجتمع|Community Dentistry', 'أخلاقيات المهنة والقانون الطبي|Ethics and Dental Jurisprudence',
                'الإكلينيك المتكامل (1)|Integrated Clinic I', 'علاج الجذور الإكلينيكي|Clinical Endodontics', 'التركيبات الإكلينيكية|Clinical Prosthodontics',
                'جراحة الفم الإكلينيكية|Clinical Oral Surgery', 'طب الأسنان الرقمي|Digital Dentistry', 'إدارة العيادة السنية|Dental Practice Management',
                'الإكلينيك المتكامل (2)|Integrated Clinic II', 'التقويم الإكلينيكي|Clinical Orthodontics', 'أمراض اللثة الإكلينيكي|Clinical Periodontology',
                'طب أسنان الأطفال الإكلينيكي|Clinical Pediatric Dentistry', 'طب الأسنان الشرعي|Forensic Dentistry', 'مشروع بحثي|Research Project',
            ],
            'pt' => [
                'التشريح العام|General Anatomy', 'الفسيولوجيا (1)|Physiology I', 'علم الأنسجة|Histology',
                'الفيزياء الطبية|Medical Physics', 'مقدمة في العلاج الطبيعي|Introduction to Physical Therapy', 'المصطلحات الطبية|Medical Terminology',
                'تشريح الجهاز الحركي|Musculoskeletal Anatomy', 'الفسيولوجيا (2)|Physiology II', 'الكيمياء الحيوية|Biochemistry',
                'الميكانيكا الحيوية (1)|Biomechanics I', 'مبادئ التمرينات العلاجية|Principles of Therapeutic Exercise', 'الإسعافات الأولية|First Aid',
                'الميكانيكا الحيوية (2)|Biomechanics II', 'العلاج بالكهرباء (1)|Electrotherapy I', 'التقييم العلاجي|Physical Therapy Assessment',
                'علم الأمراض|Pathology', 'علم النفس|Psychology', 'علم الحركة|Kinesiology',
                'العلاج بالكهرباء (2)|Electrotherapy II', 'العلاج المائي والتدليك|Hydrotherapy and Massage', 'فسيولوجيا الجهد البدني|Exercise Physiology',
                'الأشعة والتشخيص|Radiology and Diagnosis', 'الفارماكولوجيا|Pharmacology', 'طرق البحث العلمي|Research Methodology',
                'العلاج الطبيعي لأمراض العظام (1)|PT for Musculoskeletal Disorders I', 'العلاج الطبيعي لأمراض الأعصاب (1)|PT for Neurological Disorders I', 'العلاج الطبيعي للأطفال (1)|PT for Pediatrics I',
                'الأمراض الباطنة|Internal Medicine', 'جراحة العظام|Orthopedic Surgery', 'علاج الإصابات الرياضية|Sports Injuries Management',
                'العلاج الطبيعي لأمراض العظام (2)|PT for Musculoskeletal Disorders II', 'العلاج الطبيعي لأمراض الأعصاب (2)|PT for Neurological Disorders II', 'العلاج الطبيعي للأطفال (2)|PT for Pediatrics II',
                'العلاج الطبيعي للقلب والصدر (1)|PT for Cardiopulmonary Disorders I', 'جراحة المخ والأعصاب|Neurosurgery', 'الإحصاء الحيوي|Biostatistics',
                'العلاج الطبيعي للقلب والصدر (2)|PT for Cardiopulmonary Disorders II', 'العلاج الطبيعي للجراحة|PT for Surgical Conditions', 'العلاج الطبيعي للنساء والتوليد|PT in Obstetrics and Gynecology',
                'العلاج الطبيعي لكبار السن|Geriatric Physical Therapy', 'التأهيل المجتمعي|Community-Based Rehabilitation', 'أخلاقيات المهنة|Professional Ethics',
                'التدريب الإكلينيكي (1)|Clinical Training I', 'التدريب الإكلينيكي (2)|Clinical Training II', 'التأهيل المهني|Vocational Rehabilitation',
                'الأجهزة التعويضية والمساعدة|Orthotics and Prosthetics', 'إدارة العيادات والمراكز|Clinic and Center Management', 'مشروع التخرج|Graduation Project',
            ],
            'eng' => [
                'التفاضل والتكامل (1)|Calculus I', 'الفيزياء الهندسية (1)|Engineering Physics I', 'الكيمياء الهندسية|Engineering Chemistry',
                'الرسم الهندسي|Engineering Drawing', 'مقدمة في الحاسب والبرمجة|Introduction to Computing and Programming', 'اللغة الإنجليزية|English Language',
                'التفاضل والتكامل (2)|Calculus II', 'الفيزياء الهندسية (2)|Engineering Physics II', 'الميكانيكا الهندسية (استاتيكا)|Engineering Mechanics (Statics)',
                'علوم المواد|Materials Science', 'ورش الإنتاج|Production Workshops', 'الجبر الخطي|Linear Algebra',
                'المعادلات التفاضلية|Differential Equations', 'الديناميكا|Dynamics', 'مقاومة المواد (1)|Strength of Materials I',
                'الدوائر الكهربية (1)|Electric Circuits I', 'الديناميكا الحرارية|Thermodynamics', 'الاحتمالات والإحصاء|Probability and Statistics',
                'الرياضيات الهندسية|Engineering Mathematics', 'مقاومة المواد (2)|Strength of Materials II', 'ميكانيكا الموائع|Fluid Mechanics',
                'الدوائر الكهربية (2)|Electric Circuits II', 'التحليل العددي|Numerical Methods', 'المساحة الهندسية|Engineering Surveying',
                'تحليل الإنشاءات (1)|Structural Analysis I', 'الآلات الكهربية|Electrical Machines', 'انتقال الحرارة|Heat Transfer',
                'نظم التحكم الآلي (1)|Control Systems I', 'هندسة التصميم|Engineering Design', 'الاقتصاد الهندسي|Engineering Economics',
                'تحليل الإنشاءات (2)|Structural Analysis II', 'الإلكترونيات|Electronics', 'تصميم عناصر الآلات|Machine Design',
                'نظم التحكم الآلي (2)|Control Systems II', 'إدارة المشروعات الهندسية|Engineering Project Management', 'السلامة والصحة المهنية|Occupational Health and Safety',
                'الخرسانة المسلحة (1)|Reinforced Concrete I', 'نظم القوى الكهربية|Electrical Power Systems', 'هندسة التبريد والتكييف|Refrigeration and Air Conditioning',
                'المحاكاة الهندسية|Engineering Simulation', 'ميكانيكا التربة|Soil Mechanics', 'الطاقة المتجددة|Renewable Energy',
                'الخرسانة المسلحة (2)|Reinforced Concrete II', 'إلكترونيات القوى|Power Electronics', 'هندسة التصنيع|Manufacturing Engineering',
                'نظم الاتصالات|Communication Systems', 'هندسة الأساسات|Foundation Engineering', 'تقييم الأثر البيئي|Environmental Impact Assessment',
                'مشروع التخرج (1)|Graduation Project I', 'التصميم المتقدم|Advanced Design', 'الأتمتة الصناعية|Industrial Automation',
                'إدارة الجودة|Quality Management', 'هندسة القيمة|Value Engineering', 'موضوعات مختارة في الهندسة|Selected Topics in Engineering',
                'مشروع التخرج (2)|Graduation Project II', 'التدريب الميداني|Field Training', 'أخلاقيات المهنة الهندسية|Engineering Ethics',
                'ريادة الأعمال الهندسية|Engineering Entrepreneurship', 'تقنيات البناء الحديثة|Modern Construction Technologies', 'الاستدامة والهندسة الخضراء|Sustainability and Green Engineering',
            ],
        ];
    }
}
