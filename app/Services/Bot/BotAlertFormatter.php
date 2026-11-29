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
        return match (strtolower((string) $s)) {'critical' => '🔴', 'high' => '🟠', 'medium', 'warning' => '🟡', default => '🔵'};
    }

    private function action(string $key, string $l): string
    {
        return match ($key) {
            'ip_blocked'      => $this->tr($l, 'تم حظر عنوان الـ IP', 'Source IP is blocked'),
            'acknowledged'    => $this->tr($l, 'تم استلام التنبيه (قيد المراجعة)', 'Alert acknowledged (under review)'),
            'resolved'        => $this->tr($l, 'تم الحل', 'Resolved'),
            'escalated'       => $this->tr($l, 'تم التصعيد', 'Escalated'),
            default           => $this->tr($l, 'في انتظار المراجعة', 'Awaiting review'),
        };
    }

    // ───────────── تنبيهات تلقائية ─────────────

    public function alert(object $a, string $l): string
    {
        $country = $this->sec->country($a->source_ip ?? null);
        $ip = $a->source_ip ? '<code>' . $this->e($a->source_ip) . '</code>' : $this->tr($l, 'غير معروف', 'Unknown');
        $country = $country ?: $this->tr($l, 'غير متاح', 'Unknown');
        $type = $this->e(str_replace('_', ' ', (string) $a->type));
        $act = $this->action($this->sec->actionFor($a), $l);
        $meta = is_string($a->meta ?? null) ? (json_decode($a->meta, true) ?: []) : (array) ($a->meta ?? []);
        $sev = strtolower((string) $a->severity);

        if (in_array($sev, ['critical', 'high'], true)) {
            $head = $sev === 'critical'
                ? $this->tr($l, '🚨 <b>تنبيه أمني حرج</b>', '🚨 <b>CRITICAL SECURITY ALERT</b>')
                : $this->tr($l, '🚨 <b>تنبيه أمني عالي الخطورة</b>', '🚨 <b>HIGH-RISK SECURITY ALERT</b>');
            $intro = $sev === 'critical' ? $this->tr($l, 'تم اكتشاف تهديد عالي الخطورة.', 'A high-risk security threat has been detected.') : $this->tr($l, 'تم اكتشاف نشاط أمني عالي الخطورة.', 'A high-severity security event has been detected.');

            return "{$head}\n\n{$intro}\n\n"
                . '📍 ' . $this->tr($l, 'عنوان المصدر', 'Source IP') . ": {$ip}\n"
                . '🌐 ' . $this->tr($l, 'الدولة', 'Country') . ': ' . $this->e($country) . "\n"
                . '⚠️ ' . $this->tr($l, 'نوع التهديد', 'Threat Type') . ": {$type}\n"
                . '📝 ' . $this->e((string) $a->title) . "\n"
                . $this->sevIcon($sev) . ' ' . $this->tr($l, 'مستوى الخطورة', 'Risk Level') . ': <b>' . strtoupper($sev) . "</b>\n"
                . '🕒 ' . $this->tr($l, 'الوقت', 'Time') . ': ' . $this->time($a->created_at ?? null) . "\n\n"
                . '🛡️ ' . $this->tr($l, 'الإجراء', 'Action Taken') . ": {$act}\n\n"
                . $this->tr($l, "UIPE Security بتتابع الحادثة دي.\n<b>يُنصح بالتحقيق الفوري.</b>", "UIPE Security is monitoring this incident.\n<b>Immediate investigation is recommended.</b>")
                . '  #' . (int) $a->id;
        }

        $score = isset($meta['risk_score']) ? (string) (int) $meta['risk_score'] : null;

        return $this->tr($l, '⚠️ <b>تم رصد نشاط مشبوه</b>', '⚠️ <b>SUSPICIOUS ACTIVITY DETECTED</b>') . "\n\n"
            . $this->tr($l, 'تم رصد نشاط غير معتاد.', 'Unusual activity has been identified.') . "\n\n"
            . '📍 ' . $this->tr($l, 'عنوان المصدر', 'Source IP') . ": {$ip}\n"
            . '🌐 ' . $this->tr($l, 'الدولة', 'Country') . ': ' . $this->e($country) . "\n"
            . '🔎 ' . $this->tr($l, 'النشاط', 'Activity') . ": {$type} — " . $this->e((string) $a->title) . "\n"
            . ($score !== null ? '⚠️ ' . $this->tr($l, 'درجة الخطورة', 'Risk Score') . ": {$score}\n" : '⚠️ ' . $this->tr($l, 'الخطورة', 'Severity') . ': ' . strtoupper($sev) . "\n")
            . '🕒 ' . $this->tr($l, 'الوقت', 'Time') . ': ' . $this->time($a->created_at ?? null) . "\n\n"
            . $this->tr($l, 'الإجراء', 'Action') . ": {$act}\n\nUIPE Security Monitoring System.  #" . (int) $a->id;
    }

    public function incidentResolved(object $i, string $l): string
    {
        return $this->tr($l, '✅ <b>تم حل الحادثة الأمنية</b>', '✅ <b>SECURITY INCIDENT RESOLVED</b>') . "\n\n"
            . $this->tr($l, 'تم حل حادثة أمنية اتكشفت قبل كده.', 'A previously detected security incident has been resolved.') . "\n\n"
            . '🔎 ' . $this->tr($l, 'رقم الحادثة', 'Incident ID') . ': <code>' . $this->e((string) $i->reference_code) . "</code>\n"
            . '⚠️ ' . $this->tr($l, 'نوع التهديد', 'Threat Type') . ': ' . $this->e((string) ($i->category ?: $i->title)) . "\n"
            . '🛡️ ' . $this->tr($l, 'الحالة', 'Resolution') . ': ' . $this->e((string) $i->status) . "\n"
            . '🕒 ' . $this->tr($l, 'وقت الحل', 'Resolved At') . ': ' . $this->time($i->resolved_at ?? null) . "\n\n"
            . $this->tr($l, "الحادثة لم تعد نشطة.\nUIPE Security Center.", "The incident is no longer active.\nUIPE Security Center.");
    }

    // ───────────── ردود الأوامر ─────────────

    /** @param array<string,mixed> $s */
    public function status(array $s, string $l): string
    {
        $chain = $s['audit_chain'] ?? null;
        $chainLine = $chain === null ? $this->tr($l, 'غير متاح', 'N/A')
            : ($chain['ok'] === true ? '🟢 ' . $this->tr($l, 'سليم', 'Intact') : ($chain['ok'] === false ? '🔴 ' . $this->tr($l, 'تم رصد خلل', 'Issue detected') : '⚪ ' . $this->tr($l, 'لم يُفحص بعد', 'Not verified yet')));
        $crit = ((int) ($s['critical_incidents'] ?? 0)) + ((int) ($s['critical_alerts'] ?? 0));
        $overall = $crit > 0 ? '🔴 ' . $this->tr($l, 'يحتاج تدخل', 'Needs attention') : (((int) ($s['open_incidents'] ?? 0)) > 0 || ((int) ($s['open_alerts'] ?? 0)) > 0 ? '🟡 ' . $this->tr($l, 'فيه عناصر مفتوحة', 'Open items') : '🟢 ' . $this->tr($l, 'مستقر', 'Stable'));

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
            return '🟢 ' . $this->tr($l, '<b>مفيش حوادث أمنية نشطة دلوقتي.</b>', '<b>No active security incidents right now.</b>');
        }
        $out = $this->tr($l, "🚨 <b>التهديدات النشطة</b> (" . count($rows) . ")\n", "🚨 <b>Active threats</b> (" . count($rows) . ")\n");
        foreach ($rows as $r) {
            $out .= "\n" . $this->sevIcon($r->severity) . ' <b>' . $this->e((string) $r->title) . "</b>\n"
                . '   ' . $this->e((string) $r->reference_code) . ' • ' . strtoupper((string) $r->severity) . ' • ' . $this->e((string) $r->status)
                . ($r->source_ip ? ' • <code>' . $this->e($r->source_ip) . '</code>' : '') . "\n"
                . '   🕒 ' . $this->time($r->detected_at);
        }

        return $out;
    }

    /** @param list<object>|null $rows */
    public function alertsList(?array $rows, string $l): string
    {
        if ($rows === null) {
            return $this->tr($l, '⚠️ تعذّر قراءة التنبيهات دلوقتي.', '⚠️ Could not read alerts right now.');
        }
        if (!$rows) {
            return '🟢 ' . $this->tr($l, 'مفيش تنبيهات حديثة.', 'No recent alerts.');
        }
        $out = $this->tr($l, "🔔 <b>آخر تنبيهات الأمان</b>\n", "🔔 <b>Recent security alerts</b>\n");
        foreach ($rows as $r) {
            $out .= "\n" . $this->sevIcon($r->severity) . ' <b>' . $this->e((string) $r->title) . "</b>\n"
                . '   ' . $this->e(str_replace('_', ' ', (string) $r->type)) . ' • ' . $this->e((string) $r->status)
                . ($r->source_ip ? ' • <code>' . $this->e($r->source_ip) . '</code>' : '') . "\n   🕒 " . $this->time($r->created_at);
        }

        return $out;
    }

    /** @param array<string,mixed> $i */
    public function ipInfo(array $i, string $l): string
    {
        if (!$i['valid']) {
            return $this->tr($l, '❌ ده مش عنوان IP صالح. مثال: <code>203.0.113.7</code>', '❌ That is not a valid IP address. Example: <code>203.0.113.7</code>');
        }
        $g = $i['geo'] ?? [];
        $label = ['clean' => ['🟢', 'نظيف (مفيش سجل عندنا)', 'Clean (no record on our side)'], 'low' => ['🟡', 'منخفض', 'Low'], 'medium' => ['🟠', 'متوسط', 'Medium'], 'high' => ['🔴', 'عالي', 'High']][$i['risk_label']];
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
        $out .= '<i>' . $this->tr($l, 'التقييم مبني على سجلات UIPE الداخلية + بيانات الموقع الجغرافي، مش قاعدة سمعة خارجية.', 'Score is based on UIPE internal records + geo data, not an external reputation feed.') . '</i>';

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
            $out .= $this->tr($l, 'مفيش تقارير مرفوعة.', 'No uploaded reports.') . "\n";
        }
        $out .= "\n" . $this->tr($l, 'التقارير الكاملة من بورتال الأمان: ', 'Full reports in the Security Portal: ') . $this->e((string) config('bot.site_url')) . '/security/reports';

        return $out;
    }

    /** @param list<object>|null $rows */
    public function activity(?array $rows, string $l): string
    {
        if (!$rows) {
            return $this->tr($l, '⚠️ مفيش نشاط متاح دلوقتي.', '⚠️ No activity available right now.');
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

    /** @param array<string,mixed> $d */
    public function dailySummary(array $d, string $l): string
    {
        return $this->tr($l, "📅 <b>الملخص الأمني اليومي</b>\n<i>آخر 24 ساعة</i>\n\n", "📅 <b>Daily security summary</b>\n<i>Last 24 hours</i>\n\n")
            . '🔔 ' . $this->tr($l, 'تنبيهات', 'Alerts') . ': ' . $this->n($d['alerts_total'], $l) . ' (' . $this->tr($l, 'حرجة', 'critical') . ' ' . $this->n($d['alerts_critical'], $l) . ' • ' . $this->tr($l, 'عالية', 'high') . ' ' . $this->n($d['alerts_high'], $l) . ")\n"
            . '🚨 ' . $this->tr($l, 'حوادث جديدة', 'New incidents') . ': ' . $this->n($d['incidents_new'], $l) . ' • ' . $this->tr($l, 'اتحلّت', 'resolved') . ': ' . $this->n($d['incidents_resolved'], $l) . ' • ' . $this->tr($l, 'مفتوحة الآن', 'open now') . ': ' . $this->n($d['incidents_open'], $l) . "\n"
            . '🚫 ' . $this->tr($l, 'عناوين IP اتحظرت', 'IPs blocked') . ': ' . $this->n($d['blocked_new'], $l) . "\n"
            . '🔑 ' . $this->tr($l, 'محاولات دخول فاشلة', 'Failed logins') . ': ' . $this->n($d['failed_logins'], $l) . "\n"
            . '🐞 ' . $this->tr($l, 'ثغرات مفتوحة', 'Open vulnerabilities') . ': ' . $this->n($d['vulns_open'], $l) . "\n"
            . '🧾 ' . $this->tr($l, 'سلامة سجل التدقيق', 'Audit log integrity') . ': ' . ($d['audit_chain'] === null ? $this->tr($l, 'غير متاح', 'N/A') : ($d['audit_chain']['ok'] === true ? '🟢' : ($d['audit_chain']['ok'] === false ? '🔴' : '⚪'))) . "\n\n"
            . '🕒 ' . $this->time() . "\nUIPE Security Center.";
    }
}
