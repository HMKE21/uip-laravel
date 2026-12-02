<?php

namespace App\Services\Deen;

use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;

/**
 * قسم الدين — بند 14: المراجعة الشرعية للحلقات (المعلّم + الحلقة) وقائمة البلاغات.
 *
 * - الاعتماد/الرفض/الإيقاف بصلاحية deen.review، وإعادة الفتح بـ deen.manage (محدّدة على الـ routes).
 * - approve/reject على حاجة منشورة وعليها تعديل معلّق (pending_profile / pending_content) بتطبّق/تتجاهل التعديل بس، والحالة تفضل زي ما هي.
 * - كل انتقال بيتسجّل في deen_halaqat_revisions (append-only) وفي audit_logs عن طريق DeenHalaqatService::log.
 * - إيقاف معلّم أو حلقة بيلغي الجلسات الجاية (مش الشغّالة دلوقتي) وبيبعت إشعار للمعلّم.
 *
 * الأخطاء المتوقعة بتترمي DeenReviewException (الكنترولر بيحوّلها لـ apiError).
 */
class DeenHalaqatReviewService
{
    private const H = 'deen_halaqat';
    private const T = 'deen_halaqat_teachers';
    private const S = 'deen_halaqat_sessions';
    private const M = 'deen_halaqat_members';
    private const R = 'deen_halaqat_reports';
    private const V = 'deen_halaqat_revisions';

    public function __construct(private DeenHalaqatService $svc, private NotificationService $notifications)
    {
    }

    // ------------------------------------------------------------------ عام

    private function guard(): void
    {
        if (!DeenHalaqat::tablesReady()) {
            throw new DeenReviewException('halaqat_not_ready', 'Study circles tables are missing. Run php artisan migrate.', 503);
        }
    }

    private function note(?string $n): ?string
    {
        return DeenHalaqat::clean($n, (int) DeenHalaqat::limit('note_max', 500));
    }

    private function notify(?int $userId, string $type, string $title, ?string $body = null): void
    {
        if (!$userId) {
            return;
        }
        try {
            $this->notifications->notify($userId, $type, $title, $body, null, 'normal');
        } catch (\Throwable $e) {
            report($e); // الإشعار مبيكسرش القرار
        }
    }

    private function iso($v): ?string
    {
        return $v ? \Illuminate\Support\Carbon::parse($v)->toIso8601String() : null;
    }

    private function json($v): ?array
    {
        if ($v === null || $v === '') {
            return null;
        }
        $a = is_array($v) ? $v : json_decode((string) $v, true);

        return is_array($a) && $a !== [] ? $a : null;
    }

    private function page(array $f): array
    {
        $per = max(1, min((int) ($f['per_page'] ?? DeenHalaqat::limit('list_page', 20)), (int) DeenHalaqat::limit('list_max_page', 50)));
        $page = max(1, (int) ($f['page'] ?? 1));

        return [$page, $per];
    }

    // ------------------------------------------------------------------ نظرة عامة

    public function overview(): array
    {
        $this->guard();
        $teachers = DB::table(self::T)->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->all();
        $halaqat = DB::table(self::H)->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->all();
        $out = ['teachers' => [], 'halaqat' => []];
        foreach (DeenHalaqat::TEACHER_STATUSES as $s) {
            $out['teachers'][$s] = (int) ($teachers[$s] ?? 0);
        }
        foreach (DeenHalaqat::HALAQA_STATUSES as $s) {
            $out['halaqat'][$s] = (int) ($halaqat[$s] ?? 0);
        }
        $out['pending_teacher_edits'] = (int) DB::table(self::T)->where('status', DeenHalaqat::T_APPROVED)->whereNotNull('pending_profile')->count();
        $out['pending_halaqa_edits'] = (int) DB::table(self::H)->whereIn('status', [DeenHalaqat::H_PUBLISHED, DeenHalaqat::H_PAUSED])->whereNotNull('pending_content')->count();
        $out['open_reports'] = (int) DB::table(self::R)->where('status', 'open')->count();
        $out['upcoming_sessions'] = (int) DB::table(self::S)->whereNull('cancelled_at')->where('starts_at', '>=', now())->count();
        $out['needs_review'] = $out['teachers'][DeenHalaqat::T_PENDING] + $out['halaqat'][DeenHalaqat::H_PENDING]
            + $out['pending_teacher_edits'] + $out['pending_halaqa_edits'];
        $out['enabled'] = DeenHalaqat::enabled();
        $out['require_review'] = (bool) config('deen_halaqat.require_review', true);
        $out['teacher_requires_approval'] = (bool) config('deen_halaqat.teacher_requires_approval', true);

        return $out;
    }

