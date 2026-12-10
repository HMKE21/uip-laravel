<?php

namespace App\Services;

use App\Services\Identity\TokenRevocationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * سجل الموظفين (المرحلة D — البند 8) + تحكّم الجامعة في جلساتهم (البند 9).
 *  - log():      كل تصرفات موظفي نطاقي (مين، إيه، على مين، قبل/بعد، IP، جهاز). view=by (اللي عملوه) | on (اللي اتعمل على حساباتهم).
 *  - export():   نفس الفلاتر كـ CSV (آمن من حقن الصيغ).
 *  - sessions(): سجل الدخول والجلسات (جهاز، مكان، نشطة/منتهية، اتقفلت بسبب إيه ومين قفلها).
 *  - revokeSession / revokeAll: قفل جلسة أو كل جلسات موظف فورًا (بيتسجّل ويوصل إشعار للموظف).
 *  - integrity(): حالة سلسلة السجل (الختم بالهاش) — السجل مايتعدلش من غير ما يتكشف.
 * النطاق = نفس restrictAccounts بتاعة بقية المرحلة (جامعة/كلية/أمن/أدمن/موظف مفوَّض).
 */
class StaffAuditService
{
    public const PER_PAGE_MAX = 100;
    public const EXPORT_MAX = 5000;

    public function __construct(
        private AuditLogService $audit,
        private StaffServicePolicyService $policies,
        private TokenRevocationService $revocation
    ) {
    }

    public static function ready(): bool
    {
        static $ready = null;
        return $ready ??= StaffAccountService::tablesReady() && Schema::hasTable('audit_logs') && Schema::hasTable('user_sessions');
    }

    /** حسابات الموظفين اللي في نطاقي. */
    private function scopeAccounts(array $actor, array $f = [])
    {
        $q = DB::table('staff_accounts as sa')->join('users as u', 'u.id', '=', 'sa.user_id');
        $this->policies->restrictAccounts($q, $actor);
        if (!empty($f['account_id'])) {
            $q->where('sa.id', (int) $f['account_id']);
        }
        if (!empty($f['faculty_id'])) {
            $q->where('sa.faculty_id', (int) $f['faculty_id']);
        }
        if (!empty($f['job_template_id'])) {
            $q->where('sa.job_template_id', (int) $f['job_template_id']);
        }
        return $q;
    }

    /** @return array<int,array{account_id:int,name:?string}> user_id => info */
    private function accountMap(array $actor, array $f = []): array
    {
        $map = [];
        foreach ($this->scopeAccounts($actor, $f)->get(['sa.id', 'sa.user_id', 'u.full_name']) as $r) {
            $map[(int) $r->user_id] = ['account_id' => (int) $r->id, 'name' => $r->full_name];
        }
        return $map;
    }

    private static function json($v)
    {
        if (is_array($v) || $v === null) {
            return $v;
        }
        $d = json_decode((string) $v, true);
        return is_array($d) ? $d : null;
    }

