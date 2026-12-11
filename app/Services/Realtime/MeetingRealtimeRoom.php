<?php

namespace App\Services\Realtime;

use App\Events\Meetings\MeetingRealtimeProviderChanged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * خطة Pusher الاحتياطي — بند 8: مزوّد الـ realtime لكل غرفة اجتماع، بـ epoch (نفس فلسفة MeetingTransportService).
 *
 * المشكلة: الغرفة كلها لازم تبقى على مزوّد واحد (الـ whispers والـ events بتمشي عليه بس). لو كل مشارك تبع المزوّد العام لوحده،
 * ممكن مشارك يبدّل قبل التاني بثواني. فهنا السيرفر هو اللي بيقرر لكل غرفة:
 *   - أول واحد يدخل: الغرفة بتتثبّت (pin) على المزوّد النشط وقتها.
 *   - بعد كده الغرفة مابتتحركش مع التبديل العام. بتتحرك بس في 4 حالات (decide()):
 *       mode          الأدمن اختار Reverb فقط / Pusher فقط وغرفتنا على التاني
 *       manual_force  الأدمن عمل "Failover الآن" (في وضع auto)
 *       provider_down مزوّد الغرفة واقع (assess = down) والتاني سليم، وعدّى min_dwell من آخر تحويل للغرفة
 *       pinned_unavailable مفاتيح مزوّد الغرفة اتشالت
 *     ومفيش رجوع تلقائي للأساسي في نص اجتماع (الـ failback بيتطبّق على الاجتماعات الجديدة بس).
 *   - كل تحويل: epoch بيزيد + بيتبث MeetingRealtimeProviderChanged. العميل بيتجاهل أي epoch أقدم من اللي عنده.
 *   - فترة سماح (GRACE_SECONDS) بعد التحويل: أي event للغرفة بيتبعت للمزوّد الجديد والقديم، عشان اللي لسه ماحوّلش مايفوتهوش حاجة.
 *   - في وضع both الغرفة بتستقبل من الاتنين (FanOutBroadcaster بيبعت للاتنين زي أي قناة).
 *
 * FanOutBroadcaster بيسأل providersForChannel() لكل قناة اجتماع (meeting.<uuid>…) فمفيش Event محتاج يتعدّل.
 * الحالة في الـ cache (معزول لكل tenant زي باقي حالة الاجتماع) ومعمولها lock. القرار نفسه decide() دالة نقية (بتتختبر لوحدها).
 */
final class MeetingRealtimeRoom
{
    /** مدة (ثواني) بدون أي طلب من العملاء قبل ما الغرفة تنسى المزوّد المثبّت وتتثبّت من جديد. */
    private const TTL = 1800;
    /** بعد التحويل بالمدة دي بنبعت للمزوّد القديم كمان. */
    public const GRACE_SECONDS = 30;
    /** أقل مدة بين تحويلين لنفس الغرفة بسبب وقوع المزوّد (يمنع التذبذب). */
    public const MIN_DWELL_SECONDS = 60;

    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /** @var array{at:int,v:array<string,string>}|null لقطة حالة المزوّدين (5 ثواني) عشان آلاف الطلبات مايعيدوش الحساب. */
    private static ?array $statusMemo = null;

    // ------------------------------------------------------------------
    // القرار (نقي)
    // ------------------------------------------------------------------

