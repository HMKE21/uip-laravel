<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UIPullSiteLogin;
use App\Services\AuditLogService;
use App\Services\UIPullAdminSettings;
use App\Services\UIPullLogins;
use App\Services\UIPullService;
use App\Support\UIPullException;
use App\Support\UIPullUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Admin → UIPull Control → Site logins (/api/v1/admin/uipull/control/logins*) — محمي بـ uip.auth + uip.admin.
 *
 *   GET    logins              كل تسجيلات الدخول (وصف بدون أسرار) + presets جاهزة (يوتيوب، فيميو، فيسبوك...)
 *   POST   logins              {name, domains, extractor?, cookies?, username?, password?, enabled?}
 *   PUT    logins/{id}         نفس الحقول (كلها اختيارية) + clear_cookies / clear_password. الباسورد/الـ cookies الفاضيين = سيبهم زي ما هم.
 *   DELETE logins/{id}
 *   POST   logins/{id}/test    {url} يحلّل رابط حقيقي بالدخول ده من غير كاش ويرجّع النتيجة (ok / رسالة الخطأ + سطر yt-dlp الأصلي)
 *
 * الـ cookies والباسورد بيتحفظوا مشفّرين ومبيرجعوش في أي response ولا في audit logs أبدًا (summary() وصفية بس).
 * كل تغيير بيتسجّل في audit logs بإجراء admin.uipull.login_* (من غير أسرار).
 */
class AdminUIPullLoginsApiController extends Controller
{
    /** قوالب جاهزة للأدمن (الفرونت بيملا منها الاسم والدومينات والـ extractor). */
    private const PRESETS = [
        ['key' => 'youtube',   'name' => 'YouTube',   'domains' => 'youtube.com,youtu.be', 'extractor' => '',          'methods' => ['cookies']],
        ['key' => 'vimeo',     'name' => 'Vimeo',     'domains' => 'vimeo.com',            'extractor' => 'vimeo',     'methods' => ['password', 'cookies']],
        ['key' => 'facebook',  'name' => 'Facebook',  'domains' => 'facebook.com,fb.watch', 'extractor' => '',         'methods' => ['cookies']],
        ['key' => 'instagram', 'name' => 'Instagram', 'domains' => 'instagram.com',        'extractor' => '',          'methods' => ['cookies']],
        ['key' => 'tiktok',    'name' => 'TikTok',    'domains' => 'tiktok.com',           'extractor' => '',          'methods' => ['cookies']],
        ['key' => 'x',         'name' => 'X (Twitter)', 'domains' => 'x.com,twitter.com',  'extractor' => '',          'methods' => ['cookies']],
    ];

    public function __construct(private AuditLogService $auditLog, private UIPullLogins $logins, private UIPullService $svc)
    {
    }

    private function adminId(Request $request): int
    {
        return (int) $request->attributes->get('uip_user_id');
    }

    /** سجل في audit logs من غير أسرار. */
    private function log(Request $request, string $action, UIPullSiteLogin $l, ?array $old = null): void
    {
        $this->auditLog->record($this->adminId($request), 'admin.uipull.login_' . $action, 'UIPullLogin', $l->id, $old, $this->safe($l), $request->ip());
    }

    /** @return array<string,mixed> */
    private function safe(UIPullSiteLogin $l): array
    {
        $s = $this->logins->summary($l);

        return [
            'name' => $s['name'], 'domains' => $s['domains'], 'extractor' => $s['extractor'], 'enabled' => $s['enabled'],
            'has_cookies' => $s['has_cookies'], 'has_password' => $s['has_password'], 'username' => $s['username'],
        ];
    }

    // ───────────────────────── قراءة ─────────────────────────

    public function index()
    {
        $items = UIPullSiteLogin::query()->orderBy('id')->get()->map(fn (UIPullSiteLogin $l) => $this->logins->summary($l))->all();

        return $this->apiSuccess(['items' => $items, 'presets' => self::PRESETS]);
    }

    // ───────────────────────── كتابة ─────────────────────────

    public function store(Request $request)
    {
        [$data, $err, $notes] = $this->validated($request, null);
        if ($err) {
            return $err;
        }
        $l = new UIPullSiteLogin();
        $l->fill($data + ['enabled' => (bool) $request->input('enabled', true), 'updated_by' => $this->adminId($request)]);
        $l->save();
        UIPullLogins::flush();
        $this->log($request, 'created', $l);

        return $this->apiSuccess($this->logins->summary($l), $this->saveMessage($notes), 201);
    }

