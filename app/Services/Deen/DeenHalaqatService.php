<?php

namespace App\Services\Deen;

use App\Models\Meeting;
use App\Repositories\MeetingRepository;
use App\Services\AuditLogService;
use App\Services\MeetingPolicyService;
use App\Services\MeetingService;
use App\Services\NotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * قسم الدين — بند 14: الحلقات التعليمية المباشرة.
 *
 * كل جلسة = اجتماع عادي في نظام الاجتماعات (attachable_type = deen_halaqa) فالغرفة والـ SFU والتحكم والحضور والتذكيرات بتيجي منه.
 * الخدمة دي بتضيف: المعلّم المعتمد، الحلقة ومراجعتها، التسجيل، جدولة الجلسات، البلاغات، وخصوصية بيانات الطالب.
 * المراجعة الشرعية (اعتماد/رفض/إيقاف) في DeenHalaqatReviewService. المنطق كله هنا، الكنترولر بيتحقق من الشكل بس.
 * الأخطاء المتوقعة بتترمي DeenReviewException (code + status) والكنترولر بيحوّلها لـ apiError.
 */
class DeenHalaqatService
{
    private const H = 'deen_halaqat';
    private const T = 'deen_halaqat_teachers';
    private const S = 'deen_halaqat_sessions';
    private const M = 'deen_halaqat_members';
    private const R = 'deen_halaqat_reports';
    private const V = 'deen_halaqat_revisions';

    public function __construct(
        private MeetingService $meetingSvc,
        private MeetingRepository $meetingRepo,
        private MeetingPolicyService $policy,
        private NotificationService $notifications,
        private AuditLogService $audit
    ) {
    }

    // ------------------------------------------------------------------ عام

    private function guard(): void
    {
        if (!DeenHalaqat::enabled()) {
            throw new DeenReviewException('halaqat_disabled', 'Study circles are switched off.', 503);
        }
        if (!DeenHalaqat::tablesReady()) {
            throw new DeenReviewException('halaqat_not_ready', 'Study circles tables are missing. Run php artisan migrate.', 503);
        }
    }

    private function iso($v): ?string
    {
        return $v ? Carbon::parse($v)->toIso8601String() : null;
    }

    private function json($v): ?array
    {
        if ($v === null || $v === '') {
            return null;
        }
        $a = is_array($v) ? $v : json_decode((string) $v, true);

        return is_array($a) && $a !== [] ? $a : null;
    }

    private function categoryName(string $id): array
    {
        $c = DeenHalaqat::categories()[$id] ?? null;

        return ['ar' => $c['name_ar'] ?? $id, 'en' => $c['name_en'] ?? $id];
    }

