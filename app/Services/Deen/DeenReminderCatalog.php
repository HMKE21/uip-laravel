<?php

namespace App\Services\Deen;

/**
 * قسم الدين — F4: بناء كتالوج التذكيرات من config/deen_reminders.php.
 * بيتحقق من كل عنصر (وقت HH:MM، أيام 0-6، معرّف، مسار نسبي آمن) ويشيل أي عنصر غلط بدل ما يبوّظ الرد كله،
 * ومن غير أي استعلام داتا بيز. بياخد الإعدادات في الـ constructor عشان يتختبر من غير لارافيل.
 */
class DeenReminderCatalog
{
    private const ID_RE = '/^[a-z][a-z0-9_]{1,39}$/';
    private const TIME_RE = '/^([01]\d|2[0-3]):[0-5]\d$/';
    /** مسارات داخل /deen/ مسموح بيها: فاضي، resume، أو مقاطع حروف/أرقام/شرطات مفصولة بـ /. */
    private const LINK_RE = '#^(|resume|[a-z0-9-]+(/[a-z0-9-]+)*)$#';
    /** الصلوات اللي ينفع التذكير قبلها (المواقيت بتتحسب على الجهاز — بند 5). */
    public const PRAYERS = ['fajr', 'dhuhr', 'asr', 'maghrib', 'isha'];

    /** @param array<string,mixed> $config */
    public function __construct(private array $config)
    {
    }

    public static function fromConfig(): self
    {
        return new self((array) config('deen_reminders', []));
    }

    public function enabled(): bool
    {
        return (bool) ($this->config['enabled'] ?? false);
    }

    /**
     * التذكيرات الذكية (المرحلة 1 — بند 5): «قبل الصلاة» و«الأيام البيض». جدولتها بتتحسب على الجهاز من مواقيت الصلاة والتاريخ الهجري،
     * فمتفعّلة بس لما الفرونت الجديد يتنشر (DEEN_REMINDERS_SMART=true). قبل كده بتفضل «قريبًا» عشان نسخة فرونت قديمة متجدولهاش غلط.
     */
    public function smart(): bool
    {
        return (bool) ($this->config['smart_schedules'] ?? false);
    }

    /** تغيّر بتغيّر المحتوى (بيدخل في الـ ETag). */
    public function version(): string
    {
        return substr(md5(json_encode([(int) ($this->config['revision'] ?? 1), $this->enabled(), $this->smart(), $this->items(), $this->limits()])), 0, 12);
    }

    /** @return array{min_gap_minutes:int,max_custom:int,max_title:int} */
    public function limits(): array
    {
        $l = (array) ($this->config['limits'] ?? []);

        return [
            'max_custom'      => max(0, min(50, (int) ($l['max_custom'] ?? 10))),
            'max_title'       => max(10, min(120, (int) ($l['max_title'] ?? 60))),
            'min_gap_minutes' => max(1, min(120, (int) ($l['min_gap_minutes'] ?? 5))),
        ];
    }

    /** @return array<string,string> */
    public function channel(): array
    {
        $c = (array) ($this->config['channel'] ?? []);
        $s = static fn ($k, $d) => mb_substr(trim((string) ($c[$k] ?? $d)), 0, 120);

        return [
            'id'             => preg_match('/^[a-z0-9-]{3,40}$/', (string) ($c['id'] ?? '')) ? (string) $c['id'] : 'deen-reminders',
            'name_ar'        => $s('name_ar', 'تذكيرات الدين'),
            'name_en'        => $s('name_en', 'Deen reminders'),
            'description_ar' => $s('description_ar', ''),
            'description_en' => $s('description_en', ''),
        ];
    }

    /**
     * العناصر الصالحة فقط، بترتيبها في الإعدادات.
     * @return list<array<string,mixed>>
     */
    public function items(): array
    {
        if (!$this->enabled()) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ((array) ($this->config['items'] ?? []) as $it) {
            $n = $this->normalize($it);
            if ($n === null || isset($seen[$n['id']])) {
                continue;
            }
            $seen[$n['id']] = true;
            $out[] = $n;
        }

        return $out;
    }

    /** @return array<string,mixed> الرد الكامل للـ API */
    public function toArray(): array
    {
        return [
            'enabled'  => $this->enabled(),
            'schema'   => 2,
            'smart'    => $this->smart(),
            'version'  => $this->version(),
            'limits'   => $this->limits(),
            'channel'  => $this->channel(),
            'items'    => $this->items(),
        ];
    }