    /**
     * @param array{
     *   mode:string, primary:string, pinned:?string, global:?string, forced:?string,
     *   configured:array<string,bool>, status:array<string,string>,
     *   now:int, changed_at:int, min_dwell?:int
     * } $in
     * @return array{provider:?string,switch:bool,reason:string}
     */
    public static function decide(array $in): array
    {
        $mode = RealtimeManager::normalizeMode((string) ($in['mode'] ?? ''));
        $primary = RealtimeManager::normalizeProvider((string) ($in['primary'] ?? ''));
        $backup = $primary === RealtimeManager::REVERB ? RealtimeManager::PUSHER : RealtimeManager::REVERB;
        $cfg = (array) ($in['configured'] ?? []);
        $status = (array) ($in['status'] ?? []);
        $pinned = $in['pinned'] ?? null;
        $global = $in['global'] ?? null;
        $now = (int) ($in['now'] ?? time());
        $dwell = (int) ($in['min_dwell'] ?? self::MIN_DWELL_SECONDS);

        $ready = static fn (?string $p): bool => $p !== null && !empty($cfg[$p]);
        $other = static fn (string $p): string => $p === RealtimeManager::REVERB ? RealtimeManager::PUSHER : RealtimeManager::REVERB;

        // أول تثبيت: المزوّد النشط عموماً، أو أي مزوّد مجهّز.
        if (!in_array($pinned, RealtimeManager::PROVIDERS, true)) {
            foreach ([$global, $primary, $backup] as $p) {
                if (in_array($p, RealtimeManager::PROVIDERS, true) && $ready($p)) {
                    return ['provider' => $p, 'switch' => false, 'reason' => 'init'];
                }
            }

            return ['provider' => null, 'switch' => false, 'reason' => 'no_provider'];
        }

        $stay = static fn (string $reason): array => ['provider' => $pinned, 'switch' => false, 'reason' => $reason];
        $go = static fn (string $to, string $reason): array => ['provider' => $to, 'switch' => $to !== $pinned, 'reason' => $reason];

        // مفاتيح مزوّد الغرفة اتشالت: مفيش حاجة تتبعت له أصلاً.
        if (!$ready($pinned)) {
            return $ready($other($pinned)) ? $go($other($pinned), 'pinned_unavailable') : $stay('no_provider');
        }

        // الأدمن حدّد مزوّد واحد صراحة (Reverb فقط / Pusher فقط): الغرفة تتبعه فوراً.
        if (in_array($mode, [RealtimeManager::MODE_REVERB, RealtimeManager::MODE_PUSHER], true)) {
            return ($ready($global) && $global !== $pinned) ? $go((string) $global, 'mode') : $stay('ok');
        }

        // الاتنين شغّالين: كل event بيروح للاتنين، فالغرفة مش محتاجة تتحرك.
        if ($mode === RealtimeManager::MODE_BOTH) {
            return $stay('mode_both');
        }

        // auto: تحويل يدوي من الأدمن.
        $forced = $in['forced'] ?? null;
        if (in_array($forced, RealtimeManager::PROVIDERS, true) && $ready($forced) && $forced !== $pinned) {
            return $go($forced, 'manual_force');
        }

        // auto: مزوّد الغرفة واقع والتاني صالح.
        $o = $other($pinned);
        if (($status[$pinned] ?? null) === FailoverDecision::DOWN
            && $ready($o)
            && !in_array($status[$o] ?? FailoverDecision::UNKNOWN, [FailoverDecision::DOWN, FailoverDecision::UNAVAILABLE], true)) {
            if (($now - (int) ($in['changed_at'] ?? 0)) < $dwell) {
                return $stay('dwell');
            }

            return $go($o, 'provider_down');
        }

        return $stay('ok');
    }

    // ------------------------------------------------------------------
    // حالة الغرفة
    // ------------------------------------------------------------------

    /**
     * مزوّد الغرفة + epoch دلوقتي. بيثبّت الغرفة لو أول مرة، وبيحوّلها لو decide() قال كده (وبيبث الحدث).
     * ولا حاجة هنا بترمي استثناء: لو الحالة مش متاحة بنرجع المزوّد العام (زي قبل بند 8).
     *
     * @return array{provider:?string,epoch:int,reason:string,switched:bool}
     */
    public static function resolve(string $meetingUuid): array
    {
        $uuid = strtolower($meetingUuid);
        $now = time();

        try {
            $settings = RealtimeManager::settings();
            $configured = [
                RealtimeManager::REVERB => RealtimeManager::isConfigured(RealtimeManager::REVERB),
                RealtimeManager::PUSHER => RealtimeManager::isConfigured(RealtimeManager::PUSHER),
            ];
            $global = RealtimeManager::activeProviders()[0] ?? null;
            $forced = FailoverStore::state()['forced'] ?? null;
            $status = self::statuses($now);
        } catch (\Throwable $e) {
            Log::debug('meeting realtime room inputs failed: ' . $e->getMessage());

            return ['provider' => RealtimeManager::activeProviders()[0] ?? null, 'epoch' => 0, 'reason' => 'inputs_unavailable', 'switched' => false];
        }

        $out = ['provider' => $global, 'epoch' => 0, 'reason' => 'init', 'switched' => false];
        $changed = null;

        try {
            Cache::lock(self::key($uuid, 'lock'), 5)->block(3, function () use ($uuid, $now, $settings, $configured, $global, $forced, $status, &$out, &$changed) {
                $st = self::load($uuid);

                $d = self::decide([
                    'mode'       => $settings['mode'],
                    'primary'    => $settings['primary'],
                    'pinned'     => $st['provider'],
                    'global'     => $global,
                    'forced'     => $forced,
                    'configured' => $configured,
                    'status'     => $status,
                    'now'        => $now,
                    'changed_at' => $st['changed_at'],
                ]);

                if ($d['provider'] === null) {
                    $out = ['provider' => null, 'epoch' => (int) $st['epoch'], 'reason' => $d['reason'], 'switched' => false];

                    return;
                }

                if ($st['provider'] === null) {
                    $st = ['provider' => $d['provider'], 'previous' => null, 'epoch' => 1, 'changed_at' => $now, 'switched_at' => 0, 'reason' => 'init'];
                } elseif ($d['switch']) {
                    $st = [
                        'provider'    => $d['provider'],
                        'previous'    => $st['provider'],
                        'epoch'       => (int) $st['epoch'] + 1,
                        'changed_at'  => $now,
                        'switched_at' => $now,
                        'reason'      => $d['reason'],
                    ];
                    $changed = $st;
                    Log::warning('meeting ' . $uuid . ' realtime room moved to ' . $st['provider'] . ' (' . $d['reason'] . ', epoch ' . $st['epoch'] . ')');
                }

                Cache::put(self::key($uuid, 'state'), $st, self::TTL); // كل طلب بيجدّد المدة طول ما في ناس في الغرفة
                $out = ['provider' => $st['provider'], 'epoch' => (int) $st['epoch'], 'reason' => (string) $st['reason'], 'switched' => $changed !== null];
            });
        } catch (\Throwable $e) {
            Log::debug('meeting realtime room state failed: ' . $e->getMessage());

            return ['provider' => $global, 'epoch' => 0, 'reason' => 'state_unavailable', 'switched' => false];
        }

        if ($changed !== null) {
            // بعد الـ lock والحالة اتحفظت: FanOutBroadcaster هيبعت للمزوّدين (الجديد والقديم) طول فترة السماح.
            try {
                broadcast(new MeetingRealtimeProviderChanged($uuid, (string) $changed['provider'], (int) $changed['epoch'], (string) $changed['reason']));
            } catch (\Throwable $e) {
                Log::warning('Meetings: realtime provider broadcast failed', ['error' => $e->getMessage()]);
            }
        }

        return $out;
    }

