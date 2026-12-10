<?php

namespace App\Services\Comms;

/**
 * UIPE Communication Gateway — البند 4: كتالوج أحداث القوالب (عربي/إنجليزي).
 *
 * كل حدث ليه: مجموعة، اسم، متغيراته (مع قيم عيّنة للمعاينة)، المتغيرات الإجبارية، والنص الافتراضي لكل لغة.
 * الافتراضي هنا = نفس النصوص اللي كانت مكتوبة جوه الخدمات قبل البند 4 (فمفيش تغيير في السلوك لحد ما الأدمن أو الجامعة يخصّص).
 *
 * صيغة القالب:
 *   {var}        متغير. القيمة بتتحط مرة واحدة بس (محتوى المتغير نفسه مبيتعالجش تاني).
 *   [[ ... ]]    مقطع اختياري: بيتشال كله لو أي متغير جواه فاضي. مثال: "{brand}: {title}[[ - {body}]]".
 */
final class CommTemplateCatalog
{
    public const LOCALES = ['ar', 'en'];

    /** متغيرات متاحة في كل الأحداث. */
    private const GLOBAL_VARS = [
        'brand' => ['ar' => 'اسم الجهة (من إعدادات الجامعة، الافتراضي UIPE)', 'en' => 'Brand name (university setting, default UIPE)', 'sample' => 'UIPE'],
    ];

    /** @var array<string, array<string,mixed>>|null */
    private static ?array $cache = null;

    /** @return array<string, array<string,mixed>> */
    public static function all(): array
    {
        return self::$cache ??= self::build();
    }

    public static function has(string $key): bool
    {
        return isset(self::all()[$key]);
    }

    /** @return array<string,mixed>|null */
    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /** @return array<string, array{ar:string,en:string,sample:string}> */
    public static function varsFor(string $key): array
    {
        $e = self::get($key);

        return $e ? array_merge(self::GLOBAL_VARS, $e['vars']) : [];
    }

    /** @return array<string,string> قيم عيّنة لكل المتغيرات (للمعاينة والإرسال التجريبي). */
    public static function sample(string $key): array
    {
        $out = [];
        foreach (self::varsFor($key) as $name => $meta) {
            $out[$name] = (string) $meta['sample'];
        }

        return $out;
    }

    /** @return array{sms:?string,email_subject:?string,email_body:?string} */
    public static function defaults(string $key, string $locale): array
    {
        $e = self::get($key);
        $loc = $locale === 'en' ? 'en' : 'ar';

        return $e ? $e['defaults'][$loc] : ['sms' => null, 'email_subject' => null, 'email_body' => null];
    }

    // ───────────────────────── البناء ─────────────────────────