    /** @return array<string,mixed>|null */
    private function normalize(mixed $it): ?array
    {
        if (!is_array($it)) {
            return null;
        }
        $id = (string) ($it['id'] ?? '');
        $kind = (string) ($it['kind'] ?? '');
        $time = (string) ($it['time'] ?? '');
        $link = (string) ($it['link'] ?? '');
        if (!preg_match(self::ID_RE, $id) || !in_array($kind, ['daily', 'weekly'], true)
            || !preg_match(self::TIME_RE, $time) || !preg_match(self::LINK_RE, $link)) {
            return null;
        }
        $titleAr = trim((string) ($it['title_ar'] ?? ''));
        $titleEn = trim((string) ($it['title_en'] ?? ''));
        if ($titleAr === '' || $titleEn === '') {
            return null;
        }
        $days = [];
        foreach ((array) ($it['days'] ?? []) as $d) {
            if (is_int($d) && $d >= 0 && $d <= 6) {
                $days[$d] = $d;
            }
        }
        $days = array_values($days);
        sort($days);
        if ($kind === 'daily') {
            $days = [0, 1, 2, 3, 4, 5, 6];
        }
        $schedule = (string) ($it['schedule'] ?? 'fixed');
        if (!in_array($schedule, ['fixed', 'prayer', 'hijri'], true)) {
            return null;
        }
        $extra = [];
        if ($schedule === 'prayer') {
            $off = (int) ($it['offset_minutes'] ?? -10);
            $prayers = array_values(array_unique(array_filter((array) ($it['prayers'] ?? self::PRAYERS), fn ($p) => is_string($p) && in_array($p, self::PRAYERS, true))));
            if ($off < -60 || $off > -1 || !$prayers) {
                return null;
            }
            $extra = ['offset_minutes' => $off, 'prayers' => $prayers];
            $days = [0, 1, 2, 3, 4, 5, 6];
        } elseif ($schedule === 'hijri') {
            $hd = [];
            foreach ((array) ($it['hijri_days'] ?? []) as $d) {
                if (is_int($d) && $d >= 1 && $d <= 30) {
                    $hd[$d] = $d;
                }
            }
            $hd = array_values($hd);
            sort($hd);
            if (!$hd) {
                return null;
            }
            $except = [];
            foreach ((array) ($it['hijri_except'] ?? []) as $pair) {
                if (is_array($pair) && count($pair) === 2 && is_int($pair[0]) && is_int($pair[1]) && $pair[0] >= 1 && $pair[0] <= 12 && $pair[1] >= 1 && $pair[1] <= 30) {
                    $except[] = [$pair[0], $pair[1]];
                }
            }
            $extra = ['hijri_days' => $hd, 'hijri_except' => $except];
        }

        $requires = isset($it['requires']) && $it['requires'] !== '' ? (string) $it['requires'] : null;
        $available = (bool) ($it['available'] ?? true) && $requires === null;
        // عنصر «ذكي» (المواقيت / الهجري) بيتفتح لما التذكيرات الذكية تتفعّل في الإعدادات.
        if ($schedule !== 'fixed' && !empty($it['smart']) && $this->smart()) {
            $requires = null;
            $available = true;
        }
        // عنصر ثابت متاح لازم يكون له أيام (الأسبوعي من غير أيام معناه مفيش حاجة تتجدول).
        if ($available && $schedule === 'fixed' && $days === []) {
            return null;
        }

        return [
            'id'        => $id,
            'group'     => preg_match('/^[a-z]{2,20}$/', (string) ($it['group'] ?? '')) ? (string) $it['group'] : 'other',
            'kind'      => $kind,
            'schedule'  => $schedule,
            'icon'      => preg_match('/^[a-z0-9-]{2,30}$/', (string) ($it['icon'] ?? '')) ? (string) $it['icon'] : 'bell',
            'time'      => $time,
            'days'      => $days,
            'link'      => $link,
            'requires'  => $requires,
            'available' => $available,
            'title_ar'  => mb_substr($titleAr, 0, 80),
            'title_en'  => mb_substr($titleEn, 0, 80),
            'body_ar'   => mb_substr(trim((string) ($it['body_ar'] ?? '')), 0, 200),
            'body_en'   => mb_substr(trim((string) ($it['body_en'] ?? '')), 0, 200),
        ] + $extra;
    }
}
