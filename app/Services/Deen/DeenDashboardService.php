<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — داش بورد الإدارة (بند 1): أرقام مجمّعة فقط.
 *
 * قاعدة الخصوصية: الخدمة دي بترجّع عدّادات وتوزيعات (COUNT / GROUP BY) وتواريخ آخر نشاط بس.
 * مفيش هنا أي اسم أو إيميل أو معرّف مستخدم أو محتوى مزامنة (المحتوى مشفّر أصلًا ومبنقراهوش)
 * ولا أي ربط بين مستخدم وسلوكه. أي إضافة جديدة لازم تلتزم بنفس القاعدة.
 *
 * كل جزء بيتحسب لوحده ومحمي بفحص وجود الجداول، فلو جدول لسه متعملّوش migrate الجزء ده بيرجع ready=false
 * والباقي يشتغل عادي (الداش بورد مبتقعش بسبب قسم ناقص).
 */
final class DeenDashboardService
{
    private const T_SRC = 'deen_content_sources';
    private const T_REV = 'deen_content_revisions';
    private const T_SYNC = 'deen_sync_state';
    private const T_TEACHERS = 'deen_halaqat_teachers';
    private const T_HALAQAT = 'deen_halaqat';
    private const T_SESSIONS = 'deen_halaqat_sessions';
    private const T_MEMBERS = 'deen_halaqat_members';
    private const T_REPORTS = 'deen_halaqat_reports';
    private const T_HREV = 'deen_halaqat_revisions';
    private const T_SERIES = 'deen_recorded_series';
    private const T_LESSONS = 'deen_recorded_lessons';
    private const T_PROGRESS = 'deen_recorded_progress';

    /** عدد أيام الرسم البياني لنشاط المراجعة. */
    private const TREND_DAYS = 14;

    /**
     * @return array<string,mixed>
     */
    public function summary(): array
    {
        return [
            'generated_at' => now()->toIso8601String(),
            'sources'      => $this->safe('sources', fn () => $this->sources()),
            'users'        => $this->safe('users', fn () => $this->users()),
            'halaqat'      => $this->safe('halaqat', fn () => $this->halaqat()),
            'recorded'     => $this->safe('recorded', fn () => $this->recorded()),
            'reports'      => $this->safe('reports', fn () => $this->reports()),
            'activity'     => $this->safe('activity', fn () => $this->activity()),
        ];
    }

    /**
     * لو جزء واحد وقع (جدول ناقص، اختلاف عمود، إلخ) بنرجّع قيمه الافتراضية بـ ready=false
     * بدل ما الداش بورد كله يطلع 500. الخطأ بيتسجّل في اللوج من غير أي بيانات مستخدمين.
     *
     * @param  callable():array<string,mixed>  $fn
     * @return array<string,mixed>
     */
    private function safe(string $part, callable $fn): array
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            report($e);

