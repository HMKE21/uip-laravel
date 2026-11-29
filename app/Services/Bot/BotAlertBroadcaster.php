<?php

namespace App\Services\Bot;

use App\Models\BotSession;
use App\Services\SecurityHealthService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * الإرسال التلقائي لقناة UIPE Security Alerts Bot — من بيانات نظام الحماية في الـ Backend لكل أدمن أمان مربوط (+ TELEGRAM_ADMIN_CHAT_IDS):
 *  - التنبيهات الأمنية الجديدة (security_alerts) بحد أدنى خطورة (TELEGRAM_PUSH_MIN_SEVERITY) — من غير تنبيهات صحة السيرفر health_*.
 *  - حظر عناوين IP الجديدة (blocked_ips).
 *  - الحوادث الجديدة (security_incidents) المرتفعة/الحرجة اللي محتاجة تدخل + حوادث عدّت موعد الـ SLA.
 *  - إشعار "تم حل الحادثة".
 *  - الملخص اليومي والتقرير الأسبوعي.
 * منع التكرار الذكي: نفس (النوع + الـ IP + الخطورة) مايتبعتش تاني خلال TELEGRAM_PUSH_DEDUPE_MIN دقيقة.
 * أول تشغيل بيبدأ من آخر id موجود (من غير ما يغرق الشات بأحداث قديمة).
 * قبل كل إرسال بنتأكد إن الحساب المربوط لسه فعّال وعنده دور أمان (لو اتسحبت صلاحيته بيتوقف عنه الإرسال فورًا).
 */
class BotAlertBroadcaster
{
    public function __construct(private TelegramApi $api, private BotAlertFormatter $fmt, private SecurityBotData $sec)
    {
    }

    private function state(string $k): ?string
    {
        $v = DB::table('bot_state')->where('k', $k)->value('v');

        return $v === null ? null : (string) $v;
    }

    private function setState(string $k, string $v): void
    {
        DB::table('bot_state')->updateOrInsert(['k' => $k], ['v' => $v, 'updated_at' => now()]);
    }

    /** @return list<array{chat:string,lang:string}> */
    public function recipients(): array
    {
        $out = [];
        foreach (BotSession::where('channel', 'telegram')->where('is_security_admin', true)->where('push_enabled', true)->get() as $s) {
            // الصلاحية لسه سارية؟ (حساب فعّال + دور أمان). غير كده نوقف الإرسال ونشيل علامة الأدمن.
            if (!$s->user_id || !TelegramBotService::securityRole((int) $s->user_id)) {
                $s->forceFill(['is_security_admin' => false])->save();

                continue;
            }
            $out[(string) $s->external_id] = ['chat' => (string) $s->external_id, 'lang' => $s->language ?: 'en'];
        }
        foreach ((array) config('bot.telegram.admin_chat_ids', []) as $id) {
            $out[(string) $id] ??= ['chat' => (string) $id, 'lang' => 'en'];
        }

        return array_values($out);
    }

