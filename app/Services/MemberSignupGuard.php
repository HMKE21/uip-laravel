<?php
namespace App\Services;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/** حماية تسجيل العضو العام من الحسابات الوهمية. */
class MemberSignupGuard
{
    /** تسجيل العضو بحساب Google/Microsoft/GitHub: مغلق؟ (يُفحص قبل بدء التسجيل). */
    public static function socialClosed(string $locale = 'en'): ?string
    {
        if (config('member.signup_enabled')) return null;
        return $locale === 'ar' ? 'التسجيل للأعضاء غير متاح حاليًا.' : 'Member sign-up is not open yet.';
    }

    /**
     * عند إنشاء حساب عضو بعد التحقق من هويته عند المزوّد. الهوية والبريد مؤكَّدان من المزوّد،
     * فلا حاجة لفخ الروبوتات ولا لقياس زمن التعبئة؛ يبقى الهاتف والحد اليومي لكل شبكة.
     */
    public static function rejectSocial(Request $request, string $locale = 'en'): ?string
    {
        $ar = $locale === 'ar';
        if ($closed = self::socialClosed($locale)) return $closed;
        $phone = trim((string) $request->input('phone'));
        if (!preg_match('/^\+?[0-9]{10,15}$/', $phone)) return $ar ? 'أدخل رقم هاتف محمول صحيحًا.' : 'Enter a valid mobile number.';
        if (DB::table('users')->where('phone', $phone)->exists()) {
            return $ar ? 'رقم الهاتف هذا مستخدم من قبل.' : 'This mobile number is already used.';
        }
        $key = 'member-signup:' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, (int) config('member.signups_per_ip_per_day'))) {
            return $ar ? 'تجاوزت الحد المسموح للتسجيل من هذه الشبكة اليوم.' : 'Too many sign-ups from this network today.';
        }
        RateLimiter::hit($key, 86400);
        return null;
    }

    /** Returns an error message, or null when the signup may continue. */
    public static function reject(Request $request): ?string
    {
        if (!config('member.signup_enabled')) return 'Member sign-up is not open yet.';
        // Honeypot + a form filled faster than a person can type.
        if ($request->filled('website') || (int) $request->input('elapsed_ms') < 4000) return 'Could not create the account. Please try again.';
        $phone = trim((string) $request->input('phone'));
        if (!preg_match('/^\+?[0-9]{10,15}$/', $phone)) return 'Enter a valid mobile number.';
        if (DB::table('users')->where('phone', $phone)->where('email', '!=', (string) $request->input('email'))->exists()) {
            return 'This mobile number is already used.';
        }
        $key = 'member-signup:' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, (int) config('member.signups_per_ip_per_day'))) return 'Too many sign-ups from this network today.';
        RateLimiter::hit($key, 86400);
        return null;
    }
}
