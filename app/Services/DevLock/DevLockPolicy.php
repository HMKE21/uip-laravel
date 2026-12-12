<?php

namespace App\Services\DevLock;

use App\Services\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Developer-tools lock (F12 / Ctrl+U / Ctrl+Shift+I …) — who may use them, which shortcut, and for how long.
 * Controlled from Admin → Developer tools lock; config/devlock.php (.env) stays the DEFAULT when nothing is saved.
 *
 * Tables (database/migrations/2029_07_10_000000_create_devlock_tables.php) live on the platform's central database:
 *   devlock_settings  key/value  (shortcut, unlock_min, role_rules = JSON {"student": {"mode": "open", "unlock_min": 30}, ...})
 *   devlock_grants    per-account rule, optionally time-limited (expires_at) until revoked (revoked_at)
 *   devlock_events    who unlocked / locked the tools in the browser
 *
 * Modes (what an account gets):
 *   allow  the page stays LOCKED, but this account may unlock a tab with the shortcut for `unlock_min` minutes
 *   open   no lock at all (F12, Ctrl+U … work normally) — for as long as the rule lasts
 *   deny   locked, and NO way to unlock it, even when the role / .env allows it
 *
 * Resolution order for one signed-in account (first match wins):
 *   1. active per-account grants (not revoked, not expired). deny beats open beats allow.
 *   2. the role rule saved for the account's role
 *   3. the .env allow-list (DEVTOOLS_ROLES / DEVTOOLS_USER_IDS / DEVTOOLS_EMAILS) -> allow
 *   4. nothing -> deny
 *
 * Inside a workspace (tenant) the central tables are not consulted for per-account rules (account ids are not comparable between
 * databases): only the role rules and the .env defaults apply there.
 */
final class DevLockPolicy
{
    public const MODES = ['allow', 'open', 'deny'];

    private static ?array $memo = null;
    private static int $memoAt = 0;

    public static function db(): Connection
    {
        return DB::connection(TenantContext::centralConnection());
    }

    /** @return array{shortcut:string,unlock_min:int,role_rules:array<string,array{mode:string,unlock_min:?int}>} */
    public static function settings(): array
    {
        if (self::$memo !== null && (time() - self::$memoAt) < 10) {
            return self::$memo;
        }

        $rows = [];
        try {
            $rows = self::db()->table('devlock_settings')->pluck('value', 'key')->all();
        } catch (\Throwable $e) {
            // tables not migrated yet / database hiccup: keep working on .env
        }

        $shortcut = self::cleanShortcut($rows['shortcut'] ?? null) ?? self::cleanShortcut((string) config('devlock.shortcut', 'ctrl+shift+2')) ?? 'off';
        $min = self::cleanMinutes($rows['unlock_min'] ?? null) ?? self::cleanMinutes(config('devlock.unlock_min', 10)) ?? 10;

        $rules = [];
        if (!empty($rows['role_rules'])) {
            $decoded = json_decode((string) $rows['role_rules'], true);
            if (is_array($decoded)) {
                $rules = self::cleanRules($decoded);
            }
        }

        self::$memoAt = time();

        return self::$memo = ['shortcut' => $shortcut, 'unlock_min' => $min, 'role_rules' => $rules];
    }

    public static function forget(): void
    {
        self::$memo = null;
    }

    /** "Ctrl + Y" / ' ctrl+y ' -> ctrl+y ; invalid -> null. "off" stays "off". */
    public static function cleanShortcut($raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $s = strtolower(preg_replace('/[\s"\']+/', '', (string) $raw));
        if ($s === '') {
            return null;
        }

        return preg_match('/^[a-z0-9+]{1,40}$/', $s) ? $s : null;
    }

    public static function cleanMinutes($raw): ?int
    {
        if ($raw === null || $raw === '' || !is_numeric($raw)) {
            return null;
        }

        return max(1, min(240, (int) $raw));
    }

    /** @return array<string,array{mode:string,unlock_min:?int}> */
    public static function cleanRules(array $in): array
    {
        $out = [];
        foreach ($in as $role => $rule) {
            $role = strtolower(trim((string) $role));
            if ($role === '' || !preg_match('/^[a-z0-9_*\-]{1,50}$/', $role) || !is_array($rule)) {
                continue;
            }
            $mode = strtolower((string) ($rule['mode'] ?? ''));
            if (!in_array($mode, self::MODES, true)) {
                continue;
            }
            $out[$role] = ['mode' => $mode, 'unlock_min' => self::cleanMinutes($rule['unlock_min'] ?? null)];
        }

        return $out;
    }

    /**
     * Saves the global settings. null / '' = go back to the .env default for that key.
     *
     * @param array<string,mixed> $in shortcut, unlock_min, role_rules
     * @return string[] keys that changed
     */
    public static function saveSettings(array $in, ?int $by): array
    {
        $write = [];
        if (array_key_exists('shortcut', $in)) {
            $v = $in['shortcut'];
            if ($v === null || trim((string) $v) === '') {
                $write['shortcut'] = null;
            } else {
                $c = self::cleanShortcut($v);
                if ($c === null) {
                    throw new InvalidArgumentException('shortcut');
                }
                $write['shortcut'] = $c;
            }
        }
        if (array_key_exists('unlock_min', $in)) {
            $v = $in['unlock_min'];
            if ($v === null || $v === '') {
                $write['unlock_min'] = null;
            } else {
                $c = self::cleanMinutes($v);
                if ($c === null) {
                    throw new InvalidArgumentException('unlock_min');
                }
                $write['unlock_min'] = (string) $c;
            }
        }
        if (array_key_exists('role_rules', $in)) {
            $r = $in['role_rules'];
            $write['role_rules'] = is_array($r) && $r ? json_encode(self::cleanRules($r), JSON_UNESCAPED_UNICODE) : null;
        }

        $db = self::db();
        $now = now();
        foreach ($write as $key => $value) {
            if ($value === null) {
                $db->table('devlock_settings')->where('key', $key)->delete();
                continue;
            }
            $db->table('devlock_settings')->updateOrInsert(
                ['key' => $key],
                ['value' => $value, 'updated_by' => $by, 'updated_at' => $now, 'created_at' => $now]
            );
        }
        self::forget();

        return array_keys($write);
    }

