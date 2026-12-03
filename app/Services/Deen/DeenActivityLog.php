<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — بند 6: سجل نشاط الأدمن.
 *
 * بيقرا من audit_logs (نفس السجل الموحّد للمنصة، المختوم بسلسلة هاش) الإجراءات اللي بدايتها deen.* ومصدرها لوحة الإدارة بس:
 * المصادر (تقديم/اعتماد/رفض/إيقاف/لقطة/إعادة استيراد)، الإعدادات، الصيانة، موديلات التسميع، تصدير التقرير، الحلقات والحلقات المسجّلة.
 *
 * مستبعد عمدًا: deen.privacy.* و deen.sync.* (إجراءات المستخدم على بياناته: مبتظهرش في سجل الأدمن أبدًا).
 * الصف بيرجّع: الفاعل (الاسم المعروض زي شاشات المراجعة)، تسمية عربي/إنجليزي للإجراء، وتفاصيل من قائمة مفاتيح مسموحة بس
 * (مفيش IP ولا أي حقل غير معروف يتسرّب من new_values).
 */
final class DeenActivityLog
{
    /** المجموعة ← بادئة الإجراء. الترتيب هو ترتيب العرض. */
    public const GROUPS = [
        'source'      => 'deen.source.',
        'settings'    => 'deen.settings.',
        'maintenance' => 'deen.maintenance.',
        'model'       => 'deen.model.',
        'report'      => 'deen.report.',
        'halaqat'     => 'deen.halaqat.',
        'recorded'    => 'deen.recorded.',
        'users'       => 'deen.users.',
        'complaints'  => 'deen.complaints.',
    ];

    public const GROUP_LABELS = [
        'source'      => ['Sources & review', 'المصادر والمراجعة'],
        'settings'    => ['Settings', 'الإعدادات'],
        'maintenance' => ['Maintenance', 'الصيانة'],
        'model'       => ['Recitation models', 'موديلات التسميع'],
        'report'      => ['Reports', 'التقارير'],
        'halaqat'     => ['Circles', 'الحلقات'],
        'recorded'    => ['Recorded circles', 'الحلقات المسجّلة'],
        'users'       => ['User details', 'تفاصيل المستخدمين'],
        'complaints'  => ['Complaints', 'الشكاوى'],
    ];

    /** تسميات الإجراءات المعروفة [en, ar]. أي إجراء مش هنا بيتعرض بصيغة مقروءة مشتقة من اسمه. */
    public const ACTIONS = [
        'deen.source.submit'              => ['Submitted a source for review', 'قدّم مصدرًا للمراجعة'],
        'deen.source.approve'             => ['Approved a source', 'اعتمد مصدرًا'],
        'deen.source.reject'              => ['Rejected a source', 'رفض مصدرًا'],
        'deen.source.suspend'             => ['Suspended a source', 'أوقف مصدرًا'],
        'deen.source.reopen'              => ['Reopened a source', 'أعاد فتح مصدر'],
        'deen.source.snapshot'            => ['Took a content snapshot', 'أخذ لقطة من المحتوى'],
        'deen.source.reimport_requested'  => ['Started a re-import', 'بدأ إعادة استيراد'],
        'deen.settings.update'            => ['Changed Deen settings', 'غيّر إعدادات قسم الدين'],
        'deen.maintenance.clear_cache'    => ['Cleared a cache', 'مسح كاش'],
        'deen.maintenance.prune_audio'    => ['Trimmed the audio cache', 'نضّف كاش الصوت'],
        'deen.model.verify'               => ['Verified model fingerprints', 'فحص بصمات موديل'],
        'deen.report.export'              => ['Exported the sources report', 'صدّر تقرير المصادر'],
        'deen.users.view'                 => ['Opened a user\'s details', 'فتح تفاصيل مستخدم'],
        'deen.complaints.status'          => ['Changed a complaint\'s status', 'غيّر حالة شكوى'],
        'deen.complaints.priority'        => ['Changed a complaint\'s priority', 'غيّر أولوية شكوى'],
        'deen.complaints.assign'          => ['Assigned a complaint', 'عيّن شكوى لأدمن'],
        'deen.complaints.reply'           => ['Replied to a complaint', 'رد على شكوى'],
        'deen.complaints.note'            => ['Added an internal note to a complaint', 'أضاف ملاحظة داخلية على شكوى'],
    ];

