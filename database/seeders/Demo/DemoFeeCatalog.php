<?php

namespace Database\Seeders\Demo;

/**
 * كتالوج المصاريف الوهمية (مصدر واحد تقرأ منه DemoFeesSeeder و DemoPaymentsSeeder):
 *  - أسعار كل كلية (بالجنيه): سعر الساعة المعتمدة + مصاريف إدارية + قيد سنوي + خدمات + تخرج
 *  - طرق الدفع (على مستوى الجامعة + كل كلية)
 *  - الخصومات (تفوق / إخوة / أبناء هيئة التدريس / منحة ثانوية عامة...)
 *  - خطط الأقساط (قسطين / 3 أقساط / 4 أقساط)
 *
 * كل المواعيد UTC (زي ما المنصة بتخزّنها). الأرقام وهمية بالكامل (حسابات بنكية وهمية).
 */
final class DemoFeeCatalog
{
    /** أسعار الكليات: rate = سعر الساعة، admin = مصاريف إدارية ثابتة في الفصل، reg = قيد سنوي، svc = خدمات + تأمين صحي، grad = رسوم التخرج، max = أقصى ساعات تُحاسب */
    private const PRICES = [
        'cs'   => ['rate' => 1100, 'admin' => 1500, 'reg' => 2000, 'svc' => 450, 'grad' => 1500, 'max' => 21, 'summer' => 900],
        'med'  => ['rate' => 2600, 'admin' => 3000, 'reg' => 3500, 'svc' => 600, 'grad' => 3000, 'max' => 24, 'summer' => 2000],
        'dent' => ['rate' => 2300, 'admin' => 2500, 'reg' => 3000, 'svc' => 600, 'grad' => 2500, 'max' => 21, 'summer' => 1800],
        'pt'   => ['rate' => 1500, 'admin' => 2000, 'reg' => 2200, 'svc' => 500, 'grad' => 1800, 'max' => 21, 'summer' => 1200],
        'eng'  => ['rate' => 1400, 'admin' => 1800, 'reg' => 2200, 'svc' => 500, 'grad' => 1800, 'max' => 20, 'summer' => 1100],
    ];

    public static function price(string $key): array
    {
        return self::PRICES[$key] ?? self::PRICES['cs'];
    }

    /**
     * طرق الدفع على مستوى الجامعة.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function universityMethods(): array
    {
        return [
            ['kind' => 'bank_transfer', 'label' => 'تحويل بنكي - بنك مصر', 'account_name' => 'جامعة UIPE الدولية - حساب المصروفات', 'account_number' => 'EG380002000100010012345678901',
                'instructions' => "حوّل المبلغ على الحساب ده، واكتب رقمك الجامعي في خانة البيان، وارفع صورة إيصال التحويل من صفحة المصاريف.\nالتحويلات بتتراجع خلال يوم عمل واحد."],
            ['kind' => 'instapay', 'label' => 'إنستاباي', 'account_name' => 'UIPE University', 'account_number' => 'uipe.fees@instapay',
                'instructions' => 'ابعت المبلغ على العنوان ده عن طريق تطبيق إنستاباي، وخد لقطة شاشة لتأكيد العملية وارفعها مع رقم المرجع.'],
            ['kind' => 'wallet', 'label' => 'فودافون كاش', 'account_name' => 'جامعة UIPE الدولية', 'account_number' => '01000000100',
                'instructions' => 'حوّل من محفظتك على الرقم ده، واحتفظ برسالة التأكيد، وارفع صورتها مع رقم العملية.'],
            ['kind' => 'cash', 'label' => 'الخزينة - المبنى الإداري', 'account_name' => 'خزينة الجامعة', 'account_number' => null,
                'instructions' => 'الدفع النقدي في الخزينة من 9 الصبح لحد 2 الضهر (الأحد للخميس). الموظف بيسجّل الدفعة ويصدر الإيصال في نفس اللحظة.'],
        ];
    }

    /**
     * طرق الدفع الخاصة بكلية.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function facultyMethods(array $f): array
    {
        return [
            ['kind' => 'bank_transfer', 'label' => 'البنك الأهلي - حساب ' . $f['short_ar'], 'account_name' => 'كلية ' . $f['short_ar'] . ' - جامعة UIPE', 'account_number' => 'EG38000200' . $f['code'] . '00123456789012',
                'instructions' => 'حساب خاص بمصاريف الكلية. اكتب رقمك الجامعي في البيان وارفع صورة الإيصال.'],
            ['kind' => 'cash', 'label' => 'خزينة كلية ' . $f['short_ar'], 'account_name' => 'خزينة الكلية', 'account_number' => null,
                'instructions' => 'الدفع النقدي في شؤون الطلاب بالكلية يوميًا من 9 إلى 1.'],
        ];
    }

    /**
     * الخصومات (على مستوى الجامعة، عدا الأخير على مستوى كلية الحاسبات).
     *
     * @return array<int,array<string,mixed>>
     */
    public static function discounts(): array
    {
        return [
            ['key' => 'excel', 'name' => 'خصم التفوق الدراسي (معدل 3.5 فأكثر)', 'type' => 'percent', 'value' => 15, 'applies_kind' => 'tuition', 'condition' => 'min_gpa', 'condition_value' => '3.5',
                'note' => 'منحة تفوق دراسي لمن يحقق معدل تراكمي 3.5 فأكثر.'],
            ['key' => 'siblings', 'name' => 'خصم الإخوة', 'type' => 'percent', 'value' => 10, 'applies_kind' => 'tuition', 'condition' => 'manual', 'condition_value' => null,
                'note' => 'خصم للإخوة المقيدين بالجامعة في نفس الفصل (بعد تقديم المستندات).'],
            ['key' => 'staff_kids', 'name' => 'خصم أبناء أعضاء هيئة التدريس', 'type' => 'percent', 'value' => 25, 'applies_kind' => 'tuition', 'condition' => 'manual', 'condition_value' => null,
                'note' => 'لأبناء أعضاء هيئة التدريس والهيئة المعاونة العاملين بالجامعة.'],
            ['key' => 'thanaweya', 'name' => 'منحة المتفوقين في الثانوية العامة', 'type' => 'percent', 'value' => 20, 'applies_kind' => 'tuition', 'condition' => 'manual', 'condition_value' => null,
                'note' => 'منحة للحاصلين على 98% فأكثر في الثانوية العامة (سنة أولى).'],
            ['key' => 'senior_cs', 'name' => 'خصم الفرقة الرابعة - الحاسبات', 'type' => 'fixed', 'value' => 500, 'applies_kind' => 'tuition', 'condition' => 'academic_year', 'condition_value' => '4',
                'faculty_key' => 'cs', 'note' => 'تشجيع طلاب الفرقة النهائية بكلية الحاسبات والمعلومات.'],
        ];
    }