    /**
     * What this account gets right now.
     *
     * @return array{mode:string,shortcut:string,unlock_min:int,expires_at:?string,source:string}
     */
    public static function resolve(string $role, string $uid): array
    {
        $s = self::settings();
        $role = strtolower($role);
        $out = ['mode' => 'deny', 'shortcut' => 'off', 'unlock_min' => $s['unlock_min'], 'expires_at' => null, 'source' => 'default'];

        // 1. per-account grants
        $grant = null;
        if ($uid !== '' && !TenantContext::active()) {
            $grant = self::activeGrantFor((int) $uid);
        }
        if ($grant) {
            $out['mode'] = $grant->mode;
            $out['source'] = 'grant';
            $out['expires_at'] = $grant->expires_at ? (string) $grant->expires_at : null;
            if ($grant->unlock_min) {
                $out['unlock_min'] = (int) $grant->unlock_min;
            }
        } elseif ($role !== '' && isset($s['role_rules'][$role])) {
            // 2. role rule
            $rule = $s['role_rules'][$role];
            $out['mode'] = $rule['mode'];
            $out['source'] = 'role';
            if ($rule['unlock_min']) {
                $out['unlock_min'] = $rule['unlock_min'];
            }
        } elseif (isset($s['role_rules']['*'])) {
            $rule = $s['role_rules']['*'];
            $out['mode'] = $rule['mode'];
            $out['source'] = 'role';
            if ($rule['unlock_min']) {
                $out['unlock_min'] = $rule['unlock_min'];
            }
        } elseif (self::envAllows($role, $uid)) {
            // 3. .env allow-list
            $out['mode'] = 'allow';
            $out['source'] = 'env';
        }

        if ($out['mode'] === 'allow') {
            $out['shortcut'] = $s['shortcut'];
            if ($out['shortcut'] === 'off') {
                $out['mode'] = 'deny'; // nothing to unlock with
            }
        }

        return $out;
    }

    private static function activeGrantFor(int $uid): ?object
    {
        if ($uid <= 0) {
            return null;
        }
        try {
            $now = now();
            $rows = self::db()->table('devlock_grants')
                ->where('user_id', $uid)->whereNull('revoked_at')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                ->get();
        } catch (\Throwable $e) {
            return null;
        }
        if ($rows->isEmpty()) {
            return null;
        }
        $rank = ['deny' => 3, 'open' => 2, 'allow' => 1];

        return $rows->sortByDesc(fn ($r) => $rank[$r->mode] ?? 0)->first();
    }

    private static function envAllows(string $role, string $uid): bool
    {
        $roles = (array) config('devlock.roles', ['admin']);
        if (in_array('*', $roles, true) || ($role !== '' && in_array($role, $roles, true))) {
            return true;
        }
        if ($uid !== '' && in_array(strtolower($uid), (array) config('devlock.user_ids', []), true)) {
            return true;
        }
        $emails = (array) config('devlock.emails', []);
        if ($uid !== '' && $emails) {
            try {
                $email = strtolower(trim((string) DB::table('users')->where('id', $uid)->value('email')));
                if ($email !== '' && in_array($email, $emails, true)) {
                    return true;
                }
            } catch (\Throwable $e) {
                // no e-mail match
            }
        }

        return false;
    }

    // ------------------------------------------------------------------ grants

    /** @return \Illuminate\Support\Collection<int,object> */
    public static function grants(bool $onlyActive = false)
    {
        $q = self::db()->table('devlock_grants')->orderByDesc('id')->limit(300);
        if ($onlyActive) {
            $q->whereNull('revoked_at')->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()));
        }

        return $q->get();
    }

    public static function addGrant(int $userId, string $mode, ?int $unlockMin, ?\DateTimeInterface $expiresAt, ?string $note, ?int $by): int
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('mode');
        }
        $now = now();

        return (int) self::db()->table('devlock_grants')->insertGetId([
            'user_id'    => $userId,
            'mode'       => $mode,
            'unlock_min' => self::cleanMinutes($unlockMin),
            'expires_at' => $expiresAt,
            'note'       => $note !== null ? mb_substr(trim($note), 0, 255) : null,
            'created_by' => $by,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public static function revokeGrant(int $id, ?int $by): bool
    {
        return self::db()->table('devlock_grants')->where('id', $id)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoked_by' => $by, 'updated_at' => now()]) > 0;
    }

    // ------------------------------------------------------------------ events

    public static function recordEvent(int $userId, string $event, ?string $ip, ?string $ua): void
    {
        if (!in_array($event, ['unlock', 'lock'], true) || $userId <= 0) {
            return;
        }
        try {
            self::db()->table('devlock_events')->insert([
                'user_id'    => $userId,
                'event'      => $event,
                'ip'         => $ip ? mb_substr($ip, 0, 45) : null,
                'user_agent' => $ua ? mb_substr($ua, 0, 160) : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // monitoring only
        }
    }
}
