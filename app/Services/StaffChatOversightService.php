<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * الاطلاع الرقابي على شات موظف (المرحلة D — البند 9). مش اطلاع صامت:
 *  - بيتطلب سبب مكتوب + فترة تواريخ (حد أقصى من config messaging.oversight.max_range_days) + مدة قصيرة بتنتهي لوحدها.
 *  - الموظف بيوصله إشعار فورًا (مين، السبب، الفترة)، والفتح والقراءة والإلغاء كلها بتتسجّل في سجل التدقيق.
 *  - قراءة بس: مفيش حذف ولا تعديل ولا تحميل مرفقات (اسم المرفق بس).
 *  - مين يقدر: الأدمن والجامعة (لموظفيها)، والموظف المفوَّض بصلاحية staff.oversight. الكلية والأمن لأ. ومحدش على نفسه.
 */
class StaffChatOversightService
{
    public const MAX_MINUTES = 120;
    public const DEFAULT_MINUTES = 15;
    public const PER_PAGE_MAX = 100;

    public function __construct(
        private AuditLogService $audit,
        private StaffServicePolicyService $policies,
        private NotificationService $notifications
    ) {
    }

    public static function ready(): bool
    {
        static $ready = null;
        return $ready ??= Schema::hasTable('staff_chat_oversight') && StaffAccountService::tablesReady();
    }

    private function maxRangeDays(): int
    {
        return max(1, (int) config('messaging.oversight.max_range_days', 31));
    }

    /** مسموح له بالاطلاع الرقابي؟ (الموظف لازم تعدّي middleware الـ staff.oversight قبل كده). */
    private function canOversee(array $actor): bool
    {
        return in_array($actor['kind'], ['admin', 'university', 'employee'], true);
    }

    private function targetAccount(array $actor, int $accountId): ?object
    {
        $q = DB::table('staff_accounts as sa')->join('users as u', 'u.id', '=', 'sa.user_id')->where('sa.id', $accountId);
        $this->policies->restrictAccounts($q, $actor);
        return $q->first(['sa.id', 'sa.university_id', 'sa.user_id', 'u.full_name']);
    }

    // ------------------------------------------------------------------ التصاريح

    public function grants(array $actor, string $locale = 'ar'): array
    {
        if (!self::ready() || !$this->canOversee($actor)) {
            return $this->fail($locale === 'ar' ? 'الاطلاع الرقابي غير متاح لحسابك.' : 'Supervisory access is not available to your account.', 403);
        }
        $rows = DB::table('staff_chat_oversight as o')->join('users as t', 't.id', '=', 'o.target_user_id')
            ->where('o.requested_by', $actor['userId'])->where('o.created_at', '>', now()->subDays(30))->orderByDesc('o.id')->limit(50)
            ->get(['o.id', 'o.staff_account_id', 't.full_name as employee', 'o.reason', 'o.date_from', 'o.date_to', 'o.expires_at', 'o.revoked_at', 'o.reads', 'o.created_at'])
            ->map(fn ($r) => [
                'id' => (int) $r->id, 'account_id' => (int) $r->staff_account_id, 'employee' => $r->employee, 'reason' => $r->reason,
                'date_from' => (string) $r->date_from, 'date_to' => (string) $r->date_to, 'expires_at' => (string) $r->expires_at,
                'active' => !$r->revoked_at && strtotime((string) $r->expires_at) > time(), 'reads' => (int) $r->reads, 'created_at' => (string) $r->created_at,
            ])->all();
        return ['success' => true, 'data' => ['items' => $rows, 'limits' => ['max_range_days' => $this->maxRangeDays(), 'default_minutes' => self::DEFAULT_MINUTES, 'max_minutes' => self::MAX_MINUTES]]];
    }

