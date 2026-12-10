<?php

namespace App\Services\Deen;

use App\Services\AuditLogService;
use App\Services\NotificationService;
use App\Support\Realtime;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * قسم الدين — نظام الشكاوى والبلاغات.
 *
 * طرفان:
 *  - المشتكي (زائر دون حساب أو مستخدم مسجّل): يقدّم شكوى، ويحصل على رقم تتبع، ويتابع الحالة والردود، ويرد إذا طلب مدير النظام توضيحًا.
 *    لا تتسرّب إليه أي بيانات إدارية (لا تظهر الملاحظات الداخلية ولا أسماء المديرين).
 *  - المدير (deen.manage أو deen.review): صندوق وارد، تفاصيل، تغيير الحالة/الأولوية، تعيين، رد على المشتكي، وملاحظات داخلية.
 *
 * التحديث اللحظي: كل شكوى جديدة أو رد من المشتكي يرسل ping (topic: deen_complaint) لجميع المديرين + إشعارًا في الجرس.
 * كل إجراء إداري يُسجَّل في audit_logs (deen.complaints.*) فيظهر في سجل النشاط.
 */
class DeenComplaintService
{
    /** أحرف رقم التتبع: دون 0/O/1/I/L تجنبًا للالتباس. */
    private const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct(private AuditLogService $audit, private NotificationService $notifications)
    {
    }

    // ------------------------------------------------------------------ إعدادات للواجهة الأمامية

    /** القوالب والحالات والحدود (دون أي بيانات حساسة). للنموذج العام وللوحة الإدارة. */
    public function meta(): array
    {
        $templates = [];
        foreach ((array) config('deen_complaints.templates', []) as $key => $t) {
            $templates[] = [
                'key' => $key, 'scope' => (string) ($t['scope'] ?? 'deen'), 'label' => $t['label'], 'hint' => $t['hint'], 'icon' => $t['icon'],
                'urgent_default' => (bool) ($t['urgent_default'] ?? false),
                'fields' => array_map(fn ($f) => $f, (array) ($t['fields'] ?? [])),
            ];
        }
        $l = (array) config('deen_complaints.limits', []);

        return [
            'accepting'  => $this->accepting(),
            'guests'     => (bool) config('deen_complaints.allow_guests', true),
            'templates'  => $templates,
            'statuses'   => (array) config('deen_complaints.statuses', []),
            'priorities' => (array) config('deen_complaints.priorities', []),
            'closed'     => (array) config('deen_complaints.closed_statuses', []),
            'limits'     => [
                'title_max' => (int) $l['title_max'], 'description_min' => (int) $l['description_min'], 'description_max' => (int) $l['description_max'],
                'reply_max' => (int) $l['reply_max'], 'links_max' => (int) $l['links_max'], 'files_max' => (int) $l['files_max'],
                'image_mb' => round($l['image_max_kb'] / 1024, 1), 'video_mb' => round($l['video_max_kb'] / 1024, 1), 'file_mb' => round($l['file_max_kb'] / 1024, 1),
                'total_mb' => round($l['total_max_kb'] / 1024, 1), 'min_fill_seconds' => (int) $l['min_fill_seconds'],
                'mimes' => array_map('array_keys', (array) config('deen_complaints.mimes', [])),
            ],
        ];
    }

    public function accepting(): bool
    {
        return (bool) config('deen_complaints.accepting', true);
    }

    // ------------------------------------------------------------------ المشتكي

    /**
     * تقديم شكوى. $in: template, priority, title, description, fields[], links[], page_url, locale, reporter_name/email/contact, identify (bool).
     * $files: UploadedFile[]. $viewerId: صاحب الحساب إذا كان مسجّل الدخول (ولا يُحفظ إلا إذا كان identify=true).
     *
     * @return array{code:string,status:string,priority:string,anonymous:bool}
     */
    public function submit(array $in, array $files, ?int $viewerId, string $fingerprint): array
    {
        if (!$this->accepting()) {
            throw new DeenReviewException('closed', 'استقبال الشكاوى متوقف مؤقتًا. حاول مرة أخرى بعد قليل.', 503);
        }
        if (!$viewerId && !config('deen_complaints.allow_guests', true)) {
            throw new DeenReviewException('login_required', 'يجب تسجيل الدخول لإرسال شكوى.', 401);
        }

        $tplKey = (string) ($in['template'] ?? '');
        $tpl = config('deen_complaints.templates.' . $tplKey);
        if (!is_array($tpl)) {
            throw new DeenReviewException('bad_template', 'نوع الشكوى غير معروف.', 422);
        }
        $lim = (array) config('deen_complaints.limits');

        $title = $this->clean((string) ($in['title'] ?? ''), $lim['title_max']);
        $desc = $this->clean((string) ($in['description'] ?? ''), $lim['description_max'], true);
        if ($title === '') {
            throw new DeenReviewException('title_required', 'اكتب عنوان مختصر للشكوى.', 422);
        }
        if (mb_strlen($desc) < (int) $lim['description_min']) {
            throw new DeenReviewException('description_short', 'وضّح المشكلة بتفصيل أكبر (على الأقل ' . (int) $lim['description_min'] . ' أحرف).', 422);
        }

        $fields = $this->validateFields($tpl, (array) ($in['fields'] ?? []));
        $links = $this->cleanLinks((array) ($in['links'] ?? []), (int) $lim['links_max']);
        $prepared = $this->prepareFiles($files);

        $priority = ($in['priority'] ?? 'normal') === 'urgent' ? 'urgent' : 'normal';

        // هوية المشتكي: جميع حقولها اختيارية.
        $name = $this->clean((string) ($in['reporter_name'] ?? ''), 120);
        $email = $this->clean((string) ($in['reporter_email'] ?? ''), 190);
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new DeenReviewException('bad_email', 'البريد الإلكتروني غير صحيح.', 422);
        }
        $contact = $this->clean((string) ($in['reporter_contact'] ?? ''), 120);
        $identify = (bool) ($in['identify'] ?? false) && $viewerId;
        $userId = $identify ? (int) $viewerId : null;
        $anonymous = ($name === '' && $email === '' && $contact === '' && !$userId);