    // ------------------------------------------------------------------ القوائم

    /**
     * طلبات المعلّمين. filter: pending | edits | approved | rejected | suspended | all (الافتراضي pending).
     *
     * @param array{filter?:?string,q?:?string,page?:int,per_page?:int} $f
     */
    public function teachers(array $f): array
    {
        $this->guard();
        [$page, $per] = $this->page($f);
        $q = DB::table(self::T . ' as t')->leftJoin('users as u', 'u.id', '=', 't.user_id');
        $filter = (string) ($f['filter'] ?? 'pending');
        if ($filter === 'edits') {
            $q->where('t.status', DeenHalaqat::T_APPROVED)->whereNotNull('t.pending_profile');
        } elseif (in_array($filter, DeenHalaqat::TEACHER_STATUSES, true)) {
            $q->where('t.status', $filter);
        } elseif ($filter !== 'all') {
            $q->where('t.status', DeenHalaqat::T_PENDING);
        }
        $term = trim((string) ($f['q'] ?? ''));
        if ($term !== '') {
            $like = '%' . DeenHalaqat::likeEscape(mb_substr($term, 0, 80)) . '%';
            $q->where(function ($w) use ($like) {
                $w->where('t.display_name', 'like', $like)->orWhere('u.full_name', 'like', $like)->orWhere('u.email', 'like', $like);
            });
        }
        $total = (clone $q)->count();
        $rows = $q->orderByRaw("t.status = 'pending' desc")->orderByDesc('t.submitted_at')->orderByDesc('t.id')
            ->offset(($page - 1) * $per)->limit($per)
            ->get(['t.*', 'u.full_name', 'u.email'])->all();

        $counts = DB::table(self::H)->whereIn('teacher_user_id', array_map(fn ($r) => (int) $r->user_id, $rows) ?: [0])
            ->whereIn('status', DeenHalaqat::ACTIVE_FOR_TEACHER)->selectRaw('teacher_user_id, COUNT(*) as n')->groupBy('teacher_user_id')->pluck('n', 'teacher_user_id')->all();

        return [
            'items' => array_map(fn ($r) => $this->teacherRow($r) + ['halaqat_count' => (int) ($counts[$r->user_id] ?? 0)], $rows),
            'page' => $page, 'per_page' => $per, 'total' => $total, 'has_more' => $page * $per < $total,
        ];
    }

    private function teacherRow(object $r): array
    {
        $pending = $this->json($r->pending_profile ?? null);

        return [
            'id' => (int) $r->id, 'user_id' => (int) $r->user_id, 'full_name' => $r->full_name ?? null, 'email' => $r->email ?? null,
            'display_name' => $r->display_name, 'bio' => $r->bio, 'qualifications' => $r->qualifications,
            'status' => $r->status, 'review_note' => $r->review_note, 'pending_profile' => $pending, 'has_pending_edit' => $pending !== null,
            'submitted_at' => $this->iso($r->submitted_at), 'reviewed_at' => $this->iso($r->reviewed_at), 'reviewed_by' => $r->reviewed_by ? (int) $r->reviewed_by : null,
        ];
    }