    /**
     * خطط الأقساط للفصل الأول 2026/2027 (مجموع النسب = 100).
     *
     * @return array<int,array{name:string,rows:array<int,array{pct:int,due_at:string}>,is_default:bool}>
     */
    public static function plansTerm1(): array
    {
        return [
            ['name' => 'قسطين (60% / 40%)', 'is_default' => false, 'rows' => [
                ['pct' => 60, 'due_at' => '2026-10-05 09:00:00'], ['pct' => 40, 'due_at' => '2026-11-20 10:00:00'],
            ]],
            ['name' => '3 أقساط (40% / 30% / 30%)', 'is_default' => false, 'rows' => [
                ['pct' => 40, 'due_at' => '2026-10-05 09:00:00'], ['pct' => 30, 'due_at' => '2026-11-10 10:00:00'], ['pct' => 30, 'due_at' => '2026-12-20 10:00:00'],
            ]],
            ['name' => '4 أقساط متساوية', 'is_default' => false, 'rows' => [
                ['pct' => 25, 'due_at' => '2026-10-05 09:00:00'], ['pct' => 25, 'due_at' => '2026-11-05 10:00:00'],
                ['pct' => 25, 'due_at' => '2026-12-05 10:00:00'], ['pct' => 25, 'due_at' => '2027-01-05 10:00:00'],
            ]],
        ];
    }

    /** خطط الفصل الثاني 2026/2027 (لسه ما بدأش). */
    public static function plansTerm2(): array
    {
        return [
            ['name' => 'قسطين (50% / 50%)', 'is_default' => false, 'rows' => [
                ['pct' => 50, 'due_at' => '2027-02-05 10:00:00'], ['pct' => 50, 'due_at' => '2027-03-20 09:00:00'],
            ]],
            ['name' => '3 أقساط (40% / 30% / 30%)', 'is_default' => false, 'rows' => [
                ['pct' => 40, 'due_at' => '2027-02-05 10:00:00'], ['pct' => 30, 'due_at' => '2027-03-10 09:00:00'], ['pct' => 30, 'due_at' => '2027-04-10 09:00:00'],
            ]],
        ];
    }

