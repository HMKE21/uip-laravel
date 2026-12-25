<?php

namespace Database\Seeders\Demo;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * أدوات مشتركة لكل Seeders الداتا الوهمية (Demo*):
 *  - أسماء عربية (ثلاثية: الاسم + اسم الأب + اسم الجد) وما يقابلها بالإنجليزي
 *  - رقم قومي مصري صحيح البنية (قرن + تاريخ ميلاد + كود محافظة + نوع + رقم تحقق)
 *  - تليفونات مصرية، عناوين، محافظات
 *  - إدخال "آمن للأعمدة": بيتجاهل أي عمود مش موجود في الجدول (لو الـ schema اتغيّر)
 *
 * كل الأرقام العشوائية بتتولّد من seed ثابت => نفس الداتا في كل تشغيل.
 */
final class DemoKit
{
    public const DOMAIN_STUDENTS = 'students.uip.demo';
    public const DOMAIN_STAFF    = 'staff.uip.demo';
    public const UNIVERSITY_MAIL = 'university.uip.demo';

    /** كلمة سر كل الحسابات الوهمية (ثابتة بطلب صاحب المشروع). */
    public const PASSWORD = 'Passw0rd@2026';

    /** دومين الحسابات الوهمية الجديدة: drcomputer1@uipe.com / studentcomputer1@uipe.com ... */
    public const DOMAIN_UIPE = 'uipe.com';

    /** مفتاح الكلية في الكتالوج => الاسم المستخدم في الإيميل */
    public const FAC_SLUGS = [
        'cs' => 'computer', 'med' => 'medicine', 'dent' => 'dentistry', 'pt' => 'physicaltherapy', 'eng' => 'engineering',
    ];

    /** @var array<string,int> */
    private static array $accSeq = [];

    /** @var array<string,array<int,string>> */
    private static array $colCache = [];
    private static ?string $hash = null;
    private static int $emailSeq = 0;

    /** [عربي, English] */
    public const MALE = [
        ['أحمد', 'Ahmed'], ['محمد', 'Mohamed'], ['محمود', 'Mahmoud'], ['مصطفى', 'Mostafa'], ['علي', 'Ali'],
        ['عمر', 'Omar'], ['خالد', 'Khaled'], ['إبراهيم', 'Ibrahim'], ['حسن', 'Hassan'], ['حسين', 'Hussein'],
        ['يوسف', 'Youssef'], ['كريم', 'Karim'], ['طارق', 'Tarek'], ['عبد الله', 'Abdallah'], ['عبد الرحمن', 'Abdelrahman'],
        ['سيد', 'Sayed'], ['إسلام', 'Islam'], ['هشام', 'Hesham'], ['ياسر', 'Yasser'], ['وليد', 'Walid'],
        ['أيمن', 'Ayman'], ['شريف', 'Sherif'], ['تامر', 'Tamer'], ['باسم', 'Basem'], ['رامي', 'Ramy'],
        ['سامح', 'Sameh'], ['حاتم', 'Hatem'], ['ماجد', 'Maged'], ['نبيل', 'Nabil'], ['سعيد', 'Saeed'],
        ['جمال', 'Gamal'], ['صلاح', 'Salah'], ['فتحي', 'Fathy'], ['رمضان', 'Ramadan'], ['عادل', 'Adel'],
        ['أسامة', 'Osama'], ['مجدي', 'Magdy'], ['هاني', 'Hany'], ['وائل', 'Wael'], ['بلال', 'Belal'],
        ['زياد', 'Ziad'], ['مروان', 'Marwan'], ['آدم', 'Adam'], ['ياسين', 'Yassin'], ['سيف', 'Seif'],
        ['كريم', 'Kareem'], ['عمرو', 'Amr'], ['أنس', 'Anas'], ['فادي', 'Fady'], ['مينا', 'Mina'],
        ['بيشوي', 'Bishoy'], ['مارك', 'Mark'], ['جورج', 'George'], ['مايكل', 'Michael'], ['أدهم', 'Adham'],
        ['حمزة', 'Hamza'], ['معاذ', 'Moaz'], ['إيهاب', 'Ihab'], ['عصام', 'Essam'], ['رضا', 'Reda'],
        ['فؤاد', 'Fouad'], ['سمير', 'Samir'], ['منير', 'Mounir'], ['شعبان', 'Shaaban'], ['عزت', 'Ezzat'],
        ['لطفي', 'Lotfy'], ['ممدوح', 'Mamdouh'], ['صبري', 'Sabry'], ['كمال', 'Kamal'], ['محسن', 'Mohsen'],
    ];

