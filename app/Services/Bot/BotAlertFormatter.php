<?php

namespace App\Services\Bot;

use Illuminate\Support\Carbon;

/**
 * تنسيق رسائل Telegram الأمنية (HTML) بالعربي والإنجليزي: قوالب Critical / Suspicious / Resolved + ردود الأوامر.
 * أي قيمة مش متاحة بتتكتب "غير متاح / N/A" — مفيش أرقام مخترعة.
 */
class BotAlertFormatter
{
    public function __construct(private SecurityBotData $sec)
    {
    }

    private function e(?string $s): string
    {
        return TelegramApi::esc((string) $s);
    }

    private function tr(string $l, string $ar, string $en): string
    {
        return $l === 'ar' ? $ar : $en;
    }

    private function n(mixed $v, string $l): string
    {
        return $v === null ? $this->tr($l, 'غير متاح', 'N/A') : (string) $v;
    }

    private function time(mixed $t = null): string
    {
        $c = $t ? Carbon::parse($t) : now();

        return $c->timezone((string) config('ai.timezone', 'Africa/Cairo'))->format('Y-m-d H:i') . ' (' . (string) config('ai.timezone', 'Africa/Cairo') . ')';
    }

    private function sevIcon(?string $s): string
    {
        return match (SecurityBotData::level($s)) {'critical' => '🔴', 'high' => '🟠', 'medium' => '🟡', default => '🔵'};
    }

    /** منخفض / متوسط / مرتفع / حرج */
    private function sevLabel(?string $s, string $l): string
    {
        return match (SecurityBotData::level($s)) {
            'critical' => $this->tr($l, 'حرج', 'Critical'),
            'high'     => $this->tr($l, 'مرتفع', 'High'),
            'medium'   => $this->tr($l, 'متوسط', 'Medium'),
            default    => $this->tr($l, 'منخفض', 'Low'),
        };
    }

    private const TYPES = [
        'failed_login'              => ['محاولة دخول فاشلة', 'Failed login'],
        'account_lockout'           => ['قفل حساب', 'Account lockout'],
        'privilege_escalation'      => ['رفع صلاحيات', 'Privilege escalation'],
        'suspicious_login_location' => ['دخول من موقع مشبوه', 'Suspicious login location'],
        'brute_force'               => ['هجوم تخمين كلمات المرور (Brute force)', 'Brute-force attack'],
        'multiple_session_detection' => ['جلسات متعددة مشبوهة', 'Multiple suspicious sessions'],
        'unauthorized_file_access'  => ['وصول غير مصرّح لملفات', 'Unauthorized file access'],
        'security_policy_violation' => ['مخالفة سياسة أمنية', 'Security policy violation'],
        'password_spray'            => ['هجوم Password Spray', 'Password spraying'],
        'account_under_attack'      => ['حساب تحت هجوم', 'Account under attack'],
        'mass_download'             => ['تنزيل جماعي مشبوه', 'Mass download'],
        'new_device_login'          => ['دخول من جهاز جديد', 'New-device login'],
        'injection_attempt'         => ['محاولة اختراق/حقن (Injection)', 'Intrusion / injection attempt'],
        'path_scanning'             => ['فحص مسارات غير معتاد (Path scanning)', 'Unusual path scanning'],
        'credential_stuffing'       => ['هجوم Credential Stuffing', 'Credential stuffing'],
        'mass_export'               => ['تصدير بيانات جماعي', 'Mass data export'],
        'mass_delete'               => ['حذف بيانات جماعي', 'Mass deletion'],
        'mass_modify'               => ['تعديل بيانات جماعي', 'Mass modification'],
        'sensitive_change'          => ['تغيير حساس في الصلاحيات/الإعدادات', 'Sensitive permission / configuration change'],
    ];

    private function typeLabel(?string $type, string $l): string
    {
        $t = (string) $type;
        if (isset(self::TYPES[$t])) {
            return $this->e(self::TYPES[$t][$l === 'ar' ? 0 : 1]);
        }

        return $this->e(str_replace('_', ' ', $t));
    }