    /** @param array{reason?:string,date_from?:string,date_to?:string,minutes?:int|string|null} $in */
    public function open(array $actor, int $accountId, array $in, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        if (!self::ready() || !$this->canOversee($actor)) {
            return $this->fail($ar ? 'الاطلاع الرقابي غير متاح لحسابك.' : 'Supervisory access is not available to your account.', 403);
        }
        $acc = $this->targetAccount($actor, $accountId);
        if (!$acc) {
            return $this->fail($ar ? 'الحساب غير موجود أو خارج نطاقك.' : 'Account not found or outside your scope.', 404);
        }
        if ((int) $acc->user_id === (int) $actor['userId']) {
            return $this->fail($ar ? 'لا يمكنك الاطلاع على محادثاتك بهذه الطريقة.' : 'You cannot open your own chat this way.', 403);
        }
        $reason = trim((string) ($in['reason'] ?? ''));
        if (mb_strlen($reason) < 15) {
            return $this->fail($ar ? 'اكتب سبب واضح للاطلاع (15 حرف على الأقل).' : 'Write a clear reason (at least 15 characters).', 422);
        }
        $from = !empty($in['date_from']) ? strtotime((string) $in['date_from']) : false;
        $to = !empty($in['date_to']) ? strtotime((string) $in['date_to']) : false;
        if (!$from || !$to || $to < $from) {
            return $this->fail($ar ? 'حدّد فترة تواريخ صحيحة.' : 'Give a valid date range.', 422);
        }
        if ($to > time()) {
            $to = strtotime('today');
        }
        if ((($to - $from) / 86400) + 1 > $this->maxRangeDays()) {
            return $this->fail($ar ? 'أقصى فترة ' . $this->maxRangeDays() . ' يوم.' : 'The range can be at most ' . $this->maxRangeDays() . ' days.', 422);
        }
        $minutes = (int) ($in['minutes'] ?? self::DEFAULT_MINUTES);
        $minutes = max(1, min(self::MAX_MINUTES, $minutes ?: self::DEFAULT_MINUTES));
        $expires = date('Y-m-d H:i:s', time() + $minutes * 60);

        $id = (int) DB::table('staff_chat_oversight')->insertGetId([
            'university_id' => $acc->university_id, 'staff_account_id' => $acc->id, 'target_user_id' => $acc->user_id, 'requested_by' => $actor['userId'],
            'reason' => mb_substr($reason, 0, 1000), 'date_from' => date('Y-m-d', $from), 'date_to' => date('Y-m-d', $to), 'expires_at' => $expires,
        ]);
        $this->audit->record($actor['userId'], 'staff.chat_oversight_opened', 'StaffAccount', (int) $acc->id, null,
            ['grant_id' => $id, 'reason' => $reason, 'date_from' => date('Y-m-d', $from), 'date_to' => date('Y-m-d', $to), 'expires_at' => $expires], $ip);
        // إشعار للموظف: مش اطلاع صامت.
        $this->notifications->notify((int) $acc->user_id, 'staff_oversight',
            'تم فتح اطلاع رقابي على محادثاتك / Supervisory review of your chats opened',
            'السبب: ' . mb_substr($reason, 0, 300) . ' — الفترة: ' . date('Y-m-d', $from) . ' → ' . date('Y-m-d', $to), null, 'high');
        return ['success' => true, 'message' => $ar ? 'تم فتح الاطلاع ووصل إشعار للموظف.' : 'Opened. The employee has been notified.', 'data' => ['grant_id' => $id, 'expires_at' => $expires]];
    }

    public function revoke(array $actor, int $grantId, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        $g = DB::table('staff_chat_oversight')->where('id', $grantId)->where('requested_by', $actor['userId'])->whereNull('revoked_at')->first(['id', 'staff_account_id']);
        if (!$g) {
            return $this->fail($ar ? 'التصريح غير موجود.' : 'Grant not found.', 404);
        }
        DB::table('staff_chat_oversight')->where('id', $g->id)->update(['revoked_at' => now(), 'revoked_by' => $actor['userId']]);
        $this->audit->record($actor['userId'], 'staff.chat_oversight_closed', 'StaffAccount', (int) $g->staff_account_id, null, ['grant_id' => (int) $g->id], $ip);
        return ['success' => true, 'message' => $ar ? 'تم إنهاء الاطلاع.' : 'Access closed.', 'data' => null];
    }

    /** التصريح السارى بتاع الشخص ده، وبرضه لسه الموظف جوه نطاقه. */
    private function activeGrant(array $actor, int $grantId): ?object
    {
        $g = DB::table('staff_chat_oversight')->where('id', $grantId)->where('requested_by', $actor['userId'])
            ->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        if (!$g || !$this->targetAccount($actor, (int) $g->staff_account_id)) {
            return null;
        }
        return $g;
    }

    // ------------------------------------------------------------------ القراءة (محتوى الفترة بس)

