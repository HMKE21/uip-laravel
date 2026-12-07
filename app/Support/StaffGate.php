<?php

namespace App\Support;

use App\Repositories\SettingRepository;
use App\Services\UipJwtService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Server-side access-code gate for the hidden staff sign-in (see config/staff_gate.php).
 * The code is checked here only; the browser just holds a short-lived signed ticket.
 */
final class StaffGate
{
    private const TYP = 'staff_gate';

    public static function enabled(): bool
    {
        return (bool) config('staff_gate.enabled', true);
    }

    /** @return array<string,string> code => group (invalid pairs and unknown groups ignored) */
    private static function codes(): array
    {
        $groups = (array) config('staff_gate.groups', []);
        $out = [];
        foreach (explode(',', (string) config('staff_gate.codes', '')) as $pair) {
            [$code, $group] = array_pad(explode(':', trim($pair), 2), 2, '');
            $code = trim($code);
            $group = trim($group);
            if ($code !== '' && isset($groups[$group])) {
                $out[$code] = $group;
            }
        }

        return $out;
    }

    private const KEY = 'policy_staff_gate_';
    public const CODE_MAX = 64;

    /** Shortest code the dashboard accepts (config staff_gate.min_code_length, never below 8). */
    public static function minLength(): int
    {
        return max(8, (int) config('staff_gate.min_code_length', 10));
    }

    /** Code strength rules for NEW codes: letters AND digits, no trivial repeats like aaaa1111. @return string|null error code */
    private static function codeWeakness(string $code): ?string
    {
        $len = strlen($code);
        if ($len < self::minLength() || $len > self::CODE_MAX || !preg_match('/^[A-Za-z0-9]+$/', $code)) {
            return 'invalid_code';
        }
        if (!preg_match('/[A-Za-z]/', $code) || !preg_match('/[0-9]/', $code) || count(count_chars($code, 1)) < 5) {
            return 'weak_code';
        }

        return null;
    }

    /** Peppers the code with the app key BEFORE hashing, so a leaked settings table alone cannot be brute-forced offline. */
    private static function pepper(string $code): string
    {
        return hash_hmac('sha512', $code, 'uip-staff-gate|' . (string) config('app.key', 'uip'));
    }

    private static function hashCode(string $code): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        $opts = $algo === PASSWORD_BCRYPT ? ['cost' => 13] : [];

