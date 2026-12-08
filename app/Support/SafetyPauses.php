<?php

namespace App\Support;

use App\Repositories\SettingRepository;
use Illuminate\Support\Facades\DB;

/**
 * Temporary (or open-ended) pauses of the content-safety layers, controlled by the admin from Admin → Content Safety.
 * Stored as one JSON row in the `settings` table (scope=global, key `csafe_pauses`) — no .env edit, no deploy, shared by every server.
 *
 *   all         the whole content-safety system (text, files, data-images, GIF checks…)
 *   text        the word / dictionary filter (chat, posts, names, file names…)
 *   media       image / video / GIF scanning (every provider)
 *   sightengine the Sightengine provider only (OpenAI keeps scanning if it is configured)
 *   openai      the OpenAI Moderation provider only (Sightengine keeps scanning if it is configured)
 *
 * A pause has an end time (`until`, unix seconds) or is open-ended (`until` = 0) until the admin resumes it. Expired pauses disappear by
 * themselves — the system is back ON with no action. Every read fails SAFE: a DB problem means "nothing is paused" (protection stays on).
 */
final class SafetyPauses
{
    public const KEY = 'csafe_pauses';
    public const SYSTEMS = ['all', 'text', 'media', 'sightengine', 'openai'];
    public const MAX_MINUTES = 10080; // 7 days; longer = open-ended on purpose

    private static ?array $memo = null;
    private static int $memoAt = 0;

    /** @return array<string,array{until:int,at:int,by:int|null,reason:string}> only the pauses still running */
    public static function all(): array
    {
        if (self::$memo !== null && (time() - self::$memoAt) < 5) {
            return self::$memo;
        }
        $out = [];
        try {
            $raw = DB::table('settings')->where('scope', 'global')->whereNull('user_id')->where('key', self::KEY)->value('value');
            $data = $raw ? json_decode((string) $raw, true) : [];
            $now = time();
            foreach ((is_array($data) ? $data : []) as $sys => $p) {
                if (!in_array($sys, self::SYSTEMS, true) || !is_array($p)) {
                    continue;
                }
                $until = (int) ($p['until'] ?? 0);
                if ($until !== 0 && $until <= $now) {
                    continue; // over: back on
                }
                $out[$sys] = ['until' => $until, 'at' => (int) ($p['at'] ?? 0), 'by' => isset($p['by']) ? (int) $p['by'] : null, 'reason' => (string) ($p['reason'] ?? '')];
            }
        } catch (\Throwable $e) {
            $out = [];
        }
        self::$memo = $out;
        self::$memoAt = time();

        return $out;
    }

    public static function paused(string $system): bool
    {
        return isset(self::all()[$system]);
    }

    /** A layer is skipped when it, or the whole system, is paused. */
    public static function off(string $system): bool
    {
        $a = self::all();

        return isset($a['all']) || isset($a[$system]);
    }

    public static function anyProviderPaused(): bool
    {
        $a = self::all();

        return isset($a['sightengine']) || isset($a['openai']);
    }

    /** @param int|null $minutes null = until the admin resumes it */
    public static function pause(string $system, ?int $minutes, ?int $by = null, string $reason = ''): void
    {
        if (!in_array($system, self::SYSTEMS, true)) {
            return;
        }
        $data = self::all();
        $data[$system] = [
            'until' => $minutes === null ? 0 : time() + max(1, min(self::MAX_MINUTES, $minutes)) * 60,
            'at' => time(), 'by' => $by, 'reason' => mb_substr(trim($reason), 0, 200),
        ];
        self::save($data);
    }

    public static function resume(string $system): void
    {
        $data = self::all();
        unset($data[$system]);
        self::save($data);
    }

    private static function save(array $data): void
    {
        app(SettingRepository::class)->set(self::KEY, json_encode($data, JSON_UNESCAPED_UNICODE), 'global', null);
        self::$memo = null;
        self::$memoAt = 0;
    }
}