    /** الأفعال الشائعة في الحلقات (آخر جزء من الإجراء) [en, ar]. */
    public const VERBS = [
        'create' => ['created', 'أنشأ'], 'edit' => ['edited', 'عدّل'], 'submit' => ['submitted', 'قدّم'], 'approve' => ['approved', 'اعتمد'],
        'reject' => ['rejected', 'رفض'], 'suspend' => ['suspended', 'أوقف'], 'reopen' => ['reopened', 'أعاد فتح'], 'pause' => ['paused', 'أوقف مؤقتًا'],
        'resume' => ['resumed', 'استأنف'], 'archive' => ['archived', 'أرشف'], 'publish' => ['published', 'نشر'], 'unpublish' => ['unpublished', 'ألغى نشر'],
        'restore' => ['restored', 'استعاد'], 'edit_approve' => ['approved an edit of', 'اعتمد تعديل'], 'edit_reject' => ['rejected an edit of', 'رفض تعديل'],
    ];
    public const SUBJECTS = [
        'teacher' => ['a teacher', 'معلّم'], 'halaqa' => ['a circle', 'حلقة'], 'series' => ['a recorded series', 'سلسلة مسجّلة'], 'lesson' => ['a lesson', 'درس'],
    ];

    /** مفاتيح new_values / old_values المسموح تظهر في التفاصيل (قيم نصية/رقمية/منطقية قصيرة بس). */
    private const DETAIL_KEYS = ['source', 'status', 'note', 'scope', 'cleared', 'deleted', 'limit_mb', 'model', 'ok', 'format', 'rows', 'task', 'command', 'sha256', 'target_user', 'priority', 'assigned_to'];

    public static function ready(): bool
    {
        return Schema::hasTable('audit_logs');
    }

    /** كل بادئات الإجراءات المسموحة (لفلتر الاستعلام). @return list<string> */
    public static function prefixes(?string $group = null): array
    {
        return $group !== null && isset(self::GROUPS[$group]) ? [self::GROUPS[$group]] : array_values(self::GROUPS);
    }

    /** المجموعة من اسم الإجراء؛ null لو مش من إجراءات الأدمن. */
    public static function groupOf(string $action): ?string
    {
        foreach (self::GROUPS as $g => $prefix) {
            if (str_starts_with($action, $prefix)) {
                return $g;
            }
        }

        return null;
    }

