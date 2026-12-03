<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Legal Center — الموافقات الإلزامية عند إنشاء أي حساب جديد (تسجيل بالإيميل أو عبر Google / Microsoft / GitHub).
 *
 * الفرونت بيبعت 4 علامات لازم تكون true، والسيرفر بيرفض إنشاء الحساب لو أي واحدة ناقصة (فمفيش طريقة للالتفاف من الـ API):
 *   accept_terms · accept_privacy · accept_aup · confirm_eligibility
 * والاختياري: marketing_opt_in (بيتسجّل true أو false ومش بيمنع التسجيل).
 *
 * الإصدارات هنا لازم تطابق `version` في src/config/legal/catalog.js بالفرونت. لما تنشر إصدار جديد من مستند غيّر رقمه هنا كمان.
 */
class LegalConsent
{
    public const REQUIRED = [
        'accept_terms'        => ['document' => 'terms-of-service', 'version' => '1.0'],
        'accept_privacy'      => ['document' => 'privacy-policy',   'version' => '1.0'],
        'accept_aup'          => ['document' => 'acceptable-use',   'version' => '1.0'],
        'confirm_eligibility' => ['document' => 'eligibility',      'version' => '1.0'],
    ];

    public const MARKETING = 'marketing_opt_in';

    private static function flag(Request $request, string $key): bool
    {
        return filter_var($request->input($key), FILTER_VALIDATE_BOOLEAN);
    }

    /** أسماء الموافقات الإلزامية الناقصة (فاضية = كله تمام). */
    public static function missing(Request $request): array
    {
        $missing = [];
        foreach (array_keys(self::REQUIRED) as $field) {
            if (!self::flag($request, $field)) {
                $missing[] = $field;
            }
        }
        return $missing;
    }

    /** 422 جاهز لو في موافقة ناقصة، وإلا null. */
    public static function reject(Request $request, bool $ar): ?JsonResponse
    {
        $missing = self::missing($request);
        if (!$missing) {
            return null;
        }
        return response()->json([
            'success' => false,
            'message' => $ar
                ? 'لازم توافق على كل الشروط المطلوبة (الشروط، والخصوصية، والاستخدام المقبول، وشرط العمر والأهلية) عشان تنشئ حسابك.'
                : 'You must accept all the required agreements (Terms, Privacy Policy, Acceptable Use and the age and eligibility confirmation) to create an account.',
            'data'    => null,
            'errors'  => ['code' => 'consent_required', 'missing' => $missing],
            'meta'    => (object) [],
        ], 422);
    }

    /**
     * بيسجّل الموافقات. بيتنادى جوه نفس transaction إنشاء الحساب، فلو التسجيل فشل ما يتبقاش سجل يتيم،
     * ولو السجل فشل (مثلًا الـ migration لسه ما اتشغلتش) الحساب ما يتعملش من غير إثبات موافقة.
     */
    public static function record(int $userId, Request $request, string $source = 'register'): void
    {
        $now = now();
        $base = [
            'user_id'     => $userId,
            'accepted'    => 1,
            'source'      => $source,
            'ip'          => $request->ip(),
            'user_agent'  => mb_substr((string) $request->userAgent(), 0, 255),
            'accepted_at' => $now,
        ];
        $rows = [];
        foreach (self::REQUIRED as $def) {
            $rows[] = $base + ['document' => $def['document'], 'version' => $def['version']];
        }
        // الاختياري: بنسجّل القرار نفسه (قبل/رفض) عشان نعرف نحترمه.
        $rows[] = array_merge($base, [
            'document' => 'marketing', 'version' => '1', 'accepted' => self::flag($request, self::MARKETING) ? 1 : 0,
        ]);

        DB::table('user_legal_consents')->insertOrIgnore($rows);
    }
}
