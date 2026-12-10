<?php

namespace App\Services;

use App\Models\UIPullUserLimit;
use Illuminate\Support\Facades\DB;

/**
 * Admin → UIPull Control: كل إعداد في UIPull يقدر الأدمن يغيّره وقت التشغيل (من غير .env ولا deploy).
 * القيمة بتتخزن في جدول `settings` (scope=global) بمفتاح `uipull_<key>`؛ لو مفيش override بنرجع لـ config/uipull.php (.env).
 * نفس فكرة DriveAdminSettings.
 *
 * التطبيق: UIPullService / UIPullDownloader / UIPullJobService بيندهوا applyToConfig() في الـ constructor، فكل كود UIPull
 * اللي بيقرا config('uipull.*') بياخد قيمة الأدمن تلقائيًا.
 *
 * الحصة اليومية (الأولوية): تخصيص المستخدم (uipull_user_limits.daily_limit) > حد الدور (role_daily_limit) > الحد العام (daily_limit).
 * 0 = بلا حد. لو المستخدم عنده أكتر من دور بياخد أكبر حد دور.
 */
class UIPullAdminSettings
{
    public const PREFIX = 'uipull_';

    public const GROUPS = ['system', 'access', 'limits', 'sources'];

    /** @var array<string,string>|null */
    private static ?array $cache = null;
    private static int $cacheAt = 0;
    /** @var array<string,mixed>|null قيم config/uipull.php الأصلية (قبل override الأدمن). */
    private static ?array $base = null;
    /** @var array<int,array> */
    private static array $limitMemo = [];
    private static int $limitMemoAt = 0;

    private static function base(string $k)
    {
        if (self::$base === null) {
            self::$base = [
                'enabled'       => (bool) config('uipull.enabled'),
                'daily_limit'   => (int) config('uipull.daily_limit'),
                'max_active'    => (int) config('uipull.max_active'),
                'max_mb'        => (int) config('uipull.max_mb'),
                'max_minutes'   => (int) config('uipull.max_minutes'),
                'blocked_hosts' => array_values((array) config('uipull.blocked_hosts', [])),
            ];
        }

        return self::$base[$k];
    }

    /** @return array<string, array{group:string,type:string,default:mixed,min?:int,max?:int,max_length?:int}> */
    public static function catalog(): array
    {
        return [
            // -- النظام ----------------------------------------------------
            'feature_uipull'      => ['group' => 'system', 'type' => 'bool', 'default' => self::base('enabled')],
            'maintenance_message' => ['group' => 'system', 'type' => 'string', 'default' => '', 'max_length' => 300],

            // -- مين يستخدمه (فاضي = كل الأدوار اللي ليها جهازي) ------------
            'allowed_roles' => ['group' => 'access', 'type' => 'list_role', 'default' => []],

            // -- الحصة والحدود ---------------------------------------------
            'daily_limit'      => ['group' => 'limits', 'type' => 'int', 'default' => self::base('daily_limit'), 'min' => 0, 'max' => 1000],
            'role_daily_limit' => ['group' => 'limits', 'type' => 'map_int', 'default' => []],
            'max_active'       => ['group' => 'limits', 'type' => 'int', 'default' => self::base('max_active'), 'min' => 1, 'max' => 10],
            'max_mb'           => ['group' => 'limits', 'type' => 'int', 'default' => self::base('max_mb'), 'min' => 1, 'max' => 10240],
            'max_minutes'      => ['group' => 'limits', 'type' => 'int', 'default' => self::base('max_minutes'), 'min' => 1, 'max' => 1440],

            // -- مواقع ممنوعة (بتتضاف لـ UIPULL_BLOCKED_HOSTS في .env) -----
            'blocked_hosts' => ['group' => 'sources', 'type' => 'list_host', 'default' => []],
        ];
    }

    // ------------------------------------------------------------------
    // القراءة
    // ------------------------------------------------------------------

    private static function stored(): array
    {
        if (self::$cache !== null && (time() - self::$cacheAt) < 3) {
            return self::$cache;
        }
        $out = [];
        try {
            $rows = DB::table('settings')
                ->where('scope', 'global')
                ->whereNull('user_id')
                ->where('key', 'like', self::PREFIX . '%')
                ->get(['key', 'value']);
            foreach ($rows as $row) {
                $out[substr($row->key, strlen(self::PREFIX))] = $row->value;
            }
        } catch (\Throwable $e) {
            // جدول settings مش موجود لسه -> الافتراضي.
        }
        self::$cache = $out;
        self::$cacheAt = time();

        return $out;
    }

    public static function flush(): void
    {
        self::$cache = null;
        self::$cacheAt = 0;
        self::$limitMemo = [];
        self::$limitMemoAt = 0;
    }

