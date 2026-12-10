<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — بند 3: إعدادات القسم في قاعدة البيانات (فوق .env).
 *
 * الفكرة: كل الكود الموجود بيقرا الإعدادات من config('deen_*.…') (حوالي 20 مكان). بدل ما نعدّل كل الأماكن دي،
 * بنطبّق التعديلات المخزّنة في جدول deen_settings فوق الـ config وقت الإقلاع (AppServiceProvider::boot → DeenSettings::apply()).
 * فلو مفيش صف للمفتاح، القيمة بتفضل من .env زي ما هي (fallback)، ولو الجدول مش موجود (قبل migrate) كل حاجة بتشتغل زي الأول.
 *
 * الصلاحيات (محدّدة على الـ routes في routes/deen.php):
 *  - group "general" (الأقسام + الموديل الافتراضي): deen.manage
 *  - group "review"  (اشتراط الاعتماد ومراجعة الحلقات): deen.review
 *
 * الخصوصية: الإعدادات دي مفاتيح تشغيل عامة؛ مفيش فيها أي بيانات مستخدمين.
 */
final class DeenSettings
{
    public const TABLE = 'deen_settings';
    public const GROUP_GENERAL = 'general';
    public const GROUP_REVIEW = 'review';

    private const CACHE_KEY = 'deen:settings:v1';
    /** أقصى تأخير لو السيرفر عنده كاش محلي لكل instance (بعد التعديل الكاش بيتمسح فورًا على السيرفر اللي عدّل). */
    private const CACHE_TTL = 60;

    /** @var array<string,mixed> القيم الأصلية من .env قبل ما نطبّق أي تعديل (config path => value). */
    private static array $originals = [];