        $ipHash = hash_hmac('sha256', $fingerprint, (string) config('app.key'));   // بصمة (IP + متصفح + لغة) مشفّرة، دون تخزين IP الخام
        $this->guardAbuse($ipHash, $title . '|' . $desc);

        $contextKey = $this->contextKey($tplKey, $tpl, $fields);
        $pageUrl = $this->cleanPath($in['page_url'] ?? null);
        $locale = ($in['locale'] ?? 'ar') === 'en' ? 'en' : 'ar';
        $now = now();
        $sla = (int) config('deen_complaints.sla_hours.' . $priority, 120);

        $stored = [];
        try {
            $complaint = DB::transaction(function () use ($tplKey, $priority, $title, $desc, $fields, $links, $contextKey, $pageUrl, $locale, $anonymous, $name, $email, $contact, $userId, $ipHash, $now, $sla, $prepared, &$stored) {
                $uuid = (string) Str::uuid();
                $id = DB::table('deen_complaints')->insertGetId([
                    'uuid' => $uuid, 'public_code' => $this->newCode(), 'template' => $tplKey, 'priority' => $priority, 'status' => 'new',
                    'title' => $title, 'description' => $desc,
                    'fields' => $fields ? json_encode($fields, JSON_UNESCAPED_UNICODE) : null,
                    'links' => $links ? json_encode($links, JSON_UNESCAPED_UNICODE) : null,
                    'context_key' => $contextKey, 'page_url' => $pageUrl, 'locale' => $locale,
                    'is_anonymous' => $anonymous ? 1 : 0, 'reporter_name' => $name ?: null, 'reporter_email' => $email ?: null,
                    'reporter_contact' => $contact ?: null, 'reporter_user_id' => $userId, 'ip_hash' => $ipHash,
                    'sla_due_at' => $now->copy()->addHours($sla), 'last_activity_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $stored = $this->storeFiles($id, $uuid, null, $prepared);
                $this->event($id, 'created', null, $priority, null, true);

                return DB::table('deen_complaints')->where('id', $id)->first();
            });
        } catch (\Throwable $e) {
            foreach ($stored as $p) {
                Storage::disk('local')->delete($p);
            }
            throw $e;
        }

        $this->notifyAdmins($complaint, 'created');

        return ['code' => $complaint->public_code, 'status' => 'new', 'priority' => $priority, 'anonymous' => (bool) $complaint->is_anonymous];
    }

    /** صفحة المتابعة للمشتكي: الحالة + الردود العامة + المخطط الزمني العام. برقم التتبع فقط. */
    public function track(string $code): array
    {
        $c = $this->byCode($code);
        $closed = $this->isClosed($c->status);
        $replies = DB::table('deen_complaint_replies')->where('complaint_id', $c->id)->whereIn('visibility', ['public', 'reporter'])
            ->orderBy('id')->get(['id', 'visibility', 'body', 'created_at']);
        $events = DB::table('deen_complaint_events')->where('complaint_id', $c->id)->where('public', 1)
            ->orderBy('id')->get(['type', 'from_value', 'to_value', 'created_at']);
        $tpl = config('deen_complaints.templates.' . $c->template);

        return [
            'code' => $c->public_code, 'template' => $c->template, 'template_label' => $tpl['label'] ?? [$c->template, $c->template],
            'title' => $c->title, 'status' => $c->status, 'priority' => $c->priority, 'anonymous' => (bool) $c->is_anonymous,
            'created_at' => $c->created_at, 'resolved_at' => $c->resolved_at,
            'can_reply' => !$closed,
            'awaiting_you' => $c->status === 'needs_info',
            'replies' => $replies->map(fn ($r) => ['id' => (int) $r->id, 'from' => $r->visibility === 'reporter' ? 'you' : 'team', 'body' => $r->body, 'created_at' => $r->created_at])->all(),
            'timeline' => $events->map(fn ($e) => ['type' => $e->type, 'from' => $e->from_value, 'to' => $e->to_value, 'created_at' => $e->created_at])->all(),
        ];
    }

    /** رد المشتكي (توضيح/معلومة إضافية) برقم التتبع. يعيد الشكوى إلى المراجعة إذا كانت حالتها «تحتاج إلى توضيح». */
    public function reporterReply(string $code, string $body, array $files): array
    {
        $c = $this->byCode($code);
        if ($this->isClosed($c->status)) {
            throw new DeenReviewException('closed', 'أُغلقت هذه الشكوى ولا يمكن الرد عليها. أرسل شكوى جديدة عند الحاجة.', 409);
        }
        $body = $this->clean($body, (int) config('deen_complaints.limits.reply_max'), true);
        if ($body === '') {
            throw new DeenReviewException('body_required', 'اكتب الرد.', 422);
        }
        $prepared = $this->prepareFiles($files);

        $stored = [];
        try {
            DB::transaction(function () use ($c, $body, $prepared, &$stored) {
                $now = now();
                $rid = DB::table('deen_complaint_replies')->insertGetId(['complaint_id' => $c->id, 'visibility' => 'reporter', 'author_user_id' => null, 'body' => $body, 'created_at' => $now]);
                $stored = $this->storeFiles((int) $c->id, (string) $c->uuid, $rid, $prepared);
                $this->event((int) $c->id, 'reporter_reply', null, null, null, true);
                $upd = ['reporter_unread' => 1, 'last_activity_at' => $now, 'updated_at' => $now];
                if ($c->status === 'needs_info') {
                    $upd['status'] = 'in_review';
                    $this->event((int) $c->id, 'status', 'needs_info', 'in_review', null, true);
                }
                DB::table('deen_complaints')->where('id', $c->id)->update($upd);
            });
        } catch (\Throwable $e) {
            foreach ($stored as $p) {
                Storage::disk('local')->delete($p);
            }
            throw $e;
        }

        $this->notifyAdmins(DB::table('deen_complaints')->where('id', $c->id)->first(), 'reporter_reply');

        return $this->track($code);
    }

    // ------------------------------------------------------------------ الأدمن

    /** @return array{items:array,total:int,counts:array,page:int,per_page:int} */
    public function list(array $f, int $viewerId): array
    {
        $closed = (array) config('deen_complaints.closed_statuses');
        $q = DB::table('deen_complaints as c')->leftJoin('users as au', 'au.id', '=', 'c.assigned_to');

        $status = (string) ($f['status'] ?? '');
        if ($status === 'open') {
            $q->whereNotIn('c.status', $closed);
        } elseif ($status === 'closed') {
            $q->whereIn('c.status', $closed);
        } elseif ($status !== '' && array_key_exists($status, (array) config('deen_complaints.statuses'))) {
            $q->where('c.status', $status);
        }
        if (in_array($f['priority'] ?? '', ['normal', 'urgent'], true)) {
            $q->where('c.priority', $f['priority']);
        }
        if (!empty($f['template']) && is_string($f['template']) && config('deen_complaints.templates.' . $f['template'])) {
            $q->where('c.template', $f['template']);
        }
        // نطاق الصندوق: deen = شكاوى قسم الدين فقط | platform = شكاوى المنصة فقط (دون scope = كلاهما كما في السابق)
        $scope = in_array($f['scope'] ?? '', ['deen', 'platform'], true) ? (string) $f['scope'] : null;
        if ($scope === 'platform') {
            $q->whereIn('c.template', $this->templatesOf('platform') ?: ['__none__']);
        } elseif ($scope === 'deen') {
            $q->whereNotIn('c.template', $this->templatesOf('platform') ?: ['__none__']);
        }
        $assigned = (string) ($f['assigned'] ?? '');
        if ($assigned === 'me') {
            $q->where('c.assigned_to', $viewerId);
        } elseif ($assigned === 'none') {
            $q->whereNull('c.assigned_to');
        } elseif (ctype_digit($assigned)) {
            $q->where('c.assigned_to', (int) $assigned);
        }
        if (!empty($f['overdue'])) {
            $q->whereNotIn('c.status', $closed)->whereNull('c.first_response_at')->where('c.sla_due_at', '<', now());
        }
        if (!empty($f['unread'])) {
            $q->where('c.reporter_unread', 1);
        }
        $term = trim((string) ($f['q'] ?? ''));
        if ($term !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($term, 0, 80)) . '%';
            $q->where(function ($w) use ($like) {
                $w->where('c.title', 'like', $like)->orWhere('c.public_code', 'like', $like)->orWhere('c.description', 'like', $like)->orWhere('c.context_key', 'like', $like);
            });
        }

        $total = (clone $q)->count();
        $per = max(1, min(100, (int) ($f['per_page'] ?? 20)));
        $page = max(1, (int) ($f['page'] ?? 1));
        $ph = implode(',', array_fill(0, count($closed), '?'));
        $rows = $q->select('c.*', 'au.full_name as assignee_name')
            ->selectRaw('(select count(*) from deen_complaint_attachments a where a.complaint_id = c.id) as att_count')
            ->selectRaw('(select count(*) from deen_complaint_replies r where r.complaint_id = c.id) as reply_count')
            ->orderByRaw("CASE WHEN c.priority = 'urgent' AND c.status NOT IN ($ph) THEN 0 ELSE 1 END", $closed)
            ->orderByDesc('c.last_activity_at')->orderByDesc('c.id')
            ->forPage($page, $per)->get();

        return [
            'items' => $rows->map(fn ($r) => $this->row($r, $closed))->all(),
            'total' => $total, 'page' => $page, 'per_page' => $per,
            'counts' => $this->counts($scope),
        ];
    }