    public function conversations(array $actor, int $grantId, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        $g = $this->activeGrant($actor, $grantId);
        if (!$g) {
            return $this->fail($ar ? 'التصريح منتهٍ أو غير موجود.' : 'The grant is expired or not found.', 403);
        }
        [$from, $to] = [$g->date_from . ' 00:00:00', $g->date_to . ' 23:59:59'];
        $rows = DB::table('conversation_participants as cp')->join('conversations as c', 'c.id', '=', 'cp.conversation_id')
            ->join('messages as m', 'm.conversation_id', '=', 'c.id')
            ->where('cp.user_id', $g->target_user_id)->whereBetween('m.created_at', [$from, $to])
            ->groupBy('c.id', 'c.is_group', 'c.group_name', 'c.subject')->orderByDesc(DB::raw('MAX(m.created_at)'))->limit(200)
            ->get(['c.id', 'c.is_group', 'c.group_name', 'c.subject', DB::raw('COUNT(m.id) as messages'), DB::raw('MAX(m.created_at) as last_at')]);
        $ids = $rows->pluck('id')->all();
        $names = $ids ? DB::table('conversation_participants as p')->join('users as u', 'u.id', '=', 'p.user_id')->whereIn('p.conversation_id', $ids)
            ->get(['p.conversation_id', 'u.full_name'])->groupBy('conversation_id')->map(fn ($x) => $x->pluck('full_name')->take(6)->all()) : collect();
        DB::table('staff_chat_oversight')->where('id', $g->id)->increment('reads');
        $this->audit->record($actor['userId'], 'staff.chat_oversight_list', 'StaffAccount', (int) $g->staff_account_id, null, ['grant_id' => (int) $g->id, 'conversations' => count($ids)], $ip);
        return ['success' => true, 'data' => ['items' => $rows->map(fn ($r) => [
            'id' => (int) $r->id, 'title' => $r->is_group ? ($r->group_name ?: $r->subject) : null, 'is_group' => (bool) $r->is_group,
            'participants' => $names[$r->id] ?? [], 'messages' => (int) $r->messages, 'last_at' => (string) $r->last_at,
        ])->all()]];
    }

    public function thread(array $actor, int $grantId, int $conversationId, int $page, int $perPage, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        $g = $this->activeGrant($actor, $grantId);
        if (!$g) {
            return $this->fail($ar ? 'التصريح منتهٍ أو غير موجود.' : 'The grant is expired or not found.', 403);
        }
        if (!DB::table('conversation_participants')->where('conversation_id', $conversationId)->where('user_id', $g->target_user_id)->exists()) {
            return $this->fail($ar ? 'هذه المحادثة لا تخص الموظف.' : 'This conversation does not include the employee.', 404);
        }
        $page = max(1, $page);
        $perPage = max(1, min(self::PER_PAGE_MAX, $perPage));
        $q = DB::table('messages as m')->join('users as u', 'u.id', '=', 'm.sender_id')->where('m.conversation_id', $conversationId)
            ->whereBetween('m.created_at', [$g->date_from . ' 00:00:00', $g->date_to . ' 23:59:59']);
        $total = (int) (clone $q)->count();
        $rows = $q->orderBy('m.id')->forPage($page, $perPage)->get(['m.id', 'm.sender_id', 'u.full_name', 'm.body', 'm.message_type', 'm.attachment_path', 'm.is_deleted', 'm.created_at']);
        DB::table('staff_chat_oversight')->where('id', $g->id)->increment('reads');
        $this->audit->record($actor['userId'], 'staff.chat_oversight_read', 'StaffAccount', (int) $g->staff_account_id, null,
            ['grant_id' => (int) $g->id, 'conversation_id' => $conversationId, 'page' => $page, 'messages' => $rows->count()], $ip);
        return ['success' => true, 'data' => [
            'items' => $rows->map(fn ($r) => [
                'id' => (int) $r->id, 'sender_id' => (int) $r->sender_id, 'sender' => $r->full_name, 'from_target' => (int) $r->sender_id === (int) $g->target_user_id,
                'type' => $r->message_type, 'body' => $r->is_deleted ? null : $r->body, 'deleted' => (bool) $r->is_deleted,
                'attachment' => $r->attachment_path && !$r->is_deleted ? basename((string) $r->attachment_path) : null, 'at' => (string) $r->created_at,
            ])->all(),
            'total' => $total, 'page' => $page, 'per_page' => $perPage, 'expires_at' => (string) $g->expires_at,
        ]];
    }

    private function fail(string $message, int $code = 400): array
    {
        return ['success' => false, 'message' => $message, 'code' => $code, 'errors' => null];
    }
}