    /**
     * طلبات الحلقات. filter: pending | edits | published | paused | suspended | draft | archived | all (الافتراضي pending).
     *
     * @param array{filter?:?string,q?:?string,page?:int,per_page?:int} $f
     */
    public function halaqat(array $f): array
    {
        $this->guard();
        [$page, $per] = $this->page($f);
        $q = DB::table(self::H . ' as h')->leftJoin(self::T . ' as t', 't.user_id', '=', 'h.teacher_user_id');
        $filter = (string) ($f['filter'] ?? 'pending');
        if ($filter === 'edits') {
            $q->whereIn('h.status', [DeenHalaqat::H_PUBLISHED, DeenHalaqat::H_PAUSED])->whereNotNull('h.pending_content');
        } elseif (in_array($filter, DeenHalaqat::HALAQA_STATUSES, true)) {
            $q->where('h.status', $filter);
        } elseif ($filter !== 'all') {
            $q->where('h.status', DeenHalaqat::H_PENDING);
        }
        $term = trim((string) ($f['q'] ?? ''));
        if ($term !== '') {
            $like = '%' . DeenHalaqat::likeEscape(mb_substr($term, 0, 80)) . '%';
            $q->where(function ($w) use ($like) {
                $w->where('h.title', 'like', $like)->orWhere('t.display_name', 'like', $like);
            });
        }
        $total = (clone $q)->count();
        $rows = $q->orderByRaw("h.status = 'pending' desc")->orderByDesc('h.submitted_at')->orderByDesc('h.id')
            ->offset(($page - 1) * $per)->limit($per)
            ->get(['h.*', 't.display_name as teacher_name', 't.id as teacher_id', 't.status as teacher_status'])->all();

        return [
            'items' => array_map(fn ($r) => $this->halaqaRow($r, false), $rows),
            'page' => $page, 'per_page' => $per, 'total' => $total, 'has_more' => $page * $per < $total,
        ];
    }

    private function halaqaRow(object $r, bool $full): array
    {
        $pending = $this->json($r->pending_content ?? null);
        $cat = DeenHalaqat::categories()[$r->category] ?? null;
        $out = [
            'id' => (int) $r->id, 'uuid' => $r->uuid, 'title' => $r->title, 'category' => $r->category,
            'category_name' => ['ar' => $cat['name_ar'] ?? $r->category, 'en' => $cat['name_en'] ?? $r->category],
            'level' => $r->level, 'language' => $r->language, 'capacity' => (int) $r->capacity, 'members_count' => (int) $r->members_count,
            'status' => $r->status, 'review_note' => $r->review_note, 'has_pending_edit' => $pending !== null,
            'submitted_at' => $this->iso($r->submitted_at), 'published_at' => $this->iso($r->published_at), 'reviewed_at' => $this->iso($r->reviewed_at),
            'teacher' => ['id' => $r->teacher_id ? (int) $r->teacher_id : null, 'user_id' => (int) $r->teacher_user_id, 'display_name' => $r->teacher_name ?? null, 'status' => $r->teacher_status ?? null],
        ];
        if ($full) {
            $out += ['description' => $r->description, 'syllabus' => $r->syllabus, 'sources' => $r->sources, 'pending_content' => $pending];
        }

        return $out;
    }

    public function showTeacher(int $id): array
    {
        $this->guard();
        $r = DB::table(self::T . ' as t')->leftJoin('users as u', 'u.id', '=', 't.user_id')->where('t.id', $id)->first(['t.*', 'u.full_name', 'u.email']);
        if (!$r) {
            throw new DeenReviewException('teacher_not_found', 'Teacher not found.', 404);
        }
        $halaqat = DB::table(self::H)->where('teacher_user_id', $r->user_id)->orderByDesc('id')->limit(50)->get(['id', 'title', 'status', 'members_count'])->all();

        return $this->teacherRow($r) + [
            'halaqat' => array_map(fn ($h) => ['id' => (int) $h->id, 'title' => $h->title, 'status' => $h->status, 'members_count' => (int) $h->members_count], $halaqat),
            'open_reports' => (int) DB::table(self::R)->where('target_type', 'teacher')->where('target_id', $id)->where('status', 'open')->count(),
            'revisions' => $this->revisions('teacher', $id),
        ];
    }

    public function showHalaqa(int $id): array
    {
        $this->guard();
        $r = DB::table(self::H . ' as h')->leftJoin(self::T . ' as t', 't.user_id', '=', 'h.teacher_user_id')->where('h.id', $id)
            ->first(['h.*', 't.display_name as teacher_name', 't.id as teacher_id', 't.status as teacher_status']);
        if (!$r) {
            throw new DeenReviewException('halaqa_not_found', 'Study circle not found.', 404);
        }

        return $this->halaqaRow($r, true) + [
            'upcoming_sessions' => (int) DB::table(self::S)->where('halaqa_id', $id)->whereNull('cancelled_at')->where('starts_at', '>=', now())->count(),
            'open_reports' => (int) DB::table(self::R)->where('target_type', 'halaqa')->where('target_id', $id)->where('status', 'open')->count(),
            'revisions' => $this->revisions('halaqa', $id),
        ];
    }