    /** أرقام علامات التبويب (جميع الشكاوى، دون فلاتر). */
    public function counts(?string $scope = null): array
    {
        $closed = (array) config('deen_complaints.closed_statuses');
        $tq = function () use ($scope) {
            $q = DB::table('deen_complaints');
            if ($scope === 'platform') {
                $q->whereIn('template', $this->templatesOf('platform') ?: ['__none__']);
            } elseif ($scope === 'deen') {
                $q->whereNotIn('template', $this->templatesOf('platform') ?: ['__none__']);
            }

            return $q;
        };
        $byStatus = $tq()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all();
        $out = ['all' => array_sum($byStatus), 'by_status' => array_map('intval', $byStatus)];
        $open = $tq()->whereNotIn('status', $closed);
        $out['open'] = (clone $open)->count();
        $out['urgent_open'] = (clone $open)->where('priority', 'urgent')->count();
        $out['overdue'] = (clone $open)->whereNull('first_response_at')->where('sla_due_at', '<', now())->count();
        $out['unread'] = $tq()->where('reporter_unread', 1)->count();
        $out['unassigned'] = (clone $open)->whereNull('assigned_to')->count();

        return $out;
    }

    /** إحصاءات اللوحة (آخر 30 يومًا) + أكثر المواضع تكرارًا في الشكاوى المفتوحة. */
    public function stats(?string $scope = null): array
    {
        $scope = in_array($scope, ['deen', 'platform'], true) ? $scope : null;
        $tq = function () use ($scope) {
            $q = DB::table('deen_complaints');
            if ($scope === 'platform') {
                $q->whereIn('template', $this->templatesOf('platform') ?: ['__none__']);
            } elseif ($scope === 'deen') {
                $q->whereNotIn('template', $this->templatesOf('platform') ?: ['__none__']);
            }

            return $q;
        };
        $since = now()->subDays(30);
        $closed = (array) config('deen_complaints.closed_statuses');
        $new30 = $tq()->where('created_at', '>=', $since)->count();
        $resolved30 = $tq()->where('resolved_at', '>=', $since)->where('status', 'resolved')->count();
        $rows = $tq()->where('created_at', '>=', $since)->whereNotNull('first_response_at')->get(['created_at', 'first_response_at']);
        $avgH = $rows->count() ? round($rows->avg(fn ($r) => max(0, strtotime($r->first_response_at) - strtotime($r->created_at)) / 3600), 1) : null;
        $byTemplate = $tq()->where('created_at', '>=', $since)->selectRaw('template, count(*) as n')->groupBy('template')->orderByDesc('n')->pluck('n', 'template')->all();
        $hot = $tq()->whereNotIn('status', $closed)->whereNotNull('context_key')
            ->selectRaw('template, context_key, count(*) as n')->groupBy('template', 'context_key')->having('n', '>', 1)->orderByDesc('n')->limit(5)->get();

        return [
            'counts' => $this->counts($scope), 'last_30_days' => ['received' => $new30, 'resolved' => $resolved30, 'avg_first_response_hours' => $avgH, 'by_template' => array_map('intval', $byTemplate)],
            'hot_spots' => $hot->map(fn ($h) => ['template' => $h->template, 'context_key' => $h->context_key, 'count' => (int) $h->n])->all(),
            'admins' => $this->adminOptions(),
        ];
    }