    public const FEMALE = [
        ['ندى', 'Nada'], ['سارة', 'Sara'], ['مريم', 'Mariam'], ['فاطمة', 'Fatma'], ['آية', 'Aya'],
        ['نور', 'Nour'], ['هدى', 'Huda'], ['منى', 'Mona'], ['رنا', 'Rana'], ['دينا', 'Dina'],
        ['هبة', 'Heba'], ['إيمان', 'Eman'], ['أسماء', 'Asmaa'], ['شيماء', 'Shaimaa'], ['ريم', 'Reem'],
        ['ياسمين', 'Yasmin'], ['جميلة', 'Gamila'], ['سلمى', 'Salma'], ['ملك', 'Malak'], ['جنى', 'Jana'],
        ['لينا', 'Lina'], ['رودينا', 'Rodina'], ['أميرة', 'Amira'], ['داليا', 'Dalia'], ['نهى', 'Noha'],
        ['إسراء', 'Esraa'], ['بسمة', 'Basma'], ['رحمة', 'Rahma'], ['حبيبة', 'Habiba'], ['زينب', 'Zeinab'],
        ['عائشة', 'Aisha'], ['خديجة', 'Khadiga'], ['مي', 'Mai'], ['علا', 'Ola'], ['ولاء', 'Walaa'],
        ['سمر', 'Samar'], ['رشا', 'Rasha'], ['غادة', 'Ghada'], ['نجلاء', 'Naglaa'], ['سهير', 'Soheir'],
        ['ليلى', 'Laila'], ['تسنيم', 'Tasneem'], ['روان', 'Rawan'], ['جودي', 'Judy'], ['كنزي', 'Kenzy'],
        ['مروة', 'Marwa'], ['أمل', 'Amal'], ['سماح', 'Samah'], ['نيرمين', 'Nermeen'], ['ماريان', 'Marian'],
        ['مارتينا', 'Martina'], ['يمنى', 'Yomna'], ['فرح', 'Farah'], ['لبنى', 'Lobna'], ['هالة', 'Hala'],
    ];

    /** كود المحافظة في الرقم القومي => [عربي, English] */
    public const GOVS = [
        '01' => ['القاهرة', 'Cairo'], '02' => ['الإسكندرية', 'Alexandria'], '03' => ['بورسعيد', 'Port Said'],
        '04' => ['السويس', 'Suez'], '11' => ['دمياط', 'Damietta'], '12' => ['الدقهلية', 'Dakahlia'],
        '13' => ['الشرقية', 'Sharqia'], '14' => ['القليوبية', 'Qalyubia'], '15' => ['كفر الشيخ', 'Kafr El Sheikh'],
        '16' => ['الغربية', 'Gharbia'], '17' => ['المنوفية', 'Monufia'], '18' => ['البحيرة', 'Beheira'],
        '19' => ['الإسماعيلية', 'Ismailia'], '21' => ['الجيزة', 'Giza'], '22' => ['بني سويف', 'Beni Suef'],
        '23' => ['الفيوم', 'Fayoum'], '24' => ['المنيا', 'Minya'], '25' => ['أسيوط', 'Assiut'],
        '26' => ['سوهاج', 'Sohag'], '27' => ['قنا', 'Qena'], '28' => ['أسوان', 'Aswan'], '29' => ['الأقصر', 'Luxor'],
    ];

    /** أحياء/مناطق للعناوين */
    public const STREETS = [
        'شارع الجمهورية', 'شارع النصر', 'شارع التحرير', 'شارع الجيش', 'شارع فيصل', 'شارع الهرم', 'شارع مصطفى النحاس',
        'شارع عباس العقاد', 'شارع الثورة', 'شارع سعد زغلول', 'شارع البحر', 'شارع الجلاء', 'شارع الحرية', 'شارع المدينة المنورة',
    ];

