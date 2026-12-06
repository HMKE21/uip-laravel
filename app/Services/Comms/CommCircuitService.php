<?php

namespace App\Services\Comms;

use App\Repositories\SettingRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * UIPE Communication Gateway — البند 5: قواطع الدايرة + حماية الـ IP + البادئات المحظورة (ضد SMS pumping).
 *
 *  • القاطع (circuit): إيقاف مؤقت لإرسال أكواد الـ SMS (OTP) على مستوى المنصة (g) أو جامعة (u:{id}).
 *    بيتفتح تلقائيًا من المراقب (CommWatchService: نسبة تحويل واطية / ارتفاع مفاجئ) أو يدويًا من الأدمن، وبيتقفل لوحده عند `until`.
 *    الإيميل والإشعارات العادية مبتتأثرش — الـ OTP بيرجع للإيميل (fallback) لو الوضع email_then_sms.
 *  • حد الـ IP: عدد أكواد الـ SMS لكل IP في الساعة/اليوم + عدد الأرقام المختلفة في الساعة. الـ IP مبيتخزنش (hash بس).
 *  • البادئات المحظورة: بادئات أرقام (بدون +) من config أو من settings (comms_blocked_prefixes) — الأدمن يزوّد عليها.
 *
 * كل دالة قراءة آمنة: لو الجداول مش موجودة (قبل migrate) → مفيش حجب.
 */
class CommCircuitService
{
    private const CACHE_KEY = 'comm_circuits:open:v1';
    private const CACHE_TTL = 30;
    private const PREFIX_SETTING = 'comms_blocked_prefixes';

    public function __construct(private CommSecurityEvents $events, private SettingRepository $settings)
    {
    }

    // ───────────────────────── القواطع ─────────────────────────

    public static function scopeKey(?int $universityId): string
    {
        return $universityId ? 'u:' . $universityId : 'g';
    }

    /** @return array<string,array{reason:string,until:?string}> القواطع المفتوحة دلوقتي (مفتاح النطاق ← تفاصيل). */
    private function openMap(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, function () {
                $out = [];
                foreach (DB::table('comm_circuits')->where('until', '>', now())->get(['scope_key', 'reason', 'until']) as $r) {
                    $out[(string) $r->scope_key] = ['reason' => (string) $r->reason, 'until' => (string) $r->until];
                }

                return $out;
            });
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array{scope:string,reason:string,until:?string}|null القاطع اللي بيحجب الجامعة دي (العام أو بتاعها) أو null. */
    public function blocking(?int $universityId): ?array
    {
        $map = $this->openMap();
        foreach (array_filter(['g', $universityId ? 'u:' . $universityId : null]) as $k) {
            if (isset($map[$k])) {
                return ['scope' => $k] + $map[$k];
            }
        }

        return null;
    }

    /**
     * يفتح (أو يمدّد) قاطع. بيرجّع true لو اتفتح جديد.
     *
     * @param array<string,mixed> $detail
     */
    public function open(string $scopeKey, string $reason, int $minutes, array $detail = [], ?int $byUserId = null, bool $notify = true): bool
    {
        if (!preg_match('/^(g|u:\d{1,10})$/', $scopeKey)) {
            return false;
        }
        $minutes = max(1, min(60 * 24 * 7, $minutes));
        $uni = $scopeKey === 'g' ? null : (int) substr($scopeKey, 2);
        $until = now()->addMinutes($minutes);
        $fresh = true;
        try {
            $row = DB::table('comm_circuits')->where('scope_key', $scopeKey)->first();
            $fresh = !$row || !$row->until || $row->until <= now();
            $data = ['reason' => mb_substr($reason, 0, 32), 'opened_at' => $fresh ? now() : $row->opened_at, 'until' => $until, 'opened_by_user_id' => $byUserId, 'updated_at' => now()];
            if ($row) {
                DB::table('comm_circuits')->where('id', $row->id)->update($data);
            } else {
                DB::table('comm_circuits')->insert($data + ['scope_key' => $scopeKey, 'created_at' => now()]);
            }
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable $e) {
            Log::warning('CommCircuitService::open failed', ['error' => $e->getMessage()]);

            return false;
        }
        if ($fresh) {
            $this->events->record('circuit_open', "OTP SMS paused for {$minutes} min ({$scopeKey}): {$reason}.", ['scope' => $scopeKey, 'reason' => $reason, 'minutes' => $minutes] + $detail, 'high', $uni, $byUserId, $notify);
        }

        return $fresh;
    }

    /** يقفل قاطع (يدويًا). */
    public function close(string $scopeKey, ?int $byUserId = null): bool
    {
        try {
            $n = DB::table('comm_circuits')->where('scope_key', $scopeKey)->where('until', '>', now())->update(['until' => now(), 'updated_at' => now()]);
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable) {
            return false;
        }
        if ($n > 0) {
            $this->events->record('circuit_close', "OTP SMS resumed ({$scopeKey}).", ['scope' => $scopeKey], 'info', $scopeKey === 'g' ? null : (int) substr($scopeKey, 2), $byUserId);
        }

        return $n > 0;
    }

    /** @return array<int,array<string,mixed>> للواجهة: القواطع (المفتوحة أول) مع الوقت المتبقي. */
    public function list(?int $universityId = null, bool $onlyOpen = false): array
    {
        try {
            $q = DB::table('comm_circuits')->when($onlyOpen, fn ($w) => $w->where('until', '>', now()))
                ->when($universityId, fn ($w) => $w->whereIn('scope_key', ['g', 'u:' . $universityId]));

            return $q->orderByDesc('until')->limit(100)->get()->map(function ($r) {
                $open = $r->until && $r->until > now()->toDateTimeString();

                return [
                    'scope_key' => $r->scope_key, 'scope' => $r->scope_key === 'g' ? 'global' : 'university',
                    'university_id' => $r->scope_key === 'g' ? null : (int) substr((string) $r->scope_key, 2),
                    'reason' => $r->reason, 'open' => $open, 'opened_at' => $r->opened_at, 'until' => $r->until,
                    'minutes_left' => $open ? max(1, (int) ceil((strtotime((string) $r->until) - time()) / 60)) : 0,
                    'opened_by_user_id' => $r->opened_by_user_id,
                ];
            })->all();
        } catch (Throwable) {
            return [];
        }
    }