    private function action(string $key, string $l): string
    {
        return match ($key) {
            'ip_blocked'      => $this->tr($l, 'تم حظر عنوان الـ IP', 'Source IP is blocked'),
            'acknowledged'    => $this->tr($l, 'تم استلام التنبيه (قيد المراجعة)', 'Alert acknowledged (under review)'),
            'resolved'        => $this->tr($l, 'تم الحل', 'Resolved'),
            'escalated'       => $this->tr($l, 'تم التصعيد', 'Escalated'),
            default           => $this->tr($l, 'مسجّل — في انتظار المراجعة', 'Logged — awaiting review'),
        };
    }

    /** زر "افتح في بوابة الأمان" (https بس — تليجرام بيرفض غير كده). */
    public function portalButton(string $path, string $l): ?array
    {
        $base = rtrim((string) config('bot.site_url'), '/');
        if (!str_starts_with($base, 'https://')) {
            return null;
        }

        return ['inline_keyboard' => [[['text' => $this->tr($l, '🔗 فتح في بوابة الأمان', '🔗 Open in Security Portal'), 'url' => $base . $path]]]];
    }

    // ───────────── تنبيهات تلقائية ─────────────

    /** تنبيه أمني فوري: نفس القالب لكل المستويات (منخفض / متوسط / مرتفع / حرج) بتفاصيل الحادث. */
    public function alert(object $a, string $l): string
    {
        $sev = SecurityBotData::level($a->severity ?? null);
        $country = $this->sec->country($a->source_ip ?? null) ?: $this->tr($l, 'غير متاح', 'Unknown');
        $ip = !empty($a->source_ip) ? '<code>' . $this->e((string) $a->source_ip) . '</code>' : $this->tr($l, 'غير معروف', 'Unknown');
        $meta = is_string($a->meta ?? null) ? (json_decode($a->meta, true) ?: []) : (array) ($a->meta ?? []);

        $head = match ($sev) {
            'critical' => $this->tr($l, '🚨 <b>تنبيه أمني حرج</b>', '🚨 <b>CRITICAL SECURITY ALERT</b>'),
            'high'     => $this->tr($l, '🚨 <b>تنبيه أمني مرتفع الخطورة</b>', '🚨 <b>HIGH-SEVERITY SECURITY ALERT</b>'),
            'medium'   => $this->tr($l, '⚠️ <b>تم رصد نشاط مشبوه</b>', '⚠️ <b>SUSPICIOUS ACTIVITY DETECTED</b>'),
            default    => $this->tr($l, 'ℹ️ <b>ملاحظة أمنية</b>', 'ℹ️ <b>SECURITY NOTICE</b>'),
        };

        $out = $head . "\n\n"
            . '📝 ' . $this->e((string) $a->title) . "\n\n"
            . '⚠️ ' . $this->tr($l, 'نوع التهديد', 'Threat type') . ': ' . $this->typeLabel($a->type ?? null, $l) . "\n"
            . $this->sevIcon($sev) . ' ' . $this->tr($l, 'مستوى الخطورة', 'Severity') . ': <b>' . $this->sevLabel($sev, $l) . "</b>\n"
            . '📍 ' . $this->tr($l, 'المصدر', 'Source') . ": {$ip}\n"
            . '🌐 ' . $this->tr($l, 'الدولة', 'Country') . ': ' . $this->e($country) . "\n";
        if (!empty($a->user_id)) {
            $out .= '👤 ' . $this->tr($l, 'الحساب المرتبط', 'Related account') . ': #' . (int) $a->user_id . "\n";
        }
        if (isset($meta['risk_score'])) {
            $out .= '📊 ' . $this->tr($l, 'درجة الخطر', 'Risk score') . ': ' . (int) $meta['risk_score'] . "\n";
        }
        $out .= '🕒 ' . $this->tr($l, 'الوقت', 'Time') . ': ' . $this->time($a->created_at ?? null) . "\n"
            . '🛡️ ' . $this->tr($l, 'الإجراء المتخذ', 'Action taken') . ': ' . $this->action($this->sec->actionFor($a), $l) . "\n";

        if ($this->sec->alertNeedsIntervention($a)) {
            $out .= "\n🔔 <b>" . $this->tr($l, 'هذا الحادث يحتاج إلى تدخلك — يُنصح بالتحقيق الفوري.', 'This needs your intervention — immediate investigation is recommended.') . '</b>';
        }

        return $out . "\n\nUIPE Security  #A" . (int) $a->id;
    }