    /** @return list<array<string,mixed>> آخر 100 حدث للمعلّم أو الحلقة (الأحدث أولًا). */
    public function revisions(string $subjectType, int $subjectId): array
    {
        $rows = DB::table(self::V . ' as v')->leftJoin('users as u', 'u.id', '=', 'v.actor_id')
            ->where('v.subject_type', $subjectType)->where('v.subject_id', $subjectId)->orderByDesc('v.id')->limit(100)
            ->get(['v.id', 'v.action', 'v.from_status', 'v.to_status', 'v.actor_id', 'u.full_name as actor_name', 'v.note', 'v.created_at'])->all();

        return array_map(fn ($r) => [
            'id' => (int) $r->id, 'action' => $r->action, 'from_status' => $r->from_status, 'to_status' => $r->to_status,
            'actor' => $r->actor_id ? ['id' => (int) $r->actor_id, 'name' => $r->actor_name] : null, 'note' => $r->note, 'at' => $this->iso($r->created_at),
        ], $rows);
    }

    /** سجل المراجعة العام (كل المعلّمين والحلقات). */
    public function recentRevisions(array $f): array
    {
        $this->guard();
        [$page, $per] = $this->page($f);
        $q = DB::table(self::V . ' as v')->leftJoin('users as u', 'u.id', '=', 'v.actor_id');
        if (!empty($f['subject_type']) && in_array($f['subject_type'], ['halaqa', 'teacher'], true)) {
            $q->where('v.subject_type', $f['subject_type']);
        }
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('v.id')->offset(($page - 1) * $per)->limit($per)
            ->get(['v.id', 'v.subject_type', 'v.subject_id', 'v.action', 'v.from_status', 'v.to_status', 'v.actor_id', 'u.full_name as actor_name', 'v.note', 'v.created_at'])->all();

        return [
            'items' => array_map(fn ($r) => [
                'id' => (int) $r->id, 'subject_type' => $r->subject_type, 'subject_id' => (int) $r->subject_id, 'action' => $r->action,
                'from_status' => $r->from_status, 'to_status' => $r->to_status,
                'actor' => $r->actor_id ? ['id' => (int) $r->actor_id, 'name' => $r->actor_name] : null, 'note' => $r->note, 'at' => $this->iso($r->created_at),
            ], $rows),
            'page' => $page, 'per_page' => $per, 'total' => $total, 'has_more' => $page * $per < $total,
        ];
    }

    // ------------------------------------------------------------------ انتقالات المعلّم

