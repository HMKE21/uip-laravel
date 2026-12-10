<?php
namespace App\Services;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/** حماية تسجيل العضو العام من الحسابات الوهمية. */
class MemberSignupGuard
{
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