    /** تنبيه المراجعين (deen.manage / deen.review + الأدمن) بحاجة جديدة مستنية مراجعتهم. اللي عمل الإجراء نفسه بيتتخطى، والفشل مبيكسرش العملية. */
    private function notifyReviewers(int $exceptUserId, string $type, string $title, ?string $body = null): void
    {
        try {
            foreach (app(DeenComplaintService::class)->adminIds() as $rid) {
                if ($rid !== $exceptUserId) {
                    $this->notifications->notify($rid, $type, $title, $body, '/admin/deen/admin/halaqat', 'normal');
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function notify(int $userId, string $type, string $title, ?string $body = null): void
    {
        try {
            $this->notifications->notify($userId, $type, $title, $body, null, 'normal');
        } catch (\Throwable $e) {
            report($e); // الإشعار مبيكسرش العملية
        }
    }

    /** سجل المراجعة (append-only) + الـ audit log. بيتنادى هنا ومن DeenHalaqatReviewService. */
    public function log(string $subjectType, int $subjectId, string $action, ?string $from, ?string $to, ?int $actorId, ?string $note = null, ?string $ip = null): void
    {
        DB::table(self::V)->insert([
            'subject_type' => $subjectType, 'subject_id' => $subjectId, 'action' => $action,
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $actorId,
            'note' => $note !== null ? mb_substr($note, 0, 1000) : null, 'ip_address' => $ip, 'created_at' => now(),
        ]);
        $this->audit->record($actorId, 'deen.halaqat.' . $subjectType . '.' . $action, 'deen_halaqat_' . $subjectType, $subjectId,
            $from !== null ? ['status' => $from] : null, ['status' => $to], $ip);
    }

    // ------------------------------------------------------------------ المعلّم

    private function teacherRow(int $userId): ?object
    {
        return DB::table(self::T)->where('user_id', $userId)->first() ?: null;
    }

    private function approvedTeacher(int $userId): object
    {
        $t = $this->teacherRow($userId);
        if (!$t) {
            throw new DeenReviewException('not_a_teacher', 'Apply as a teacher first.', 403);
        }
        if ($t->status !== DeenHalaqat::T_APPROVED) {
            throw new DeenReviewException('teacher_not_approved', 'Your teacher application is not approved.', 403);
        }

        return $t;
    }

    private function teacherOut(?object $t, bool $own): ?array
    {
        if (!$t) {
            return null;
        }
        $out = ['id' => (int) $t->id, 'display_name' => $t->display_name, 'bio' => $t->bio, 'qualifications' => $t->qualifications];
        if ($own) {
            $pending = $this->json($t->pending_profile ?? null);
            $out += [
                'status' => $t->status, 'review_note' => $t->review_note, 'submitted_at' => $this->iso($t->submitted_at),
                'reviewed_at' => $this->iso($t->reviewed_at), 'pending_profile' => $pending, 'has_pending_edit' => $pending !== null,
            ];
        }

        return $out;
    }

    public function teacherMe(int $userId): ?array
    {
        $this->guard();

        return $this->teacherOut($this->teacherRow($userId), true);
    }

    /** تقديم طلب معلّم، أو تعديل الملف (بعد الاعتماد التعديل بيستنى المراجع ومبيظهرش قبل كده). */
    public function applyTeacher(int $userId, array $d, ?string $ip): array
    {
        $this->guard();
        $f = [
            'display_name'   => DeenHalaqat::clean($d['display_name'] ?? null, (int) DeenHalaqat::limit('display_name_max', 80)),
            'bio'            => DeenHalaqat::clean($d['bio'] ?? null, (int) DeenHalaqat::limit('bio_max', 1000)),
            'qualifications' => DeenHalaqat::clean($d['qualifications'] ?? null, (int) DeenHalaqat::limit('qualifications_max', 1500)),
        ];
        if ($f['display_name'] === null) {
            throw new DeenReviewException('display_name_required', 'A display name is required.', 422);
        }
        if ($f['qualifications'] === null) {
            throw new DeenReviewException('qualifications_required', 'Please describe your qualifications (ijazah, studies, experience).', 422);
        }
        $auto = !config('deen_halaqat.teacher_requires_approval', true);
        $t = $this->teacherRow($userId);

        if (!$t) {
            $id = (int) DB::table(self::T)->insertGetId($f + [
                'user_id' => $userId, 'status' => $auto ? DeenHalaqat::T_APPROVED : DeenHalaqat::T_PENDING,
                'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->log('teacher', $id, 'create', null, $auto ? DeenHalaqat::T_APPROVED : DeenHalaqat::T_PENDING, $userId, null, $ip);
            if (!$auto) {
                $this->notifyReviewers($userId, 'deen_review_teacher', 'طلب معلّم جديد بانتظار المراجعة — قسم الدين', mb_substr((string) ($f['display_name'] ?? ''), 0, 140) ?: null);
            }

            return $this->teacherOut($this->teacherRow($userId), true);
        }

        if ($t->status === DeenHalaqat::T_SUSPENDED) {
            throw new DeenReviewException('teacher_suspended', 'Your teacher account is suspended. Please contact the administration.', 403);
        }

        if ($t->status === DeenHalaqat::T_APPROVED && !$auto) {
            $changed = [];
            foreach (DeenHalaqat::TEACHER_REVIEWED_FIELDS as $k) {
                if (($t->{$k} ?? null) !== $f[$k]) {
                    $changed[$k] = $f[$k];
                }
            }
            if ($changed !== []) {
                DB::table(self::T)->where('id', $t->id)->update(['pending_profile' => json_encode($changed, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
                $this->log('teacher', (int) $t->id, 'edit', DeenHalaqat::T_APPROVED, DeenHalaqat::T_APPROVED, $userId, 'profile edit awaiting review', $ip);
                $this->notifyReviewers($userId, 'deen_review_teacher_edit', 'تعديل بيانات معلّم بانتظار المراجعة — قسم الدين', mb_substr((string) ($t->display_name ?? ''), 0, 140) ?: null);
            }

            return $this->teacherOut($this->teacherRow($userId), true);
        }

        $to = $auto ? DeenHalaqat::T_APPROVED : DeenHalaqat::T_PENDING;
        DB::table(self::T)->where('id', $t->id)->update($f + [
            'status' => $to, 'review_note' => null, 'pending_profile' => null, 'submitted_at' => now(), 'updated_at' => now(),
        ]);
        if ($t->status !== $to) {
            $this->log('teacher', (int) $t->id, 'submit', $t->status, $to, $userId, null, $ip);
            if (!$auto) {
                $this->notifyReviewers($userId, 'deen_review_teacher', 'طلب معلّم بانتظار المراجعة — قسم الدين', mb_substr((string) ($f['display_name'] ?? ''), 0, 140) ?: null);
            }
        }

        return $this->teacherOut($this->teacherRow($userId), true);
    }

    // ------------------------------------------------------------------ meta

    public function meta(int $userId): array
    {
        $this->guard();
        $cats = [];
        foreach (DeenHalaqat::categories() as $id => $c) {
            $cats[] = ['id' => $id, 'order' => (int) ($c['order'] ?? 99), 'name_ar' => $c['name_ar'] ?? $id, 'name_en' => $c['name_en'] ?? $id];
        }
        usort($cats, fn ($a, $b) => $a['order'] <=> $b['order']);
        $lim = (array) config('deen_halaqat.limits', []);

        return [
            'enabled'                   => true,
            'meetings_enabled'          => $this->policy->systemEnabled(),
            'categories'                => $cats,
            'levels'                    => (array) config('deen_halaqat.levels', []),
            'languages'                 => (array) config('deen_halaqat.languages', []),
            'report_reasons'            => (array) config('deen_halaqat.report_reasons', []),
            'require_review'            => (bool) config('deen_halaqat.require_review', true),
            'teacher_requires_approval' => (bool) config('deen_halaqat.teacher_requires_approval', true),
            'limits'                    => array_intersect_key($lim, array_flip([
                'title_max', 'description_max', 'syllabus_max', 'sources_max', 'bio_max', 'qualifications_max', 'display_name_max', 'note_max',
                'default_capacity', 'max_capacity', 'min_duration_minutes', 'max_duration_minutes', 'max_repeat_weeks', 'min_lead_minutes', 'horizon_days',
            ])),
            'teacher'                   => $this->teacherOut($this->teacherRow($userId), true),
        ];
    }

    // ------------------------------------------------------------------ القوائم والعرض

    private function publicQuery()
    {
        return DB::table(self::H . ' as h')
            ->join(self::T . ' as t', 't.user_id', '=', 'h.teacher_user_id')
            ->where('h.status', DeenHalaqat::H_PUBLISHED)->where('t.status', DeenHalaqat::T_APPROVED);
    }

    /** @param list<object> $rows @return list<array<string,mixed>> */
    private function cards(array $rows, int $userId, bool $withDescription = true): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(fn ($r) => (int) $r->id, $rows);
        $member = DB::table(self::M)->where('user_id', $userId)->where('status', 'active')->whereIn('halaqa_id', $ids)->pluck('halaqa_id')->flip()->all();
        $next = DB::table(self::S . ' as s')->join('meetings as m', 'm.id', '=', 's.meeting_id')
            ->whereIn('s.halaqa_id', $ids)->whereNull('s.cancelled_at')->whereNull('m.deleted_at')
            ->whereIn('m.status', ['scheduled', 'lobby', 'live'])->where('s.starts_at', '>=', now()->subHours(4))
            ->groupBy('s.halaqa_id')->selectRaw('s.halaqa_id as hid, MIN(s.starts_at) as next_at')->pluck('next_at', 'hid')->all();

        $out = [];
        foreach ($rows as $r) {
            $cap = (int) $r->capacity;
            $out[] = [
                'id'              => (int) $r->id,
                'uuid'            => $r->uuid,
                'title'           => $r->title,
                'description'     => $withDescription ? mb_substr((string) $r->description, 0, 280) : null,
                'category'        => $r->category,
                'category_name'   => $this->categoryName((string) $r->category),
                'level'           => $r->level,
                'language'        => $r->language,
                'capacity'        => $cap,
                'members_count'   => (int) $r->members_count,
                'seats_left'      => max(0, $cap - (int) $r->members_count),
                'status'          => $r->status,
                'teacher'         => ['id' => (int) ($r->teacher_id ?? 0), 'display_name' => $r->teacher_name ?? null],
                'next_session_at' => isset($next[$r->id]) ? $this->iso($next[$r->id]) : null,
                'is_member'       => isset($member[$r->id]),
                'is_owner'        => (int) $r->teacher_user_id === $userId,
            ];
        }

        return $out;
    }

    private const CARD_COLS = [
        'h.id', 'h.uuid', 'h.title', 'h.description', 'h.category', 'h.level', 'h.language', 'h.capacity', 'h.members_count',
        'h.status', 'h.teacher_user_id', 't.id as teacher_id', 't.display_name as teacher_name',
    ];

    /** @param array{q?:?string,category?:?string,level?:?string,language?:?string,page?:int,per_page?:int} $f */
    public function listPublic(int $userId, array $f): array
    {
        $this->guard();
        $per = max(1, min((int) ($f['per_page'] ?? DeenHalaqat::limit('list_page', 20)), (int) DeenHalaqat::limit('list_max_page', 50)));
        $page = max(1, (int) ($f['page'] ?? 1));
        $q = $this->publicQuery();
        if (!empty($f['category']) && isset(DeenHalaqat::categories()[$f['category']])) {
            $q->where('h.category', $f['category']);
        }
        if (!empty($f['level']) && in_array($f['level'], (array) config('deen_halaqat.levels'), true)) {
            $q->where('h.level', $f['level']);
        }
        if (!empty($f['language']) && in_array($f['language'], (array) config('deen_halaqat.languages'), true)) {
            $q->where('h.language', $f['language']);
        }
        $term = trim((string) ($f['q'] ?? ''));
        if ($term !== '') {
            $like = '%' . DeenHalaqat::likeEscape(mb_substr($term, 0, 80)) . '%';
            $q->where(function ($w) use ($like) {
                $w->where('h.title', 'like', $like)->orWhere('h.description', 'like', $like)->orWhere('t.display_name', 'like', $like);
            });
        }
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('h.published_at')->orderByDesc('h.id')->offset(($page - 1) * $per)->limit($per)->get(self::CARD_COLS)->all();

        return [
            'items' => $this->cards($rows, $userId), 'page' => $page, 'per_page' => $per, 'total' => $total,
            'has_more' => $page * $per < $total,
        ];
    }

    /** حلقاتي كطالب (التسجيلات النشطة). */
    public function mine(int $userId): array
    {
        $this->guard();
        $rows = DB::table(self::M . ' as m')->join(self::H . ' as h', 'h.id', '=', 'm.halaqa_id')
            ->join(self::T . ' as t', 't.user_id', '=', 'h.teacher_user_id')
            ->where('m.user_id', $userId)->where('m.status', 'active')->orderByDesc('m.joined_at')->limit(100)
            ->get(array_merge(self::CARD_COLS, ['m.joined_at']))->all();
        $items = $this->cards($rows, $userId);
        foreach ($items as $i => $it) {
            $r = $rows[$i];
            $items[$i]['joined_at'] = $this->iso($r->joined_at);
            // لو الحلقة اتوقفت أو الاعتماد اتسحب من المعلّم، الطالب لازم يعرف.
            $items[$i]['available'] = in_array($r->status, [DeenHalaqat::H_PUBLISHED, DeenHalaqat::H_PAUSED], true);
        }

        return ['items' => $items];
    }

    /** حلقاتي كمعلّم (كل الحالات ما عدا المؤرشفة، + المؤرشفة آخر القائمة). */
    public function teaching(int $userId): array
    {
        $this->guard();
        $rows = DB::table(self::H . ' as h')->leftJoin(self::T . ' as t', 't.user_id', '=', 'h.teacher_user_id')
            ->where('h.teacher_user_id', $userId)->orderByRaw("h.status = 'archived'")->orderByDesc('h.id')->limit(100)
            ->get(array_merge(self::CARD_COLS, ['h.review_note', 'h.pending_content', 'h.submitted_at', 'h.published_at']))->all();
        $items = $this->cards($rows, $userId);
        foreach ($items as $i => $it) {
            $r = $rows[$i];
            $pending = $this->json($r->pending_content);
            $items[$i] += [
                'review_note' => $r->review_note, 'has_pending_edit' => $pending !== null,
                'submitted_at' => $this->iso($r->submitted_at), 'published_at' => $this->iso($r->published_at),
            ];
        }

        return ['items' => $items, 'teacher' => $this->teacherOut($this->teacherRow($userId), true)];
    }

    public function show(int $userId, int $id): array
    {
        $this->guard();
        $h = DB::table(self::H . ' as h')->leftJoin(self::T . ' as t', 't.user_id', '=', 'h.teacher_user_id')
            ->where('h.id', $id)
            ->first(['h.*', 't.id as t_id', 't.display_name', 't.bio', 't.qualifications', 't.status as t_status']);
        if (!$h) {
            throw new DeenReviewException('halaqa_not_found', 'Study circle not found.', 404);
        }
        $owner = (int) $h->teacher_user_id === $userId;
        $isMember = DB::table(self::M)->where('halaqa_id', $id)->where('user_id', $userId)->where('status', 'active')->exists();
        $teacherOk = $h->t_status === DeenHalaqat::T_APPROVED;
        $public = $h->status === DeenHalaqat::H_PUBLISHED && $teacherOk;
        $memberView = $isMember && $teacherOk && in_array($h->status, [DeenHalaqat::H_PUBLISHED, DeenHalaqat::H_PAUSED], true);
        if (!$owner && !$public && !$memberView) {
            throw new DeenReviewException('halaqa_not_found', 'Study circle not found.', 404);
        }

        $card = $this->cards([(object) array_merge((array) $h, ['teacher_id' => $h->t_id, 'teacher_name' => $h->display_name])], $userId, false)[0];
        $card['description'] = $h->description;
        $card['syllabus'] = $h->syllabus;
        $card['sources'] = $h->sources;
        $card['teacher'] = ['id' => (int) $h->t_id, 'display_name' => $h->display_name, 'bio' => $h->bio, 'qualifications' => $h->qualifications];
        $card['sessions'] = $this->sessionsFor($h, $owner || $isMember, 'upcoming', 20);
        if ($owner) {
            $card['review_note'] = $h->review_note;
            $card['pending_content'] = $this->json($h->pending_content);
            $card['submitted_at'] = $this->iso($h->submitted_at);
            $card['published_at'] = $this->iso($h->published_at);
        }

        return $card;
    }

    // ------------------------------------------------------------------ الحلقة (المعلّم)

    private function owned(int $userId, int $id, bool $lock = false): object
    {
        $q = DB::table(self::H)->where('id', $id)->where('teacher_user_id', $userId);
        if ($lock) {
            $q->lockForUpdate();
        }
        $h = $q->first();
        if (!$h) {
            throw new DeenReviewException('halaqa_not_found', 'Study circle not found.', 404);
        }

        return $h;
    }

    /** يتحقق ويوحّد الحقول المراجَعة. $partial=true في التعديل (الحقول المبعوتة بس). */
    private function content(array $d, bool $partial): array
    {
        $lim = fn (string $k, int $def) => (int) DeenHalaqat::limit($k, $def);
        $maxes = ['title' => $lim('title_max', 120), 'description' => $lim('description_max', 2000), 'syllabus' => $lim('syllabus_max', 4000), 'sources' => $lim('sources_max', 2000)];
        $out = [];
        foreach ($maxes as $k => $max) {
            if ($partial && !array_key_exists($k, $d)) {
                continue;
            }
            $v = DeenHalaqat::clean($d[$k] ?? null, $max);
            if ($v === null && in_array($k, ['title', 'description'], true)) {
                throw new DeenReviewException($k . '_required', 'The ' . $k . ' is required.', 422);
            }
            $out[$k] = $v;
        }
        $lists = [
            'category' => [array_keys(DeenHalaqat::categories()), 'general'],
            'level'    => [(array) config('deen_halaqat.levels'), 'all'],
            'language' => [(array) config('deen_halaqat.languages'), 'ar'],
        ];
        foreach ($lists as $k => [$allowed, $default]) {
            if ($partial && !array_key_exists($k, $d)) {
                continue;
            }
            $v = isset($d[$k]) && $d[$k] !== '' ? (string) $d[$k] : $default;
            if (!in_array($v, $allowed, true)) {
                throw new DeenReviewException('invalid_' . $k, 'Invalid ' . $k . '.', 422);
            }
            $out[$k] = $v;
        }

        return $out;
    }

    private function capacity($v, int $minAllowed = 1): int
    {
        $max = (int) DeenHalaqat::limit('max_capacity', 300);
        $n = $v === null || $v === '' ? (int) DeenHalaqat::limit('default_capacity', 50) : (int) $v;
        if ($n < max(1, $minAllowed) || $n > $max) {
            throw new DeenReviewException('invalid_capacity', 'Capacity must be between ' . max(1, $minAllowed) . ' and ' . $max . '.', 422);
        }

        return $n;
    }

    public function createHalaqa(int $userId, array $d, ?string $ip): array
    {
        $this->guard();
        $this->approvedTeacher($userId);
        $active = DB::table(self::H)->where('teacher_user_id', $userId)->whereIn('status', DeenHalaqat::ACTIVE_FOR_TEACHER)->count();
        if ($active >= (int) DeenHalaqat::limit('max_active_per_teacher', 10)) {
            throw new DeenReviewException('too_many_halaqat', 'You reached the maximum number of active study circles. Archive one first.', 409);
        }
        $c = $this->content($d, false);
        $id = (int) DB::table(self::H)->insertGetId($c + [
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'teacher_user_id' => $userId, 'capacity' => $this->capacity($d['capacity'] ?? null),
            'status' => DeenHalaqat::H_DRAFT, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->log('halaqa', $id, 'create', null, DeenHalaqat::H_DRAFT, $userId, null, $ip);

        return $this->show($userId, $id);
    }

    public function updateHalaqa(int $userId, int $id, array $d, ?string $ip): array
    {
        $this->guard();
        $h = $this->owned($userId, $id);
        if (in_array($h->status, [DeenHalaqat::H_SUSPENDED, DeenHalaqat::H_ARCHIVED], true)) {
            throw new DeenReviewException('halaqa_locked', 'This study circle can not be edited in its current status.', 409);
        }
        $c = $this->content($d, true);
        $upd = [];
        if (array_key_exists('capacity', $d)) {
            $upd['capacity'] = $this->capacity($d['capacity'], (int) $h->members_count);
        }

        $live = in_array($h->status, [DeenHalaqat::H_PUBLISHED, DeenHalaqat::H_PAUSED], true);
        if ($live && config('deen_halaqat.require_review', true)) {
            // المنشور يفضل زي ما اتراجع. التعديل بيستنى المراجع.
            $diff = [];
            foreach ($c as $k => $v) {
                if (($h->{$k} ?? null) !== $v) {
                    $diff[$k] = $v;
                }
            }
            if ($diff !== []) {
                $merged = array_merge($this->json($h->pending_content) ?? [], $diff);
                $upd['pending_content'] = json_encode($merged, JSON_UNESCAPED_UNICODE);
                $this->log('halaqa', $id, 'edit', $h->status, $h->status, $userId, 'content edit awaiting review: ' . implode(',', array_keys($diff)), $ip);
            }
        } else {
            $upd += $c;
            if ($c !== [] && $h->status === DeenHalaqat::H_PENDING) {
                $this->log('halaqa', $id, 'edit', $h->status, $h->status, $userId, 'edited while in review', $ip);
            }
        }
        if ($upd !== []) {
            DB::table(self::H)->where('id', $id)->update($upd + ['updated_at' => now()]);
        }

        return $this->show($userId, $id);
    }

    public function submit(int $userId, int $id, ?string $ip): array
    {
        $this->guard();
        $this->approvedTeacher($userId);
        $h = $this->owned($userId, $id);
        if ($h->status !== DeenHalaqat::H_DRAFT) {
            throw new DeenReviewException('invalid_transition', 'Only a draft can be submitted.', 409);
        }
        if (trim((string) $h->syllabus) === '') {
            throw new DeenReviewException('syllabus_required', 'Add the syllabus before submitting for review.', 422);
        }
        if (config('deen_halaqat.require_review', true)) {
            DB::table(self::H)->where('id', $id)->update(['status' => DeenHalaqat::H_PENDING, 'submitted_at' => now(), 'review_note' => null, 'updated_at' => now()]);
            $this->log('halaqa', $id, 'submit', DeenHalaqat::H_DRAFT, DeenHalaqat::H_PENDING, $userId, null, $ip);
            $this->notifyReviewers($userId, 'deen_review_halaqa', 'حلقة جديدة بانتظار المراجعة — قسم الدين', mb_substr((string) ($h->title ?? ''), 0, 140) ?: null);
        } else {
            DB::table(self::H)->where('id', $id)->update(['status' => DeenHalaqat::H_PUBLISHED, 'submitted_at' => now(), 'published_at' => now(), 'updated_at' => now()]);
            $this->log('halaqa', $id, 'approve', DeenHalaqat::H_DRAFT, DeenHalaqat::H_PUBLISHED, null, 'published without review (require_review=false)', $ip);
        }

        return $this->show($userId, $id);
    }

    public function setPaused(int $userId, int $id, bool $pause, ?string $ip): array
    {
        $this->guard();
        $h = $this->owned($userId, $id);
        $from = $pause ? DeenHalaqat::H_PUBLISHED : DeenHalaqat::H_PAUSED;
        $to = $pause ? DeenHalaqat::H_PAUSED : DeenHalaqat::H_PUBLISHED;
        if ($h->status !== $from) {
            throw new DeenReviewException('invalid_transition', $pause ? 'Only a published study circle can be paused.' : 'Only a paused study circle can be resumed.', 409);
        }
        if (!$pause) {
            $this->approvedTeacher($userId);
        }
        DB::table(self::H)->where('id', $id)->update(['status' => $to, 'updated_at' => now()]);
        $this->log('halaqa', $id, $pause ? 'pause' : 'resume', $from, $to, $userId, null, $ip);

        return $this->show($userId, $id);
    }

    public function archive(int $userId, int $id, ?string $ip): array
    {
        $this->guard();
        $h = $this->owned($userId, $id);
        if (in_array($h->status, [DeenHalaqat::H_ARCHIVED, DeenHalaqat::H_SUSPENDED], true)) {
            throw new DeenReviewException('invalid_transition', 'This study circle can not be archived now.', 409);
        }
        $cancelled = $this->cancelUpcomingForHalaqa($id);
        DB::table(self::H)->where('id', $id)->update(['status' => DeenHalaqat::H_ARCHIVED, 'pending_content' => null, 'updated_at' => now()]);
        $this->log('halaqa', $id, 'archive', $h->status, DeenHalaqat::H_ARCHIVED, $userId, $cancelled > 0 ? $cancelled . ' upcoming sessions cancelled' : null, $ip);

        return ['id' => $id, 'status' => DeenHalaqat::H_ARCHIVED, 'cancelled_sessions' => $cancelled];
    }

    // ------------------------------------------------------------------ التسجيل

    public function enroll(int $userId, int $id): array
    {
        $this->guard();
        $count = DB::transaction(function () use ($userId, $id) {
            $h = DB::table(self::H)->where('id', $id)->lockForUpdate()->first();
            $teacherOk = $h && DB::table(self::T)->where('user_id', $h->teacher_user_id)->where('status', DeenHalaqat::T_APPROVED)->exists();
            if (!$h || $h->status !== DeenHalaqat::H_PUBLISHED || !$teacherOk) {
                throw new DeenReviewException('halaqa_not_found', 'Study circle not found.', 404);
            }
            if ((int) $h->teacher_user_id === $userId) {
                throw new DeenReviewException('own_halaqa', 'You can not enroll in your own study circle.', 422);
            }
            $row = DB::table(self::M)->where('halaqa_id', $id)->where('user_id', $userId)->first();
            if ($row && $row->status === 'removed') {
                throw new DeenReviewException('removed_from_halaqa', 'You were removed from this study circle by the teacher.', 403);
            }
            if (!$row || $row->status !== 'active') {
                $active = DB::table(self::M)->where('halaqa_id', $id)->where('status', 'active')->count();
                if ($active >= (int) $h->capacity) {
                    throw new DeenReviewException('halaqa_full', 'This study circle is full.', 409);
                }
                $mine = DB::table(self::M)->where('user_id', $userId)->where('status', 'active')->count();
                if ($mine >= (int) DeenHalaqat::limit('max_enrollments_per_user', 30)) {
                    throw new DeenReviewException('too_many_enrollments', 'You reached the maximum number of study circles you can join.', 409);
                }
                if ($row) {
                    DB::table(self::M)->where('id', $row->id)->update(['status' => 'active', 'joined_at' => now(), 'left_at' => null, 'updated_at' => now()]);
                } else {
                    DB::table(self::M)->insert(['halaqa_id' => $id, 'user_id' => $userId, 'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            $n = DB::table(self::M)->where('halaqa_id', $id)->where('status', 'active')->count();
            DB::table(self::H)->where('id', $id)->update(['members_count' => $n]);

            return $n;
        });
        $this->syncParticipant($id, $userId, 'invited');

        return ['enrolled' => true, 'members_count' => $count];
    }

    public function leave(int $userId, int $id): array
    {
        $this->guard();
        $row = DB::table(self::M)->where('halaqa_id', $id)->where('user_id', $userId)->where('status', 'active')->first();
        if (!$row) {
            throw new DeenReviewException('not_enrolled', 'You are not enrolled in this study circle.', 404);
        }
        DB::table(self::M)->where('id', $row->id)->update(['status' => 'left', 'left_at' => now(), 'updated_at' => now()]);
        $this->refreshCount($id);
        $this->syncParticipant($id, $userId, 'declined');

        return ['enrolled' => false];
    }

    private function refreshCount(int $halaqaId): int
    {
        $n = DB::table(self::M)->where('halaqa_id', $halaqaId)->where('status', 'active')->count();
        DB::table(self::H)->where('id', $halaqaId)->update(['members_count' => $n]);

        return $n;
    }

    /** meeting ids لجلسات الحلقة اللي لسه ممكن حد يدخلها. @return list<int> */
    private function openMeetingIds(int $halaqaId): array
    {
        return DB::table(self::S . ' as s')->join('meetings as m', 'm.id', '=', 's.meeting_id')
            ->where('s.halaqa_id', $halaqaId)->whereNull('s.cancelled_at')->whereNull('m.deleted_at')
            ->whereNotIn('m.status', ['ended', 'cancelled'])->pluck('m.id')->map(fn ($v) => (int) $v)->all();
    }

    /** يظبط صف المشارك في اجتماعات الحلقة الجاية. invited | declined (سايب) | removed (اتشال). */
    private function syncParticipant(int $halaqaId, int $userId, string $status, ?int $actorId = null): void
    {
        $ids = $this->openMeetingIds($halaqaId);
        if ($ids === []) {
            return;
        }
        $hostId = (int) DB::table(self::H)->where('id', $halaqaId)->value('teacher_user_id');
        if ($userId === $hostId) {
            return;
        }
        if ($status === 'invited') {
            $rows = array_map(fn ($mid) => [
                'meeting_id' => $mid, 'user_id' => $userId, 'role' => 'participant', 'status' => 'invited',
                'invited_by_user_id' => $hostId, 'created_at' => now(), 'updated_at' => now(),
            ], $ids);
            DB::table('meeting_participants')->insertOrIgnore($rows);
            DB::table('meeting_participants')->whereIn('meeting_id', $ids)->where('user_id', $userId)->whereIn('status', ['declined', 'removed'])
                ->update(['status' => 'invited', 'removed_at' => null, 'removed_by_user_id' => null, 'updated_at' => now()]);

            return;
        }
        if ($status === 'declined') {
            DB::table('meeting_participants')->whereIn('meeting_id', $ids)->where('user_id', $userId)->where('status', 'invited')
                ->update(['status' => 'declined', 'updated_at' => now()]);

            return;
        }
        DB::table('meeting_participants')->whereIn('meeting_id', $ids)->where('user_id', $userId)->whereIn('status', ['invited', 'joined', 'left', 'declined'])
            ->update(['status' => 'removed', 'removed_at' => now(), 'removed_by_user_id' => $actorId, 'updated_at' => now()]);
    }

    public function members(int $userId, int $id): array
    {
        $this->guard();
        $this->owned($userId, $id);
        $rows = DB::table(self::M . ' as m')->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.halaqa_id', $id)->where('m.status', 'active')->orderBy('m.joined_at')->limit(500)
            ->get(['m.user_id', 'm.joined_at', 'u.full_name'])->all();

        return ['items' => array_map(fn ($r) => ['user_id' => (int) $r->user_id, 'full_name' => $r->full_name, 'joined_at' => $this->iso($r->joined_at)], $rows)];
    }

    public function removeMember(int $userId, int $id, int $memberUserId, ?string $ip): array
    {
        $this->guard();
        $h = $this->owned($userId, $id);
        $row = DB::table(self::M)->where('halaqa_id', $id)->where('user_id', $memberUserId)->where('status', 'active')->first();
        if (!$row) {
            throw new DeenReviewException('not_enrolled', 'This student is not enrolled.', 404);
        }
        DB::table(self::M)->where('id', $row->id)->update(['status' => 'removed', 'left_at' => now(), 'removed_by' => $userId, 'updated_at' => now()]);
        $n = $this->refreshCount($id);
        $this->syncParticipant($id, $memberUserId, 'removed', $userId);
        $this->notify($memberUserId, 'deen_halaqa_removed', 'Removed from study circle: ' . $h->title, null);

        return ['removed' => true, 'members_count' => $n];
    }

    // ------------------------------------------------------------------ الجلسات

    /** @return list<array<string,mixed>> */
    private function sessionsFor(object $h, bool $canJoin, string $scope, int $limit): array
    {
        $q = DB::table(self::S . ' as s')->join('meetings as m', 'm.id', '=', 's.meeting_id')
            ->where('s.halaqa_id', $h->id)->whereNull('m.deleted_at');
        if ($scope === 'upcoming') {
            $q->whereNull('s.cancelled_at')->whereNotIn('m.status', ['ended', 'cancelled'])->where('s.starts_at', '>=', now()->subHours(4))->orderBy('s.starts_at');
        } else {
            $q->where(function ($w) {
                $w->whereNotNull('s.cancelled_at')->orWhereIn('m.status', ['ended', 'cancelled'])->orWhere('s.starts_at', '<', now()->subHours(4));
            })->orderByDesc('s.starts_at');
        }
        $rows = $q->limit($limit)->get(['s.id', 's.title', 's.starts_at', 's.duration_minutes', 's.cancelled_at', 'm.status as m_status', 'm.uuid as m_uuid', 'm.join_token as m_token'])->all();

        $out = [];
        foreach ($rows as $r) {
            $status = $r->cancelled_at || $r->m_status === 'cancelled' ? 'cancelled' : ($r->m_status === 'ended' ? 'ended' : ($r->m_status === 'live' ? 'live' : 'scheduled'));
            $row = [
                'id' => (int) $r->id, 'title' => $r->title, 'starts_at' => $this->iso($r->starts_at),
                'duration_minutes' => (int) $r->duration_minutes, 'status' => $status,
            ];
            if ($canJoin && in_array($status, ['scheduled', 'live'], true)) {
                $row['meeting_uuid'] = $r->m_uuid;
                $row['join_token'] = $r->m_token;
            }
            $out[] = $row;
        }

        return $out;
    }

    private function viewable(int $userId, int $halaqaId): array
    {
        $h = DB::table(self::H)->where('id', $halaqaId)->first();
        if (!$h) {
            throw new DeenReviewException('halaqa_not_found', 'Study circle not found.', 404);
        }
        $owner = (int) $h->teacher_user_id === $userId;
        $isMember = DB::table(self::M)->where('halaqa_id', $halaqaId)->where('user_id', $userId)->where('status', 'active')->exists();
        $teacherOk = DB::table(self::T)->where('user_id', $h->teacher_user_id)->where('status', DeenHalaqat::T_APPROVED)->exists();
        $ok = $owner || ($teacherOk && (($h->status === DeenHalaqat::H_PUBLISHED) || ($isMember && $h->status === DeenHalaqat::H_PAUSED)));
        if (!$ok) {
            throw new DeenReviewException('halaqa_not_found', 'Study circle not found.', 404);
        }

        return [$h, $owner, $isMember];
    }

    public function sessions(int $userId, int $id, string $scope = 'upcoming'): array
    {
        $this->guard();
        [$h, $owner, $isMember] = $this->viewable($userId, $id);
        $scope = $scope === 'past' ? 'past' : 'upcoming';

        return ['items' => $this->sessionsFor($h, $owner || $isMember, $scope, $scope === 'past' ? 30 : (int) DeenHalaqat::limit('max_upcoming_sessions', 40))];
    }

    /**
     * جدولة جلسة، أو جلسة أسبوعية متكررة (repeat_weeks). كل جلسة اجتماع حقيقي. الطلاب النشطين بيتضافوا مشاركين (فبيوصلهم تذكير الاجتماعات).
     *
     * @param array{title?:?string,starts_at:string,duration_minutes?:int,repeat_weeks?:int} $d
     */
    public function createSessions(int $userId, int $id, array $d, ?string $ip): array
    {
        $this->guard();
        if (!$this->policy->systemEnabled()) {
            throw new DeenReviewException('meetings_disabled', $this->policy->maintenanceMessage(), 503);
        }
        $h = $this->owned($userId, $id);
        $this->approvedTeacher($userId);
        if ($h->status !== DeenHalaqat::H_PUBLISHED) {
            throw new DeenReviewException('halaqa_not_published', 'Sessions can be scheduled only for a published study circle.', 409);
        }

        try {
            $first = Carbon::parse((string) ($d['starts_at'] ?? ''))->setTimezone(config('app.timezone'));
        } catch (\Throwable $e) {
            throw new DeenReviewException('invalid_starts_at', 'Invalid session start time.', 422);
        }
        $dur = (int) ($d['duration_minutes'] ?? 60);
        $minD = (int) DeenHalaqat::limit('min_duration_minutes', 15);
        $maxD = (int) DeenHalaqat::limit('max_duration_minutes', 180);
        if ($dur < $minD || $dur > $maxD) {
            throw new DeenReviewException('invalid_duration', "Duration must be between {$minD} and {$maxD} minutes.", 422);
        }
        $weeks = max(1, min((int) ($d['repeat_weeks'] ?? 1), (int) DeenHalaqat::limit('max_repeat_weeks', 12)));
        if ($first->lt(now()->addMinutes((int) DeenHalaqat::limit('min_lead_minutes', 5)))) {
            throw new DeenReviewException('session_too_soon', 'The session must start in the future.', 422);
        }
        $last = $first->copy()->addWeeks($weeks - 1);
        if ($last->gt(now()->addDays((int) DeenHalaqat::limit('horizon_days', 120)))) {
            throw new DeenReviewException('session_too_far', 'The session is too far in the future.', 422);
        }
        $upcoming = DB::table(self::S)->where('halaqa_id', $id)->whereNull('cancelled_at')->where('starts_at', '>=', now())->count();
        if ($upcoming + $weeks > (int) DeenHalaqat::limit('max_upcoming_sessions', 40)) {
            throw new DeenReviewException('too_many_sessions', 'Too many upcoming sessions for this study circle.', 409);
        }
        $title = DeenHalaqat::clean($d['title'] ?? null, (int) DeenHalaqat::limit('session_title_max', 120)) ?? (string) $h->title;
        $memberIds = DB::table(self::M)->where('halaqa_id', $id)->where('status', 'active')->pluck('user_id')->map(fn ($v) => (int) $v)->all();

        $created = [];
        DB::transaction(function () use ($userId, $h, $id, $first, $dur, $weeks, $title, $memberIds, &$created) {
            for ($i = 0; $i < $weeks; $i++) {
                $start = $first->copy()->addWeeks($i);
                $meeting = $this->meetingSvc->create($userId, [
                    'title'                => $title,
                    'description'          => null,
                    'type'                 => 'scheduled',
                    'scheduled_start_at'   => $start,
                    'duration_minutes'     => $dur,
                    'waiting_room_enabled' => false,
                    'allow_guests'         => false,
                    'attachable_type'      => DeenHalaqat::ATTACHABLE_TYPE,
                    'attachable_id'        => $id,
                    'settings'             => ['mute_on_entry' => true, 'camera_on_entry' => false],
                ]);
                $sid = (int) DB::table(self::S)->insertGetId([
                    'halaqa_id' => $id, 'meeting_id' => (int) $meeting->id, 'title' => $title, 'starts_at' => $start,
                    'duration_minutes' => $dur, 'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($memberIds !== []) {
                    foreach (array_chunk($memberIds, 500) as $chunk) {
                        DB::table('meeting_participants')->insertOrIgnore(array_map(fn ($uid) => [
                            'meeting_id' => (int) $meeting->id, 'user_id' => $uid, 'role' => 'participant', 'status' => 'invited',
                            'invited_by_user_id' => $userId, 'created_at' => now(), 'updated_at' => now(),
                        ], $chunk));
                    }
                }
                $created[] = ['id' => $sid, 'starts_at' => $start->toIso8601String(), 'meeting_uuid' => (string) $meeting->uuid];
            }
        });

        $when = $first->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i');
        foreach ($memberIds as $uid) {
            $this->notify($uid, 'deen_halaqa_session_scheduled', 'New session: ' . $h->title, $weeks > 1 ? "{$weeks} weekly sessions starting {$when}" : "Starts {$when}");
        }

        return ['created' => $created];
    }

    private function sessionOf(int $halaqaId, int $sessionId): object
    {
        $s = DB::table(self::S)->where('id', $sessionId)->where('halaqa_id', $halaqaId)->first();
        if (!$s) {
            throw new DeenReviewException('session_not_found', 'Session not found.', 404);
        }

        return $s;
    }

    public function cancelSession(int $userId, int $id, int $sessionId, ?string $ip): array
    {
        $this->guard();
        $this->owned($userId, $id);
        $s = $this->sessionOf($id, $sessionId);
        $meeting = $this->meetingRepo->find($s->meeting_id);
        if ($s->cancelled_at || !$meeting || in_array($meeting->status, ['ended', 'cancelled'], true)) {
            throw new DeenReviewException('session_closed', 'This session is already closed.', 409);
        }
        if ($meeting->status === 'live') {
            throw new DeenReviewException('session_live', 'The session is live now. End it from the room.', 409);
        }
        $this->meetingSvc->cancel($meeting); // بيبعت إشعار الإلغاء لكل المشاركين
        DB::table(self::S)->where('id', $s->id)->update(['cancelled_at' => now(), 'updated_at' => now()]);

        return ['cancelled' => true];
    }

    /** إلغاء كل الجلسات الجاية (غير الشغّالة) للحلقة. بيتنادى عند الأرشفة وإيقاف الحلقة/المعلّم. */
    public function cancelUpcomingForHalaqa(int $halaqaId): int
    {
        $rows = DB::table(self::S)->where('halaqa_id', $halaqaId)->whereNull('cancelled_at')->get(['id', 'meeting_id'])->all();
        $n = 0;
        foreach ($rows as $s) {
            try {
                $meeting = $this->meetingRepo->find($s->meeting_id);
                if (!$meeting || in_array($meeting->status, ['ended', 'cancelled', 'live'], true)) {
                    continue;
                }
                $this->meetingSvc->cancel($meeting);
                DB::table(self::S)->where('id', $s->id)->update(['cancelled_at' => now(), 'updated_at' => now()]);
                $n++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $n;
    }

    /** بيانات الدخول لجلسة (الفرونت بيكمل من نفس مسار join بتاع الاجتماعات بالـ join_token). */
    public function joinInfo(int $userId, int $id, int $sessionId): array
    {
        $this->guard();
        [$h, $owner, $isMember] = $this->viewable($userId, $id);
        if (!$owner && !$isMember) {
            throw new DeenReviewException('not_enrolled', 'Enroll in the study circle to join its sessions.', 403);
        }
        $s = $this->sessionOf($id, $sessionId);
        $meeting = $this->meetingRepo->find($s->meeting_id);
        if ($s->cancelled_at || !$meeting || in_array($meeting->status, ['ended', 'cancelled'], true)) {
            throw new DeenReviewException('session_closed', 'This session is closed.', 409);
        }

        return [
            'session_id' => (int) $s->id, 'halaqa_id' => (int) $h->id, 'title' => $s->title, 'starts_at' => $this->iso($s->starts_at),
            'status' => $meeting->status === 'live' ? 'live' : 'scheduled', 'is_host' => $owner,
            'meeting_uuid' => (string) $meeting->uuid, 'join_token' => (string) $meeting->join_token,
        ];
    }

    /**
     * هل المستخدم يقدر يدخل اجتماع حلقة؟ (بيتنادى من MeetingLobbyService::requestAccess.)
     * اجتماع مش تبع حلقة: true (مش شغلنا). حلقة: المعلّم أو طالب نشط، والحلقة منشورة/موقوفة مؤقتًا (مش معلّقة/مرفوضة/مؤرشفة)، والمعلّم لسه معتمد، والجلسة مش ملغية.
     */
    public function userMayEnter(Meeting $meeting, int $userId): bool
    {
        if ($meeting->attachable_type !== DeenHalaqat::ATTACHABLE_TYPE) {
            return true;
        }
        if (!DeenHalaqat::enabled() || !DeenHalaqat::tablesReady()) {
            return false;
        }
        $h = DB::table(self::H)->where('id', (int) $meeting->attachable_id)->first(['id', 'status', 'teacher_user_id']);
        if (!$h || !in_array($h->status, [DeenHalaqat::H_PUBLISHED, DeenHalaqat::H_PAUSED], true)) {
            return false;
        }
        if (!DB::table(self::T)->where('user_id', $h->teacher_user_id)->where('status', DeenHalaqat::T_APPROVED)->exists()) {
            return false;
        }
        if (!DB::table(self::S)->where('meeting_id', $meeting->id)->whereNull('cancelled_at')->exists()) {
            return false;
        }
        if ((int) $h->teacher_user_id === $userId) {
            return true;
        }

        return DB::table(self::M)->where('halaqa_id', $h->id)->where('user_id', $userId)->where('status', 'active')->exists();
    }

    // ------------------------------------------------------------------ البلاغات

    public function report(int $userId, string $type, int $targetId, string $reason, ?string $note): array
    {
        $this->guard();
        if (!in_array($type, ['halaqa', 'teacher'], true)) {
            throw new DeenReviewException('invalid_target', 'Invalid report target.', 422);
        }
        if (!in_array($reason, (array) config('deen_halaqat.report_reasons', []), true)) {
            throw new DeenReviewException('invalid_reason', 'Invalid report reason.', 422);
        }
        if ($type === 'halaqa') {
            $owner = DB::table(self::H)->where('id', $targetId)->where('status', '!=', DeenHalaqat::H_DRAFT)->value('teacher_user_id');
        } else {
            $owner = DB::table(self::T)->where('id', $targetId)->value('user_id');
        }
        if ($owner === null) {
            throw new DeenReviewException('target_not_found', 'Nothing to report here.', 404);
        }
        if ((int) $owner === $userId) {
            throw new DeenReviewException('own_target', 'You can not report your own content.', 422);
        }
        $dup = DB::table(self::R)->where('reporter_id', $userId)->where('target_type', $type)->where('target_id', $targetId)->where('status', 'open')->exists();
        if ($dup) {
            throw new DeenReviewException('already_reported', 'You already reported this. It is under review.', 409);
        }
        $open = DB::table(self::R)->where('reporter_id', $userId)->where('status', 'open')->count();
        if ($open >= (int) DeenHalaqat::limit('max_pending_reports_per_user', 5)) {
            throw new DeenReviewException('too_many_reports', 'You have too many open reports. Please wait for them to be reviewed.', 429);
        }
        $id = (int) DB::table(self::R)->insertGetId([
            'target_type' => $type, 'target_id' => $targetId, 'reporter_id' => $userId, 'reason' => $reason,
            'note' => DeenHalaqat::clean($note, (int) DeenHalaqat::limit('note_max', 500)), 'status' => 'open', 'created_at' => now(),
        ]);

        return ['id' => $id, 'status' => 'open'];
    }

    // ------------------------------------------------------------------ الخصوصية (F6)

    /** بيانات المستخدم الخاصة بالحلقات للتصدير. */
    public function exportForUser(int $userId): array
    {
        if (!DeenHalaqat::tablesReady()) {
            return ['teacher' => null, 'teaching' => [], 'enrollments' => [], 'reports' => []];
        }
        $t = $this->teacherRow($userId);
        $enroll = DB::table(self::M . ' as m')->leftJoin(self::H . ' as h', 'h.id', '=', 'm.halaqa_id')->where('m.user_id', $userId)->orderBy('m.id')
            ->get(['m.halaqa_id', 'h.title', 'm.status', 'm.joined_at', 'm.left_at'])->all();
        $teaching = DB::table(self::H)->where('teacher_user_id', $userId)->orderBy('id')->get(['id', 'title', 'status', 'created_at'])->all();
        $reports = DB::table(self::R)->where('reporter_id', $userId)->orderBy('id')->get(['target_type', 'target_id', 'reason', 'note', 'status', 'created_at'])->all();

        return [
            'teacher'     => $t ? ['display_name' => $t->display_name, 'bio' => $t->bio, 'qualifications' => $t->qualifications, 'status' => $t->status] : null,
            'teaching'    => array_map(fn ($r) => (array) $r, $teaching),
            'enrollments' => array_map(fn ($r) => (array) $r, $enroll),
            'reports'     => array_map(fn ($r) => (array) $r, $reports),
        ];
    }

    /**
     * مسح بيانات الحلقات الخاصة بالمستخدم: تسجيلاته وبلاغاته. لو الحساب بيتحذف: ملف المعلّم كمان، وحلقاته بتتأرشف وجلساتها الجاية بتتلغي.
     * (حذف "كل بيانات القسم" من الخصوصية مبيمسحش ملف المعلّم وحلقاته: دي محتوى عام، المعلّم بيأرشفها بنفسه.)
     *
     * @return array{enrollments:int,reports:int,archived_halaqat:int}
     */
    public function eraseForUser(int $userId, bool $accountDeleted = false): array
    {
        $out = ['enrollments' => 0, 'reports' => 0, 'archived_halaqat' => 0];
        if (!DeenHalaqat::tablesReady()) {
            return $out;
        }
        $ids = DB::table(self::M)->where('user_id', $userId)->pluck('halaqa_id')->map(fn ($v) => (int) $v)->all();
        foreach ($ids as $hid) {
            $this->syncParticipant($hid, $userId, 'declined');
        }
        $out['enrollments'] = (int) DB::table(self::M)->where('user_id', $userId)->delete();
        foreach ($ids as $hid) {
            $this->refreshCount($hid);
        }
        $out['reports'] = (int) DB::table(self::R)->where('reporter_id', $userId)->delete();

        if ($accountDeleted) {
            $mine = DB::table(self::H)->where('teacher_user_id', $userId)->where('status', '!=', DeenHalaqat::H_ARCHIVED)->pluck('id')->map(fn ($v) => (int) $v)->all();
            foreach ($mine as $hid) {
                $this->cancelUpcomingForHalaqa($hid);
                DB::table(self::H)->where('id', $hid)->update(['status' => DeenHalaqat::H_ARCHIVED, 'pending_content' => null, 'updated_at' => now()]);
                $out['archived_halaqat']++;
            }
            DB::table(self::T)->where('user_id', $userId)->delete();
        }

        return $out;
    }
}