    /**
     * @param string $action approve | reject | suspend | reopen
     */
    public function transitionTeacher(int $id, string $action, ?int $actorId, ?string $note, ?string $ip): array
    {
        $this->guard();
        $this->assertAction($action, $note, $n);
        $suspendedUserId = null;

        DB::transaction(function () use ($id, $action, $actorId, $n, $ip, &$suspendedUserId) {
            $t = DB::table(self::T)->where('id', $id)->lockForUpdate()->first();
            if (!$t) {
                throw new DeenReviewException('teacher_not_found', 'Teacher not found.', 404);
            }
            $from = (string) $t->status;
            $pending = $this->json($t->pending_profile ?? null);
            $now = now();
            $base = ['reviewed_by' => $actorId, 'reviewed_at' => $now, 'updated_at' => $now];

            switch ($action) {
                case 'approve':
                    if ($from === DeenHalaqat::T_APPROVED && $pending !== null) {
                        $apply = array_intersect_key($pending, array_flip(DeenHalaqat::TEACHER_REVIEWED_FIELDS));
                        DB::table(self::T)->where('id', $id)->update($apply + $base + ['pending_profile' => null, 'review_note' => null]);
                        $this->svc->log('teacher', $id, 'edit_approve', $from, $from, $actorId, $n, $ip);
                        $this->notify((int) $t->user_id, 'deen_teacher_edit_live', 'Your teacher details update was accepted', null);

                        return;
                    }
                    if ($from !== DeenHalaqat::T_PENDING) {
                        throw new DeenReviewException('invalid_transition', 'Only a pending application can be approved.', 409);
                    }
                    DB::table(self::T)->where('id', $id)->update($base + ['status' => DeenHalaqat::T_APPROVED, 'review_note' => $n, 'pending_profile' => null]);
                    $this->svc->log('teacher', $id, 'approve', $from, DeenHalaqat::T_APPROVED, $actorId, $n, $ip);
                    $this->notify((int) $t->user_id, 'deen_teacher_accepted', 'Your teacher application was accepted', 'You can now create study circles.');

                    return;

                case 'reject':
                    if ($from === DeenHalaqat::T_APPROVED && $pending !== null) {
                        DB::table(self::T)->where('id', $id)->update($base + ['pending_profile' => null, 'review_note' => $n]);
                        $this->svc->log('teacher', $id, 'edit_reject', $from, $from, $actorId, $n, $ip);
                        $this->notify((int) $t->user_id, 'deen_teacher_edit_declined', 'Your teacher details update was not accepted', $n);

                        return;
                    }
                    if ($from !== DeenHalaqat::T_PENDING) {
                        throw new DeenReviewException('invalid_transition', 'Only a pending application can be rejected.', 409);
                    }
                    DB::table(self::T)->where('id', $id)->update($base + ['status' => DeenHalaqat::T_REJECTED, 'review_note' => $n, 'pending_profile' => null]);
                    $this->svc->log('teacher', $id, 'reject', $from, DeenHalaqat::T_REJECTED, $actorId, $n, $ip);
                    $this->notify((int) $t->user_id, 'deen_teacher_declined', 'Your teacher application was not accepted', $n);

                    return;

                case 'suspend':
                    if ($from !== DeenHalaqat::T_APPROVED) {
                        throw new DeenReviewException('invalid_transition', 'Only an approved teacher can be suspended.', 409);
                    }
                    DB::table(self::T)->where('id', $id)->update($base + ['status' => DeenHalaqat::T_SUSPENDED, 'review_note' => $n, 'pending_profile' => null]);
                    $this->svc->log('teacher', $id, 'suspend', $from, DeenHalaqat::T_SUSPENDED, $actorId, $n, $ip);
                    $suspendedUserId = (int) $t->user_id;

                    return;

                case 'reopen':
                    if (!in_array($from, [DeenHalaqat::T_REJECTED, DeenHalaqat::T_SUSPENDED], true)) {
                        throw new DeenReviewException('invalid_transition', 'Only a rejected or suspended teacher can be reopened.', 409);
                    }
                    DB::table(self::T)->where('id', $id)->update($base + ['status' => DeenHalaqat::T_PENDING, 'review_note' => $n, 'submitted_at' => $now]);
                    $this->svc->log('teacher', $id, 'reopen', $from, DeenHalaqat::T_PENDING, $actorId, $n, $ip);
                    $this->notify((int) $t->user_id, 'deen_teacher_reopened', 'Your teacher application is back in review', null);

                    return;
            }
        });

        // خارج الترانزاكشن: إلغاء الجلسات بيبعت إشعارات وبيكلّم نظام الاجتماعات.
        if ($suspendedUserId !== null) {
            $cancelled = 0;
            foreach (DB::table(self::H)->where('teacher_user_id', $suspendedUserId)->whereIn('status', DeenHalaqat::ACTIVE_FOR_TEACHER)->pluck('id') as $hid) {
                $cancelled += $this->svc->cancelUpcomingForHalaqa((int) $hid);
            }
            $this->notify($suspendedUserId, 'deen_teacher_suspended', 'Your teacher account was suspended',
                $cancelled > 0 ? $cancelled . ' upcoming sessions were cancelled.' : null);
        }

        return $this->showTeacher($id);
    }

    // ------------------------------------------------------------------ انتقالات الحلقة