    public static function isOverridden(string $key): bool
    {
        $stored = self::stored();

        return isset($stored[$key]) && $stored[$key] !== '';
    }

    /** @return bool|int|string|array */
    public static function get(string $key)
    {
        $def = self::catalog()[$key] ?? null;
        if ($def === null) {
            throw new \InvalidArgumentException('Unknown UIPull setting: ' . $key);
        }
        $stored = self::stored();
        if (!isset($stored[$key]) || ($stored[$key] === '' && $def['type'] !== 'string')) {
            return $def['default'];
        }

        return self::decode($def['type'], (string) $stored[$key], $def['default']);
    }

    /** يطبّق قيم الأدمن على config('uipull.*') عشان باقي الكود يلتقطها. آمن لو الجدول مش موجود. */
    public static function applyToConfig(): void
    {
        try {
            config([
                'uipull.enabled'       => (bool) self::get('feature_uipull'),
                'uipull.daily_limit'   => (int) self::get('daily_limit'),
                'uipull.max_active'    => (int) self::get('max_active'),
                'uipull.max_mb'        => (int) self::get('max_mb'),
                'uipull.max_minutes'   => (int) self::get('max_minutes'),
                'uipull.blocked_hosts' => array_values(array_unique(array_merge((array) self::base('blocked_hosts'), (array) self::get('blocked_hosts')))),
            ]);
        } catch (\Throwable $e) {
            // نسيب القيم الأصلية.
        }
    }

    public static function snapshot(): array
    {
        $values = [];
        foreach (self::catalog() as $key => $def) {
            $values[$key] = [
                'group'      => $def['group'],
                'type'       => $def['type'],
                'value'      => self::get($key),
                'default'    => $def['default'],
                'overridden' => self::isOverridden($key),
                'min'        => $def['min'] ?? null,
                'max'        => $def['max'] ?? null,
                'max_length' => $def['max_length'] ?? null,
            ];
        }

        return [
            'groups'          => self::GROUPS,
            'values'          => $values,
            'env_blocked_hosts' => array_values((array) self::base('blocked_hosts')),
            'available_roles' => array_values((array) config('roles.available', [])),
        ];
    }

    // ------------------------------------------------------------------
    // الحصة والمنع لكل مستخدم
    // ------------------------------------------------------------------

    /**
     * يحمّل تخصيص + أدوار مجموعة مستخدمين مرة واحدة (للقوائم) عشان مفيش N+1.
     *
     * @param int[] $uids
     */
    public static function prime(array $uids): void
    {
        if (self::$limitMemo && (time() - self::$limitMemoAt) >= 3) { // workers طويلة: متفضلش على قيمة قديمة
            self::$limitMemo = [];
        }
        $uids = array_values(array_unique(array_filter(array_map('intval', $uids), fn ($i) => $i > 0 && !isset(self::$limitMemo[$i]))));
        if (!$uids) {
            return;
        }
        $limits = [];
        $roles = [];
        try {
            $limits = UIPullUserLimit::query()->whereIn('user_id', $uids)->get()->keyBy('user_id')->all();
            foreach (DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->whereIn('user_roles.user_id', $uids)
                ->get(['user_roles.user_id', 'roles.slug']) as $r) {
                $roles[(int) $r->user_id][] = (string) $r->slug;
            }
        } catch (\Throwable $e) {
            // الجدول لسه معمولهوش migrate -> بدون تخصيصات.
        }
        self::$limitMemoAt = self::$limitMemoAt ?: time();
        foreach ($uids as $uid) {
            self::$limitMemo[$uid] = self::resolve($limits[$uid] ?? null, $roles[$uid] ?? []);
        }
    }

    /** @return array{daily_limit:int,source:string,blocked:bool,reason:?string,note:?string,has_override:bool,override:array} */
    public static function limitsFor(int $uid): array
    {
        if (!isset(self::$limitMemo[$uid])) {
            self::prime([$uid]);
        }

        return self::$limitMemo[$uid] ?? self::resolve(null, []);
    }

    private static function resolve(?UIPullUserLimit $row, array $roleSlugs): array
    {
        $limit = (int) self::get('daily_limit');
        $source = 'global';
        $roleMap = (array) self::get('role_daily_limit');
        $best = null;
        foreach ($roleSlugs as $slug) {
            if (isset($roleMap[$slug])) {
                $v = (int) $roleMap[$slug];
                $best = ($best === null) ? $v : (($best === 0 || $v === 0) ? 0 : max($best, $v));
            }
        }
        if ($best !== null) {
            $limit = $best;
            $source = 'role';
        }
        if ($row && $row->daily_limit !== null) {
            $limit = (int) $row->daily_limit;
            $source = 'user';
        }

        return [
            'daily_limit'  => $limit,
            'source'       => $source,
            'blocked'      => (bool) ($row?->blocked),
            'reason'       => $row?->reason,
            'note'         => $row?->note,
            'has_override' => $row !== null,
            'override'     => $row ? ['daily_limit' => $row->daily_limit, 'blocked' => (bool) $row->blocked, 'reason' => $row->reason, 'note' => $row->note] : [],
        ];
    }