    /**
     * بنود الرسوم لكلية. ترتيب المفاتيح ثابت ويستخدمه DemoPaymentsSeeder:
     *   hist2 | t1 | t2 | reg | svc | grad | summer
     *
     * @return array<string,array<string,mixed>>
     */
    public static function items(string $key): array
    {
        $p = self::price($key);
        $histAmount = $p['admin'] + 16 * $p['rate'];

        return [
            // الفصل الثاني 2025/2026 (انتهى — كله مسدّد تقريبًا)
            'hist2' => [
                'name' => 'مصروفات الفصل الدراسي الثاني 2025/2026', 'kind' => 'tuition', 'pricing_mode' => 'fixed', 'amount' => $histAmount,
                'due_at' => '2026-02-15 10:00:00', 'late_type' => 'none', 'late_value' => 0, 'late_cap' => null, 'grace_days' => 0,
                'apply_discounts' => 0, 'allow_plan_choice' => 0,
                'description' => 'المصروفات الدراسية للفصل الثاني من العام الجامعي 2025/2026.',
            ],
            // الفصل الأول 2026/2027 — بالساعة المعتمدة
            't1' => [
                'name' => 'مصروفات الفصل الدراسي الأول 2026/2027', 'kind' => 'tuition', 'pricing_mode' => 'per_credit', 'amount' => $p['admin'],
                'per_credit_amount' => $p['rate'], 'min_hours' => 9, 'max_hours' => $p['max'],
                'due_at' => '2026-10-05 09:00:00', 'late_type' => 'per_week', 'late_value' => 150, 'late_cap' => 2000, 'grace_days' => 5,
                'apply_discounts' => 1, 'allow_plan_choice' => 1, 'remind_days' => 3,
                'description' => 'مصاريف إدارية ثابتة + سعر الساعة المعتمدة × ساعات الطالب المسجّلة في الفصل. تتوفر خطط تقسيط.',
            ],
            // الفصل الثاني 2026/2027 (قادم)
            't2' => [
                'name' => 'مصروفات الفصل الدراسي الثاني 2026/2027', 'kind' => 'tuition', 'pricing_mode' => 'fixed', 'amount' => $p['admin'] + 16 * $p['rate'],
                'due_at' => '2027-02-05 10:00:00', 'late_type' => 'per_week', 'late_value' => 150, 'late_cap' => 2000, 'grace_days' => 5,
                'apply_discounts' => 1, 'allow_plan_choice' => 1, 'remind_days' => 7,
                'description' => 'مقدّر على أساس 16 ساعة معتمدة، ويتم تسوية الفرق بعد التسجيل الفعلي في الفصل الثاني.',
            ],
            // قيد سنوي
            'reg' => [
                'name' => 'رسوم القيد السنوية 2026/2027', 'kind' => 'registration', 'pricing_mode' => 'fixed', 'amount' => $p['reg'],
                'due_at' => '2026-09-20 09:00:00', 'late_type' => 'percent', 'late_value' => 5, 'late_cap' => 500, 'grace_days' => 3,
                'apply_discounts' => 0, 'allow_plan_choice' => 0,
                'description' => 'رسوم القيد والملف الدراسي للعام 2026/2027 (تُسدّد مرة واحدة في العام).',
            ],
            // خدمات
            'svc' => [
                'name' => 'رسوم الخدمات الطلابية والتأمين الصحي 2026/2027', 'kind' => 'service', 'pricing_mode' => 'fixed', 'amount' => $p['svc'],
                'due_at' => '2026-10-20 09:00:00', 'late_type' => 'fixed', 'late_value' => 100, 'late_cap' => null, 'grace_days' => 0,
                'apply_discounts' => 0, 'allow_plan_choice' => 0,
                'description' => 'تأمين صحي + أنشطة طلابية + المكتبة + الاتحاد الرياضي.',
            ],
            // التخرج
            'grad' => [
                'name' => 'رسوم التخرج واستخراج الشهادة', 'kind' => 'other', 'pricing_mode' => 'fixed', 'amount' => $p['grad'],
                'due_at' => '2026-12-30 10:00:00', 'late_type' => 'fixed', 'late_value' => 200, 'late_cap' => null, 'grace_days' => 0,
                'apply_discounts' => 0, 'allow_plan_choice' => 0,
                'description' => 'رسوم الشهادة المؤقتة وكشف الدرجات النهائي وحفل التخرج.',
            ],
            // الصيفي
            'summer' => [
                'name' => 'رسوم الفصل الصيفي 2026', 'kind' => 'tuition', 'pricing_mode' => 'per_credit', 'amount' => 0,
                'per_credit_amount' => $p['summer'], 'min_hours' => 3, 'max_hours' => 9,
                'due_at' => '2026-06-18 09:00:00', 'late_type' => 'none', 'late_value' => 0, 'late_cap' => null, 'grace_days' => 0,
                'apply_discounts' => 0, 'allow_plan_choice' => 0,
                'description' => 'رسوم المواد المسجّلة في الفصل الصيفي (سعر الساعة المخفّض).',
            ],
        ];
    }
}