    /** تفاصيل الشكوى للمدير. يصفّر علامة «رد جديد من المشتكي». */
    public function show(int $id): array
    {
        $c = DB::table('deen_complaints as c')->leftJoin('users as au', 'au.id', '=', 'c.assigned_to')->leftJoin('users as ru', 'ru.id', '=', 'c.reporter_user_id')
            ->where('c.id', $id)->select('c.*', 'au.full_name as assignee_name', 'ru.full_name as reporter_user_name')->first();
        if (!$c) {
            throw new DeenReviewException('not_found', 'الشكوى غير موجودة.', 404);
        }
        if ($c->reporter_unread) {
            DB::table('deen_complaints')->where('id', $id)->update(['reporter_unread' => 0]);
            $c->reporter_unread = 0;
        }
        $closed = (array) config('deen_complaints.closed_statuses');
        $tpl = config('deen_complaints.templates.' . $c->template) ?: [];
        $fieldsIn = json_decode((string) $c->fields, true) ?: [];
        $fields = [];
        foreach ((array) ($tpl['fields'] ?? []) as $def) {
            if (isset($fieldsIn[$def['key']]) && $fieldsIn[$def['key']] !== '') {
                $val = $fieldsIn[$def['key']];
                if (($def['type'] ?? '') === 'select' && isset($def['options'][$val])) {
                    $val = $def['options'][$val];
                }
                $fields[] = ['key' => $def['key'], 'label' => $def['label'], 'value' => $val];
            }
        }
        $att = DB::table('deen_complaint_attachments')->where('complaint_id', $id)->orderBy('id')->get();
        $events = DB::table('deen_complaint_events as e')->leftJoin('users as u', 'u.id', '=', 'e.actor_user_id')->where('e.complaint_id', $id)
            ->orderBy('e.id')->get(['e.id', 'e.type', 'e.from_value', 'e.to_value', 'e.public', 'e.created_at', 'u.full_name as actor_name']);
        $replies = DB::table('deen_complaint_replies as r')->leftJoin('users as u', 'u.id', '=', 'r.author_user_id')->where('r.complaint_id', $id)
            ->orderBy('r.id')->get(['r.id', 'r.visibility', 'r.body', 'r.created_at', 'u.full_name as author_name']);
        $similar = $c->context_key
            ? DB::table('deen_complaints')->where('template', $c->template)->where('context_key', $c->context_key)->where('id', '!=', $id)->orderByDesc('id')->limit(6)->get(['id', 'public_code', 'status', 'title', 'created_at'])
            : collect();

        return $this->row($c, $closed) + [
            'description' => $c->description, 'fields' => $fields, 'links' => json_decode((string) $c->links, true) ?: [],
            'context_key' => $c->context_key, 'page_url' => $c->page_url, 'locale' => $c->locale,
            'reporter' => [
                'anonymous' => (bool) $c->is_anonymous, 'name' => $c->reporter_name, 'email' => $c->reporter_email,
                'contact' => $c->reporter_contact, 'user_id' => $c->reporter_user_id ? (int) $c->reporter_user_id : null, 'user_name' => $c->reporter_user_name,
                'can_reach' => (bool) ($c->reporter_email || $c->reporter_contact || $c->reporter_user_id),
            ],
            'attachments' => $att->map(fn ($a) => ['id' => (int) $a->id, 'reply_id' => $a->reply_id ? (int) $a->reply_id : null, 'kind' => $a->kind, 'name' => $a->original_name, 'mime' => $a->mime, 'size' => (int) $a->size_bytes, 'created_at' => $a->created_at])->all(),
            'events' => $events->map(fn ($e) => ['id' => (int) $e->id, 'type' => $e->type, 'from' => $e->from_value, 'to' => $e->to_value, 'public' => (bool) $e->public, 'actor' => $e->actor_name, 'created_at' => $e->created_at])->all(),
            'replies' => $replies->map(fn ($r) => ['id' => (int) $r->id, 'visibility' => $r->visibility, 'body' => $r->body, 'author' => $r->author_name, 'created_at' => $r->created_at])->all(),
            'similar' => $similar->map(fn ($s) => ['id' => (int) $s->id, 'code' => $s->public_code, 'status' => $s->status, 'title' => $s->title, 'created_at' => $s->created_at])->all(),
            'canned_replies' => (array) config('deen_complaints.canned_replies', []),
        ];
    }