    /** الحد اليومي الفعلي لمستخدم (0 = بلا حد). */
    public static function dailyLimitFor(int $uid): int
    {
        return (int) self::limitsFor($uid)['daily_limit'];
    }

    /**
     * هل UIPull مقفول لهذا المستخدم؟ null = مسموح. غير كده [رسالة، HTTP، كود].
     * (فحص "جهازي" نفسه بيتعمل قبل ده في DriveAdminSettings::denial.)
     *
     * @return array{0:string,1:int,2:string}|null
     */
    public static function denial(int $uid, ?string $role = null): ?array
    {
        if (!(bool) self::get('feature_uipull')) {
            $m = trim((string) self::get('maintenance_message'));

            return [$m !== '' ? $m : 'UIPE Pull متوقف حاليًا من الإدارة.', 503, 'disabled'];
        }
        // العضو العام يملك UIPull مجانًا لكل عضو (config/member.php → free_sections)، فلا تُقيّده قائمة الأدوار؛
        // ولو أرادت الإدارة منعه فلها مفتاح الميزة أو قفل المستخدم الواحد.
        $roles = (array) self::get('allowed_roles');
        if ($role !== null && $role !== 'member' && $roles && !in_array($role, $roles, true)) {
            return ['UIPE Pull غير متاح لنوع حسابك.', 403, 'role'];
        }
        $l = self::limitsFor($uid);
        if ($l['blocked']) {
            $r = trim((string) $l['reason']);

            return [$r !== '' ? $r : 'أوقفت الإدارة UIPE Pull على حسابك.', 403, 'blocked'];
        }

        return null;
    }