    /** @return array{alerts:int,blocks:int,incidents:int,overdue:int,resolved:int,sent:int} */
    public function pushNew(): array
    {
        $stats = ['alerts' => 0, 'blocks' => 0, 'incidents' => 0, 'overdue' => 0, 'resolved' => 0, 'sent' => 0];
        if (!$this->api->configured()) {
            return $stats;
        }
        $recipients = $this->recipients();

        foreach (['pushAlerts', 'pushBlocks', 'pushIncidents', 'pushOverdue', 'pushResolved'] as $step) {
            try {
                $this->{$step}($recipients, $stats);
            } catch (\Throwable $e) {
                // خطوة بتفشل (جدول/عمود مش موجود مثلًا) مبتوقفش باقي الإشعارات.
                Log::warning('bot push step failed', ['step' => $step, 'e' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        return $stats;
    }

    /** نقطة بداية آمنة: أول مرة بنبدأ من آخر id موجود بدل ما نبعت التاريخ كله. */
    private function cursor(string $key, string $table): int
    {
        $last = $this->state($key);
        if ($last === null) {
            $last = (string) (int) DB::table($table)->max('id');
            $this->setState($key, $last);
        }

        return (int) $last;
    }

    /** @param list<array{chat:string,lang:string}> $recipients @param array<string,int> $stats */
    private function pushAlerts(array $recipients, array &$stats): void
    {
        $last = $this->cursor('push_last_alert_id', 'security_alerts');
        $min = SecurityBotData::rank((string) config('bot.telegram.push_min_severity', 'medium'));
        $withHealth = (bool) config('bot.telegram.push_include_health', false);
        $rows = DB::table('security_alerts')->where('id', '>', $last)->orderBy('id')->limit(30)->get();
        $maxId = $last;
        foreach ($rows as $a) {
            $maxId = max($maxId, (int) $a->id);
            if (SecurityBotData::rank($a->severity) < $min) {
                continue;
            }
            if (!$withHealth && str_starts_with((string) $a->type, SecurityHealthService::ALERT_PREFIX)) {
                continue; // صحة السيرفر مش تنبيه أمني
            }
            $dk = 'uipe_bot:push_dedupe:' . md5($a->type . '|' . $a->source_ip . '|' . $a->severity);
            if (!Cache::add($dk, 1, now()->addMinutes(max(1, (int) config('bot.telegram.push_dedupe_minutes', 10))))) {
                continue; // اتبعت قبل كده من قريب
            }
            $stats['alerts']++;
            if ($recipients) {
                $stats['sent'] += $this->sendAll($recipients, fn (string $l) => $this->fmt->alert($a, $l), fn (string $l) => $this->fmt->portalButton('/security/alerts', $l));
            }
        }
        if ($maxId > $last) {
            $this->setState('push_last_alert_id', (string) $maxId);
        }
    }

    /** @param list<array{chat:string,lang:string}> $recipients @param array<string,int> $stats */
    private function pushBlocks(array $recipients, array &$stats): void
    {
        if (!config('bot.telegram.push_ip_blocks', true)) {
            return;
        }
        $last = $this->cursor('push_last_block_id', 'blocked_ips');
        $rows = DB::table('blocked_ips')->where('id', '>', $last)->orderBy('id')->limit(20)->get();
        $maxId = $last;
        foreach ($rows as $b) {
            $maxId = max($maxId, (int) $b->id);
            $stats['blocks']++;
            if ($recipients) {
                $stats['sent'] += $this->sendAll($recipients, fn (string $l) => $this->fmt->ipBlocked($b, $l), fn (string $l) => $this->fmt->portalButton('/security/network-control', $l));
            }
        }
        if ($maxId > $last) {
            $this->setState('push_last_block_id', (string) $maxId);
        }
    }

    /** حوادث جديدة بخطورة كفاية (TELEGRAM_PUSH_INCIDENT_MIN_SEVERITY، الافتراضي high) — محتاجة تدخل. */
    private function pushIncidents(array $recipients, array &$stats): void
    {
        $last = $this->cursor('push_last_incident_id', 'security_incidents');
        $min = SecurityBotData::rank((string) config('bot.telegram.push_incident_min_severity', 'high'));
        $rows = DB::table('security_incidents')->where('id', '>', $last)->orderBy('id')->limit(20)->get();
        $maxId = $last;
        foreach ($rows as $i) {
            $maxId = max($maxId, (int) $i->id);
            if (SecurityBotData::rank($i->severity) < $min || in_array((string) $i->status, ['resolved', 'closed'], true)) {
                continue;
            }
            $stats['incidents']++;
            if ($recipients) {
                $stats['sent'] += $this->sendAll($recipients, fn (string $l) => $this->fmt->incidentNew($i, $l), fn (string $l) => $this->fmt->portalButton('/security/incidents', $l));
            }
        }
        if ($maxId > $last) {
            $this->setState('push_last_incident_id', (string) $maxId);
        }
    }

    /** حوادث مرتفعة/حرجة عدّت موعد الـ SLA في آخر 24 ساعة ولسه مفتوحة: تنبيه واحد لكل حادثة (كل 12 ساعة بحد أقصى). */
    private function pushOverdue(array $recipients, array &$stats): void
    {
        if (!$recipients) {
            return;
        }
        $rows = DB::table('security_incidents')->whereNotIn('status', ['resolved', 'closed'])->whereIn('severity', ['high', 'critical'])
            ->whereNotNull('sla_due_at')->where('sla_due_at', '<=', now())->where('sla_due_at', '>=', now()->subDay())
            ->orderBy('sla_due_at')->limit(10)->get();
        foreach ($rows as $i) {
            if (!Cache::add('uipe_bot:push_sla:' . $i->id, 1, now()->addHours(12))) {
                continue;
            }
            $stats['overdue']++;
            $stats['sent'] += $this->sendAll($recipients, fn (string $l) => $this->fmt->incidentOverdue($i, $l), fn (string $l) => $this->fmt->portalButton('/security/incidents', $l));
        }
    }

    private function pushResolved(array $recipients, array &$stats): void
    {
        if (!config('bot.telegram.push_incident_resolved', true)) {
            return;
        }
        $since = $this->state('push_last_resolved_at');
        if ($since === null) {
            $this->setState('push_last_resolved_at', now()->toDateTimeString());

            return;
        }
        $inc = DB::table('security_incidents')->whereIn('status', ['resolved', 'closed'])->where('resolved_at', '>', $since)->orderBy('resolved_at')->limit(20)->get();
        $latest = $since;
        foreach ($inc as $i) {
            $latest = max($latest, (string) $i->resolved_at);
            $stats['resolved']++;
            if ($recipients) {
                $stats['sent'] += $this->sendAll($recipients, fn (string $l) => $this->fmt->incidentResolved($i, $l));
            }
        }
        if ($latest !== $since) {
            $this->setState('push_last_resolved_at', $latest);
        }
    }

    /** ملخص دوري: 1 = يومي، 7 = أسبوعي. */
    public function sendPeriodicSummary(int $days = 1): int
    {
        if (!$this->api->configured()) {
            return 0;
        }
        $d = $this->sec->periodSummary($days);

        return $this->sendAll($this->recipients(), fn (string $l) => $this->fmt->periodSummary($d, $l), fn (string $l) => $this->fmt->portalButton('/security/dashboard', $l));
    }

    public function sendDailySummary(): int
    {
        return $this->sendPeriodicSummary(1);
    }

    /**
     * @param list<array{chat:string,lang:string}> $recipients
     * @param (callable(string):?array<string,mixed>)|null $keyboard
     */
    private function sendAll(array $recipients, callable $render, ?callable $keyboard = null): int
    {
        $n = 0;
        $cache = [];
        foreach ($recipients as $r) {
            $cache[$r['lang']] ??= [$render($r['lang']), $keyboard ? $keyboard($r['lang']) : null];
            if ($this->api->send($r['chat'], $cache[$r['lang']][0], $cache[$r['lang']][1])) {
                $n++;
            }
        }

        return $n;
    }
}