        return password_hash(self::pepper($code), $algo, $opts);
    }

    /** Peppered hashes (new) and plain ones (set before this update) both verify; both are always evaluated. */
    private static function verifyCode(string $code, string $hash): bool
    {
        $a = password_verify(self::pepper($code), $hash);
        $b = password_verify($code, $hash);

        return $a || $b;
    }

    /**
     * Codes the admin set from the dashboard (Admin → Platform Policy), stored only as bcrypt hashes.
     * A group with a dashboard code ignores the .env codes of that group.
     * @return array<string,array{hash:string,ver:int,at:?string,by:?int}>
     */
    public static function stored(): array
    {
        $out = [];
        try {
            $rows = DB::table('settings')->where('scope', 'global')->whereNull('user_id')
                ->where('key', 'like', self::KEY . '%')->get(['key', 'value']);
            foreach ($rows as $r) {
                $group = substr((string) $r->key, strlen(self::KEY));
                $v = json_decode((string) $r->value, true);
                if (isset(config('staff_gate.groups', [])[$group]) && is_array($v)) {
                    $out[$group] = ['hash' => (string) ($v['hash'] ?? ''), 'ver' => (int) ($v['ver'] ?? 1), 'at' => $v['at'] ?? null, 'by' => isset($v['by']) ? (int) $v['by'] : null];
                }
            }
        } catch (\Throwable $e) {
            // DB unreachable: fall back to the .env codes rather than locking staff out
        }

        return $out;
    }

    /** Version of a group's code; a ticket issued before the code was changed stops working. */
    private static function version(string $group, array $stored): int
    {
        return $stored[$group]['ver'] ?? 0;
    }

    /** Group of the code, or null. Checks every group so timing does not reveal a near-miss. */
    public static function groupFor(string $code): ?string
    {
        $stored = self::stored();
        $found = null;
        foreach (array_keys((array) config('staff_gate.groups', [])) as $group) {
            if (!empty($stored[$group]['hash']) && self::verifyCode($code, $stored[$group]['hash'])) {
                $found = $group;
            }
        }
        foreach (self::codes() as $known => $group) {
            if (empty($stored[$group]['hash']) && hash_equals(hash('sha256', (string) $known), hash('sha256', $code))) {
                $found = $group;
            }
        }

        return $found;
    }

    private static function shortestEnvCode(string $group): int
    {
        $min = PHP_INT_MAX;
        foreach (self::codes() as $code => $g) {
            if ($g === $group) {
                $min = min($min, strlen((string) $code));
            }
        }

        return $min === PHP_INT_MAX ? 0 : $min;
    }

    /** @return array<int,array{group:string,roles:array,source:string,changed_at:?string,changed_by:?int}> */
    public static function overview(): array
    {
        $stored = self::stored();
        $envGroups = array_flip(array_values(self::codes()));
        $out = [];
        foreach ((array) config('staff_gate.groups', []) as $group => $roles) {
            $out[] = [
                'group'      => $group,
                'roles'      => array_values($roles),
                'source'     => !empty($stored[$group]['hash']) ? 'dashboard' : (isset($envGroups[$group]) ? 'server' : 'none'),
                'changed_at' => !empty($stored[$group]['hash']) ? ($stored[$group]['at'] ?? null) : null,
                'changed_by' => !empty($stored[$group]['hash']) ? ($stored[$group]['by'] ?? null) : null,
                // a server (.env) code shorter than 8 characters can be guessed by brute force: set a longer one from the dashboard
                'weak'       => empty($stored[$group]['hash']) && isset($envGroups[$group]) && self::shortestEnvCode($group) < self::minLength(),
            ];
        }

        return $out;
    }

    /** @return string|null error code: invalid_group | invalid_code | weak_code | code_in_use */
    public static function setCode(string $group, string $code, ?int $adminId): ?string
    {
        if (!isset(config('staff_gate.groups', [])[$group])) {
            return 'invalid_group';
        }
        if ($weak = self::codeWeakness($code)) {
            return $weak;
        }
        $owner = self::groupFor($code);
        if ($owner !== null && $owner !== $group) {
            return 'code_in_use'; // one code must open exactly one kind of account
        }
        $ver = self::version($group, self::stored()) + 1;
        app(SettingRepository::class)->set(self::KEY . $group, json_encode([
            'hash' => self::hashCode($code), 'ver' => $ver, 'at' => gmdate('c'), 'by' => $adminId,
        ]), 'global', null);

        return null;
    }

    /** Back to the .env code(s) of the group. Old tickets stop working. */
    public static function resetCode(string $group, ?int $adminId): bool
    {
        $stored = self::stored();
        if (empty($stored[$group]['hash'])) {
            return false;
        }
        // keep the row with an empty hash and a higher version, so tickets issued before the reset stay dead
        app(SettingRepository::class)->set(self::KEY . $group, json_encode([
            'hash' => '', 'ver' => $stored[$group]['ver'] + 1, 'at' => gmdate('c'), 'by' => $adminId,
        ]), 'global', null);

        return true;
    }

    // ───────── device identity (the lock belongs to the device, not to one browser) ─────────

    /** Network part of the device: IPv4 as is, IPv6 cut to its /64 (privacy addresses rotate inside it), IPv4-mapped IPv6 as IPv4. */
    private static function netKey(string $ip): string
    {
        $bin = @inet_pton(trim($ip));
        if ($bin === false) {
            return 'raw:' . strtolower(substr($ip, 0, 64));
        }
        if (strlen($bin) === 16) {
            $bin = strncmp($bin, str_repeat("\0", 10) . "\xff\xff", 12) === 0 ? substr($bin, 12) : substr($bin, 0, 8);
        }

        return bin2hex($bin);
    }

    private static function mac(string $value): string
    {
        return substr(hash_hmac('sha256', $value, 'uip-sg|' . (string) config('app.key', 'uip')), 0, 40);
    }

    private static function cookieName(): string
    {
        return (string) config('staff_gate.device_cookie', 'uip_sgd');
    }

    /**
     * Id from the signed device cookie ('' when the browser has none or it was tampered with).
     * $mint = true creates one (and remembers it on the request so the response can set the cookie).
     */
    public static function deviceId(Request $request, bool $mint = false): string
    {
        $raw = $request->cookies->get(self::cookieName());
        if (is_string($raw) && preg_match('/^([a-f0-9]{48})\.([a-f0-9]{40})$/', $raw, $m) === 1 && hash_equals(self::mac('dev|' . $m[1]), $m[2])) {
            return $m[1];
        }
        $minted = $request->attributes->get('staff_gate_device');
        if (is_string($minted) && $minted !== '') {
            return $minted;
        }
        if (!$mint) {
            return '';
        }
        $id = bin2hex(random_bytes(24));
        $request->attributes->set('staff_gate_device', $id);

        return $id;
    }

    /** True when the response has to hand this browser a (new) device cookie. */
    public static function needsCookie(Request $request): bool
    {
        $minted = $request->attributes->get('staff_gate_device');

        return is_string($minted) && $minted !== '';
    }

    public static function deviceCookie(string $id, Request $request): Cookie
    {
        return new Cookie(
            self::cookieName(), $id . '.' . self::mac('dev|' . $id), time() + 86400 * 365, '/', null,
            $request->isSecure(), true, false, Cookie::SAMESITE_LAX
        );
    }

    /** @return string[] counters of this caller: its network (shared by every browser on the machine) and, when it has one, its device cookie */
    public static function keys(string $ip, string $deviceId = ''): array
    {
        $keys = ['n' . self::mac('net|' . self::netKey($ip))];
        if ($deviceId !== '') {
            $keys[] = 'd' . self::mac('dev|' . $deviceId);
        }

        return $keys;
    }

    // ───────── brute-force protection ─────────

    /**
     * Runs the "is this caller locked? / is the code right? / count the failure" sequence one request at a time.
     * Without it, a tool firing hundreds of parallel requests (Burp Intruder, ffuf, Hydra…) all read the same
     * "attempts so far" before any of them writes it back, and gets far more guesses than the limit allows.
     * @return mixed the callback's result, or null when the gate is too busy (caller answers 429)
     */
    public static function exclusive(callable $fn)
    {
        try {
            return Cache::lock('staff_gate:mutex', 10)->block(4, $fn);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            return null;
        }
    }

    /** Pause after a wrong code (outside the lock). Grows with the misses already made, so guessing gets slower and slower. */
    public static function failureDelay(int $priorFails = 0): void
    {
        $ms = max(0, (int) config('staff_gate.failure_delay_ms', 900)) + 350 * min(8, max(0, $priorFails));
        if ($ms > 0) {
            usleep(($ms + random_int(0, 400)) * 1000);
        }
    }

    /** Seconds the caller must still wait (0 = free to try). $includeGlobal also counts the pause that hits every device. */
    public static function retryAfter(array $keys, bool $includeGlobal = true): int
    {
        $until = 0;
        foreach ($keys as $k) {
            $until = max($until, (int) Cache::get('staff_gate:lock:' . $k, 0));
        }
        if ($includeGlobal) {
            $until = max($until, (int) Cache::get('staff_gate:global_lock', 0));
        }

        return max(0, $until - time());
    }

    /** Wrong codes already counted against this device (highest of its counters). */
    public static function failures(array $keys): int
    {
        $n = 0;
        foreach ($keys as $k) {
            $n = max($n, (int) Cache::get('staff_gate:fail:' . $k, 0));
        }

        return $n;
    }

    /** Records a wrong code; returns attempts left before this device is locked (0 when it just got locked). */
    public static function registerFailure(array $keys): int
    {
        $max = max(1, (int) config('staff_gate.max_attempts', 4));
        $n = 0;
        foreach ($keys as $k) {
            $n = max($n, (int) Cache::get('staff_gate:fail:' . $k, 0) + 1);
        }
        foreach ($keys as $k) {
            Cache::put('staff_gate:fail:' . $k, $n, 3600); // network and cookie counters always move together
        }

        if ($n >= $max) {
            $strikes = 0;
            foreach ($keys as $k) {
                $strikes = max($strikes, (int) Cache::get('staff_gate:strikes:' . $k, 0));
            }
            $strikes++;
            $memory = max(1, (int) config('staff_gate.strike_memory_hours', 168)) * 3600;
            $minutes = min(
                max(1, (int) config('staff_gate.max_lock_minutes', 4320)),
                max(1, (int) config('staff_gate.lock_minutes', 30)) * (2 ** min(12, $strikes - 1))
            );
            foreach ($keys as $k) { // lock the network AND the cookie together: another browser on this machine is locked too
                Cache::put('staff_gate:strikes:' . $k, $strikes, $memory);
                Cache::put('staff_gate:peers:' . $k, $keys, $memory); // which counters were locked together (for staff-gate:unlock)
                Cache::put('staff_gate:lock:' . $k, time() + $minutes * 60, $minutes * 60);
                Cache::forget('staff_gate:fail:' . $k);
            }
        }

        // Distributed guessing: too many wrong codes overall in a short window -> everybody waits a bit.
        $gKey = 'staff_gate:global_fail';
        $g = (int) Cache::get($gKey, 0) + 1;
        Cache::put($gKey, $g, 600);
        if ($g >= max(10, (int) config('staff_gate.global_limit', 20))) {
            // Every repeat doubles the pause (15 min, 30, 60 … max 24 h), so spreading guesses over many IPs
            // (proxy lists, Burp / Hydra with rotating addresses) still cannot cover even a short code.
            $gs = (int) Cache::get('staff_gate:global_strikes', 0) + 1;
            Cache::put('staff_gate:global_strikes', $gs, 86400);
            $gm = min(1440, max(1, (int) config('staff_gate.global_lock_minutes', 15)) * (2 ** min(8, $gs - 1)));
            Cache::put('staff_gate:global_lock', time() + $gm * 60, $gm * 60);
            Cache::forget($gKey);
            \App\Support\SecurityLog::write('Staff gate - distributed guessing, gate paused for everyone', ['minutes' => $gm, 'strikes' => $gs]);
        }

        return max(0, $max - $n);
    }

    public static function clearFailures(array $keys): void
    {
        foreach ($keys as $k) {
            Cache::forget('staff_gate:fail:' . $k);
        }
    }

    /** Lifts a device's lock (artisan staff-gate:unlock <ip>): the network counters and every cookie counter that was locked with them. */
    public static function unlockNetwork(string $ip, bool $global = false): void
    {
        foreach (self::keys($ip) as $netKey) {
            $peers = Cache::get('staff_gate:peers:' . $netKey, []);
            foreach (array_unique(array_merge([$netKey], is_array($peers) ? $peers : [])) as $k) {
                Cache::forget('staff_gate:lock:' . $k);
                Cache::forget('staff_gate:fail:' . $k);
                Cache::forget('staff_gate:strikes:' . $k);
                Cache::forget('staff_gate:peers:' . $k);
            }
        }
        if ($global) {
            Cache::forget('staff_gate:global_lock');
            Cache::forget('staff_gate:global_fail');
            Cache::forget('staff_gate:global_strikes');
        }
    }

    // ───────── proof of work (a price on every guess) ─────────

    public static function powEnabled(): bool
    {
        return (bool) config('staff_gate.pow.enabled', true);
    }

    private static function powBitsFor(int $fails): int
    {
        $bits = (int) config('staff_gate.pow.bits', 16) + max(0, $fails) * (int) config('staff_gate.pow.step', 2);

        return max(8, min((int) config('staff_gate.pow.max_bits', 22), $bits));
    }

    /**
     * Puzzle for the browser: find a counter so that SHA-256(seed ":" counter) starts with `bits` zero bits.
     * The server-side copy (sealed token) is what is verified, so the numbers the browser gets back cannot be altered.
     * @return array{token:string,seed:string,bits:int,ttl:int}|null null when proof of work is switched off
     */
    public static function powChallenge(array $keys, string $ip): ?array
    {
        if (!self::powEnabled()) {
            return null;
        }
        $ttl = max(30, (int) config('staff_gate.pow.ttl', 120));
        $bits = self::powBitsFor(self::failures($keys));
        $seed = bin2hex(random_bytes(16));
        $token = UipJwtService::seal(UipJwtService::encode([
            'typ' => 'staff_pow', 'sd' => $seed, 'b' => $bits, 'j' => bin2hex(random_bytes(10)), 'nk' => self::mac('net|' . self::netKey($ip)),
        ], $ttl));

        return ['token' => $token, 'seed' => $seed, 'bits' => $bits, 'ttl' => $ttl];
    }

    private static function leadingZeroBits(string $bin): int
    {
        $bits = 0;
        for ($i = 0, $n = strlen($bin); $i < $n; $i++) {
            $b = ord($bin[$i]);
            if ($b === 0) {
                $bits += 8;
                continue;
            }
            for ($m = 0x80; $m > 0 && ($b & $m) === 0; $m >>= 1) {
                $bits++;
            }

            return $bits;
        }

        return $bits;
    }

    /** A puzzle answer counts once: the token is burned whether the answer is right or wrong. */
    public static function powValid($token, $counter, string $ip): bool
    {
        if (!self::powEnabled()) {
            return true;
        }
        if (is_int($counter)) {
            $counter = (string) $counter;
        }
        if (!is_string($token) || $token === '' || strlen($token) > 2048 || !is_string($counter) || preg_match('/^[0-9]{1,12}$/', $counter) !== 1) {
            return false;
        }
        $c = UipJwtService::decode($token);
        if (!$c || ($c['typ'] ?? null) !== 'staff_pow' || !isset($c['sd'], $c['b'], $c['j'], $c['nk'])) {
            return false;
        }
        if (!hash_equals((string) $c['nk'], self::mac('net|' . self::netKey($ip)))) {
            return false;
        }
        if (!Cache::add('staff_gate:pow:' . $c['j'], 1, max(30, (int) config('staff_gate.pow.ttl', 120)) + 10)) {
            return false; // already used
        }

        return self::leadingZeroBits(hash('sha256', $c['sd'] . ':' . $counter, true)) >= (int) $c['b'];
    }

    // ───────── ticket ─────────

    /** Short fingerprint that ties a ticket to the browser that earned it (network + User-Agent + device cookie), so a copied ticket is useless elsewhere. */
    private static function fingerprint(?string $ip, ?string $ua, string $deviceId = ''): string
    {
        $parts = [];
        if (config('staff_gate.bind_ip', true)) {
            $parts[] = self::netKey((string) $ip);
        }
        if (config('staff_gate.bind_ua', true)) {
            $parts[] = substr((string) $ua, 0, 300);
        }
        $parts[] = $deviceId;

        return substr(hash_hmac('sha256', implode('|', $parts), (string) config('app.key', 'uip')), 0, 32);
    }

    /** The ticket is a signed JWT wrapped in AES-256-GCM, so the browser cannot even read which group it opens. */
    public static function issue(string $group, ?string $ip = null, ?string $ua = null, string $deviceId = ''): string
    {
        return UipJwtService::seal(UipJwtService::encode([
            'typ' => self::TYP, 'grp' => $group, 'v' => self::version($group, self::stored()),
            'fp' => self::fingerprint($ip, $ua, $deviceId), 'jti' => bin2hex(random_bytes(12)),
        ], (int) config('staff_gate.ttl', 300)));
    }

    /** @return string[]|null staff roles the ticket opens, null when the ticket is missing / forged / expired / used up / from a locked device */
    public static function rolesFromTicket($ticket, ?string $ip = null, ?string $ua = null, ?string $deviceId = null): ?array
    {
        if (!is_string($ticket) || $ticket === '' || strlen($ticket) > 4096) {
            return null;
        }
        $claims = UipJwtService::decode($ticket);
        if (!$claims || ($claims['typ'] ?? null) !== self::TYP || !isset($claims['grp'])) {
            return null;
        }
        // A ticket only works from the browser (network + User-Agent + device cookie) that passed the gate.
        if (!isset($claims['fp']) || !hash_equals((string) $claims['fp'], self::fingerprint($ip, $ua, (string) $deviceId))) {
            return null;
        }
        // The code of that group was changed or reset after this ticket was issued: it no longer counts.
        if ((int) ($claims['v'] ?? 0) !== self::version((string) $claims['grp'], self::stored())) {
            return null;
        }
        // A device that is locked out holds no valid ticket, whatever it earned a minute ago.
        if (self::retryAfter(self::keys((string) $ip, (string) $deviceId), false) > 0) {
            return null;
        }
        // A ticket opens a few sign-in attempts only (staff_gate.ticket_uses): password guessing needs the code again and again.
        $uses = max(0, (int) config('staff_gate.ticket_uses', 3));
        if ($uses > 0) {
            $jti = (string) ($claims['jti'] ?? '');
            if ($jti === '') {
                return null;
            }
            $key = 'staff_gate:used:' . $jti;
            Cache::add($key, 0, (int) config('staff_gate.ttl', 300) + 60);
            if ((int) Cache::increment($key) > $uses) {
                return null;
            }
        }
        $roles = config('staff_gate.groups.' . $claims['grp']);

        return is_array($roles) ? array_values($roles) : null;
    }
}