    /**
     * يحفظ تخصيص مستخدم. أي مفتاح غايب = مايتغيّرش. daily_limit فاضي/null = وراثة.
     *
     * @return array{errors:array<string,string>,old:array,new:array}
     */
    public static function setUserLimits(int $uid, array $in, int $adminId): array
    {
        $errors = [];
        $row = UIPullUserLimit::query()->where('user_id', $uid)->first();
        $old = $row ? $row->only(['daily_limit', 'blocked', 'reason', 'note']) : [];
        $data = [];

        if (array_key_exists('daily_limit', $in)) {
            $v = $in['daily_limit'];
            if ($v === null || $v === '') {
                $data['daily_limit'] = null;
            } elseif (!is_numeric($v) || (int) $v < 0 || (int) $v > 1000 || (string) (int) $v !== (string) (int) $v) {
                $errors['daily_limit'] = 'Daily limit must be 0 (unlimited) to 1000.';
            } else {
                $data['daily_limit'] = (int) $v;
            }
        }
        if (array_key_exists('blocked', $in)) {
            $b = filter_var($in['blocked'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($b === null) {
                $errors['blocked'] = 'Must be true or false.';
            } else {
                $data['blocked'] = $b;
            }
        }
        foreach (['reason' => 255, 'note' => 2000] as $f => $max) {
            if (array_key_exists($f, $in)) {
                $s = trim((string) $in[$f]);
                if (mb_strlen($s) > $max) {
                    $errors[$f] = 'Maximum length is ' . $max . '.';
                } else {
                    $data[$f] = $s === '' ? null : $s;
                }
            }
        }
        if ($errors) {
            return ['errors' => $errors, 'old' => $old, 'new' => $old];
        }

        $row = $row ?: new UIPullUserLimit(['user_id' => $uid]);
        $row->fill($data + ['updated_by' => $adminId])->save();
        self::flush();

        return ['errors' => [], 'old' => $old, 'new' => $row->only(['daily_limit', 'blocked', 'reason', 'note'])];
    }

    /** @return array{old:array,new:array} */
    public static function resetUserLimits(int $uid): array
    {
        $row = UIPullUserLimit::query()->where('user_id', $uid)->first();
        $old = $row ? $row->only(['daily_limit', 'blocked', 'reason', 'note']) : [];
        if ($row) {
            $row->delete();
        }
        self::flush();

        return ['old' => $old, 'new' => []];
    }

    // ------------------------------------------------------------------
    // الكتابة
    // ------------------------------------------------------------------

    /** @return array{changed:array,errors:array} */
    public static function setMany(array $values): array
    {
        $catalog = self::catalog();
        $errors = [];
        $clean = [];

        foreach ($values as $key => $raw) {
            if (!isset($catalog[$key])) {
                $errors[$key] = 'Unknown setting.';
                continue;
            }
            if ($raw === null) {
                $clean[$key] = null; // null = رجّع للافتراضي (.env)
                continue;
            }
            [$ok, $val, $err] = self::coerce($catalog[$key], $raw);
            if (!$ok) {
                $errors[$key] = $err;
                continue;
            }
            $clean[$key] = $val;
        }
        if ($errors) {
            return ['changed' => [], 'errors' => $errors];
        }

        $changed = [];
        foreach ($clean as $key => $val) {
            $old = self::get($key);
            if ($val === null) {
                DB::table('settings')->where('scope', 'global')->whereNull('user_id')->where('key', self::PREFIX . $key)->delete();
            } else {
                app(\App\Repositories\SettingRepository::class)->set(self::PREFIX . $key, self::encode($catalog[$key]['type'], $val));
            }
            self::flush();
            $new = self::get($key);
            if ($old !== $new) {
                $changed[$key] = ['old' => $old, 'new' => $new];
            }
        }
        self::flush();

        return ['changed' => $changed, 'errors' => []];
    }

    public static function resetAll(): int
    {
        $n = DB::table('settings')->where('scope', 'global')->whereNull('user_id')->where('key', 'like', self::PREFIX . '%')->delete();
        self::flush();

        return (int) $n;
    }

    private static function encode(string $type, $val): string
    {
        return match ($type) {
            'bool'   => $val ? '1' : '0',
            'int'    => (string) (int) $val,
            'string' => (string) $val,
            default  => json_encode($val, JSON_UNESCAPED_UNICODE),
        };
    }

    private static function decode(string $type, string $raw, $default)
    {
        switch ($type) {
            case 'bool':
                return $raw === '1' || strtolower($raw) === 'true';
            case 'int':
                return is_numeric($raw) ? (int) $raw : $default;
            case 'string':
                return $raw;
            default:
                $j = json_decode($raw, true);

                return is_array($j) ? $j : $default;
        }
    }

    private static function coerce(array $def, $raw): array
    {
        switch ($def['type']) {
            case 'bool':
                $b = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

                return $b === null ? [false, null, 'Must be true or false.'] : [true, $b, ''];
            case 'int':
                if (!is_numeric($raw) || (string) (int) $raw !== (string) (int) $raw) {
                    return [false, null, 'Must be a whole number.'];
                }
                $n = (int) $raw;
                if (isset($def['min']) && $n < $def['min']) {
                    return [false, null, 'Minimum is ' . $def['min'] . '.'];
                }
                if (isset($def['max']) && $n > $def['max']) {
                    return [false, null, 'Maximum is ' . $def['max'] . '.'];
                }

                return [true, $n, ''];
            case 'string':
                $s = trim((string) $raw);
                if (isset($def['max_length']) && mb_strlen($s) > $def['max_length']) {
                    return [false, null, 'Maximum length is ' . $def['max_length'] . '.'];
                }

                return [true, $s, ''];
            case 'map_int':
                if (!is_array($raw)) {
                    return [false, null, 'Must be a map of role => daily limit.'];
                }
                $allowed = (array) config('roles.available', []);
                $out = [];
                foreach ($raw as $role => $n) {
                    $role = (string) $role;
                    if ($allowed && !in_array($role, $allowed, true)) {
                        return [false, null, 'Unknown role: ' . $role];
                    }
                    if ($n === null || $n === '') {
                        continue; // فاضي = من غير حد خاص بالدور
                    }
                    if (!is_numeric($n) || (int) $n < 0 || (int) $n > 1000) {
                        return [false, null, 'Limit for ' . $role . ' must be 0 (unlimited) to 1000.'];
                    }
                    $out[$role] = (int) $n;
                }

                return [true, $out, ''];
            case 'list_host':
                if (!is_array($raw)) {
                    return [false, null, 'Must be a list.'];
                }
                $out = [];
                foreach ($raw as $h) {
                    $h = strtolower(trim((string) $h));
                    $h = preg_replace('#^https?://#', '', $h);
                    $h = preg_replace('#/.*$#', '', (string) $h);
                    $h = ltrim((string) $h, '.');
                    if ($h === '') {
                        continue;
                    }
                    if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $h)) {
                        return [false, null, 'Invalid domain: ' . $h];
                    }
                    $out[$h] = true;
                }
                if (count($out) > 200) {
                    return [false, null, 'Too many entries.'];
                }

                return [true, array_keys($out), ''];
            default: // list_role
                if (!is_array($raw)) {
                    return [false, null, 'Must be a list.'];
                }
                $allowed = (array) config('roles.available', []);
                $vals = array_values(array_unique(array_map('strval', $raw)));
                foreach ($vals as $v) {
                    if ($allowed && !in_array($v, $allowed, true)) {
                        return [false, null, 'Unknown role: ' . $v];
                    }
                }

                return [true, $vals, ''];
        }
    }
}