    public function update(Request $request, int $id)
    {
        $l = UIPullSiteLogin::query()->find($id);
        if (!$l) {
            return $this->apiError('Login not found.', null, 404);
        }
        [$data, $err, $notes] = $this->validated($request, $l);
        if ($err) {
            return $err;
        }
        $old = $this->safe($l);
        if ($request->has('enabled')) {
            $data['enabled'] = (bool) $request->input('enabled');
        }
        $l->fill($data + ['updated_by' => $this->adminId($request)]);
        $l->save();
        UIPullLogins::flush();
        $this->log($request, 'updated', $l, $old);

        return $this->apiSuccess($this->logins->summary($l->refresh()), $this->saveMessage($notes));
    }

    public function destroy(Request $request, int $id)
    {
        $l = UIPullSiteLogin::query()->find($id);
        if (!$l) {
            return $this->apiError('Login not found.', null, 404);
        }
        $old = $this->safe($l);
        $l->delete();
        UIPullLogins::flush();
        $this->auditLog->record($this->adminId($request), 'admin.uipull.login_deleted', 'UIPullLogin', $id, $old, null, $request->ip());

        return $this->apiSuccess(null, 'Login deleted.');
    }

    // ───────────────────────── اختبار حي ─────────────────────────

    /** يحلّل رابط حقيقي بتسجيل الدخول ده (من غير كاش). بيرجّع 200 دايمًا مع ok=true/false عشان الأدمن يشوف السبب. */
    public function test(Request $request, int $id)
    {
        $l = UIPullSiteLogin::query()->find($id);
        if (!$l) {
            return $this->apiError('Login not found.', null, 404);
        }
        $url = trim((string) $request->input('url', ''));
        if ($url === '' || mb_strlen($url) > 2000) {
            return $this->apiError('url is required.', ['url' => ['A video link from this site is required.']], 422);
        }
        $chk = UIPullUrl::check($url);
        if (!$chk['ok']) {
            return $this->apiError(UIPullUrl::message($chk['code']), ['url' => [UIPullUrl::message($chk['code'])]], 422);
        }
        if (!$l->matchesHost($chk['host'])) {
            return $this->apiError('The link does not belong to this login\'s domains.', ['url' => ['Use a link from: ' . implode(', ', $l->domainList())]], 422);
        }
        if (!$l->enabled) {
            return $this->apiError('Enable this login first.', null, 422);
        }
        UIPullLogins::flush();
        UIPullAdminSettings::applyToConfig();
        Cache::forget('uipull:analyze:' . sha1($chk['url']));

        try {
            $r = $this->svc->analyze($chk['url']);
            Cache::forget('uipull:analyze:' . sha1($chk['url']));

            return $this->apiSuccess([
                'ok'       => true,
                'title'    => (string) ($r['title'] ?? ''),
                'source'   => (string) ($r['source'] ?? ''),
                'duration' => $r['duration_sec'] ?? null,
                'video'    => (bool) ($r['types']['video']['available'] ?? false),
                'audio'    => (bool) ($r['types']['audio']['available'] ?? false),
            ], 'Login works.');
        } catch (UIPullException $e) {
            return $this->apiSuccess([
                'ok'      => false,
                'code'    => $e->errorCode(),
                'message' => $e->getMessage(),
                'raw'     => $e->raw(), // سطر yt-dlp الأصلي (من غير أسرار) — للتشخيص
            ], 'Test failed.');
        }
    }

    // ───────────────────────── تحقق ─────────────────────────

    private function saveMessage(array $notes): string
    {
        $m = 'Saved.';
        if (($notes['dropped'] ?? 0) > 0 || ($notes['expired'] ?? 0) > 0) {
            $m .= ' Cookies cleaned: ' . (int) $notes['dropped'] . ' other-site and ' . (int) $notes['expired'] . ' expired lines were removed.';
        }

        return $m;
    }

    /** @return list<string>|null null = دومين غلط */
    private function normalizeDomains(mixed $raw): ?array
    {
        $parts = is_array($raw) ? $raw : preg_split('/[\s,;]+/', (string) $raw);
        $out = [];
        foreach ((array) $parts as $p) {
            $d = strtolower(trim((string) $p));
            if ($d === '') {
                continue;
            }
            $d = (string) preg_replace('#^[a-z][a-z0-9+.\-]*://#', '', $d);
            $d = (string) preg_replace('#[/?\#:].*$#', '', $d);
            $d = ltrim($d, '*.');
            if (!preg_match('/\A[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+\z/', $d) || strlen($d) > 120) {
                return null;
            }
            $out[$d] = true;
        }

        return array_keys($out);
    }