    /** إشعار حظر عنوان IP (يدوي أو تلقائي). */
    public function ipBlocked(object $b, string $l): string
    {
        $ip = (string) ($b->ip_address ?? '');
        $country = str_contains($ip, '/') ? null : $this->sec->country($ip);
        $source = strtolower((string) ($b->source ?? 'manual'));
        $by = match ($source) {
            'auto', 'rate' => $this->tr($l, 'تلقائي (نظام الحماية)', 'Automatic (protection system)'),
            'import'       => $this->tr($l, 'استيراد قائمة', 'List import'),
            default        => $this->tr($l, 'يدوي (أدمن)', 'Manual (admin)'),
        };

        return $this->tr($l, '🚫 <b>تم حظر عنوان IP</b>', '🚫 <b>IP ADDRESS BLOCKED</b>') . "\n\n"
            . '📍 ' . $this->tr($l, 'العنوان', 'Address') . ': <code>' . $this->e($ip) . "</code>\n"
            . '🌐 ' . $this->tr($l, 'الدولة', 'Country') . ': ' . $this->e($country ?: $this->tr($l, 'غير متاح', 'Unknown')) . "\n"
            . '📝 ' . $this->tr($l, 'السبب', 'Reason') . ': ' . $this->e((string) ($b->reason ?: $this->tr($l, 'غير مذكور', 'Not specified'))) . "\n"
            . '⚙️ ' . $this->tr($l, 'نوع الحظر', 'Block type') . ": {$by}\n"
            . '⏳ ' . $this->tr($l, 'المدة', 'Duration') . ': ' . (!empty($b->expires_at) ? $this->tr($l, 'حتى ', 'Until ') . $this->time($b->expires_at) : $this->tr($l, 'دائم', 'Permanent')) . "\n"
            . '🕒 ' . $this->tr($l, 'الوقت', 'Time') . ': ' . $this->time($b->created_at ?? null) . "\n\n"
            . 'UIPE Security  #B' . (int) $b->id;
    }

    /** حادثة جديدة (high/critical): فيها تفاصيل + تنبيه إنها محتاجة تدخل. */
    public function incidentNew(object $i, string $l): string
    {
        $sev = SecurityBotData::level($i->severity ?? null);
        $country = $this->sec->country($i->source_ip ?? null) ?: $this->tr($l, 'غير متاح', 'Unknown');
        $ip = !empty($i->source_ip) ? '<code>' . $this->e((string) $i->source_ip) . '</code>' : $this->tr($l, 'غير معروف', 'Unknown');

        return $this->tr($l, '🧯 <b>حادثة أمنية جديدة</b>', '🧯 <b>NEW SECURITY INCIDENT</b>') . "\n\n"
            . '📝 ' . $this->e((string) $i->title) . "\n\n"
            . '🔎 ' . $this->tr($l, 'رقم الحادثة', 'Incident ID') . ': <code>' . $this->e((string) $i->reference_code) . "</code>\n"
            . '⚠️ ' . $this->tr($l, 'نوع التهديد', 'Threat type') . ': ' . $this->e(str_replace('_', ' ', (string) $i->category)) . "\n"
            . $this->sevIcon($sev) . ' ' . $this->tr($l, 'مستوى الخطورة', 'Severity') . ': <b>' . $this->sevLabel($sev, $l) . "</b>\n"
            . '📍 ' . $this->tr($l, 'المصدر', 'Source') . ": {$ip} — " . $this->e($country) . "\n"
            . '🕒 ' . $this->tr($l, 'وقت الاكتشاف', 'Detected') . ': ' . $this->time($i->detected_at ?? null) . "\n"
            . '🛡️ ' . $this->tr($l, 'الحالة', 'Status') . ': ' . $this->e((string) $i->status) . ($i->assigned_to ? '' : ' — ' . $this->tr($l, 'غير مُسندة لأحد', 'unassigned')) . "\n"
            . "\n🔔 <b>" . $this->tr($l, 'هذه الحادثة تحتاج إلى تدخلك.', 'This incident needs your intervention.') . '</b>'
            . "\n\nUIPE Security  #I" . (int) $i->id;
    }