    /** تغيير الحالة / الأولوية / التعيين. يُسجَّل أي تغيير في المخطط الزمني وسجل التدقيق، ويصل إلى بقية المديرين لحظيًا. */
    public function update(int $id, int $actorId, array $changes): array
    {
        $c = DB::table('deen_complaints')->where('id', $id)->first();
        if (!$c) {
            throw new DeenReviewException('not_found', 'الشكوى غير موجودة.', 404);
        }
        $upd = [];
        $now = now();

        if (array_key_exists('status', $changes) && $changes['status'] !== $c->status) {
            $to = (string) $changes['status'];
            if (!array_key_exists($to, (array) config('deen_complaints.statuses'))) {
                throw new DeenReviewException('bad_status', 'الحالة غير معروفة.', 422);
            }
            $upd['status'] = $to;
            $upd['resolved_at'] = $this->isClosed($to) ? $now : null;
            if ($c->first_response_at === null && $to !== 'new') {
                $upd['first_response_at'] = $now;
            }
            $this->event($id, 'status', $c->status, $to, $actorId, true);
            $this->audit->record($actorId, 'deen.complaints.status', 'deen_complaints', $id, ['status' => $c->status], ['status' => $to]);
        }
        if (array_key_exists('priority', $changes) && $changes['priority'] !== $c->priority) {
            $to = (string) $changes['priority'];
            if (!in_array($to, ['normal', 'urgent'], true)) {
                throw new DeenReviewException('bad_priority', 'الأولوية غير معروفة.', 422);
            }
            $upd['priority'] = $to;
            $upd['sla_due_at'] = \Illuminate\Support\Carbon::parse($c->created_at)->addHours((int) config('deen_complaints.sla_hours.' . $to, 120));
            $this->event($id, 'priority', $c->priority, $to, $actorId, false);
            $this->audit->record($actorId, 'deen.complaints.priority', 'deen_complaints', $id, ['priority' => $c->priority], ['priority' => $to]);
        }
        if (array_key_exists('assigned_to', $changes)) {
            $to = $changes['assigned_to'] === null || $changes['assigned_to'] === '' ? null : (int) $changes['assigned_to'];
            if ($to !== null && !in_array($to, $this->adminIds(), true)) {
                throw new DeenReviewException('bad_assignee', 'هذا المستخدم ليس من فريق المراجعة.', 422);
            }
            if ($to !== ($c->assigned_to !== null ? (int) $c->assigned_to : null)) {
                $upd['assigned_to'] = $to;
                $this->event($id, 'assigned', $c->assigned_to !== null ? (string) $c->assigned_to : null, $to !== null ? (string) $to : null, $actorId, false);
                $this->audit->record($actorId, 'deen.complaints.assign', 'deen_complaints', $id, ['assigned_to' => $c->assigned_to], ['assigned_to' => $to]);
                if ($to !== null && $to !== $actorId) {
                    $this->notifications->notify($to, 'deen_complaint_assigned', $this->isPlatform($c->template) ? 'أُسندت إليك شكوى على المنصة' : 'أُسندت إليك شكوى في قسم الدين', $c->title, $this->adminLink($id, $c->template), $c->priority === 'urgent' ? 'high' : 'normal');
                }
            }
        }

        if ($upd) {
            $upd['last_activity_at'] = $now;
            $upd['updated_at'] = $now;
            DB::table('deen_complaints')->where('id', $id)->update($upd);
            $fresh = DB::table('deen_complaints')->where('id', $id)->first();
            $this->ping($fresh, 'updated', $actorId);
            if (isset($upd['status']) && $fresh->reporter_user_id) {
                $label = config('deen_complaints.statuses.' . $fresh->status)[1] ?? $fresh->status;
                $this->notifications->notify((int) $fresh->reporter_user_id, $this->isPlatform($fresh->template) ? 'platform_complaint_update' : 'deen_complaint_update', 'تحديث على شكواك', 'الحالة الآن: ' . $label, $this->trackLink($fresh));
            }
        }

        return $this->show($id);
    }

    /** رد المدير: public = يظهر للمشتكي في صفحة المتابعة | internal = ملاحظة للمديرين فقط. */
    public function reply(int $id, int $actorId, string $body, string $visibility, ?string $setStatus = null): array
    {
        $c = DB::table('deen_complaints')->where('id', $id)->first();
        if (!$c) {
            throw new DeenReviewException('not_found', 'الشكوى غير موجودة.', 404);
        }
        $visibility = $visibility === 'internal' ? 'internal' : 'public';
        $body = $this->clean($body, (int) config('deen_complaints.limits.reply_max'), true);
        if ($body === '') {
            throw new DeenReviewException('body_required', 'اكتب الرد.', 422);
        }
        $now = now();
        DB::table('deen_complaint_replies')->insert(['complaint_id' => $id, 'visibility' => $visibility, 'author_user_id' => $actorId, 'body' => $body, 'created_at' => $now]);
        $upd = ['last_activity_at' => $now, 'updated_at' => $now];
        if ($visibility === 'public') {
            $this->event($id, 'reply', null, null, $actorId, true);
            if ($c->first_response_at === null) {
                $upd['first_response_at'] = $now;
            }
            if ($c->status === 'new') {
                $upd['status'] = 'acknowledged';
                $this->event($id, 'status', 'new', 'acknowledged', $actorId, true);
            }
        } else {
            $this->event($id, 'note', null, null, $actorId, false);
        }
        DB::table('deen_complaints')->where('id', $id)->update($upd);
        $this->audit->record($actorId, 'deen.complaints.' . ($visibility === 'public' ? 'reply' : 'note'), 'deen_complaints', $id, null, ['len' => mb_strlen($body)]);

        if ($setStatus !== null && $setStatus !== '') {
            $this->update($id, $actorId, ['status' => $setStatus]);   // (يرسل الـ ping وإشعار المشتكي بنفسه)
        } else {
            $this->ping(DB::table('deen_complaints')->where('id', $id)->first(), 'updated', $actorId);
        }
        if ($visibility === 'public' && $c->reporter_user_id) {
            $this->notifications->notify((int) $c->reporter_user_id, $this->isPlatform($c->template) ? 'platform_complaint_reply' : 'deen_complaint_reply', 'رد جديد على شكواك', mb_substr($body, 0, 120), $this->trackLink($c));
        }

        return $this->show($id);
    }