    private function baseLogQuery(array $actor, array $f, array &$map)
    {
        $map = $this->accountMap($actor, $f);
        $ids = array_keys($map);
        $accIds = array_column($map, 'account_id');
        $q = DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id');
        if (($f['view'] ?? 'by') === 'on') {
            $q->where('a.subject_type', 'StaffAccount')->whereIn('a.subject_id', $accIds ?: [0]);
        } else {
            $q->whereIn('a.user_id', $ids ?: [0]);
        }
        if (!empty($f['action'])) {
            $q->where('a.action', 'like', '%' . str_replace(['%', '_'], ['\\%', '\\_'], (string) $f['action']) . '%');
        }
        if (!empty($f['from']) && strtotime((string) $f['from'])) {
            $q->where('a.created_at', '>=', date('Y-m-d 00:00:00', strtotime((string) $f['from'])));
        }
        if (!empty($f['to']) && strtotime((string) $f['to'])) {
            $q->where('a.created_at', '<=', date('Y-m-d 23:59:59', strtotime((string) $f['to'])));
        }
        if (!empty($f['q'])) {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], (string) $f['q']) . '%';
            $q->where(fn ($w) => $w->where('a.action', 'like', $like)->orWhere('a.subject_type', 'like', $like)->orWhere('a.ip_address', 'like', $like)->orWhere('u.full_name', 'like', $like));
        }
        return $q;
    }

    private function shape(object $r, array $map): array
    {
        $new = self::json($r->new_values);
        $device = $new['_client']['ua'] ?? null;
        unset($new['_client']);
        return [
            'id' => (int) $r->id, 'time' => (string) $r->created_at,
            'actor_id' => $r->user_id ? (int) $r->user_id : null, 'actor' => $r->full_name, 'account_id' => $map[(int) $r->user_id]['account_id'] ?? null,
            'action' => $r->action, 'subject_type' => $r->subject_type, 'subject_id' => $r->subject_id ? (int) $r->subject_id : null,
            'before' => self::json($r->old_values), 'after' => $new ?: null,
            'acting_for' => $new['acting_for_user_id'] ?? null,
            'ip' => $r->ip_address, 'device' => $device,
            'sealed' => $r->chain_seq !== null,
        ];
    }

    public function log(array $actor, array $f, int $page, int $perPage, string $locale = 'ar'): array
    {
        if (!self::ready()) {
            return $this->fail($locale === 'ar' ? 'سجل الموظفين غير جاهز.' : 'The staff log is not ready.', 503);
        }
        $page = max(1, $page);
        $perPage = max(1, min(self::PER_PAGE_MAX, $perPage));
        $map = [];
        $total = (int) $this->baseLogQuery($actor, $f, $map)->count();
        $cols = ['a.id', 'a.user_id', 'a.action', 'a.subject_type', 'a.subject_id', 'a.old_values', 'a.new_values', 'a.ip_address', 'a.created_at', 'u.full_name'];
        if (Schema::hasColumn('audit_logs', 'chain_seq')) {
            $cols[] = 'a.chain_seq';
        }
        $rows = $this->baseLogQuery($actor, $f, $map)->orderByDesc('a.id')->forPage($page, $perPage)->get($cols);
        $items = $rows->map(fn ($r) => $this->shape((object) ((array) $r + ['chain_seq' => null]), $map))->all();
        return ['success' => true, 'data' => ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage]];
    }

    /** CSV نص واحد. @return array{success:bool,data?:array{filename:string,csv:string},message?:string} */
    public function export(array $actor, array $f, string $locale = 'ar', ?string $ip = null): array
    {
        if (!self::ready()) {
            return $this->fail($locale === 'ar' ? 'سجل الموظفين غير جاهز.' : 'The staff log is not ready.', 503);
        }
        $map = [];
        $cols = ['a.id', 'a.user_id', 'a.action', 'a.subject_type', 'a.subject_id', 'a.old_values', 'a.new_values', 'a.ip_address', 'a.created_at', 'u.full_name'];
        $rows = $this->baseLogQuery($actor, $f, $map)->orderByDesc('a.id')->limit(self::EXPORT_MAX)->get($cols);
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['time', 'employee', 'action', 'subject', 'subject_id', 'ip', 'device', 'before', 'after']);
        foreach ($rows as $r) {
            $s = $this->shape((object) ((array) $r + ['chain_seq' => null]), $map);
            fputcsv($out, array_map([self::class, 'safeCell'], [
                $s['time'], $s['actor'], $s['action'], $s['subject_type'], $s['subject_id'], $s['ip'], $s['device'],
                $s['before'] ? json_encode($s['before'], JSON_UNESCAPED_UNICODE) : '', $s['after'] ? json_encode($s['after'], JSON_UNESCAPED_UNICODE) : '',
            ]));
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);
        $this->audit->record($actor['userId'], 'staff.audit_exported', 'StaffAccount', $f['account_id'] ?? null, null, ['rows' => count($rows), 'view' => $f['view'] ?? 'by'], $ip);
        return ['success' => true, 'data' => ['filename' => 'staff-activity-' . date('Ymd-His') . '.csv', 'csv' => $csv]];
    }

    /** يمنع حقن الصيغ في Excel. */
    public static function safeCell($v): string
    {
        $s = (string) ($v ?? '');
        return $s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $s : $s;
    }

    // ------------------------------------------------------------------ الجلسات وسجل الدخول

    public function sessions(array $actor, array $f, int $page, int $perPage, string $locale = 'ar'): array
    {
        if (!self::ready()) {
            return $this->fail($locale === 'ar' ? 'سجل الموظفين غير جاهز.' : 'The staff log is not ready.', 503);
        }
        $map = $this->accountMap($actor, $f);
        $page = max(1, $page);
        $perPage = max(1, min(self::PER_PAGE_MAX, $perPage));
        $q = DB::table('user_sessions as s')->leftJoin('users as rb', 'rb.id', '=', 's.revoked_by')->whereIn('s.user_id', array_keys($map) ?: [0]);
        $state = $f['state'] ?? '';
        if ($state === 'active') {
            $q->where('s.is_active', 1);
        } elseif ($state === 'ended') {
            $q->where('s.is_active', 0);
        }
        if (!empty($f['from']) && strtotime((string) $f['from'])) {
            $q->where('s.created_at', '>=', date('Y-m-d 00:00:00', strtotime((string) $f['from'])));
        }
        if (!empty($f['to']) && strtotime((string) $f['to'])) {
            $q->where('s.created_at', '<=', date('Y-m-d 23:59:59', strtotime((string) $f['to'])));
        }
        $total = (int) (clone $q)->count();
        $rows = $q->orderByDesc('s.id')->forPage($page, $perPage)
            ->get(['s.id', 's.user_id', 's.ip_address', 's.user_agent', 's.device_label', 's.location_label', 's.is_active', 's.revoked_at', 's.revoke_reason', 's.last_activity_at', 's.created_at', 's.expires_at', 'rb.full_name as revoked_by_name']);
        $items = $rows->map(fn ($r) => [
            'id' => (int) $r->id, 'account_id' => $map[(int) $r->user_id]['account_id'] ?? null, 'employee' => $map[(int) $r->user_id]['name'] ?? null,
            'ip' => $r->ip_address, 'device' => $r->device_label ?: $r->user_agent, 'location' => $r->location_label,
            'active' => (bool) $r->is_active && (!$r->expires_at || strtotime((string) $r->expires_at) > time()),
            'login_at' => (string) $r->created_at, 'last_activity_at' => (string) $r->last_activity_at, 'ended_at' => $r->revoked_at ? (string) $r->revoked_at : null,
            'end_reason' => $r->revoke_reason, 'ended_by' => $r->revoked_by_name,
        ])->all();
        return ['success' => true, 'data' => ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage]];
    }

    public function revokeSession(array $actor, int $sessionId, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        if (!self::ready()) {
            return $this->fail($ar ? 'سجل الموظفين غير جاهز.' : 'The staff log is not ready.', 503);
        }
        $map = $this->accountMap($actor);
        $s = DB::table('user_sessions')->where('id', $sessionId)->whereIn('user_id', array_keys($map) ?: [0])->first(['id', 'user_id', 'is_active']);
        if (!$s) {
            return $this->fail($ar ? 'الجلسة غير موجودة أو خارج نطاقك.' : 'Session not found or outside your scope.', 404);
        }
        if ((int) $s->user_id === (int) $actor['userId']) {
            return $this->fail($ar ? 'لا يمكنك إنهاء جلستك من هنا.' : 'You cannot end your own session here.', 403);
        }
        app(UserSessionService::class)->end($sessionId, 'staff_revoked', (int) $actor['userId']);
        $this->audit->record($actor['userId'], 'staff.session_revoked', 'StaffAccount', $map[(int) $s->user_id]['account_id'], null, ['session_id' => $sessionId], $ip);
        return ['success' => true, 'message' => $ar ? 'تم قفل الجلسة.' : 'Session ended.', 'data' => null];
    }

    public function revokeAll(array $actor, int $accountId, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        if (!self::ready()) {
            return $this->fail($ar ? 'سجل الموظفين غير جاهز.' : 'The staff log is not ready.', 503);
        }
        $map = $this->accountMap($actor, ['account_id' => $accountId]);
        if (!$map) {
            return $this->fail($ar ? 'الحساب غير موجود أو خارج نطاقك.' : 'Account not found or outside your scope.', 404);
        }
        $uid = (int) array_key_first($map);
        if ($uid === (int) $actor['userId']) {
            return $this->fail($ar ? 'لا يمكنك إنهاء جلساتك من هنا.' : 'You cannot end your own sessions here.', 403);
        }
        $res = $this->revocation->revokeAll($uid, 'staff_revoked', (int) $actor['userId']);
        $this->audit->record($actor['userId'], 'staff.sessions_revoked_all', 'StaffAccount', $accountId, null, $res, $ip);
        return ['success' => true, 'message' => $ar ? 'تم قفل كل جلسات الموظف.' : 'All sessions ended.', 'data' => $res];
    }

    // ------------------------------------------------------------------ سلامة السجل

    public function integrity(array $actor, string $locale = 'ar'): array
    {
        if (!in_array($actor['kind'], ['admin', 'university', 'security_admin'], true)) {
            return $this->fail($locale === 'ar' ? 'للأدمن والجامعة والأمن فقط.' : 'Admin, university and security only.', 403);
        }
        if (!Schema::hasTable('audit_chain_state')) {
            return ['success' => true, 'data' => ['sealed' => false]];
        }
        $st = app(AuditChainService::class)->status();
        return ['success' => true, 'data' => [
            'sealed' => true, 'head_seq' => $st['head_seq'], 'unsealed_rows' => $st['unsealed_rows'],
            'last_ok_at' => $st['last_ok_at'], 'last_verification_status' => $st['last_verification']['status'] ?? null,
        ]];
    }

    private function fail(string $message, int $code = 400): array
    {
        return ['success' => false, 'message' => $message, 'code' => $code, 'errors' => null];
    }
}