    /** حادثة عدّت موعد الـ SLA ولسه مفتوحة. */
    public function incidentOverdue(object $i, string $l): string
    {
        $sev = SecurityBotData::level($i->severity ?? null);

        return $this->tr($l, '⏰ <b>حادثة تجاوزت موعد الحل (SLA)</b>', '⏰ <b>INCIDENT PAST ITS SLA DEADLINE</b>') . "\n\n"
            . '📝 ' . $this->e((string) $i->title) . "\n"
            . '🔎 ' . $this->tr($l, 'رقم الحادثة', 'Incident ID') . ': <code>' . $this->e((string) $i->reference_code) . "</code>\n"
            . $this->sevIcon($sev) . ' ' . $this->tr($l, 'مستوى الخطورة', 'Severity') . ': <b>' . $this->sevLabel($sev, $l) . "</b>\n"
            . '🛡️ ' . $this->tr($l, 'الحالة', 'Status') . ': ' . $this->e((string) $i->status) . "\n"
            . '🕒 ' . $this->tr($l, 'كان مفروض يتحل قبل', 'Was due by') . ': ' . $this->time($i->sla_due_at ?? null) . "\n\n"
            . '🔔 <b>' . $this->tr($l, 'تحتاج إلى تدخل فوري.', 'Immediate intervention needed.') . "</b>\n\nUIPE Security  #I" . (int) $i->id;
    }

    public function incidentResolved(object $i, string $l): string
    {
        return $this->tr($l, '✅ <b>تم حل الحادثة الأمنية</b>', '✅ <b>SECURITY INCIDENT RESOLVED</b>') . "\n\n"
            . '🔎 ' . $this->tr($l, 'رقم الحادثة', 'Incident ID') . ': <code>' . $this->e((string) $i->reference_code) . "</code>\n"
            . '⚠️ ' . $this->tr($l, 'نوع التهديد', 'Threat type') . ': ' . $this->e(str_replace('_', ' ', (string) ($i->category ?: $i->title))) . "\n"
            . '🛡️ ' . $this->tr($l, 'الحالة', 'Resolution') . ': ' . $this->e((string) $i->status) . "\n"
            . '🕒 ' . $this->tr($l, 'وقت الحل', 'Resolved at') . ': ' . $this->time($i->resolved_at ?? null) . "\n\n"
            . $this->tr($l, "الحادثة لم تعد نشطة.\nUIPE Security.", "The incident is no longer active.\nUIPE Security.");
    }

    // ───────────── ردود الأوامر ─────────────