    /**
     * @param array{group?:?string,q?:?string,actor?:?int,date_from?:?string,date_to?:?string} $f
     * @return array{items:list<array<string,mixed>>,total:int,page:int,per_page:int,groups:list<array<string,mixed>>}
     */
    public function list(array $f, int $page = 1, int $perPage = 30): array
    {
        $page = max(1, $page);
        $perPage = min(200, max(1, $perPage));
        $group = isset($f['group']) && isset(self::GROUPS[(string) $f['group']]) ? (string) $f['group'] : null;

        $q = DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where(function ($w) use ($group) {
                foreach (self::prefixes($group) as $p) {
                    $w->orWhere('a.action', 'like', $p . '%');
                }
            });
        if (!empty($f['actor'])) {
            $q->where('a.user_id', (int) $f['actor']);
        }
        if (!empty($f['q'])) {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr((string) $f['q'], 0, 80)) . '%';
            $q->where(function ($w) use ($like) {
                $w->where('a.action', 'like', $like)->orWhere('u.full_name', 'like', $like);
            });
        }
        if (!empty($f['date_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['date_from'])) {
            $q->where('a.created_at', '>=', $f['date_from'] . ' 00:00:00');
        }
        if (!empty($f['date_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['date_to'])) {
            $q->where('a.created_at', '<=', $f['date_to'] . ' 23:59:59');
        }

        $total = (int) (clone $q)->count('a.id');
        $rows = $q->select('a.id', 'a.user_id', 'a.action', 'a.subject_type', 'a.subject_id', 'a.old_values', 'a.new_values', 'a.created_at', 'u.full_name as actor_name')
            ->orderByDesc('a.id')->forPage($page, $perPage)->get();

        return [
            'items'    => $rows->map(fn ($r) => $this->format($r))->all(),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'groups'   => $this->groups(),
        ];
    }

    /** قايمة المجموعات للفلتر (مفتاح + تسمية). @return list<array{key:string,label:array{en:string,ar:string}}> */
    public function groups(): array
    {
        $out = [];
        foreach (self::GROUP_LABELS as $k => [$en, $ar]) {
            $out[] = ['key' => $k, 'label' => ['en' => $en, 'ar' => $ar]];
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private function format(object $r): array
    {
        $action = (string) $r->action;
        $old = $this->decode($r->old_values);
        $new = $this->decode($r->new_values);

        return [
            'id'      => (int) $r->id,
            'action'  => $action,
            'group'   => self::groupOf($action),
            'label'   => $this->label($action),
            'actor'   => $r->user_id !== null ? ['id' => (int) $r->user_id, 'name' => $r->actor_name !== null ? (string) $r->actor_name : null] : null,
            'subject' => ['type' => $r->subject_type, 'id' => $r->subject_id !== null ? (int) $r->subject_id : null],
            'details' => $this->details($action, $old, $new),
            'created_at' => $r->created_at,
        ];
    }

    /** @return array{en:string,ar:string} */
    public function label(string $action): array
    {
        if (isset(self::ACTIONS[$action])) {
            return ['en' => self::ACTIONS[$action][0], 'ar' => self::ACTIONS[$action][1]];
        }
        // deen.halaqat.<subject>.<verb> / deen.recorded.<subject>.<verb>
        $parts = explode('.', $action);
        if (count($parts) === 4 && isset(self::SUBJECTS[$parts[2]])) {
            [$enV, $arV] = self::VERBS[$parts[3]] ?? [str_replace('_', ' ', $parts[3]), str_replace('_', ' ', $parts[3])];
            [$enS, $arS] = self::SUBJECTS[$parts[2]];

            return ['en' => ucfirst($enV) . ' ' . $enS, 'ar' => $arV . ' ' . $arS];
        }
        $h = ucfirst(trim(str_replace(['.', '_'], ' ', (string) preg_replace('/^deen\./', '', $action))));

        return ['en' => $h, 'ar' => $h];
    }

    /**
     * تفاصيل مسموحة بس. الإعدادات: التغييرات (مفتاح ← من/إلى). الحالة: من ← إلى.
     *
     * @return array<string,mixed>
     */
    private function details(string $action, ?array $old, ?array $new): array
    {
        $out = [];
        foreach (self::DETAIL_KEYS as $k) {
            if (is_array($new) && array_key_exists($k, $new) && (is_scalar($new[$k]) || is_array($new[$k]))) {
                $v = $new[$k];
                if ($k === 'sha256' && is_string($v)) {
                    $v = substr($v, 0, 12);
                }
                if (is_string($v)) {
                    $v = mb_substr($v, 0, 500);
                }
                if (is_array($v)) {
                    // قوايم بسيطة (cleared) بس: مفيش تداخل مصفوفات.
                    $v = array_values(array_filter($v, 'is_scalar'));
                }
                $out[$k] = $v;
            }
        }
        if (is_array($old) && isset($old['status']) && is_string($old['status'])) {
            $out['from_status'] = $old['status'];
        }
        if (is_array($new) && isset($new['status']) && is_string($new['status'])) {
            $out['to_status'] = $new['status'];
            unset($out['status']);
        }
        if (str_starts_with($action, 'deen.settings.') && is_array($new['changes'] ?? null)) {
            $ch = [];
            foreach ($new['changes'] as $key => $c) {
                if (is_string($key) && preg_match('/^[a-z0-9_.]{1,60}$/', $key) && is_array($c)) {
                    $ch[$key] = ['from' => is_scalar($c['from'] ?? null) ? $c['from'] : null, 'to' => is_scalar($c['to'] ?? null) ? $c['to'] : null];
                }
            }
            $out['changes'] = $ch;
            if (isset($new['group']) && is_string($new['group'])) {
                $out['group'] = $new['group'];
            }
        }

        return $out;
    }

    private function decode(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $d = json_decode($raw, true);

        return is_array($d) ? $d : null;
    }
}