    /**
     * @param string $action approve | reject | suspend | reopen
     */
    public function transitionHalaqa(int $id, string $action, ?int $actorId, ?string $note, ?string $ip): array
    {
        $this->guard();
        $this->assertAction($action, $note, $n);
        $suspended = false;
        $ownerId = null;
        $title = '';

        DB::transaction(function () use ($id, $action, $actorId, $n, $ip, &$suspended, &$ownerId, &$title) {
            $h = DB::table(self::H)->where('id', $id)->lockForUpdate()->first();
            if (!$h) {
                throw new DeenReviewException('halaqa_not_found', 'Study circle not found.', 404);
            }
            $from = (string) $h->status;
            $ownerId = (int) $h->teacher_user_id;
            $title = (string) $h->title;
            $pending = $this->json($h->pending_content ?? null);
            $live = in_array($from, [DeenHalaqat::H_PUBLISHED, DeenHalaqat::H_PAUSED], true);
            $now = now();
            $base = ['reviewed_by' => $actorId, 'reviewed_at' => $now, 'updated_at' => $now];

            switch ($action) {
                case 'approve':
                    if ($live && $pending !== null) {
                        $apply = array_intersect_key($pending, array_flip(DeenHalaqat::REVIEWED_FIELDS));
                        DB::table(self::H)->where('id', $id)->update($apply + $base + ['pending_content' => null, 'review_note' => null]);
                        $this->svc->log('halaqa', $id, 'edit_approve', $from, $from, $actorId, $n, $ip);
                        $this->notify($ownerId, 'deen_halaqa_edit_live', 'Your study circle update is now live: ' . $title, null);

                        return;
                    }
                    if ($from !== DeenHalaqat::H_PENDING) {
                        throw new DeenReviewException('invalid_transition', 'Only a pending study circle can be approved.', 409);
                    }
                    if (!DB::table(self::T)->where('user_id', $ownerId)->where('status', DeenHalaqat::T_APPROVED)->exists()) {
                        throw new DeenReviewException('teacher_not_approved', 'The teacher is not approved. Approve the teacher first.', 409);
                    }
                    DB::table(self::H)->where('id', $id)->update($base + ['status' => DeenHalaqat::H_PUBLISHED, 'published_at' => $now, 'review_note' => $n]);
                    $this->svc->log('halaqa', $id, 'approve', $from, DeenHalaqat::H_PUBLISHED, $actorId, $n, $ip);
                    $this->notify($ownerId, 'deen_halaqa_published', 'Your study circle is published: ' . $title, 'You can now schedule its sessions.');

                    return;

                case 'reject':
                    if ($live && $pending !== null) {
                        DB::table(self::H)->where('id', $id)->update($base + ['pending_content' => null, 'review_note' => $n]);
                        $this->svc->log('halaqa', $id, 'edit_reject', $from, $from, $actorId, $n, $ip);
                        $this->notify($ownerId, 'deen_halaqa_edit_declined', 'Your study circle update was not accepted: ' . $title, $n);

                        return;
                    }
                    if ($from !== DeenHalaqat::H_PENDING) {
                        throw new DeenReviewException('invalid_transition', 'Only a pending study circle can be rejected.', 409);
                    }
                    // مفيش حالة "مرفوض" للحلقة: بترجع مسودة ومعاها ملاحظة المراجع، والمعلّم يعدّل ويقدّم تاني.
                    DB::table(self::H)->where('id', $id)->update($base + ['status' => DeenHalaqat::H_DRAFT, 'review_note' => $n]);
                    $this->svc->log('halaqa', $id, 'reject', $from, DeenHalaqat::H_DRAFT, $actorId, $n, $ip);
                    $this->notify($ownerId, 'deen_halaqa_changes_requested', 'Your study circle needs changes: ' . $title, $n);

                    return;

                case 'suspend':
                    if (in_array($from, [DeenHalaqat::H_SUSPENDED, DeenHalaqat::H_ARCHIVED], true)) {
                        throw new DeenReviewException('invalid_transition', 'This study circle can not be suspended now.', 409);
                    }
                    DB::table(self::H)->where('id', $id)->update($base + ['status' => DeenHalaqat::H_SUSPENDED, 'review_note' => $n, 'pending_content' => null]);
                    $this->svc->log('halaqa', $id, 'suspend', $from, DeenHalaqat::H_SUSPENDED, $actorId, $n, $ip);
                    $suspended = true;

                    return;

                case 'reopen':
                    if ($from !== DeenHalaqat::H_SUSPENDED) {
                        throw new DeenReviewException('invalid_transition', 'Only a suspended study circle can be reopened.', 409);
                    }
                    DB::table(self::H)->where('id', $id)->update($base + ['status' => DeenHalaqat::H_PENDING, 'review_note' => $n, 'submitted_at' => $now]);
                    $this->svc->log('halaqa', $id, 'reopen', $from, DeenHalaqat::H_PENDING, $actorId, $n, $ip);
                    $this->notify($ownerId, 'deen_halaqa_reopened', 'Your study circle is back in review: ' . $title, null);

                    return;
            }
        });

        if ($suspended) {
            $cancelled = $this->svc->cancelUpcomingForHalaqa($id);
            $this->notify($ownerId, 'deen_halaqa_suspended', 'Your study circle was suspended: ' . $title,
                $cancelled > 0 ? $cancelled . ' upcoming sessions were cancelled.' : null);
        }

        return $this->showHalaqa($id);
    }

