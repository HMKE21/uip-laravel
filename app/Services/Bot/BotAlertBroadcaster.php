<?php

namespace App\Services\Bot;

use App\Models\BotSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * إرسال التنبيهات الأمنية التلقائية على Telegram لكل أدمن مربوط (+ chat ids في TELEGRAM_ADMIN_CHAT_IDS).
 * - التنبيهات الجديدة (security_alerts) بحد أدنى خطورة (TELEGRAM_PUSH_MIN_SEVERITY).
 * - منع التكرار الذكي: نفس (النوع + الـ IP + الخطورة) مايتبعتش تاني خلال TELEGRAM_PUSH_DEDUPE_MIN دقيقة.
 * - إشعار "تم حل الحادثة" لما حادثة تتقفل.
 * - ملخص يومي.
 * أول تشغيل بيبدأ من آخر id موجود (من غير ما يغرق الشات بتنبيهات قديمة).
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
            $out[(string) $s->external_id] = ['chat' => (string) $s->external_id, 'lang' => $s->language ?: 'en'];
        }
        foreach ((array) config('bot.telegram.admin_chat_ids', []) as $id) {
            $out[(string) $id] ??= ['chat' => (string) $id, 'lang' => 'en'];
        }

        return array_values($out);
    }

    /** @return array{alerts:int,resolved:int,sent:int} */
    public function pushNew(): array
    {
        $stats = ['alerts' => 0, 'resolved' => 0, 'sent' => 0];
        if (!$this->api->configured()) {
            return $stats;
        }
        $recipients = $this->recipients();

        // ── alerts
        $last = $this->state('push_last_alert_id');
        if ($last === null) {
            $this->setState('push_last_alert_id', (string) (int) DB::table('security_alerts')->max('id'));
            $last = (string) (int) DB::table('security_alerts')->max('id');
        }
        $min = SecurityBotData::rank((string) config('bot.telegram.push_min_severity', 'high'));
        $rows = DB::table('security_alerts')->where('id', '>', (int) $last)->orderBy('id')->limit(30)->get();
        $maxId = (int) $last;
        foreach ($rows as $a) {
            $maxId = max($maxId, (int) $a->id);
            if (SecurityBotData::rank($a->severity) < $min) {
                continue;
            }
            $dk = 'uipe_bot:push_dedupe:' . md5($a->type . '|' . $a->source_ip . '|' . $a->severity);
            if (!Cache::add($dk, 1, now()->addMinutes(max(1, (int) config('bot.telegram.push_dedupe_minutes', 10))))) {
                continue; // اتبعت قبل كده من قريب
            }
            $stats['alerts']++;
            if ($recipients) {
                $stats['sent'] += $this->sendAll($recipients, fn (string $l) => $this->fmt->alert($a, $l));
            }
        }
        if ($maxId > (int) $last) {
            $this->setState('push_last_alert_id', (string) $maxId);
        }

        // ── resolved incidents
        if (config('bot.telegram.push_incident_resolved', true)) {
            $since = $this->state('push_last_resolved_at');
            if ($since === null) {
                $this->setState('push_last_resolved_at', now()->toDateTimeString());
            } else {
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
        }

        return $stats;
    }

    public function sendDailySummary(): int
    {
        if (!$this->api->configured()) {
            return 0;
        }
        $d = $this->sec->dailySummary();

        return $this->sendAll($this->recipients(), fn (string $l) => $this->fmt->dailySummary($d, $l));
    }

    /** @param list<array{chat:string,lang:string}> $recipients */
    private function sendAll(array $recipients, callable $render): int
    {
        $n = 0;
        $cache = [];
        foreach ($recipients as $r) {
            $cache[$r['lang']] ??= $render($r['lang']);
            if ($this->api->send($r['chat'], $cache[$r['lang']])) {
                $n++;
            }
        }

        return $n;
    }
}
