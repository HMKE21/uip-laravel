<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UIPullUserLogin;
use App\Services\DriveAdminSettings;
use App\Services\UIPullAdminSettings;
use App\Services\UIPullLogins;
use App\Support\UIPullPlatforms;
use Illuminate\Http\Request;

/**
 * UIPull — الحسابات المربوطة (المستخدم بيسجّل دخول بحسابه على المنصة جوه تطبيق الأندرويد، والتحميلات بتاعته هو بس بتشتغل بيه).
 *
 *   GET    /uipull/accounts              المنصات المتاحة + حالة ربط المستخدم لكل واحدة (من غير أي cookies)
 *   POST   /uipull/accounts/{platform}   {cookies:[{url, header}]}  التطبيق بيبعت الـ cookies اللي قراها بعد تسجيل الدخول
 *   DELETE /uipull/accounts/{platform}   فك الربط (بيمسح الجلسة المخزّنة نهائيًا)
 *
 * الـ cookies بتتحوّل لصيغة Netscape وبتتفلتر على دومينات المنصة بس، وبتتخزّن مشفّرة (APP_KEY) ومبترجعش في أي response ولا لوج.
 * الجلسة دي بتتستخدم لتحميلات صاحبها بس (App\Services\UIPullLogins::as) وبتاخد الأولوية على تسجيل الدخول العام اللي الأدمن ضايفه.
 */
class UIPullAccountsApiController extends Controller
{
    /** نفس فحص باقي UIPull: الأدمن قفله / الدور مش مسموح / المستخدم ممنوع. */
    private function deny(Request $request)
    {
        $uid = (int) $request->attributes->get('uip_user_id');
        $role = (string) $request->attributes->get('uip_role');
        $d = DriveAdminSettings::denial($uid, $role, true) ?: UIPullAdminSettings::denial($uid, $role);

        return $d ? $this->apiError($d[0], ['code' => $d[2]], $d[1]) : null;
    }

    /** @return array<string,mixed> */
    private function present(string $key, array $p, ?UIPullUserLogin $row): array
    {
        $needsRelink = $row && $row->last_fail_at && (!$row->last_ok_at || $row->last_fail_at->gt($row->last_ok_at));

        return [
            'key'          => $key,
            'label'        => $p['label'],
            'login_url'    => $p['login_url'],
            'cookie_urls'  => $p['cookie_urls'],
            'domains'      => $p['domains'],
            'linked'       => $row !== null && trim((string) $row->cookies) !== '',
            'needs_relink' => (bool) $needsRelink,
            'linked_at'    => $row?->updated_at?->toIso8601String(),
            'last_ok_at'   => $row?->last_ok_at?->toIso8601String(),
            'last_error'   => $needsRelink ? (string) ($row->last_error ?? '') : '',
        ];
    }

    public function index(Request $request)
    {
        if ($r = $this->deny($request)) {
            return $r;
        }
        $uid = (int) $request->attributes->get('uip_user_id');
        try {
            $rows = UIPullUserLogin::query()->where('user_id', $uid)->get()->keyBy('platform');
        } catch (\Throwable $e) {
            $rows = collect(); // الجدول لسه مش موجود (migration مشتغلتش)
        }
        $out = [];
        foreach (UIPullPlatforms::ALL as $key => $p) {
            $out[] = $this->present($key, $p, $rows->get($key));
        }

        return $this->apiSuccess(['platforms' => $out]);
    }

    public function store(Request $request, string $platform)
    {
        if ($r = $this->deny($request)) {
            return $r;
        }
        $p = UIPullPlatforms::find($platform);
        if ($p === null) {
            return $this->apiError('هذه المنصة غير مدعومة.', ['code' => 'unknown_platform'], 404);
        }
        $data = $request->validate([
            'cookies'          => ['required', 'array', 'min:1', 'max:8'],
            'cookies.*.url'    => ['required', 'string', 'max:200'],
            'cookies.*.header' => ['required', 'string', 'max:30000'],
        ]);
        $uid = (int) $request->attributes->get('uip_user_id');

        // cookie header ("a=b; c=d") -> Netscape. بنقبل بس العناوين اللي في كتالوج المنصة بالظبط، وكل دومين بيتحدد من العنوان مش من التطبيق.
        $exp = time() + 180 * 86400; // انتهاء الجلسة الحقيقي مبيوصلش من الـ cookie header؛ yt-dlp بيحدّثه بعد أول استخدام
        $lines = ['# Netscape HTTP Cookie File'];
        $seen = [];
        foreach ($data['cookies'] as $c) {
            $url = rtrim(trim((string) $c['url']), '/');
            if (!in_array($url, $p['cookie_urls'], true)) {
                continue;
            }
            $dom = '.' . UIPullPlatforms::baseDomain((string) parse_url($url, PHP_URL_HOST));
            foreach (explode(';', (string) $c['header']) as $pair) {
                $pair = trim($pair);
                $eq = strpos($pair, '=');
                if ($pair === '' || $eq === false || $eq === 0) {
                    continue;
                }
                $name = substr($pair, 0, $eq);
                $val = substr($pair, $eq + 1);
                if (preg_match('/\A[!#$%&\'*+\-.^_`|~0-9A-Za-z]+\z/', $name) !== 1 || preg_match('/[\t\r\n\0]/', $val) === 1) {
                    continue;
                }
                if (isset($seen[$dom . '|' . $name])) {
                    continue;
                }
                $seen[$dom . '|' . $name] = true;
                $lines[] = implode("\t", [$dom, 'TRUE', '/', 'TRUE', (string) $exp, $name, $val]);
            }
        }
        $parsed = UIPullLogins::parseCookies(implode("\n", $lines), $p['cookie_domains']);
        if (!$parsed['ok'] || !$parsed['has_session']) {
            return $this->apiError('لم يكتمل تسجيل الدخول بعد. سجّل الدخول بحسابك وافتح الصفحة الرئيسية للمنصة ثم اضغط «تم».', ['code' => 'not_logged_in'], 422);
        }

        $row = UIPullUserLogin::query()->updateOrCreate(
            ['user_id' => $uid, 'platform' => $platform],
            [
                'domains'      => implode(',', $p['domains']),
                'cookies'      => $parsed['text'],
                'enabled'      => true,
                'last_ok_at'   => null,
                'last_fail_at' => null,
                'last_error'   => null,
            ]
        );
        UIPullLogins::flush();

        return $this->apiSuccess($this->present($platform, $p, $row), 'Account linked.');
    }

    public function destroy(Request $request, string $platform)
    {
        if ($r = $this->deny($request)) {
            return $r;
        }
        $p = UIPullPlatforms::find($platform);
        if ($p === null) {
            return $this->apiError('هذه المنصة غير مدعومة.', ['code' => 'unknown_platform'], 404);
        }
        $uid = (int) $request->attributes->get('uip_user_id');
        UIPullUserLogin::query()->where('user_id', $uid)->where('platform', $platform)->delete();
        UIPullLogins::flush();

        return $this->apiSuccess($this->present($platform, $p, null), 'Account unlinked.');
    }
}