    /** يتحقق من الإجراء والملاحظة الإجبارية (reject/suspend). */
    private function assertAction(string $action, ?string $note, &$clean): void
    {
        if (!isset(DeenHalaqat::REVIEW_ACTIONS[$action])) {
            throw new DeenReviewException('invalid_action', 'Unknown review action.', 422);
        }
        $clean = $this->note($note);
        if (DeenHalaqat::REVIEW_ACTIONS[$action]['note'] && $clean === null) {
            throw new DeenReviewException('note_required', 'A note explaining the decision is required.', 422);
        }
    }

    // ------------------------------------------------------------------ البلاغات

    /**
     * @param array{status?:?string,target_type?:?string,page?:int,per_page?:int} $f
     */
    public function reports(array $f): array
    {
        $this->guard();
        [$page, $per] = $this->page($f);
        $q = DB::table(self::R . ' as r')->leftJoin('users as u', 'u.id', '=', 'r.reporter_id');
        $status = (string) ($f['status'] ?? 'open');
        if (in_array($status, ['open', 'closed'], true)) {
            $q->where('r.status', $status);
        }
        if (!empty($f['target_type']) && in_array($f['target_type'], ['halaqa', 'teacher'], true)) {
            $q->where('r.target_type', $f['target_type']);
        }
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('r.id')->offset(($page - 1) * $per)->limit($per)->get(['r.*', 'u.full_name as reporter_name'])->all();

        $hIds = $tIds = [];
        foreach ($rows as $r) {
            $r->target_type === 'halaqa' ? $hIds[] = (int) $r->target_id : $tIds[] = (int) $r->target_id;
        }
        $hMap = $hIds ? DB::table(self::H)->whereIn('id', $hIds)->get(['id', 'title', 'status'])->keyBy('id')->all() : [];
        $tMap = $tIds ? DB::table(self::T)->whereIn('id', $tIds)->get(['id', 'display_name', 'status'])->keyBy('id')->all() : [];

        $items = [];
        foreach ($rows as $r) {
            $tgt = $r->target_type === 'halaqa' ? ($hMap[$r->target_id] ?? null) : ($tMap[$r->target_id] ?? null);
            $items[] = [
                'id' => (int) $r->id, 'target_type' => $r->target_type, 'target_id' => (int) $r->target_id,
                'target' => $tgt ? ['label' => $r->target_type === 'halaqa' ? $tgt->title : $tgt->display_name, 'status' => $tgt->status] : null,
                'reporter' => ['id' => (int) $r->reporter_id, 'name' => $r->reporter_name], 'reason' => $r->reason, 'note' => $r->note,
                'status' => $r->status, 'handled_by' => $r->handled_by ? (int) $r->handled_by : null, 'handled_at' => $this->iso($r->handled_at),
                'resolution' => $r->resolution, 'created_at' => $this->iso($r->created_at),
            ];
        }

        return ['items' => $items, 'page' => $page, 'per_page' => $per, 'total' => $total, 'has_more' => $page * $per < $total];
    }

    /** إغلاق بلاغ مع ملاحظة القرار. أي إجراء على الحلقة/المعلّم نفسه (إيقاف مثلًا) بيتعمل بالـ transition بشكل منفصل. */
    public function closeReport(int $id, ?int $actorId, ?string $resolution, ?string $ip): array
    {
        $this->guard();
        $res = $this->note($resolution);
        $n = DB::table(self::R)->where('id', $id)->where('status', 'open')->update([
            'status' => 'closed', 'handled_by' => $actorId, 'handled_at' => now(), 'resolution' => $res,
        ]);
        if ($n === 0) {
            throw new DeenReviewException('report_not_found', 'Report not found or already closed.', 404);
        }
        $r = DB::table(self::R)->where('id', $id)->first(['target_type', 'target_id']);
        if ($r) {
            $this->svc->log($r->target_type, (int) $r->target_id, 'report_close', null, null, $actorId, 'report #' . $id . ($res ? ': ' . $res : ''), $ip);
        }

        return ['id' => $id, 'status' => 'closed'];
    }
}