    /** @return array<string, array<string,mixed>> */
    private static function build(): array
    {
        $ev = [];

        // 1) OTP — نص الـ SMS بس (الإيميل بقالبه المصمَّم في MailService). الكود إجباري.
        foreach (OtpDelivery::PURPOSES as $purpose => $label) {
            $ev['otp.' . $purpose] = [
                'group' => 'otp',
                'label' => ['ar' => 'كود تحقق: ' . $label[0], 'en' => 'Verification code: ' . $label[1]],
                'secret' => true,
                'email' => false,
                'required' => ['code'],
                'vars' => [
                    'code' => ['ar' => 'كود التحقق', 'en' => 'The verification code', 'sample' => '123456'],
                    'minutes' => ['ar' => 'مدة الصلاحية بالدقايق', 'en' => 'Validity in minutes', 'sample' => '10'],
                ],
                'defaults' => [
                    'ar' => ['sms' => '{brand}: كود ' . $label[0] . ' هو {code}. صالح {minutes} دقائق. لا تشاركه مع أحد.', 'email_subject' => null, 'email_body' => null],
                    'en' => ['sms' => '{brand}: Your ' . $label[1] . ' code is {code}. Valid for {minutes} min. Never share it.', 'email_subject' => null, 'email_body' => null],
                ],
            ];
        }

        // 2) الإشعارات العامة: generic + فئة. SMS + إيميل إشعار (subject/body).
        $notifyVars = [
            'title' => ['ar' => 'عنوان الإشعار', 'en' => 'Notification title', 'sample' => 'امتحان قريب'],
            'body' => ['ar' => 'نص الإشعار (يمكن أن يكون فارغًا)', 'en' => 'Notification text (may be empty)', 'sample' => 'امتحان البرمجة بكرة الساعة 10'],
            'name' => ['ar' => 'اسم المستلم', 'en' => 'Recipient name', 'sample' => 'أحمد'],
        ];
        $notifyDefaults = [
            'ar' => ['sms' => '{brand}: {title}[[ - {body}]]', 'email_subject' => '{title}', 'email_body' => '{body}'],
            'en' => ['sms' => '{brand}: {title}[[ - {body}]]', 'email_subject' => '{title}', 'email_body' => '{body}'],
        ];
        $notifyLabels = [
            'generic' => ['إشعار عام (الافتراضي لكل الفئات)', 'General notification (default for all categories)'],
            'security' => ['إشعار أمني', 'Security notification'],
            'exams' => ['إشعار امتحانات', 'Exams notification'],
            'fees' => ['إشعار مصروفات', 'Fees notification'],
            'projects' => ['إشعار مشاريع', 'Projects notification'],
            'university' => ['إشعار الجامعة', 'University notification'],
            'system' => ['إشعار النظام', 'System notification'],
        ];
        foreach ($notifyLabels as $cat => $label) {
            $ev['notify.' . $cat] = [
                'group' => 'notify',
                'label' => ['ar' => $label[0], 'en' => $label[1]],
                'secret' => false,
                'email' => true,
                'required' => ['title'],
                'vars' => $notifyVars,
                'defaults' => $notifyDefaults,
            ];
        }

        // 3) المصروفات (SMS).
        $fee = fn (string $ar, string $en, array $vars, array $def) => [
            'group' => 'fees',
            'label' => ['ar' => $ar, 'en' => $en],
            'secret' => false,
            'email' => false,
            'required' => ['item'],
            'vars' => ['item' => ['ar' => 'اسم بند المصروفات', 'en' => 'Fee item name', 'sample' => 'رسوم الفصل الأول']] + $vars,
            'defaults' => ['ar' => ['sms' => $def[0], 'email_subject' => null, 'email_body' => null], 'en' => ['sms' => $def[1], 'email_subject' => null, 'email_body' => null]],
        ];
        $vAmount = ['ar' => 'قيمة المستحق', 'en' => 'Amount due', 'sample' => '5,000 EGP'];
        $vDue = ['ar' => 'آخر موعد للسداد', 'en' => 'Due date', 'sample' => '2028-12-31'];
        $vBalance = ['ar' => 'المتبقي', 'en' => 'Remaining balance', 'sample' => '2,500 EGP'];
        $ev['fees.issued'] = $fee('مصروفات جديدة', 'New fee issued', ['amount' => $vAmount, 'due' => $vDue], [
            '{brand}: مصروفات جديدة «{item}» بقيمة {amount}. آخر موعد: {due}.',
            '{brand}: New fee "{item}" of {amount}. Due: {due}.',
        ]);
        $ev['fees.reminder'] = $fee('تذكير بسداد', 'Payment reminder', ['balance' => $vBalance, 'due' => $vDue], [
            '{brand}: تذكير بسداد «{item}». المتبقي {balance}. آخر موعد: {due}.',
            '{brand}: Reminder to pay "{item}". Remaining {balance}. Due: {due}.',
        ]);
        $ev['fees.overdue'] = $fee('تأخر السداد', 'Payment overdue', ['balance' => $vBalance], [
            '{brand}: تأخر سداد «{item}». المتبقي {balance}. سدّد في أقرب وقت لتجنّب زيادة الغرامة.',
            '{brand}: "{item}" is overdue. Remaining {balance}. Pay soon to avoid a higher penalty.',
        ]);
        $ev['fees.confirmed'] = $fee('تأكيد دفعة', 'Payment confirmed', [
            'extra' => ['ar' => 'المبلغ المؤكَّد', 'en' => 'Confirmed amount', 'sample' => '2,500 EGP'],
            'balance_note' => ['ar' => 'جملة المتبقي (أو «تم السداد بالكامل»)', 'en' => 'Remaining sentence (or "paid in full")', 'sample' => 'المتبقي 2,500 EGP.'],
        ], [
            '{brand}: تم تأكيد دفعتك على «{item}» ({extra}). {balance_note}',
            '{brand}: Your payment for "{item}" ({extra}) was confirmed. {balance_note}',
        ]);
        $ev['fees.rejected'] = $fee('رفض إخطار دفع', 'Payment notice rejected', [
            'reason' => ['ar' => 'سبب الرفض (أول 60 حرف)', 'en' => 'Rejection reason (first 60 chars)', 'sample' => 'الإيصال غير واضح'],
        ], [
            '{brand}: تم رفض إخطار الدفع لـ «{item}». السبب: {reason}. راجع صفحة المصاريف.',
            '{brand}: Your payment notice for "{item}" was rejected. Reason: {reason}. Check the fees page.',
        ]);

        // 4) قفل الحساب (SMS مختصر من غير لينك؛ الإيميل بقالبه المصمَّم).
        $vUntil = ['ar' => 'وقت انتهاء القفل (فارغ إذا كان دائمًا)', 'en' => 'Lock end time (empty if permanent)', 'sample' => '2028-12-31 14:30'];
        $vSupport = ['ar' => 'رقم/إيميل الدعم (يمكن أن يكون فارغًا)', 'en' => 'Support phone/email (may be empty)', 'sample' => '19999'];
        $ev['account_lock.temporary'] = [
            'group' => 'account_lock', 'label' => ['ar' => 'قفل حساب مؤقت', 'en' => 'Temporary account lock'], 'secret' => false, 'email' => false, 'required' => [],
            'vars' => ['until' => $vUntil, 'support' => $vSupport],
            'defaults' => [
                'ar' => ['sms' => '{brand}: تم قفل حسابك مؤقتًا[[ حتى {until}]] بعد محاولات دخول فاشلة. إذا لم تكن أنت فغيّر كلمة السر فورًا[[ ({support})]].', 'email_subject' => null, 'email_body' => null],
                'en' => ['sms' => '{brand}: Your account was temporarily locked[[ until {until}]] after failed sign-in attempts. If this was not you, change your password now[[ ({support})]].', 'email_subject' => null, 'email_body' => null],
            ],
        ];
        $ev['account_lock.permanent'] = [
            'group' => 'account_lock', 'label' => ['ar' => 'قفل حساب دائم', 'en' => 'Permanent account lock'], 'secret' => false, 'email' => false, 'required' => [],
            'vars' => ['support' => $vSupport],
            'defaults' => [
                'ar' => ['sms' => '{brand}: تم قفل حسابك قفلًا دائمًا بعد محاولات دخول فاشلة. إذا لم تكن أنت فتواصل مع الدعم[[ ({support})]].', 'email_subject' => null, 'email_body' => null],
                'en' => ['sms' => '{brand}: Your account was permanently locked after failed sign-in attempts. If this was not you, contact support[[ ({support})]].', 'email_subject' => null, 'email_body' => null],
            ],
        ];

        // 5) تصعيد التنبيهات الأمنية للمناوبين.
        $ev['escalation.alert'] = [
            'group' => 'escalation', 'label' => ['ar' => 'تصعيد تنبيه أمني', 'en' => 'Security alert escalation'], 'secret' => false, 'email' => false, 'required' => ['title'],
            'vars' => [
                'severity' => ['ar' => 'درجة الخطورة (بحروف كبيرة)', 'en' => 'Severity (uppercase)', 'sample' => 'CRITICAL'],
                'title' => ['ar' => 'عنوان التنبيه', 'en' => 'Alert title', 'sample' => 'Multiple failed logins'],
                'detail' => ['ar' => 'أول سطر تفاصيل (يمكن أن يكون فارغًا)', 'en' => 'First detail line (may be empty)', 'sample' => '25 attempts from one IP'],
            ],
            'defaults' => [
                'ar' => ['sms' => '{brand} ALERT [{severity}] {title}[[ - {detail}]]', 'email_subject' => null, 'email_body' => null],
                'en' => ['sms' => '{brand} ALERT [{severity}] {title}[[ - {detail}]]', 'email_subject' => null, 'email_body' => null],
            ],
        ];

        // 6) رسالة الإرسال التجريبي.
        $ev['test.sms'] = [
            'group' => 'test', 'label' => ['ar' => 'رسالة تجريبية', 'en' => 'Test message'], 'secret' => false, 'email' => false, 'required' => [], 'vars' => [],
            'defaults' => [
                'ar' => ['sms' => '{brand}: رسالة تجريبية من بوابة الاتصالات. إذا وصلتك فالإعداد يعمل.', 'email_subject' => null, 'email_body' => null],
                'en' => ['sms' => '{brand}: test message from the communication gateway. If you got this, setup works.', 'email_subject' => null, 'email_body' => null],
            ],
        ];

        return $ev;
    }

    /** @return array<string,array{ar:string,en:string}> */
    public static function groups(): array
    {
        return [
            'otp' => ['ar' => 'أكواد التحقق', 'en' => 'Verification codes'],
            'notify' => ['ar' => 'الإشعارات', 'en' => 'Notifications'],
            'fees' => ['ar' => 'المصروفات', 'en' => 'Fees'],
            'account_lock' => ['ar' => 'قفل الحساب', 'en' => 'Account lock'],
            'escalation' => ['ar' => 'تصعيد التنبيهات', 'en' => 'Alert escalation'],
            'test' => ['ar' => 'تجريبي', 'en' => 'Test'],
        ];
    }
}