    public const SCHOOLS = [
        'مدرسة الثانوية العسكرية', 'مدرسة النصر الثانوية بنين', 'مدرسة السلام الثانوية بنات', 'مدرسة المستقبل الثانوية',
        'مدرسة الشهيد أحمد حمدي الثانوية', 'مدرسة طلعت حرب الثانوية', 'مدرسة الأورمان الثانوية', 'مدرسة الإسكندرية الثانوية',
        'مدرسة الجزيرة الثانوية', 'مدرسة الشهيد عبد المنعم رياض الثانوية', 'مدرسة التوفيقية الثانوية', 'مدرسة العاشر من رمضان الثانوية',
    ];

    // ───────────────────────────── Random (deterministic) ─────────────────────────────

    public static function seed(int $seed = 20261211): void
    {
        mt_srand($seed);
    }

    public static function rand(int $a, int $b): int
    {
        return mt_rand($a, $b);
    }

    public static function chance(int $percent): bool
    {
        return mt_rand(1, 100) <= $percent;
    }

    /** @template T @param array<int,T> $arr @return T */
    public static function pick(array $arr)
    {
        return $arr[mt_rand(0, count($arr) - 1)];
    }

    /** يختار عنصر حسب أوزان [قيمة => وزن] */
    public static function weighted(array $map)
    {
        $sum = array_sum($map);
        $r = mt_rand(1, max(1, (int) $sum));
        foreach ($map as $k => $w) {
            $r -= $w;
            if ($r <= 0) {
                return $k;
            }
        }
        return array_key_first($map);
    }

    // ───────────────────────────── Identity helpers ─────────────────────────────

    /**
     * شخص عربي: الاسم الأول + اسم الأب + اسم الجد (زي: ندى محمد إبراهيم).
     *
     * @return array{gender:string,first_ar:string,first_en:string,father_ar:string,father_en:string,full_ar:string,full_en:string}
     */
    public static function person(string $gender): array
    {
        $first = $gender === 'female' ? self::pick(self::FEMALE) : self::pick(self::MALE);
        $father = self::pick(self::MALE);
        $grand = self::pick(self::MALE);

        return [
            'gender'    => $gender,
            'first_ar'  => $first[0],
            'first_en'  => $first[1],
            'father_ar' => $father[0],
            'father_en' => $father[1],
            'mother_ar' => self::pick(self::FEMALE)[0] . ' ' . self::pick(self::MALE)[0] . ' ' . self::pick(self::MALE)[0],
            'full_ar'   => $first[0] . ' ' . $father[0] . ' ' . $grand[0],
            'full_en'   => $first[1] . ' ' . $father[1] . ' ' . $grand[1],
            'grand_ar'  => $grand[0],
            'grand_en'  => $grand[1],
        ];
    }

    public static function gender(int $femalePercent = 50): string
    {
        return self::chance($femalePercent) ? 'female' : 'male';
    }

    /** إيميل فريد: ahmed.mohamed.0042@domain */
    public static function email(array $p, string $domain): string
    {
        self::$emailSeq++;

        return strtolower(preg_replace('/[^a-z]/i', '', $p['first_en']) . '.' . preg_replace('/[^a-z]/i', '', $p['father_en'])
            . '.' . str_pad((string) self::$emailSeq, 5, '0', STR_PAD_LEFT) . '@' . $domain);
    }

    /**
     * إيميل بنمط ثابت وعدّاد لكل (بادئة + كلية): drcomputer1@uipe.com, drcomputer2@uipe.com ...
     * $prefix: dr | ta | student | staff   — $facKey: cs|med|dent|pt|eng أو 'university' لموظفي الجامعة.
     */
    public static function accountEmail(string $prefix, string $facKey): string
    {
        $slug = self::FAC_SLUGS[$facKey] ?? preg_replace('/[^a-z]/', '', strtolower($facKey));
        $k = $prefix . $slug;
        self::$accSeq[$k] = (self::$accSeq[$k] ?? 0) + 1;

        return $k . self::$accSeq[$k] . '@' . self::DOMAIN_UIPE;
    }

    /** يصفّر العدّادات (قبل كل seeder بيبدأ ترقيم من 1). */
    public static function resetAccountSeq(): void
    {
        self::$accSeq = [];
    }

    public static function username(string $email): string
    {
        return substr(str_replace('.', '_', explode('@', $email)[0]), 0, 32);
    }

