<?php

namespace App\Services\Comms;

use App\Repositories\SettingRepository;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * UIPE Communication Gateway — البند 2: توصيل الـ OTP عبر البوابة.
 *
 * الكود بيتولّد ويتتحقق منه في OtpService (أو أي خدمة قائمة)؛ الخدمة دي مسؤولة عن «يوصل إزاي» بس:
 *  - القناة: اللي المستخدم طلبها (channel = email | sms | both)، وإلا الوضع المضبوط للغرض (settings: comms_mode_otp_{purpose}
 *    ثم comms_mode_otp ثم config comms.default_modes) — الافتراضي إيميل وبعدين SMS لو فشل.
 *  - الـ SMS بيتبعت لرقم متوثّق بس (phone_verified_at + hash مطابق للرقم الحالي). لو الرقم مش متوثّق بنرجع للإيميل بدل ما نفشل
 *    (فمفيش مستخدم بيتقفل برا، ومفيش تسريب في شاشات زي «نسيت كلمة السر»).
 *  - الإيميل بيتبعت بالقالب الحالي (emailSender)؛ نص الـ SMS مبيتخزنش في السجل (secret).
 */
class OtpDelivery
{
    /** الأغراض المدعومة → اسم الغرض في نص الـ SMS (عربي، إنجليزي). */
    public const PURPOSES = [
        'email_verify' => ['تأكيد الحساب', 'account verification'],
        'password_reset' => ['إعادة تعيين كلمة السر', 'password reset'],
        'login' => ['تسجيل الدخول', 'sign-in'],
        'desktop_lock' => ['فتح قفل الجهاز', 'device lock reset'],
        'session_takeover' => ['استرجاع الحساب', 'account recovery'],
        'account_recovery' => ['استرجاع الحساب', 'account recovery'],
        'self_delete' => ['حذف الحساب', 'account deletion'],
        'phone_verify' => ['تأكيد رقم الموبايل', 'mobile number verification'],
    ];

    public function __construct(private Gateway $gateway, private SettingRepository $settings)
    {
    }

    /** نص الـ SMS للـ OTP. */
    public static function smsText(string $purpose, string $code, int $minutes, string $locale, ?int $universityId = null): string
    {
        // البند 4: قالب مخصّص (جامعة ← عام ← افتراضي الكتالوج). لو مفيش/وقع → النص القديم تحت.
        $tpl = app(CommTemplateService::class)->smsFor('otp.' . $purpose, $locale, ['code' => $code, 'minutes' => $minutes], $universityId);
        if ($tpl !== null && str_contains($tpl, $code)) {
            return $tpl;
        }

        $label = self::PURPOSES[$purpose] ?? ['التحقق', 'verification'];
        if ($locale === 'en') {
            return "UIPE: Your {$label[1]} code is {$code}. Valid for {$minutes} min. Never share it.";
        }

        return "UIPE: كود {$label[0]} هو {$code}. صالح {$minutes} دقايق. متشاركوش مع حد.";
    }

    /** هل الرقم المسجّل للمستخدم متوثّق وصالح للإرسال؟ بيرجّع الرقم بصيغة E.164 أو null. */
    public static function verifiedPhone(object $user): ?string
    {
        $e164 = PhoneNumber::normalize((string) ($user->phone ?? ''));
        if (!$e164 || empty($user->phone_verified_at) || empty($user->phone_verified_hash)) {
            return null;
        }

        return hash_equals((string) $user->phone_verified_hash, PhoneNumber::hash($e164)) ? $e164 : null;
    }

    /** الجامعة التابع ليها المستخدم (لاختيار مزوّد/إعدادات الجامعة)، أو null = الإعداد العام. */
    public static function universityIdFor(int $userId): ?int
    {
        foreach (['universities', 'students', 'academic_staff'] as $table) {
            try {
                $v = DB::table($table)->where('user_id', $userId)->value($table === 'universities' ? 'id' : 'university_id');
                if ($v) {
                    return (int) $v;
                }
            } catch (Throwable) {
                // جدول/عمود مش موجود في البيئة دي — نكمّل.
            }
        }

        return null;
    }