    /** @param array<string,mixed> $s */
    public function status(array $s, string $l): string
    {
        $chain = $s['audit_chain'] ?? null;
        $chainLine = $chain === null ? $this->tr($l, 'غير متاح', 'N/A')
            : ($chain['ok'] === true ? '🟢 ' . $this->tr($l, 'سليم', 'Intact') : ($chain['ok'] === false ? '🔴 ' . $this->tr($l, 'تم رصد خلل', 'Issue detected') : '⚪ ' . $this->tr($l, 'لم يُفحص بعد', 'Not verified yet')));
        $crit = ((int) ($s['critical_incidents'] ?? 0)) + ((int) ($s['critical_alerts'] ?? 0));
        $overall = $crit > 0 ? '🔴 ' . $this->tr($l, 'يحتاج تدخل', 'Needs attention') : (((int) ($s['open_incidents'] ?? 0)) > 0 || ((int) ($s['open_alerts'] ?? 0)) > 0 ? '🟡 ' . $this->tr($l, 'توجد عناصر مفتوحة', 'Open items') : '🟢 ' . $this->tr($l, 'مستقر', 'Stable'));

        return $this->tr($l, '🛡️ <b>حالة أمان UIPE</b>', '🛡️ <b>UIPE Security Status</b>') . "\n\n"
            . $this->tr($l, 'الحالة العامة', 'Overall') . ": {$overall}\n\n"
            . '📊 <b>' . $this->tr($l, 'المؤشرات الحية', 'Live security metrics') . "</b>\n"
            . '• ' . $this->tr($l, 'تنبيهات مفتوحة', 'Open alerts') . ': ' . $this->n($s['open_alerts'], $l) . ' (' . $this->tr($l, 'حرجة', 'critical') . ': ' . $this->n($s['critical_alerts'], $l) . ")\n"
            . '• ' . $this->tr($l, 'حوادث نشطة', 'Active incidents') . ': ' . $this->n($s['open_incidents'], $l) . ' (' . $this->tr($l, 'حرجة', 'critical') . ': ' . $this->n($s['critical_incidents'], $l) . ', ' . $this->tr($l, 'عالية', 'high') . ': ' . $this->n($s['high_incidents'], $l) . ")\n"
            . '• ' . $this->tr($l, 'ثغرات مفتوحة', 'Open vulnerabilities') . ': ' . $this->n($s['open_vulns'], $l) . "\n"
            . '• ' . $this->tr($l, 'عناوين IP محظورة', 'Blocked IPs') . ': ' . $this->n($s['blocked_ips'], $l) . "\n"
            . '• ' . $this->tr($l, 'عناوين IP مشبوهة (24 ساعة)', 'Suspicious IPs (24h)') . ': ' . $this->n($s['suspicious_ips_24h'], $l) . "\n"
            . '• ' . $this->tr($l, 'محاولات دخول فاشلة (24 ساعة)', 'Failed logins (24h)') . ': ' . $this->n($s['failed_logins_24h'], $l) . "\n"
            . '• ' . $this->tr($l, 'تنبيهات آخر 24 ساعة', 'Alerts (24h)') . ': ' . $this->n($s['alerts_24h'], $l) . "\n"
            . '• ' . $this->tr($l, 'سلامة سجل التدقيق', 'Audit log integrity') . ": {$chainLine}\n\n"
            . '🕒 ' . $this->tr($l, 'آخر تحديث', 'Last Updated') . ': ' . $this->time($s['as_of']) . "\n\nPowered by UIPE Security.";
    }

    /** @param list<object> $rows */
    public function threats(array $rows, string $l): string
    {
        if (!$rows) {
            return '🟢 ' . $this->tr($l, '<b>لا توجد حوادث أمنية نشطة حاليًا.</b>', '<b>No active security incidents right now.</b>');
        }
        $out = $this->tr($l, "🚨 <b>التهديدات النشطة</b> (" . count($rows) . ")\n", "🚨 <b>Active threats</b> (" . count($rows) . ")\n");
        foreach ($rows as $r) {
            $out .= "\n" . $this->sevIcon($r->severity) . ' <b>' . $this->e((string) $r->title) . "</b>\n"
                . '   ' . $this->e((string) $r->reference_code) . ' • ' . $this->sevLabel($r->severity, $l) . ' • ' . $this->e((string) $r->status)
                . ($r->source_ip ? ' • <code>' . $this->e($r->source_ip) . '</code>' : '') . "\n"
                . '   🕒 ' . $this->time($r->detected_at);
        }

        return $out;
    }

    /** @param list<object>|null $rows */
    public function alertsList(?array $rows, string $l): string
    {
        if ($rows === null) {
            return $this->tr($l, '⚠️ تعذّر قراءة التنبيهات حاليًا.', '⚠️ Could not read alerts right now.');
        }
        if (!$rows) {
            return '🟢 ' . $this->tr($l, 'لا توجد تنبيهات حديثة.', 'No recent alerts.');
        }
        $out = $this->tr($l, "🔔 <b>آخر تنبيهات الأمان</b>\n", "🔔 <b>Recent security alerts</b>\n");
        foreach ($rows as $r) {
            $out .= "\n" . $this->sevIcon($r->severity) . ' <b>' . $this->e((string) $r->title) . "</b>\n"
                . '   ' . $this->typeLabel($r->type, $l) . ' • ' . $this->sevLabel($r->severity, $l) . ' • ' . $this->e((string) $r->status)
                . ($r->source_ip ? ' • <code>' . $this->e($r->source_ip) . '</code>' : '') . "\n   🕒 " . $this->time($r->created_at);
        }

        return $out;
    }