    /**
     * @return array<string,array<string,mixed>>
     */
    public static function definitions(): array
    {
        return [
            // ───── الأقسام (deen.manage) ─────
            'audio_enabled' => [
                'path' => 'deen_audio.enabled', 'type' => 'bool', 'group' => self::GROUP_GENERAL, 'section' => 'sections',
                'label_ar' => 'الصوتيات (القرّاء)', 'label_en' => 'Audio (reciters)',
                'hint_ar' => 'عند الإيقاف: لا تتوفر الصوتيات ولا تحميل الصوت للاستخدام دون اتصال.', 'hint_en' => 'When off: no audio and no offline audio packs.',
            ],
            'recitation_enabled' => [
                'path' => 'deen_recitation.enabled', 'type' => 'bool', 'group' => self::GROUP_GENERAL, 'section' => 'sections',
                'label_ar' => 'التسميع', 'label_en' => 'Recitation check',
                'hint_ar' => 'عند الإيقاف: لا يُقدَّم الكتالوج ولا النماذج.', 'hint_en' => 'When off: the catalog and models are not served.',
            ],
            'halaqat_enabled' => [
                'path' => 'deen_halaqat.enabled', 'type' => 'bool', 'group' => self::GROUP_GENERAL, 'section' => 'sections',
                'label_ar' => 'الحلقات', 'label_en' => 'Halaqat (study circles)',
                'hint_ar' => 'عند الإيقاف: لا تعمل الحلقات المباشرة ولا المسجّلة (المسجّلة تتبع الحلقات).', 'hint_en' => 'When off: live and recorded halaqat stop (recorded depends on halaqat).',
            ],
            'recorded_enabled' => [
                'path' => 'deen_halaqat.recorded.enabled', 'type' => 'bool', 'group' => self::GROUP_GENERAL, 'section' => 'sections',
                'label_ar' => 'الحلقات المسجّلة', 'label_en' => 'Recorded halaqat',
                'hint_ar' => 'يعمل فقط إذا كانت الحلقات مفعّلة.', 'hint_en' => 'Works only while halaqat is on.',
            ],
            'sync_enabled' => [
                'path' => 'deen_sync.enabled', 'type' => 'bool', 'group' => self::GROUP_GENERAL, 'section' => 'sections',
                'label_ar' => 'المزامنة', 'label_en' => 'Sync',
                'hint_ar' => 'عند الإيقاف: تتوقف المزامنة لكل المستخدمين (وتستمر الأجهزة محليًا).', 'hint_en' => 'When off: sync is closed for everyone (devices keep working locally).',
            ],

            'notification_sound' => [
                'path' => 'deen.notification_sound', 'type' => 'bool', 'group' => self::GROUP_GENERAL, 'section' => 'sections',
                'label_ar' => 'صوت إشعارات الدين', 'label_en' => 'Deen notification sound',
                'hint_ar' => 'عند الإيقاف: تظهر إشعارات الدين دون صوت تنبيه لكل المستخدمين (ولا تتأثر أصوات التذكير بالصلاة والأذكار).',
                'hint_en' => 'When off: Deen notifications show without an alert sound for everyone (prayer and dhikr reminder sounds are not affected).',
            ],

            // ───── الموديل الافتراضي للتسميع (deen.manage) ─────
            'recitation_default_model' => [
                'path' => 'deen_recitation.default_model', 'type' => 'enum', 'group' => self::GROUP_GENERAL, 'section' => 'recitation',
                'label_ar' => 'الموديل الافتراضي للتسميع', 'label_en' => 'Default recitation model',
                'hint_ar' => 'هو الوحيد الذي يظهر للمستخدمين؛ وإذا لم يكن متاحًا (غير معتمد/موقوف) يعرض الكتالوج البقية.', 'hint_en' => 'The only one shown to people; if unavailable (not approved/suspended) the catalog falls back.',
            ],

            // ───── الاعتماد والمراجعة (deen.review) ─────
            'require_approval' => [
                'path' => 'deen.require_approval', 'type' => 'bool', 'group' => self::GROUP_REVIEW, 'section' => 'review',
                'label_ar' => 'اشتراط الاعتماد الشرعي', 'label_en' => 'Require Sharia approval',
                'hint_ar' => 'عند التفعيل: لا يُقدَّم للمستخدمين أي مصدر غير معتمد.', 'hint_en' => 'When on: sources that are not approved are not served.',
            ],
            'allow_self_approve' => [
                'path' => 'deen.allow_self_approve', 'type' => 'bool', 'group' => self::GROUP_REVIEW, 'section' => 'review',
                'label_ar' => 'السماح باعتماد المصدر لمن قدّمه', 'label_en' => 'Allow approving what you submitted',
                'hint_ar' => 'عند الإيقاف: يجب أن يعتمد مراجع آخر.', 'hint_en' => 'When off: a different reviewer must approve.',
            ],
            'halaqat_require_review' => [
                'path' => 'deen_halaqat.require_review', 'type' => 'bool', 'group' => self::GROUP_REVIEW, 'section' => 'review',
                'label_ar' => 'مراجعة الحلقات قبل النشر', 'label_en' => 'Review halaqat before publishing',
                'hint_ar' => 'عند التفعيل: لا تظهر الحلقة إلا بعد اعتمادها.', 'hint_en' => 'When on: a halaqa is shown only after approval.',
            ],
            'halaqat_teacher_approval' => [
                'path' => 'deen_halaqat.teacher_requires_approval', 'type' => 'bool', 'group' => self::GROUP_REVIEW, 'section' => 'review',
                'label_ar' => 'اعتماد المعلّمين', 'label_en' => 'Teacher approval',
                'hint_ar' => 'عند التفعيل: ينتظر المعلّم الجديد الاعتماد قبل أن يفتح حلقات.', 'hint_en' => 'When on: a new teacher waits for approval before opening halaqat.',
            ],
        ];
    }

    /** @return list<string> مفاتيح مجموعة معيّنة. */
    public static function keysOf(string $group): array
    {
        $out = [];
        foreach (self::definitions() as $k => $d) {
            if ($d['group'] === $group) {
                $out[] = $k;
            }
        }

        return $out;
    }