    /** رقم قومي مصري: C YYMMDD GG SSSS K  (SSSS رقم النوع في الخانة 13: فردي=ذكر، زوجي=أنثى) */
    public static function nationalId(Carbon $birth, string $govCode, string $gender): string
    {
        $century = (int) $birth->format('Y') >= 2000 ? '3' : '2';
        $seq3 = str_pad((string) mt_rand(0, 999), 3, '0', STR_PAD_LEFT);
        $g = $gender === 'male' ? [1, 3, 5, 7, 9][mt_rand(0, 4)] : [0, 2, 4, 6, 8][mt_rand(0, 4)];

        return $century . $birth->format('ymd') . $govCode . $seq3 . $g . mt_rand(0, 9);
    }

    public static function mobile(): string
    {
        return self::pick(['010', '011', '012', '015']) . str_pad((string) mt_rand(0, 99999999), 8, '0', STR_PAD_LEFT);
    }

    public static function address(string $govAr): array
    {
        $addr = mt_rand(1, 120) . ' ' . self::pick(self::STREETS) . '، ' . $govAr;

        return [$addr, $govAr];
    }

    public static function birthDate(int $minAge, int $maxAge): Carbon
    {
        return Carbon::now()->subYears(mt_rand($minAge, $maxAge))->subDays(mt_rand(0, 364))->startOfDay();
    }

    // ───────────────────────────── DB helpers ─────────────────────────────

    /** كلمة سر واحدة لكل الحسابات الوهمية: Passw0rd@2026 (بتتطبع في الـ console). */
    public static function password(): string
    {
        return trim((string) env('DEMO_ACCOUNTS_PASSWORD', '')) ?: self::PASSWORD;
    }

    public static function passwordHash(): string
    {
        return self::$hash ??= password_hash(self::password(), PASSWORD_BCRYPT, ['cost' => 10]);
    }

    public static function has(string $table): bool
    {
        return Schema::hasTable($table);
    }

    /** @return array<int,string> */
    public static function columns(string $table): array
    {
        return self::$colCache[$table] ??= Schema::hasTable($table) ? Schema::getColumnListing($table) : [];
    }

    /** يحتفظ بالأعمدة الموجودة فعلًا في الجدول بس. */
    public static function filter(string $table, array $row): array
    {
        $cols = array_flip(self::columns($table));

        return array_intersect_key($row, $cols);
    }

    public static function nextId(string $table): int
    {
        return ((int) DB::table($table)->max('id')) + 1;
    }

    /** insert واحد (يرجع id لو الجدول فيه id). */
    public static function insert(string $table, array $row): int
    {
        if (!self::has($table)) {
            return 0;
        }

        return (int) DB::table($table)->insertGetId(self::filter($table, $row));
    }

    /** insert جماعي على دفعات؛ بيجمّع الصفوف حسب شكل الأعمدة. */
    public static function insertMany(string $table, array $rows, int $chunk = 400): int
    {
        if (!self::has($table) || $rows === []) {
            return 0;
        }
        $groups = [];
        foreach ($rows as $r) {
            $r = self::filter($table, $r);
            if ($r === []) {
                continue;
            }
            $groups[implode('|', array_keys($r))][] = $r;
        }
        $n = 0;
        foreach ($groups as $g) {
            foreach (array_chunk($g, $chunk) as $part) {
                DB::table($table)->insert($part);
                $n += count($part);
            }
        }

        return $n;
    }

    public static function now(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    public static function uuid(): string
    {
        return (string) \Illuminate\Support\Str::uuid();
    }

    public static function roleId(string $slug): ?int
    {
        $id = DB::table('roles')->where('slug', $slug)->value('id');

        return $id ? (int) $id : null;
    }

    /** يضمن وجود دور (لو مش موجود بيتضاف) ويرجع id. */
    public static function ensureRole(string $slug, string $ar, string $en): int
    {
        $id = self::roleId($slug);
        if ($id) {
            return $id;
        }

        return (int) DB::table('roles')->insertGetId(self::filter('roles', [
            'slug' => $slug, 'name_ar' => $ar, 'name_en' => $en,
        ]));
    }

    /** حذف cache الأعمدة (بعد أي migration تتشغّل في نفس العملية). */
    public static function flush(): void
    {
        self::$colCache = [];
    }
}
