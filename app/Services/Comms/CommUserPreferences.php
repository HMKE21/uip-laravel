<?php

namespace App\Services\Comms;

use App\Repositories\SettingRepository;
use App\Services\NotificationPreferencesService;

/**
 * UIPE Communication Gateway — البند 3: تفضيلات قناة الـ SMS لكل مستخدم (جدول settings، scope=user).
 *
 *  enabled       هل المستخدم عايز إشعارات SMS؟ (افتراضيًا لأ — الـ SMS بيكلّف، ومحتاج رقم متوثّق)
 *  categories    فئات الإشعار اللي توصله SMS: security | exams | fees | projects | university | system
 *  min_priority  أقل أولوية تبعت SMS: low | normal | high | urgent (الافتراضي high)
 *  quiet         ساعات الهدوء للـ SMS: inherit (نفس ساعات هدوء الإشعارات) | custom (start/end) | off
 *
 * الأغراض الحرجة (security / account_lock) بتتخطى ساعات الهدوء؛ والأولوية urgent كمان.
 */
class CommUserPreferences
{
    public const CATEGORIES = ['security', 'exams', 'fees', 'projects', 'university', 'system'];
    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];
    public const DEFAULT_CATEGORIES = ['security', 'exams', 'fees'];

    private const RANK = ['low' => 0, 'normal' => 1, 'high' => 2, 'urgent' => 3];

    public function __construct(private SettingRepository $settings, private NotificationPreferencesService $notifPrefs)
    {
    }

    public static function priorityRank(string $p): int
    {
        return self::RANK[$p] ?? 1;
    }

    /** @return array{enabled:bool,categories:string[],min_priority:string,quiet_mode:string,quiet_start:?string,quiet_end:?string} */
    public function get(int $userId): array
    {
        $enabled = (string) $this->settings->get('comms_sms_enabled', 'user', $userId, '0') === '1';
        $cats = json_decode((string) $this->settings->get('comms_sms_categories', 'user', $userId, ''), true);
        $cats = is_array($cats) ? array_values(array_intersect(self::CATEGORIES, array_map('strval', $cats))) : self::DEFAULT_CATEGORIES;
        $min = (string) $this->settings->get('comms_sms_min_priority', 'user', $userId, 'high');
        $mode = (string) $this->settings->get('comms_sms_quiet_mode', 'user', $userId, 'inherit');

        return [
            'enabled' => $enabled,
            'categories' => $cats,
            'min_priority' => in_array($min, self::PRIORITIES, true) ? $min : 'high',
            'quiet_mode' => in_array($mode, ['inherit', 'custom', 'off'], true) ? $mode : 'inherit',
            'quiet_start' => $this->time((string) $this->settings->get('comms_sms_quiet_start', 'user', $userId, '')),
            'quiet_end' => $this->time((string) $this->settings->get('comms_sms_quiet_end', 'user', $userId, '')),
        ];
    }

    /**
     * يحفظ (جزئيًا) — أي مفتاح مش موجود في $in بيفضل زي ما هو. بيرجّع القيم بعد الحفظ.
     *
     * @param array<string,mixed> $in
     * @return array{enabled:bool,categories:string[],min_priority:string,quiet_mode:string,quiet_start:?string,quiet_end:?string}
     */
    public function set(int $userId, array $in): array
    {
        if (array_key_exists('enabled', $in)) {
            $this->settings->set('comms_sms_enabled', filter_var($in['enabled'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0', 'user', $userId);
        }
        if (array_key_exists('categories', $in) && is_array($in['categories'])) {
            $cats = array_values(array_intersect(self::CATEGORIES, array_unique(array_map('strval', $in['categories']))));
            $this->settings->set('comms_sms_categories', json_encode($cats), 'user', $userId);
        }
        if (array_key_exists('min_priority', $in) && in_array((string) $in['min_priority'], self::PRIORITIES, true)) {
            $this->settings->set('comms_sms_min_priority', (string) $in['min_priority'], 'user', $userId);
        }
        if (array_key_exists('quiet_mode', $in) && in_array((string) $in['quiet_mode'], ['inherit', 'custom', 'off'], true)) {
            $this->settings->set('comms_sms_quiet_mode', (string) $in['quiet_mode'], 'user', $userId);
        }
        if (array_key_exists('quiet_start', $in) || array_key_exists('quiet_end', $in)) {
            $cur = $this->get($userId);
            $start = $this->time((string) ($in['quiet_start'] ?? $cur['quiet_start'] ?? ''));
            $end = $this->time((string) ($in['quiet_end'] ?? $cur['quiet_end'] ?? ''));
            if ($start === null || $end === null) {
                $start = $end = null; // واحد بس من غير التاني مالوش معنى
            }
            $this->settings->set('comms_sms_quiet_start', $start ?? '', 'user', $userId);
            $this->settings->set('comms_sms_quiet_end', $end ?? '', 'user', $userId);
        }

        return $this->get($userId);
    }

    /** هل المستخدم مفعّل SMS لفئة وأولوية دي؟ */
    public function wants(int $userId, string $smsCategory, string $priority): bool
    {
        $p = $this->get($userId);

        return $p['enabled']
            && in_array($smsCategory, $p['categories'], true)
            && self::priorityRank($priority) >= self::priorityRank($p['min_priority']);
    }

    /** @return array{start:?string,end:?string} نافذة ساعات الهدوء الفعّالة للـ SMS (null/null = مفيش). */
    public function quietHours(int $userId): array
    {
        $p = $this->get($userId);
        if ($p['quiet_mode'] === 'off') {
            return ['start' => null, 'end' => null];
        }
        if ($p['quiet_mode'] === 'custom') {
            return ['start' => $p['quiet_start'], 'end' => $p['quiet_end']];
        }

        return $this->notifPrefs->quietHoursFor($userId);
    }

    private function time(string $v): ?string
    {
        $v = trim($v);

        return preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $v) === 1 ? $v : null;
    }
}