    /** @param list<object>|null $rows */
    public function blockedList(?array $rows, string $l): string
    {
        if ($rows === null) {
            return $this->tr($l, '⚠️ تعذّر قراءة قائمة الحظر حاليًا.', '⚠️ Could not read the block list right now.');
        }
        if (!$rows) {
            return '🟢 ' . $this->tr($l, 'لا توجد عناوين IP محظورة.', 'No blocked IP addresses.');
        }
        $out = $this->tr($l, "🚫 <b>آخر عناوين IP المحظورة</b>\n", "🚫 <b>Recently blocked IP addresses</b>\n");
        foreach ($rows as $r) {
            $auto = in_array(strtolower((string) ($r->source ?? 'manual')), ['auto', 'rate'], true);
            $out .= "\n• <code>" . $this->e((string) $r->ip_address) . '</code> — ' . $this->e((string) ($r->reason ?: $this->tr($l, 'بدون سبب', 'no reason')))
                . "\n   " . ($auto ? $this->tr($l, 'تلقائي', 'auto') : $this->tr($l, 'يدوي', 'manual')) . ' • 🕒 ' . $this->time($r->created_at ?? null)
                . (!empty($r->expires_at) ? ' • ⏳ ' . $this->time($r->expires_at) : '');
        }

        return $out;
    }

    /** @param array<string,mixed> $i */
    public function ipInfo(array $i, string $l): string
    {
        if (!$i['valid']) {
            return $this->tr($l, '❌ هذا ليس عنوان IP صالحًا. مثال: <code>203.0.113.7</code>', '❌ That is not a valid IP address. Example: <code>203.0.113.7</code>');
        }
        $g = $i['geo'] ?? [];
        $label = ['clean' => ['🟢', 'نظيف (لا يوجد سجل لدينا)', 'Clean (no record on our side)'], 'low' => ['🟡', 'منخفض', 'Low'], 'medium' => ['🟠', 'متوسط', 'Medium'], 'high' => ['🔴', 'عالي', 'High']][$i['risk_label']];
        $out = '🔎 <b>' . $this->tr($l, 'فحص IP', 'IP check') . '</b>: <code>' . $this->e($i['ip']) . "</code>\n\n";
        if (!$i['public']) {
            $out .= '🏠 ' . $this->tr($l, 'عنوان خاص/محجوز (شبكة داخلية).', 'Private/reserved address (internal network).') . "\n";
        } elseif ($g && ($g['status'] ?? '') === 'ok') {
            $out .= '🌐 ' . $this->tr($l, 'الدولة', 'Country') . ': ' . $this->e((string) ($g['name'] ?? '')) . ($g['city'] ?? null ? ' — ' . $this->e((string) $g['city']) : '') . "\n";
            if (!empty($g['isp'])) {
                $out .= '🏢 ISP: ' . $this->e((string) $g['isp']) . "\n";
            }
            $flags = array_filter([!empty($g['proxy']) ? 'Proxy/VPN' : null, !empty($g['hosting']) ? 'Hosting/Datacenter' : null]);
            if ($flags) {
                $out .= '⚠️ ' . implode(' • ', $flags) . "\n";
            }
        } else {
            $out .= '🌐 ' . $this->tr($l, 'الموقع: غير متاح', 'Location: unavailable') . "\n";
        }
        $out .= "\n";
        $out .= '🚫 ' . $this->tr($l, 'محظور', 'Blocked') . ': ' . ($i['blocked'] ? '<b>' . $this->tr($l, 'نعم', 'Yes') . '</b>' . ($i['blocked']->reason ? ' — ' . $this->e((string) $i['blocked']->reason) : '') : $this->tr($l, 'لا', 'No')) . "\n";
        $out .= '🔔 ' . $this->tr($l, 'تنبيهات (30 يوم)', 'Alerts (30d)') . ': ' . $this->n($i['alerts_30d'], $l);
        if (!empty($i['alerts_by_type'])) {
            $parts = [];
            foreach ($i['alerts_by_type'] as $t => $c) {
                $parts[] = $this->e(str_replace('_', ' ', (string) $t)) . " ×{$c}";
            }
            $out .= ' (' . implode(', ', $parts) . ')';
        }
        $out .= "\n🚨 " . $this->tr($l, 'حوادث مرتبطة', 'Related incidents') . ': ' . $this->n($i['incidents'], $l) . "\n";
        if ($i['last_seen']) {
            $out .= '🕒 ' . $this->tr($l, 'آخر ظهور', 'Last seen') . ': ' . $this->time($i['last_seen']) . "\n";
        }
        $out .= "\n{$label[0]} <b>" . $this->tr($l, 'تقييم الخطورة', 'Risk') . ':</b> ' . $this->tr($l, $label[1], $label[2]) . " ({$i['risk_score']}/100)\n";
        $out .= '<i>' . $this->tr($l, 'التقييم مبني على سجلات UIPE الداخلية + بيانات الموقع الجغرافي، وليس على قاعدة سمعة خارجية.', 'Score is based on UIPE internal records + geo data, not an external reputation feed.') . '</i>';

        return $out;
    }