            return ['ready' => false, 'error' => true, 'part' => $part];
        }
    }

    // ------------------------------------------------------------------ المصادر

    /** @return array<string,mixed> */
    private function sources(): array
    {
        $statuses = array_fill_keys(DeenReview::ALL, 0);
        $out = ['ready' => false, 'total' => 0, 'by_status' => $statuses, 'by_domain' => []];
        if (!Schema::hasTable(self::T_SRC)) {
            return $out;
        }
        $out['ready'] = true;

        $rows = DB::table(self::T_SRC)
            ->selectRaw('domain, status, COUNT(*) as c')
            ->groupBy('domain', 'status')
            ->get();

        $byDomain = [];
        foreach (DeenDomains::ALL as $d) {
            $byDomain[$d] = $statuses + ['total' => 0];
        }
        foreach ($rows as $r) {
            $status = DeenReview::normalize((string) $r->status);
            $domain = (string) $r->domain;
            $n = (int) $r->c;
            $byDomain[$domain] ??= $statuses + ['total' => 0];
            $byDomain[$domain][$status] += $n;
            $byDomain[$domain]['total'] += $n;
            $out['by_status'][$status] += $n;
            $out['total'] += $n;
        }
        $out['by_domain'] = $byDomain;

        return $out;
    }

    // ------------------------------------------------------------------ المستخدمين (أعداد فقط)

    /**
     * "مزامنون" = اللي فعّلوا المزامنة (opt-in). "نشطون" = اللي حصلت منهم مزامنة في آخر ٧ / ٣٠ يوم.
     * بنقرأ من جدول الحالة بس (عدّادات)، ومبنلمسش deen_sync_docs خالص.
     *
     * @return array<string,mixed>
     */
    private function users(): array
    {
        $out = ['ready' => false, 'sync_enabled_feature' => (bool) config('deen_sync.enabled', true),
            'synced' => 0, 'sensitive_opt_in' => 0, 'active_7d' => 0, 'active_30d' => 0, 'ever_enabled' => 0];
        if (!Schema::hasTable(self::T_SYNC)) {
            return $out;
        }
        $out['ready'] = true;

        $row = DB::table(self::T_SYNC)->selectRaw(
            'COUNT(*) as ever, '
            . 'SUM(CASE WHEN enabled = 1 THEN 1 ELSE 0 END) as synced, '
            . 'SUM(CASE WHEN enabled = 1 AND sensitive = 1 THEN 1 ELSE 0 END) as sens, '
            . 'SUM(CASE WHEN enabled = 1 AND last_sync_at >= ? THEN 1 ELSE 0 END) as a7, '
            . 'SUM(CASE WHEN enabled = 1 AND last_sync_at >= ? THEN 1 ELSE 0 END) as a30',
            [now()->subDays(7), now()->subDays(30)]
        )->first();

        $out['ever_enabled'] = (int) ($row->ever ?? 0);
        $out['synced'] = (int) ($row->synced ?? 0);
        $out['sensitive_opt_in'] = (int) ($row->sens ?? 0);
        $out['active_7d'] = (int) ($row->a7 ?? 0);
        $out['active_30d'] = (int) ($row->a30 ?? 0);

        return $out;
    }

    // ------------------------------------------------------------------ الحلقات والمعلمين

    /** @return array<string,mixed> */
    private function halaqat(): array
    {
        $out = [
            'ready' => false,
            'enabled' => DeenHalaqat::enabled(),
            'teachers' => array_fill_keys(DeenHalaqat::TEACHER_STATUSES, 0),
            'halaqat' => array_fill_keys(DeenHalaqat::HALAQA_STATUSES, 0),
            'members_active' => 0,
            'upcoming_sessions' => 0,
            'pending_edits' => 0,
            'needs_review' => 0,
        ];
        if (!Schema::hasTable(self::T_TEACHERS) || !Schema::hasTable(self::T_HALAQAT)) {
            return $out;
        }
        $out['ready'] = true;

        foreach (DB::table(self::T_TEACHERS)->selectRaw('status, COUNT(*) as n')->groupBy('status')->get() as $r) {
            if (array_key_exists((string) $r->status, $out['teachers'])) {
                $out['teachers'][(string) $r->status] = (int) $r->n;
            }
        }
        foreach (DB::table(self::T_HALAQAT)->selectRaw('status, COUNT(*) as n')->groupBy('status')->get() as $r) {
            if (array_key_exists((string) $r->status, $out['halaqat'])) {
                $out['halaqat'][(string) $r->status] = (int) $r->n;
            }
        }

        if (Schema::hasTable(self::T_MEMBERS)) {
            $out['members_active'] = (int) DB::table(self::T_MEMBERS)->where('status', 'active')->count();
        }
        if (Schema::hasTable(self::T_SESSIONS)) {
            $out['upcoming_sessions'] = (int) DB::table(self::T_SESSIONS)->whereNull('cancelled_at')->where('starts_at', '>=', now())->count();
        }

        $teacherEdits = (int) DB::table(self::T_TEACHERS)->where('status', DeenHalaqat::T_APPROVED)->whereNotNull('pending_profile')->count();
        $halaqaEdits = (int) DB::table(self::T_HALAQAT)->whereIn('status', [DeenHalaqat::H_PUBLISHED, DeenHalaqat::H_PAUSED])->whereNotNull('pending_content')->count();
        $out['pending_edits'] = $teacherEdits + $halaqaEdits;
        $out['needs_review'] = ($out['teachers'][DeenHalaqat::T_PENDING] ?? 0) + ($out['halaqat'][DeenHalaqat::H_PENDING] ?? 0) + $out['pending_edits'];

        return $out;
    }

    // ------------------------------------------------------------------ الحلقات المسجّلة

    /** @return array<string,mixed> */
    private function recorded(): array
    {
        $out = ['ready' => false, 'enabled' => DeenRecorded::enabled(), 'series' => array_fill_keys(DeenRecorded::SERIES_STATUSES, 0), 'lessons' => 0, 'learners' => 0, 'completed_lessons' => 0];
        if (!Schema::hasTable(self::T_SERIES) || !Schema::hasTable(self::T_LESSONS)) {
            return $out;
        }
        $out['ready'] = true;

        foreach (DB::table(self::T_SERIES)->selectRaw('status, COUNT(*) as n')->groupBy('status')->get() as $r) {
            if (array_key_exists((string) $r->status, $out['series'])) {
                $out['series'][(string) $r->status] = (int) $r->n;
            }
        }
        $out['lessons'] = (int) DB::table(self::T_LESSONS)->count();

        // أعداد فقط (مفيش ربط بمستخدم): كام شخص متابع، وكام درس اتكمّل.
        if (Schema::hasTable(self::T_PROGRESS)) {
            $out['learners'] = (int) DB::table(self::T_PROGRESS)->distinct()->count('user_id');
            $out['completed_lessons'] = (int) DB::table(self::T_PROGRESS)->whereNotNull('completed_at')->count();
        }

        return $out;
    }

    // ------------------------------------------------------------------ البلاغات

    /** @return array<string,mixed> */
    private function reports(): array
    {
        $out = ['ready' => false, 'open' => 0, 'by_target' => ['halaqa' => 0, 'teacher' => 0], 'oldest_open_at' => null];
        if (!Schema::hasTable(self::T_REPORTS)) {
            return $out;
        }
        $out['ready'] = true;

        foreach (DB::table(self::T_REPORTS)->where('status', 'open')->selectRaw('target_type, COUNT(*) as n')->groupBy('target_type')->get() as $r) {
            $n = (int) $r->n;
            $out['by_target'][(string) $r->target_type] = $n;
            $out['open'] += $n;
        }
        // تاريخ أقدم بلاغ مفتوح بس (من غير هوية المبلّغ).
        $out['oldest_open_at'] = DB::table(self::T_REPORTS)->where('status', 'open')->min('created_at');

        return $out;
    }

    // ------------------------------------------------------------------ آخر نشاط مراجعة

    /** @return array<string,mixed> */
    private function activity(): array
    {
        $out = [
            'ready' => false,
            'last_content_review_at' => null,
            'last_halaqat_review_at' => null,
            'last_activity_at' => null,
            'actions_7d' => [],
            'trend' => [],
        ];

        $hasContent = Schema::hasTable(self::T_REV);
        $hasHalaqat = Schema::hasTable(self::T_HREV);
        if (!$hasContent && !$hasHalaqat) {
            return $out;
        }
        $out['ready'] = true;

        $since7 = now()->subDays(7);
        $trend = [];
        for ($i = self::TREND_DAYS - 1; $i >= 0; $i--) {
            $trend[now()->subDays($i)->toDateString()] = 0;
        }
        $from = now()->subDays(self::TREND_DAYS - 1)->startOfDay();
        $actions = [];

        foreach ([[self::T_REV, 'last_content_review_at', $hasContent], [self::T_HREV, 'last_halaqat_review_at', $hasHalaqat]] as [$table, $field, $ok]) {
            if (!$ok) {
                continue;
            }
            $out[$field] = DB::table($table)->max('created_at');

            foreach (DB::table($table)->where('created_at', '>=', $since7)->selectRaw('action, COUNT(*) as n')->groupBy('action')->get() as $r) {
                $actions[(string) $r->action] = ($actions[(string) $r->action] ?? 0) + (int) $r->n;
            }
            foreach (DB::table($table)->where('created_at', '>=', $from)->selectRaw('DATE(created_at) as d, COUNT(*) as n')->groupBy('d')->get() as $r) {
                $day = (string) $r->d;
                if (array_key_exists($day, $trend)) {
                    $trend[$day] += (int) $r->n;
                }
            }
        }

        arsort($actions);
        $out['actions_7d'] = $actions;
        $dates = array_values(array_filter([$out['last_content_review_at'], $out['last_halaqat_review_at']]));
        $out['last_activity_at'] = $dates ? max($dates) : null;
        foreach ($trend as $day => $n) {
            $out['trend'][] = ['date' => $day, 'count' => $n];
        }

        return $out;
    }
}