    /** بيانات مرفق للتسليم (المسار على disk local). null إذا لم يكن موجودًا. */
    public function attachment(int $complaintId, int $attId): ?object
    {
        return DB::table('deen_complaint_attachments')->where('complaint_id', $complaintId)->where('id', $attId)->first();
    }

    // ------------------------------------------------------------------ فريق المراجعة + التحديث اللحظي

    /**
     * معرّفات كل من يمكنه مراجعة الشكاوى: المديرون + كل من لديه deen.manage / deen.review (من دور أو منح خاص)، باستثناء من سُحبت منه الصلاحية.
     * مخزَّنة مؤقتًا لمدة دقيقة (قد يستغرق تغيير الأدوار دقيقة حتى ينعكس على التحديث اللحظي).
     *
     * @return int[]
     */
    public function adminIds(): array
    {
        return Cache::remember('deen:complaints:admin_ids', 60, function () {
            $slugs = ['deen.manage', 'deen.review'];
            $byRole = DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')
                ->leftJoin('role_permission as rp', 'rp.role_id', '=', 'ur.role_id')->leftJoin('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where(function ($w) use ($slugs) {
                    $w->where('r.slug', 'admin')->orWhereIn('p.slug', $slugs);
                })->distinct()->pluck('ur.user_id')->map(fn ($v) => (int) $v)->all();
            $granted = DB::table('user_permission_overrides as o')->join('permissions as p', 'p.id', '=', 'o.permission_id')
                ->whereIn('p.slug', $slugs)->where('o.effect', 'grant')->pluck('o.user_id')->map(fn ($v) => (int) $v)->all();
            $ids = array_values(array_unique(array_merge($byRole, $granted)));
            if (!$ids) {
                return [];
            }
            // من سُحبت منه الصلاحيتان (revoke) وليس مديرًا
            $adminIds = DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->where('r.slug', 'admin')->pluck('ur.user_id')->map(fn ($v) => (int) $v)->all();
            $revoked = DB::table('user_permission_overrides as o')->join('permissions as p', 'p.id', '=', 'o.permission_id')
                ->whereIn('p.slug', $slugs)->where('o.effect', 'revoke')->select('o.user_id', DB::raw('count(distinct p.slug) as n'))->groupBy('o.user_id')->having('n', '>=', count($slugs))->pluck('o.user_id')->map(fn ($v) => (int) $v)->all();
            $ids = array_values(array_filter($ids, fn ($id) => in_array($id, $adminIds, true) || !in_array($id, $revoked, true)));
            $active = DB::table('users')->whereIn('id', $ids)->where('status', 'active')->whereNull('deleted_at')->pluck('id')->map(fn ($v) => (int) $v)->all();

            return $active;
        });
    }

    /** @return array<int,array{id:int,name:string}> للتعيين في لوحة الإدارة */
    public function adminOptions(): array
    {
        $ids = $this->adminIds();
        if (!$ids) {
            return [];
        }

        return DB::table('users')->whereIn('id', $ids)->orderBy('full_name')->get(['id', 'full_name'])
            ->map(fn ($u) => ['id' => (int) $u->id, 'name' => $u->full_name])->all();
    }

    /** ping لحظي لجميع المديرين (مع استثناء منفّذ الإجراء إن كان معروفًا) + إشعار في الجرس للعاجلة ولردود المشتكي. */
    private function notifyAdmins(object $c, string $kind): void
    {
        $this->ping($c, $kind, null);
        // شكاوى «المنصة» (نموذج تواصل معنا في سياسة الخصوصية) ليست من قسم الدين: لها عنوان وإشعار ورابط ومستلمون مختلفون.
        $platform = $this->isPlatform($c->template ?? null);
        $where = $platform ? 'المنصة' : 'قسم الدين';
        $title = $kind === 'reporter_reply' ? "رد جديد من مقدّم الشكوى — $where" : ($c->priority === 'urgent' ? "شكوى عاجلة جديدة — $where" : "شكوى جديدة — $where");
        // يتلقى كل مدير تنبيهًا في الجرس (يُرسل الإشعار لحظيًا ويصل push إلى الهاتف كبقية النظام). العاجلة بأولوية urgent.
        $prio = $c->priority === 'urgent' ? 'urgent' : 'normal';
        $type = $platform ? 'platform_complaint' : 'deen_complaint';
        foreach ($platform ? $this->platformAdminIds() : $this->adminIds() as $uid) {
            $this->notifications->notify($uid, $type, $title, mb_substr((string) $c->title, 0, 140), $this->adminLink((int) $c->id, $c->template ?? null), $prio);
        }
    }

    private function ping(object $c, string $kind, ?int $exceptUserId): void
    {
        $ids = array_values(array_filter($this->adminIds(), fn ($id) => $id !== $exceptUserId));
        Realtime::toUsers($ids, 'deen_complaint', [
            'kind' => $kind, 'id' => (int) $c->id, 'code' => $c->public_code, 'priority' => $c->priority, 'status' => $c->status,
            'scope' => $this->isPlatform($c->template ?? null) ? 'platform' : 'deen',
            'title' => mb_substr((string) $c->title, 0, 80),
        ]);
    }

    private function adminLink(int $id, ?string $template = null): string
    {
        return $this->isPlatform($template) ? '/admin/complaints/' . $id : '/admin/deen/admin/complaints/' . $id;
    }

    /** رابط متابعة المشتكي: لشكاوى المنصة صفحة خارج قسم الدين. */
    private function trackLink(object $c): string
    {
        return ($this->isPlatform($c->template ?? null) ? '/complaints/track/' : '/deen/complaints/track/') . $c->public_code;
    }

    /** هذا القالب يتبع المنصة كلها (scope = platform) لا قسم الدين. */
    public function isPlatform(?string $template): bool
    {
        return $template !== null && $template !== '' && (string) config('deen_complaints.templates.' . $template . '.scope', 'deen') === 'platform';
    }

    /** مفاتيح القوالب بحسب النطاق (deen | platform) للفلترة. */
    private function templatesOf(string $scope): array
    {
        $out = [];
        foreach ((array) config('deen_complaints.templates') as $k => $t) {
            if ((string) ($t['scope'] ?? 'deen') === $scope) {
                $out[] = (string) $k;
            }
        }

        return $out;
    }

    /** مستلمو شكاوى المنصة: المديرون (role admin) النشطون فقط — لا مراجعو قسم الدين. @return int[] */
    public function platformAdminIds(): array
    {
        return Cache::remember('deen:complaints:platform_admin_ids', 60, function () {
            $ids = DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->where('r.slug', 'admin')->pluck('ur.user_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
            if (!$ids) {
                return [];
            }

            return DB::table('users')->whereIn('id', $ids)->where('status', 'active')->whereNull('deleted_at')->pluck('id')->map(fn ($v) => (int) $v)->all();
        });
    }

    // ------------------------------------------------------------------ داخلي

    private function byCode(string $code): object
    {
        $code = strtoupper(trim($code));
        $c = preg_match('/^DC-[A-Z0-9]{8}$/', $code) ? DB::table('deen_complaints')->where('public_code', $code)->first() : null;
        if (!$c) {
            throw new DeenReviewException('not_found', 'رقم التتبع غير صحيح.', 404);
        }

        return $c;
    }

    private function isClosed(string $status): bool
    {
        return in_array($status, (array) config('deen_complaints.closed_statuses'), true);
    }

    private function newCode(): string
    {
        for ($i = 0; $i < 8; $i++) {
            $s = '';
            for ($j = 0; $j < 8; $j++) {
                $s .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
            $code = 'DC-' . $s;
            if (!DB::table('deen_complaints')->where('public_code', $code)->exists()) {
                return $code;
            }
        }
        throw new DeenReviewException('code_failed', 'حدثت مشكلة مؤقتة. حاول مرة أخرى.', 500);
    }

    private function event(int $cid, string $type, ?string $from, ?string $to, ?int $actor, bool $public): void
    {
        DB::table('deen_complaint_events')->insert(['complaint_id' => $cid, 'type' => $type, 'from_value' => $from, 'to_value' => $to, 'actor_user_id' => $actor, 'public' => $public ? 1 : 0, 'created_at' => now()]);
    }

    private function row(object $r, array $closed): array
    {
        $tpl = config('deen_complaints.templates.' . $r->template) ?: [];
        $isClosed = in_array($r->status, $closed, true);

        return [
            'id' => (int) $r->id, 'code' => $r->public_code, 'template' => $r->template, 'template_label' => $tpl['label'] ?? [$r->template, $r->template],
            'icon' => $tpl['icon'] ?? 'message-square', 'priority' => $r->priority, 'status' => $r->status, 'title' => $r->title,
            'excerpt' => mb_substr((string) $r->description, 0, 160), 'anonymous' => (bool) $r->is_anonymous,
            'reporter_name' => $r->is_anonymous ? null : ($r->reporter_name ?: ($r->reporter_user_name ?? null)),
            'assigned_to' => $r->assigned_to ? (int) $r->assigned_to : null, 'assignee_name' => $r->assignee_name ?? null,
            'attachments_count' => isset($r->att_count) ? (int) $r->att_count : null, 'replies_count' => isset($r->reply_count) ? (int) $r->reply_count : null,
            'overdue' => !$isClosed && $r->first_response_at === null && $r->sla_due_at !== null && strtotime($r->sla_due_at) < time(),
            'sla_due_at' => $r->sla_due_at, 'first_response_at' => $r->first_response_at, 'resolved_at' => $r->resolved_at,
            'reporter_unread' => (bool) $r->reporter_unread, 'created_at' => $r->created_at, 'last_activity_at' => $r->last_activity_at,
        ];
    }

    /** تنقية النص: يزيل NUL ومحارف التحكم (ما عدا السطر الجديد وtab)، ويقتطع، ويقلّل الفراغات. */
    private function clean(string $s, int $max, bool $multiline = false): string
    {
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
        $s = strip_tags($s);
        $s = $multiline ? preg_replace("/\n{3,}/", "\n\n", str_replace("\r\n", "\n", $s)) : preg_replace('/\s+/u', ' ', $s);

        return mb_substr(trim((string) $s), 0, $max);
    }

    /** @return array<string,string|int> */
    private function validateFields(array $tpl, array $in): array
    {
        $out = [];
        foreach ((array) ($tpl['fields'] ?? []) as $def) {
            $key = $def['key'];
            $val = $in[$key] ?? '';
            $val = is_scalar($val) ? $this->clean((string) $val, (int) ($def['max'] ?? 200), ($def['type'] ?? '') === 'textarea') : '';
            $label = $def['label'][1] ?? $key;
            if ($val === '') {
                if (!empty($def['required'])) {
                    throw new DeenReviewException('field_required', 'الحقل "' . $label . '" مطلوب.', 422);
                }
                continue;
            }
            $type = $def['type'] ?? 'text';
            if ($type === 'number' && !ctype_digit($val)) {
                throw new DeenReviewException('field_invalid', 'الحقل "' . $label . '" يجب أن يكون رقمًا.', 422);
            }
            if ($type === 'select' && !isset(($def['options'] ?? [])[$val])) {
                throw new DeenReviewException('field_invalid', 'الاختيار في "' . $label . '" غير صحيح.', 422);
            }
            if ($type === 'url' && !$this->isHttpUrl($val)) {
                throw new DeenReviewException('field_invalid', 'رابط "' . $label . '" غير صحيح.', 422);
            }
            $out[$key] = $val;
        }

        return $out;
    }

    private function contextKey(string $tplKey, array $tpl, array $fields): ?string
    {
        $keys = (array) ($tpl['context_keys'] ?? []);
        if (!$keys) {
            return null;
        }
        $parts = [];
        foreach ($keys as $k) {
            $v = isset($fields[$k]) ? mb_strtolower(trim((string) $fields[$k])) : '';
            if ($v === '') {
                return null;
            }
            $parts[] = preg_replace('/\s+/u', '-', $v);
        }

        return mb_substr($tplKey . ':' . implode(':', $parts), 0, 120);
    }

    private function isHttpUrl(string $u): bool
    {
        return mb_strlen($u) <= 300 && (bool) filter_var($u, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $u);
    }

    private function cleanLinks(array $links, int $max): array
    {
        $out = [];
        foreach ($links as $l) {
            if (!is_string($l)) {
                continue;
            }
            $l = trim($l);
            if ($l === '') {
                continue;
            }
            if (!$this->isHttpUrl($l)) {
                throw new DeenReviewException('bad_link', 'يوجد رابط غير صحيح (يجب أن يبدأ بـ http أو https).', 422);
            }
            $out[] = $l;
        }
        $out = array_values(array_unique($out));
        if (count($out) > $max) {
            throw new DeenReviewException('too_many_links', 'أقصى عدد روابط ' . $max . '.', 422);
        }

        return $out;
    }

    /** مسار داخلي فقط (لا نطاق آخر). */
    private function cleanPath($p): ?string
    {
        if (!is_string($p)) {
            return null;
        }
        $p = trim($p);
        $p = explode('#', explode('?', $p)[0])[0];

        return (preg_match('#^/[A-Za-z0-9/_\-.]{0,280}$#', $p) && !str_contains($p, '..')) ? $p : null;
    }

    /** الحماية من الإساءة: حد في الساعة/اليوم لكل بصمة + منع تكرار النص نفسه. */
    private function guardAbuse(string $ipHash, string $textKey): void
    {
        $cfg = (array) config('deen_complaints.abuse');
        $hour = DB::table('deen_complaints')->where('ip_hash', $ipHash)->where('created_at', '>=', now()->subHour())->count();
        $day = DB::table('deen_complaints')->where('ip_hash', $ipHash)->where('created_at', '>=', now()->subDay())->count();
        if ($hour >= (int) $cfg['per_ip_hour'] || $day >= (int) $cfg['per_ip_day']) {
            throw new DeenReviewException('rate_limited', 'أرسلت شكاوى كثيرة في وقت قصير. حاول مرة أخرى بعد قليل.', 429);
        }
        $dupKey = 'deen:complaints:dup:' . $ipHash . ':' . sha1($textKey);
        if (!Cache::add($dupKey, 1, now()->addMinutes((int) $cfg['duplicate_window_minutes']))) {
            throw new DeenReviewException('duplicate', 'سبق إرسال هذه الشكوى قبل قليل.', 429);
        }
    }

    /**
     * فحص المرفقات قبل أي كتابة. يُحدَّد النوع من الـ MIME الفعلي للملف (لا من الامتداد).
     *
     * @param array<int,mixed> $files
     * @return array<int,array{file:UploadedFile,kind:string,ext:string,mime:string}>
     */
    private function prepareFiles(array $files): array
    {
        $lim = (array) config('deen_complaints.limits');
        $mimes = (array) config('deen_complaints.mimes');
        $files = array_values(array_filter($files, fn ($f) => $f instanceof UploadedFile));
        if (count($files) > (int) $lim['files_max']) {
            throw new DeenReviewException('too_many_files', 'أقصى عدد مرفقات ' . (int) $lim['files_max'] . '.', 422);
        }
        $out = [];
        $total = 0;
        foreach ($files as $f) {
            if (!$f->isValid()) {
                throw new DeenReviewException('upload_failed', 'فشل رفع الملف. حاول مرة أخرى.', 422);
            }
            $mime = (string) $f->getMimeType();
            $kind = null;
            foreach ($mimes as $k => $map) {
                if (isset($map[$mime])) {
                    $kind = $k;
                    $ext = $map[$mime];
                    break;
                }
            }
            if ($kind === null) {
                throw new DeenReviewException('file_type', 'نوع الملف "' . $this->clean($f->getClientOriginalName(), 60) . '" غير مسموح (المسموح: صور، فيديو، PDF، نص).', 422);
            }
            $kb = (int) ceil($f->getSize() / 1024);
            if ($kb > (int) $lim[$kind . '_max_kb']) {
                throw new DeenReviewException('file_big', 'الملف "' . $this->clean($f->getClientOriginalName(), 60) . '" أكبر من الحد المسموح.', 422);
            }
            $total += $kb;
            $out[] = ['file' => $f, 'kind' => $kind, 'ext' => $ext, 'mime' => $mime];
        }
        if ($total > (int) $lim['total_max_kb']) {
            throw new DeenReviewException('files_total', 'إجمالي حجم المرفقات كبير. قلّل عدد أو حجم الملفات.', 422);
        }

        return $out;
    }

    /** @return string[] المسارات المحفوظة (لحذفها إذا حدث فشل لاحقًا) */
    private function storeFiles(int $complaintId, string $uuid, ?int $replyId, array $prepared): array
    {
        $paths = [];
        foreach ($prepared as $p) {
            /** @var UploadedFile $f */
            $f = $p['file'];
            $path = Storage::disk('local')->putFileAs('deen-complaints/' . $uuid, $f, Str::random(28) . '.' . $p['ext']);
            if ($path === false) {
                throw new DeenReviewException('upload_failed', 'فشل حفظ الملف. حاول مرة أخرى.', 500);
            }
            $paths[] = $path;
            DB::table('deen_complaint_attachments')->insert([
                'complaint_id' => $complaintId, 'reply_id' => $replyId, 'kind' => $p['kind'],
                'original_name' => $this->clean(basename(str_replace('\\', '/', $f->getClientOriginalName())), 200) ?: ('file.' . $p['ext']),
                'path' => $path, 'mime' => $p['mime'], 'size_bytes' => (int) $f->getSize(), 'created_at' => now(),
            ]);
        }

        return $paths;
    }
}