    /** @param array<string,mixed> $r */
    public function reports(array $r, string $l): string
    {
        $out = $this->tr($l, "📑 <b>تقارير المراقبة الأمنية</b>\n\n", "📑 <b>Security monitoring reports</b>\n\n")
            . '• ' . $this->tr($l, 'حوادث مفتوحة', 'Open incidents') . ': ' . $this->n($r['open_incidents'], $l) . "\n"
            . '• ' . $this->tr($l, 'حوادث اتحلّت (30 يوم)', 'Resolved (30d)') . ': ' . $this->n($r['resolved_30d'], $l) . "\n\n";
        if ($r['files']) {
            $out .= '<b>' . $this->tr($l, 'آخر التقارير المرفوعة', 'Latest uploaded reports') . ":</b>\n";
            foreach ($r['files'] as $f) {
                $out .= '📄 ' . $this->e((string) $f->title) . ' (' . strtoupper($this->e((string) $f->file_extension)) . ') — ' . $this->time($f->created_at) . "\n";
            }
        } else {
            $out .= $this->tr($l, 'لا توجد تقارير مرفوعة.', 'No uploaded reports.') . "\n";
        }
        $out .= "\n" . $this->tr($l, 'التقارير الكاملة من بورتال الأمان: ', 'Full reports in the Security Portal: ') . $this->e((string) config('bot.site_url')) . '/security/reports';

        return $out;
    }

    /** @param list<object>|null $rows */
    public function activity(?array $rows, string $l): string
    {
        if (!$rows) {
            return $this->tr($l, '⚠️ لا يوجد نشاط متاح حاليًا.', '⚠️ No activity available right now.');
        }
        $out = $this->tr($l, "🧾 <b>آخر النشاطات (سجل التدقيق)</b>\n", "🧾 <b>Recent activity (audit log)</b>\n");
        foreach ($rows as $r) {
            $out .= "\n• <code>" . $this->e((string) $r->action) . '</code>' . ($r->ip_address ? ' — ' . $this->e((string) $r->ip_address) : '') . "\n   🕒 " . $this->time($r->created_at);
        }

        return $out;
    }

    /** @param array<string,mixed> $p */
    public function protection(array $p, string $l): string
    {
        $chain = $p['audit_chain'] ?? null;
        $chainLine = $chain === null ? $this->tr($l, 'غير متاح', 'N/A') : ($chain['ok'] === true ? '🟢 ' . $this->tr($l, 'سليم', 'Intact') : ($chain['ok'] === false ? '🔴 ' . $this->tr($l, 'خلل', 'Issue') : '⚪ ' . $this->tr($l, 'لم يُفحص', 'Not verified')));

        return $this->tr($l, "🛡️ <b>حالة الحماية</b>\n\n", "🛡️ <b>Protection status</b>\n\n")
            . '• ' . $this->tr($l, 'عناوين IP محظورة حاليًا', 'Currently blocked IPs') . ': ' . $this->n($p['blocked_ips'], $l) . "\n"
            . '• ' . $this->tr($l, 'اتحظر آخر 24 ساعة', 'Blocked in last 24h') . ': ' . $this->n($p['blocked_24h'], $l) . "\n"
            . '• ' . $this->tr($l, 'سلامة سجل التدقيق', 'Audit log integrity') . ": {$chainLine}\n"
            . '• ' . $this->tr($l, 'ثغرات مفتوحة', 'Open vulnerabilities') . ': ' . $this->n($p['open_vulns'], $l) . ' (' . $this->tr($l, 'حرجة', 'critical') . ': ' . $this->n($p['critical_vulns'], $l) . ")\n\n"
            . '🕒 ' . $this->time();
    }