    /**
     * @return array{0:array<string,mixed>,1:?JsonResponse,2:array<string,int>}
     */
    private function validated(Request $request, ?UIPullSiteLogin $cur): array
    {
        $fail = fn (string $field, string $msg) => [[], $this->apiError($msg, [$field => [$msg]], 422), []];
        $data = [];
        $notes = [];

        // الاسم
        if ($cur === null || $request->has('name')) {
            $name = trim((string) $request->input('name', ''));
            if ($name === '' || mb_strlen($name) > 80) {
                return $fail('name', 'Name is required (up to 80 characters).');
            }
            $data['name'] = $name;
        }

        // الدومينات
        if ($cur === null || $request->has('domains')) {
            $domains = $this->normalizeDomains($request->input('domains'));
            if ($domains === null) {
                return $fail('domains', 'Domains look wrong. Use names like youtube.com, separated by commas.');
            }
            if ($domains === [] || strlen(implode(',', $domains)) > 500) {
                return $fail('domains', 'Add at least one domain (youtube.com, youtu.be ...).');
            }
            $data['domains'] = implode(',', $domains);
        }
        $domainsNow = array_values(array_filter(explode(',', $data['domains'] ?? ($cur?->domains ?? ''))));

        // اسم الموقع عند yt-dlp
        if ($cur === null || $request->has('extractor')) {
            $ex = strtolower(trim((string) $request->input('extractor', '')));
            if ($ex !== '' && preg_match('/\A[a-z0-9_]{2,40}\z/', $ex) !== 1) {
                return $fail('extractor', 'Extractor must be letters, numbers or underscore (for example vimeo).');
            }
            $data['extractor'] = $ex !== '' ? $ex : null;
        }

        // الحساب
        if ($request->has('username')) {
            $u = trim((string) $request->input('username', ''));
            if (mb_strlen($u) > 190 || preg_match('/[\x00-\x1f\x7f]/', $u) === 1) {
                return $fail('username', 'Username is invalid.');
            }
            $data['username'] = $u !== '' ? $u : null;
        }
        $pw = (string) $request->input('password', '');
        if ($pw !== '') {
            if (mb_strlen($pw) > 500 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $pw) === 1) {
                return $fail('password', 'Password is invalid.');
            }
            $data['password'] = $pw;
        } elseif ($request->boolean('clear_password') || (array_key_exists('username', $data) && $data['username'] === null)) {
            $data['password'] = null;
        }

        // cookies
        $raw = (string) $request->input('cookies', '');
        if (trim($raw) !== '') {
            if (strlen($raw) > 2 * 1048576) {
                return $fail('cookies', 'The cookies file is too large (max 2 MB).');
            }
            $p = UIPullLogins::parseCookies($raw, $domainsNow);
            if (!$p['ok']) {
                $msg = $p['error'] === 'no_valid'
                    ? 'No valid cookies for these domains. Use the Netscape cookies.txt format, for these sites only, not expired.'
                    : 'The cookies text is empty or not text.';

                return $fail('cookies', $msg);
            }
            $data['cookies'] = $p['text'];
            $notes = ['dropped' => $p['dropped'], 'expired' => $p['expired']];
        } elseif ($request->boolean('clear_cookies')) {
            $data['cookies'] = null;
        }

        // لازم طريقة دخول واحدة على الأقل بعد الحفظ
        $hasCookies = array_key_exists('cookies', $data) ? ($data['cookies'] ?? '') !== '' : trim((string) $cur?->cookies) !== '';
        $user = array_key_exists('username', $data) ? (string) ($data['username'] ?? '') : (string) ($cur?->username ?? '');
        $pass = array_key_exists('password', $data) ? (string) ($data['password'] ?? '') : (string) ($cur?->password ?? '');
        $ext = array_key_exists('extractor', $data) ? (string) ($data['extractor'] ?? '') : (string) ($cur?->extractor ?? '');
        if (!$hasCookies && ($user === '' || $pass === '')) {
            return $fail('cookies', 'Add cookies, or a username and password.');
        }
        if ($user !== '' && $pass !== '' && $ext === '') {
            return $fail('extractor', 'Username/password needs the site name yt-dlp uses (for example vimeo). For YouTube and most others use cookies instead.');
        }

        return [$data, null, $notes];
    }
}