    public static function tableReady(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * بيطبّق التعديلات المخزّنة على config(). آمن: لو الجدول/الكاش مش جاهزين بيتجاهل ومفيش أي استثناء بيطلع.
     * بيتنده عليه من AppServiceProvider::boot (مرة لكل ريكوست).
     */
    public static function apply(): void
    {
        try {
            self::captureOriginals();
            $values = self::overrides()['values'];
            foreach (self::definitions() as $key => $def) {
                if (array_key_exists($key, $values)) {
                    config([$def['path'] => $values[$key]]);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('deen.settings.apply_failed', ['error' => $e->getMessage()]);
        }
    }

    /** نسخة قصيرة بتتغيّر مع أي تعديل (للـ ETag حتى العملاء ياخدوا الحالة الجديدة). '0' = مفيش تعديلات. */
    public static function rev(): string
    {
        try {
            return (string) (self::overrides()['rev'] ?? '0');
        } catch (\Throwable) {
            return '0';
        }
    }

    /**
     * كل الإعدادات للعرض في الصفحة.
     *
     * @return array<string,mixed>
     */
    public static function describe(): array
    {
        self::captureOriginals();
        $rows = [];
        if (self::tableReady()) {
            try {
                foreach (DB::table(self::TABLE)->get(['key', 'value', 'updated_by', 'updated_at']) as $r) {
                    $rows[(string) $r->key] = $r;
                }
            } catch (\Throwable) {
                $rows = [];
            }
        }

        $items = [];
        foreach (self::definitions() as $key => $def) {
            $default = self::cast($def, self::$originals[$def['path']] ?? null);
            $row = $rows[$key] ?? null;
            $override = $row ? self::decode($key, $def, $row->value) : null;
            $hasOverride = $row !== null && $override !== null;

            $item = [
                'key'         => $key,
                'group'       => $def['group'],
                'section'     => $def['section'],
                'type'        => $def['type'],
                'label_ar'    => $def['label_ar'],
                'label_en'    => $def['label_en'],
                'hint_ar'     => $def['hint_ar'],
                'hint_en'     => $def['hint_en'],
                'value'       => $hasOverride ? $override : $default,
                'default'     => $default,
                'source'      => $hasOverride ? 'db' : 'env',
                'updated_by'  => $hasOverride ? ($row->updated_by !== null ? (int) $row->updated_by : null) : null,
                'updated_at'  => $hasOverride ? $row->updated_at : null,
            ];
            if ($def['type'] === 'enum') {
                $item['options'] = self::options($key);
            }
            $items[] = $item;
        }

        return [
            'ready' => self::tableReady(),
            'items' => $items,
            'rev'   => self::rev(),
        ];
    }

    /**
     * تعديل إعدادات مجموعة واحدة. القيمة null = رجوع للقيمة اللي في .env (مسح التعديل).
     *
     * @param  array<string,mixed>  $input  key => value|null
     * @return array<string,mixed>  describe() بعد التعديل
     *
     * @throws \InvalidArgumentException  لو مفتاح مش من المجموعة أو قيمة غلط (الرسالة JSON بـ errors)
     */
    public static function update(string $group, array $input, ?int $actorId, ?string $ip = null): array
    {
        if (!self::tableReady()) {
            throw new \RuntimeException('deen_settings_not_ready');
        }
        $defs = self::definitions();
        $allowed = self::keysOf($group);

        $errors = [];
        $clean = [];
        foreach ($input as $key => $value) {
            $key = (string) $key;
            if (!in_array($key, $allowed, true)) {
                $errors[$key] = ['unknown or not allowed for this group'];
                continue;
            }
            if ($value === null) {
                $clean[$key] = null;
                continue;
            }
            $v = self::cast($defs[$key], $value, true);
            if ($v === null) {
                $errors[$key] = ['invalid value'];
                continue;
            }
            if ($defs[$key]['type'] === 'enum' && !in_array($v, self::options($key), true)) {
                $errors[$key] = ['unknown option'];
                continue;
            }
            $clean[$key] = $v;
        }
        if ($errors !== []) {
            throw new \InvalidArgumentException(json_encode($errors, JSON_UNESCAPED_UNICODE));
        }
        if ($clean === []) {
            throw new \InvalidArgumentException(json_encode(['settings' => ['nothing to change']]));
        }

        self::captureOriginals();
        $before = self::overrides()['values'];

        DB::transaction(function () use ($clean, $actorId) {
            foreach ($clean as $key => $value) {
                if ($value === null) {
                    DB::table(self::TABLE)->where('key', $key)->delete();
                    continue;
                }
                $now = now();
                $exists = DB::table(self::TABLE)->where('key', $key)->exists();
                if ($exists) {
                    DB::table(self::TABLE)->where('key', $key)->update(['value' => json_encode($value), 'updated_by' => $actorId, 'updated_at' => $now]);
                } else {
                    DB::table(self::TABLE)->insert(['key' => $key, 'value' => json_encode($value), 'updated_by' => $actorId, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        });

        Cache::forget(self::CACHE_KEY);

        // نطبّق فورًا في نفس الريكوست (القيمة اللي اتمسحت بترجع لأصلها من .env).
        foreach ($clean as $key => $value) {
            $path = $defs[$key]['path'];
            config([$path => $value ?? (self::$originals[$path] ?? null)]);
        }

        // سجل تدقيق خفيف في اللوج: مفاتيح وقيم تشغيل بس.
        $changes = [];
        foreach ($clean as $key => $value) {
            $changes[$key] = ['from' => $before[$key] ?? null, 'to' => $value];
        }
        Log::info('deen.settings.changed', ['group' => $group, 'actor_id' => $actorId, 'ip' => $ip, 'changes' => $changes]);

        // بند 6: نفس التغيير في سجل التدقيق الموحّد (بيظهر في سجل نشاط الأدمن). مفاتيح وقيم تشغيل بس. الفشل هنا مبيكسرش الحفظ.
        try {
            app(\App\Services\AuditLogService::class)->record($actorId, 'deen.settings.update', 'deen_settings', null, null, ['group' => $group, 'changes' => $changes], $ip);
        } catch (\Throwable $e) {
            Log::warning('deen.settings.audit_failed', ['error' => $e->getMessage()]);
        }

        return self::describe();
    }

    /** بيمسح الكاش والقيم الأصلية المحفوظة في الـ process (للاختبارات، أو بعد تغيير .env في worker طويل). */
    public static function forget(): void
    {
        self::$originals = [];
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (\Throwable) {
        }
    }

    // ─────────────────────────── داخلي ───────────────────────────

    private static function captureOriginals(): void
    {
        if (self::$originals !== []) {
            return;
        }
        foreach (self::definitions() as $def) {
            self::$originals[$def['path']] = config($def['path']);
        }
    }

    /**
     * @return array{values:array<string,mixed>,rev:string}
     */
    private static function overrides(): array
    {
        $empty = ['values' => [], 'rev' => '0'];
        try {
            return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, function () use ($empty) {
                if (!Schema::hasTable(self::TABLE)) {
                    return $empty;
                }
                $defs = self::definitions();
                $values = [];
                $stamp = [];
                foreach (DB::table(self::TABLE)->get(['key', 'value', 'updated_at']) as $r) {
                    $key = (string) $r->key;
                    if (!isset($defs[$key])) {
                        continue;
                    }
                    $v = self::decode($key, $defs[$key], $r->value);
                    if ($v === null) {
                        continue;
                    }
                    $values[$key] = $v;
                    $stamp[] = $key . '=' . json_encode($v) . '@' . $r->updated_at;
                }
                ksort($values);
                sort($stamp);

                return ['values' => $values, 'rev' => $values === [] ? '0' : substr(md5(implode('|', $stamp)), 0, 10)];
            });
        } catch (\Throwable) {
            return $empty;
        }
    }

    /** @return list<string> */
    private static function options(string $key): array
    {
        if ($key === 'recitation_default_model') {
            return array_values(array_map('strval', array_keys((array) config('deen_recitation.models', []))));
        }

        return [];
    }

    private static function decode(string $key, array $def, ?string $raw): mixed
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $v = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return null;
        }
        $v = self::cast($def, $v, true);
        if ($v !== null && $def['type'] === 'enum' && !in_array($v, self::options($key), true)) {
            return null; // موديل اتشال من الـ config بعد ما اتحفظ: نرجع للـ env بدل ما نكسر الكتالوج.
        }

        return $v;
    }

    /**
     * @param  bool  $strict  true = بيرفض القيم الغريبة (null)، false = قراءة الـ config زي ما هي.
     */
    private static function cast(array $def, mixed $value, bool $strict = false): mixed
    {
        if ($def['type'] === 'bool') {
            if (is_bool($value)) {
                return $value;
            }
            if (!$strict) {
                return (bool) $value;
            }
            if ($value === 1 || $value === '1' || $value === 'true') {
                return true;
            }
            if ($value === 0 || $value === '0' || $value === 'false') {
                return false;
            }

            return null;
        }

        // enum / string
        if (is_string($value) && $value !== '' && strlen($value) <= 80 && preg_match('/^[a-z0-9._-]+$/i', $value)) {
            return $value;
        }

        return $strict ? null : (is_scalar($value) ? (string) $value : null);
    }
}