    // ───────────────────────── حد الـ IP ─────────────────────────

    /**
     * @param string $ipHash hash الـ IP (PhoneNumber::hash)
     * @return string|null كود السبب (rate_ip) لو الحد اتعدّى
     */
    public function checkIp(string $ipHash, string $toHash): ?string
    {
        $cfg = (array) config('comms.monitoring.ip', []);
        $counted = ['queued', 'sent', 'delivered'];
        try {
            $base = fn () => DB::table('comm_messages')->where('channel', 'sms')->where('ip_hash', $ipHash)->whereIn('status', $counted);

            $perHour = (int) ($cfg['per_hour'] ?? 0);
            if ($perHour > 0 && $base()->where('created_at', '>=', now()->subHour())->count() >= $perHour) {
                return 'rate_ip';
            }
            $perDay = (int) ($cfg['per_day'] ?? 0);
            if ($perDay > 0 && $base()->where('created_at', '>=', now()->subDay())->count() >= $perDay) {
                return 'rate_ip';
            }
            $distinct = (int) ($cfg['distinct_numbers_hour'] ?? 0);
            if ($distinct > 0) {
                $nums = $base()->where('created_at', '>=', now()->subHour())->distinct()->pluck('to_hash')->all();
                if (count($nums) >= $distinct && !in_array($toHash, $nums, true)) {
                    return 'rate_ip';
                }
            }
        } catch (Throwable) {
            return null; // العمود/الجدول مش موجود لسه
        }

        return null;
    }

    /** بيسجّل حدث rate_ip (مرة كل 10 دقايق لكل IP) من غير ما يخزّن الـ IP. */
    public function noteIpBlocked(string $ipHash, ?int $universityId): void
    {
        if (Cache::add('comm_evt_ip:' . substr($ipHash, 0, 16), 1, now()->addMinutes(10))) {
            $this->events->record('rate_ip', 'An IP exceeded the OTP SMS limits (requests blocked).', ['ip' => substr($ipHash, 0, 10)], 'warning', $universityId);
        }
    }

    // ───────────────────────── البادئات المحظورة ─────────────────────────

    /** @return string[] كل البادئات المحظورة (config + settings)، أرقام بس. */
    public function blockedPrefixes(): array
    {
        $list = (array) config('comms.monitoring.blocked_prefixes', []);
        try {
            $stored = json_decode((string) $this->settings->get(self::PREFIX_SETTING, 'global', null, '[]'), true);
            if (is_array($stored)) {
                $list = array_merge($list, $stored);
            }
        } catch (Throwable) {
            // مش مشكلة.
        }

        return array_values(array_unique(array_filter(array_map(fn ($p) => preg_replace('/\D+/', '', (string) $p), $list))));
    }

    /** @return string|null البادئة المحظورة اللي الرقم بيبدأ بيها. */
    public function matchedPrefix(string $e164): ?string
    {
        $digits = ltrim($e164, '+');
        foreach ($this->blockedPrefixes() as $p) {
            if ($p !== '' && str_starts_with($digits, $p)) {
                return $p;
            }
        }

        return null;
    }

    public function noteBlockedPrefix(string $prefix, ?int $universityId): void
    {
        if (Cache::add('comm_evt_prefix:' . $prefix, 1, now()->addMinutes(30))) {
            $this->events->record('prefix_blocked', "Sending to blocked prefix +{$prefix} was refused.", ['prefix' => $prefix], 'warning', $universityId);
        }
    }

    /**
     * يحفظ البادئات اللي الأدمن ضافها (settings). بيرجّع القائمة النهائية اللي اتحفظت (من غير بادئات الـ config).
     *
     * @param array<int,mixed> $prefixes
     * @return array{ok:bool,error:?string,prefixes:string[]}
     */
    public function saveExtraPrefixes(array $prefixes, ?int $byUserId): array
    {
        $clean = [];
        foreach ($prefixes as $p) {
            $d = preg_replace('/\D+/', '', (string) $p);
            if ($d === '' || strlen($d) < 3 || strlen($d) > 10) {
                return ['ok' => false, 'error' => 'Each prefix must be 3–10 digits (country code first, without +).', 'prefixes' => []];
            }
            $clean[$d] = true;
        }
        $clean = array_keys($clean);
        if (count($clean) > 200) {
            return ['ok' => false, 'error' => 'At most 200 prefixes.', 'prefixes' => []];
        }
        $this->settings->set(self::PREFIX_SETTING, json_encode(array_values($clean)));
        $this->events->record('config_change', 'Blocked number prefixes updated (' . count($clean) . ').', ['count' => count($clean)], 'info', null, $byUserId);

        return ['ok' => true, 'error' => null, 'prefixes' => array_values($clean)];
    }

    /** @return string[] البادئات اللي الأدمن ضافها بس (من settings). */
    public function extraPrefixes(): array
    {
        try {
            $stored = json_decode((string) $this->settings->get(self::PREFIX_SETTING, 'global', null, '[]'), true);

            return is_array($stored) ? array_values(array_map('strval', $stored)) : [];
        } catch (Throwable) {
            return [];
        }
    }
}