    /** @param array<string,mixed> $d نتيجة SecurityBotData::periodSummary() */
    public function periodSummary(array $d, string $l): string
    {
        $days = (int) ($d['days'] ?? 1);
        $head = $days <= 1
            ? $this->tr($l, "📅 <b>الملخص الأمني اليومي</b>\n<i>آخر 24 ساعة</i>\n\n", "📅 <b>Daily security summary</b>\n<i>Last 24 hours</i>\n\n")
            : $this->tr($l, "📅 <b>التقرير الأمني الدوري</b>\n<i>آخر {$days} أيام</i>\n\n", "📅 <b>Security report</b>\n<i>Last {$days} days</i>\n\n");

        $out = $head
            . '🔔 ' . $this->tr($l, 'التنبيهات', 'Alerts') . ': <b>' . $this->n($d['alerts_total'], $l) . "</b>\n"
            . '   🔴 ' . $this->tr($l, 'حرج', 'Critical') . ' ' . $this->n($d['alerts_critical'], $l)
            . ' • 🟠 ' . $this->tr($l, 'مرتفع', 'High') . ' ' . $this->n($d['alerts_high'], $l)
            . ' • 🟡 ' . $this->tr($l, 'متوسط', 'Medium') . ' ' . $this->n($d['alerts_medium'], $l)
            . ' • 🔵 ' . $this->tr($l, 'منخفض', 'Low') . ' ' . $this->n($d['alerts_low'], $l) . "\n";

        if (!empty($d['top_types'])) {
            $parts = [];
            foreach ($d['top_types'] as $t => $c) {
                $parts[] = $this->typeLabel((string) $t, $l) . " ×{$c}";
            }
            $out .= '⚠️ ' . $this->tr($l, 'أكتر التهديدات', 'Top threats') . ': ' . implode(' • ', $parts) . "\n";
        }
        if (!empty($d['top_sources'])) {
            $parts = [];
            foreach ($d['top_sources'] as $ip => $c) {
                $parts[] = '<code>' . $this->e((string) $ip) . "</code> ×{$c}";
            }
            $out .= '📍 ' . $this->tr($l, 'أكتر مصادر الهجمات', 'Top attack sources') . ': ' . implode(' • ', $parts) . "\n";
        }

        return $out . "\n"
            . '🚨 ' . $this->tr($l, 'حوادث جديدة', 'New incidents') . ': ' . $this->n($d['incidents_new'], $l) . ' • ' . $this->tr($l, 'اتحلّت', 'resolved') . ': ' . $this->n($d['incidents_resolved'], $l) . ' • ' . $this->tr($l, 'مفتوحة الآن', 'open now') . ': ' . $this->n($d['incidents_open'], $l) . "\n"
            . '🚫 ' . $this->tr($l, 'عناوين IP اتحظرت', 'IPs blocked') . ': ' . $this->n($d['blocked_new'], $l) . "\n"
            . '🔑 ' . $this->tr($l, 'محاولات دخول فاشلة', 'Failed logins') . ': ' . $this->n($d['failed_logins'], $l) . "\n"
            . '🐞 ' . $this->tr($l, 'ثغرات مفتوحة', 'Open vulnerabilities') . ': ' . $this->n($d['vulns_open'], $l) . "\n"
            . '🧾 ' . $this->tr($l, 'سلامة سجل التدقيق', 'Audit log integrity') . ': ' . ($d['audit_chain'] === null ? $this->tr($l, 'غير متاح', 'N/A') : ($d['audit_chain']['ok'] === true ? '🟢' : ($d['audit_chain']['ok'] === false ? '🔴' : '⚪'))) . "\n\n"
            . '🕒 ' . $this->time() . "\nUIPE Security.";
    }
}