    /** القناة الفعّالة: الطلب → الإعداد. بيرجّع email | sms | both | email_then_sms | sms_then_email. */
    public function modeFor(string $purpose, ?string $requested, bool $hasPhone, bool $hasEmail, ?int $universityId = null): string
    {
        $mode = null;
        if (in_array($requested, ['email', 'sms', 'both'], true)) {
            $mode = $requested;
        } else {
            // البند 4: override الجامعة (otp_{غرض} ثم otp) قبل الإعداد العام.
            $tenants = app(CommTenantService::class);
            foreach (['otp_' . $purpose, 'otp'] as $k) {
                if ($own = $tenants->modeFor($universityId, $k)) {
                    $mode = $own;
                    break;
                }
            }
        }
        if ($mode === null) {
            foreach (['comms_mode_otp_' . $purpose, 'comms_mode_otp'] as $key) {
                $v = (string) $this->settings->get($key, 'global', null, '');
                if (in_array($v, ['email', 'sms', 'both', 'email_then_sms', 'sms_then_email'], true)) {
                    $mode = $v;
                    break;
                }
            }
            $mode ??= (string) (config('comms.default_modes.otp') ?? 'email_then_sms');
        }

        if (!$hasPhone) {
            return 'email'; // رقم مش متوثّق → إيميل بس
        }
        if (!$hasEmail) {
            return 'sms';
        }

        return $mode;
    }

    /**
     * يبعت OTP لمستخدم. emailSender = دالة بترجّع bool بتبعت الإيميل بالقالب القائم (مثلًا MailService::sendPasswordResetOtp).
     *
     * @param object $user صف users (id, email, phone, phone_verified_at, phone_verified_hash, full_name)
     */
    public function send(object $user, string $purpose, string $code, int $minutes, string $locale, Closure $emailSender, mixed $channel = null): CommResult
    {
        $channel = is_string($channel) ? strtolower(trim($channel)) : null;
        $uni = self::universityIdFor((int) $user->id);
        // البند 4: جامعة موقوف عندها الـ SMS → كأن الرقم مش متوثّق (الإيميل يكمّل من غير ما حد يتقفل برا).
        $phone = app(CommTenantService::class)->smsEnabled($uni) ? self::verifiedPhone($user) : null;
        $hasEmail = filter_var((string) ($user->email ?? ''), FILTER_VALIDATE_EMAIL) !== false;
        $locale = $locale === 'en' ? 'en' : 'ar';

        return $this->gateway->send(new CommRequest(
            purpose: 'otp.' . $purpose,
            mode: $this->modeFor($purpose, $channel, $phone !== null, $hasEmail, $uni),
            userId: (int) $user->id,
            email: $hasEmail ? (string) $user->email : null,
            phone: $phone,
            name: (string) ($user->full_name ?? ''),
            locale: $locale,
            universityId: $uni,
            smsText: self::smsText($purpose, $code, $minutes, $locale, $uni),
            emailSender: $emailSender,
            secret: true,
            templateKey: 'otp.' . $purpose,
        ));
    }

    /** يبعت OTP لرقم معيّن SMS بس (توثيق رقم جديد — الرقم لسه مش متوثّق). */
    public function sendToPhone(object $user, string $e164, string $purpose, string $code, int $minutes, string $locale): CommResult
    {
        $locale = $locale === 'en' ? 'en' : 'ar';
        $uni = self::universityIdFor((int) $user->id);

        return $this->gateway->send(new CommRequest(
            purpose: 'otp.' . $purpose, mode: 'sms', userId: (int) $user->id, phone: $e164, name: (string) ($user->full_name ?? ''),
            locale: $locale, universityId: $uni,
            smsText: self::smsText($purpose, $code, $minutes, $locale, $uni), secret: true, templateKey: 'otp.' . $purpose,
        ));
    }
}