    /**
     * المزوّدين اللي events قناة معيّنة لازم تتبعت لهم. null = القناة مش قناة اجتماع، أو الغرفة لسه ماتثبّتتش، أو وضع both:
     * استخدم المزوّدين العموميين (RealtimeManager::activeProviders()).
     *
     * @return string[]|null
     */
    public static function providersForChannel(string $channel): ?array
    {
        $uuid = self::uuidOf($channel);
        if ($uuid === null) {
            return null;
        }

        try {
            if (RealtimeManager::settings()['mode'] === RealtimeManager::MODE_BOTH) {
                return null;
            }
            $st = self::load($uuid);
        } catch (\Throwable $e) {
            return null;
        }

        if ($st['provider'] === null) {
            return null;
        }

        $list = [(string) $st['provider']];
        if ($st['previous'] !== null && (time() - (int) $st['switched_at']) < self::GRACE_SECONDS) {
            $list[] = (string) $st['previous'];
        }

        $list = array_values(array_filter($list, static fn (string $p) => RealtimeManager::isConfigured($p)));

        return $list === [] ? null : $list;
    }

    /** uuid الاجتماع من اسم القناة (presence-meeting.<uuid> / private-meeting.<uuid>.inbox.<key>)، أو null. */
    public static function uuidOf(string $channel): ?string
    {
        return preg_match('~(?:^|[.\-])meeting\.(' . self::UUID . ')(?:\.|$)~i', $channel, $m) ? strtolower($m[1]) : null;
    }

    /** للاختبارات والـ CLI. */
    public static function forget(string $meetingUuid): void
    {
        Cache::forget(self::key(strtolower($meetingUuid), 'state'));
        self::$statusMemo = null;
    }

    // ------------------------------------------------------------------
    // داخلي
    // ------------------------------------------------------------------

    /** @return array{provider:?string,previous:?string,epoch:int,changed_at:int,switched_at:int,reason:string} */
    private static function load(string $uuid): array
    {
        $s = Cache::get(self::key($uuid, 'state'));
        $s = is_array($s) ? $s : [];

        return [
            'provider'    => in_array($s['provider'] ?? null, RealtimeManager::PROVIDERS, true) ? $s['provider'] : null,
            'previous'    => in_array($s['previous'] ?? null, RealtimeManager::PROVIDERS, true) ? $s['previous'] : null,
            'epoch'       => (int) ($s['epoch'] ?? 0),
            'changed_at'  => (int) ($s['changed_at'] ?? 0),
            'switched_at' => (int) ($s['switched_at'] ?? 0),
            'reason'      => (string) ($s['reason'] ?? 'init'),
        ];
    }

    private static function key(string $uuid, string $part): string
    {
        return 'meeting_rt:' . $uuid . ':' . $part;
    }

    /** @return array<string,string> حالة كل مزوّد (healthy|unknown|degraded|down|unavailable). */
    private static function statuses(int $now): array
    {
        if (self::$statusMemo !== null && ($now - self::$statusMemo['at']) < 5) {
            return self::$statusMemo['v'];
        }

        [$health, $thresholds] = FailoverEngine::inputs($now);
        $out = [];
        foreach (RealtimeManager::PROVIDERS as $p) {
            $out[$p] = FailoverDecision::assess($health[$p] ?? [], $thresholds)['status'];
        }
        self::$statusMemo = ['at' => $now, 'v' => $out];

        return $out;
    }
}
